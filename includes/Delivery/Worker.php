<?php

/**
 * Delivery Worker
 *
 * Runs one delivery attempt: claim the row, call the provider, record the
 * attempt, then mark the delivery done, schedule the next attempt, or fail it.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Controllers\Submissions\Handler;
use StreameryForms\Core\Debug;
use StreameryForms\Core\FormRegistry;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\DeliveryAttempts;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Providers;
use StreameryForms\Providers\AbstractProvider;
use StreameryForms\Providers\Registry;
use StreameryForms\Traits\Base;

defined('ABSPATH') || exit;

/**
 * Class Worker
 *
 * Every dispatch path (inline after the response, loopback, Action Scheduler,
 * synchronous, manual retry) ends up in process(). The atomic claim makes it
 * safe for several paths to trigger the same delivery: only the request that
 * flips the row from pending to running sends anything.
 *
 * Only the delivery ID goes into the Action Scheduler tables; no personal
 * data.
 */
final class Worker
{
	use Base;

	/**
	 * Action Scheduler hook. Argument: the delivery ID.
	 */
	public const HOOK = 'streamery_forms_deliver';

	/**
	 * Action Scheduler group.
	 */
	public const GROUP = 'streamery-forms';

	/**
	 * A run still marked running after this many seconds is considered hung.
	 */
	public const STALE_AFTER = 600;

	/**
	 * Maximum number of hung runs reset per call.
	 */
	private const STALE_BATCH = 50;

	/**
	 * Allowed values for the dispatch column.
	 */
	public const DISPATCHES = array('inline', 'loopback', 'queue', 'sync', 'manual');

	/**
	 * Registers the Action Scheduler hook.
	 *
	 * @return void
	 */
	public function init()
	{
		add_action(self::HOOK, array($this, 'handle_action'), 10, 1);
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $delivery_id Delivery ID.
	 * @return void
	 */
	public function handle_action($delivery_id)
	{
		$this->reset_stale_runs();
		$this->process(absint($delivery_id), 'queue');
	}

	/**
	 * Queues a delivery in the Action Scheduler.
	 *
	 * Deliberately not "unique": the Action Scheduler counts an in-progress
	 * action as a duplicate, so a retry scheduled from inside the running
	 * action would be dropped. A surplus action is harmless -- the claim in
	 * process() lets only a due, pending delivery through.
	 *
	 * @param int      $delivery_id Delivery ID.
	 * @param int|null $timestamp   Unix time of the attempt; null = as soon as possible.
	 * @return bool Whether an action was queued (false if the Action Scheduler is unavailable).
	 */
	public static function enqueue(int $delivery_id, ?int $timestamp = null): bool
	{
		if ($delivery_id <= 0) {
			return false;
		}

		$args = array($delivery_id);

		try {
			if (null !== $timestamp && $timestamp > time()) {
				if (! function_exists('as_schedule_single_action')) {
					return false;
				}
				return (bool) as_schedule_single_action($timestamp, self::HOOK, $args, self::GROUP);
			}

			if (! function_exists('as_enqueue_async_action')) {
				return false;
			}
			return (bool) as_enqueue_async_action(self::HOOK, $args, self::GROUP);
		} catch (\Throwable $e) {
			self::log('Could not queue delivery ' . $delivery_id . ': ' . $e->getMessage());
			return false;
		}
	}

	/**
	 * Runs one attempt of a delivery, if it is due and nobody else is on it.
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param string $dispatch    Dispatch path, one of self::DISPATCHES.
	 * @return DeliveryResult|null The result, or null if the delivery was not
	 *                             claimed (not due, already running or done)
	 *                             or was cancelled.
	 */
	public function process(int $delivery_id, string $dispatch = 'queue'): ?DeliveryResult
	{
		if ($delivery_id <= 0) {
			return null;
		}

		if (! in_array($dispatch, self::DISPATCHES, true)) {
			$dispatch = 'queue';
		}

		$now  = time();
		$lock = self::format_time($now);

		if (! $this->claim($delivery_id, $dispatch, $lock)) {
			return null;
		}

		$delivery = Deliveries::find($delivery_id);
		if (! $delivery) {
			return null;
		}

		$attempt = (int) $delivery->attempts;
		$started = microtime(true);

		$provider = null;
		$ctx      = null;

		$prepared = $this->prepare($delivery, $attempt, $dispatch);

		if (is_string($prepared)) {
			// Entry or feed is gone: nothing to deliver, and not an error.
			$this->finish($delivery_id, $lock, array(
				'status'         => Deliveries::STATUS_CANCELLED,
				'attempts'       => max(0, $attempt - 1),
				'last_code'      => $prepared,
				'last_error'     => null,
				'date_completed' => self::format_time(time()),
			));
			return null;
		}

		if ($prepared instanceof DeliveryResult) {
			$result = $prepared;
		} else {
			list($provider, $ctx) = $prepared;

			try {
				$result = $provider->deliver($ctx);
			} catch (\Throwable $e) {
				$result = DeliveryResult::retry('exception', $e->getMessage());
			}
		}

		$duration_ms = (int) round((microtime(true) - $started) * 1000);

		$this->record_attempt($delivery_id, $attempt, $dispatch, $lock, $duration_ms, $result);
		$this->apply_result($delivery, $attempt, $lock, $result, $ctx);

		return $result;
	}

	/**
	 * Atomically claims a due, pending delivery for this worker.
	 *
	 * UPDATE ... WHERE status = 'pending' AND next_attempt_at <= now: of
	 * several concurrent callers, exactly one gets an affected row. The
	 * attempt counter is raised in the same statement, so a run that crashes
	 * still counts against max_attempts.
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param string $dispatch    Dispatch path.
	 * @param string $lock        Current UTC time (Y-m-d H:i:s), stored as locked_at.
	 * @return bool
	 */
	public function claim(int $delivery_id, string $dispatch, string $lock): bool
	{
		global $wpdb;

		$table = $wpdb->prefix . 'streamery_forms_deliveries';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic compare-and-set, must not be cached.
		$affected = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is an internal constant.
				"UPDATE `{$table}`
				SET status = %s, attempts = attempts + 1, locked_at = %s, dispatch = %s
				WHERE id = %d AND status = %s AND (next_attempt_at IS NULL OR next_attempt_at <= %s)",
				Deliveries::STATUS_RUNNING,
				$lock,
				$dispatch,
				$delivery_id,
				Deliveries::STATUS_PENDING,
				$lock
			)
		);

		return 1 === (int) $affected;
	}

	/**
	 * Resets deliveries that have been running for longer than STALE_AFTER
	 * (PHP fatal, timeout, killed process) so they get another attempt.
	 *
	 * The hung run counts as an attempt; if that was the last one, the
	 * delivery fails instead.
	 *
	 * @param int|null $now Current Unix time; for tests.
	 * @return int Number of deliveries reset or failed.
	 */
	public function reset_stale_runs(?int $now = null): int
	{
		$now    = null !== $now ? $now : time();
		$cutoff = self::format_time($now - self::STALE_AFTER);
		$count  = 0;

		try {
			$rows = Deliveries::where('status', Deliveries::STATUS_RUNNING)
				->where('locked_at', '<', $cutoff)
				->orderBy('locked_at', 'ASC')
				->limit(self::STALE_BATCH)
				->get();
		} catch (\Exception $e) {
			self::log('Could not look up hung deliveries: ' . $e->getMessage());
			return 0;
		}

		$message = __('The attempt did not finish within 10 minutes.', 'streamery-forms');

		foreach ($rows as $row) {
			$delivery_id = (int) $row->id;
			$attempt     = (int) $row->attempts;
			$final       = $attempt >= (int) $row->max_attempts;

			$values = $final
				? array(
					'status'         => Deliveries::STATUS_FAILED,
					'locked_at'      => null,
					'last_code'      => 'stale_run',
					'last_error'     => $message,
					'date_completed' => self::format_time($now),
				)
				: array(
					'status'          => Deliveries::STATUS_PENDING,
					'locked_at'       => null,
					'next_attempt_at' => self::format_time($now),
					'last_code'       => 'stale_run',
					'last_error'      => $message,
				);

			// Same guard as the query above, so a run that finishes right now wins.
			$affected = Deliveries::where('id', $delivery_id)
				->where('status', Deliveries::STATUS_RUNNING)
				->where('locked_at', '<', $cutoff)
				->update($values);

			if (1 !== (int) $affected) {
				continue;
			}

			++$count;

			$this->insert_attempt(array(
				'delivery_id' => $delivery_id,
				'attempt'     => $attempt,
				'dispatch'    => $row->dispatch,
				'started_at'  => $row->locked_at,
				'duration_ms' => 0,
				'success'     => false,
				'retryable'   => ! $final,
				'code'        => 'stale_run',
				'error'       => $message,
				'request'     => array(),
				'response'    => array(),
			));

			if ($final) {
				$this->fire_failed($delivery_id, DeliveryResult::fail('stale_run', $message), null);
			} else {
				self::enqueue($delivery_id);
			}
		}

		return $count;
	}

	/**
	 * Loads entry, feed and provider and builds the context.
	 *
	 * @param Deliveries $delivery Delivery row.
	 * @param int        $attempt  Current attempt number.
	 * @param string     $dispatch Dispatch path.
	 * @return array{0: AbstractProvider, 1: DeliveryContext}|DeliveryResult|string
	 *         Provider and context; a DeliveryResult if the attempt fails
	 *         before the provider runs; or a cancel code.
	 */
	private function prepare($delivery, int $attempt, string $dispatch)
	{
		try {
			$entry = Entries::find((int) $delivery->entry_id);
			$feed  = Providers::find((int) $delivery->feed_id);
		} catch (\Exception $e) {
			return DeliveryResult::retry('database_error', $e->getMessage());
		}

		if (! $entry) {
			return 'entry_deleted';
		}

		// Feed settings are read now, not at submit time: a corrected URL is
		// used by the next attempt. A deleted or deactivated feed cancels.
		if (! $feed) {
			return 'feed_deleted';
		}

		if (! $feed->is_active) {
			return 'feed_inactive';
		}

		$provider_type = (string) $delivery->provider_type;
		$provider      = Registry::get_instance()->get_provider($provider_type);

		if (! $provider) {
			// The plugin that adds this provider may only be deactivated for now.
			return DeliveryResult::retry(
				'provider_missing',
				sprintf(
					/* translators: %s: provider slug. */
					__('Provider "%s" not found.', 'streamery-forms'),
					$provider_type
				)
			);
		}

		$meta            = is_array($delivery->context) ? $delivery->context : array();
		$form_identifier = (string) ($entry->form_identifier ?? '');
		$form            = FormRegistry::get_instance()->get_form_config($form_identifier);
		$config          = is_array($form['config'] ?? null) ? $form['config'] : array();

		if (isset($meta['form_title']) && '' !== (string) $meta['form_title']) {
			$config['form_title'] = (string) $meta['form_title'];
		}

		// Overrides captured at submit time win over the form's current ones.
		$overrides = is_array($meta['overrides'] ?? null)
			? $meta['overrides']
			: (is_array($config['provider_overrides'] ?? null) ? $config['provider_overrides'] : array());

		$feed_id  = (int) $feed->id;
		$override = isset($overrides[$feed_id]) && is_array($overrides[$feed_id]) ? $overrides[$feed_id] : array();

		$post_id = (int) ($meta['wp_post_id'] ?? ($entry->wp_post_id ?? ($form['post_id'] ?? 0)));

		$settings = (new Handler())->build_settings($provider, $feed, $override, $config, $post_id, $feed_id, $form_identifier);

		$ctx = new DeliveryContext(array(
			'delivery_id'     => (int) $delivery->id,
			'attempt'         => $attempt,
			'entry_id'        => (int) $delivery->entry_id,
			'feed_id'         => $feed_id,
			'provider_type'   => $provider_type,
			'action_type'     => $delivery->action_type,
			'form_identifier' => $form_identifier,
			'submission_data' => is_array($entry->data) ? $entry->data : array(),
			'settings'        => $settings,
			'meta'            => $meta,
			'dispatch'        => $dispatch,
		));

		return array($provider, $ctx);
	}

	/**
	 * Updates the delivery after an attempt.
	 *
	 * @param Deliveries           $delivery Delivery row (as claimed).
	 * @param int                  $attempt  Attempt number.
	 * @param string               $lock     Lock value of this run.
	 * @param DeliveryResult       $result   Result.
	 * @param DeliveryContext|null $ctx      Context, if one was built.
	 * @return void
	 */
	private function apply_result($delivery, int $attempt, string $lock, DeliveryResult $result, ?DeliveryContext $ctx): void
	{
		$delivery_id = (int) $delivery->id;
		$now         = time();
		$error       = $result->is_success() ? null : self::limit($result->get_message(), 2000);
		$code        = self::limit($result->get_code(), 100);

		if ($result->is_success()) {
			$updated = $this->finish($delivery_id, $lock, array(
				'status'          => Deliveries::STATUS_SUCCESS,
				'last_code'       => $code,
				'last_error'      => null,
				'next_attempt_at' => null,
				'date_completed'  => self::format_time($now),
			));

			if ($updated) {
				/**
				 * Fires after a delivery succeeded.
				 *
				 * @param int                  $delivery_id Delivery ID.
				 * @param DeliveryResult       $result      Result.
				 * @param DeliveryContext|null $ctx         Context.
				 */
				do_action('streamery-forms/delivery_succeeded', $delivery_id, $result, $ctx);
			}
			return;
		}

		if ($result->is_retryable() && $attempt < (int) $delivery->max_attempts) {
			$next = $now + RetryPolicy::delay($attempt, $result->get_retry_after());

			$updated = $this->finish($delivery_id, $lock, array(
				'status'          => Deliveries::STATUS_PENDING,
				'last_code'       => $code,
				'last_error'      => $error,
				'next_attempt_at' => self::format_time($next),
			));

			if ($updated) {
				self::enqueue($delivery_id, $next);
			}
			return;
		}

		$updated = $this->finish($delivery_id, $lock, array(
			'status'          => Deliveries::STATUS_FAILED,
			'last_code'       => $code,
			'last_error'      => $error,
			'next_attempt_at' => null,
			'date_completed'  => self::format_time($now),
		));

		if ($updated) {
			$this->fire_failed($delivery_id, $result, $ctx);
		}
	}

	/**
	 * Releases the claim and writes the new state, but only while this run
	 * still holds it (status running with our locked_at). If the run was
	 * declared hung and taken over meanwhile, nothing is written.
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param string $lock        Lock value of this run.
	 * @param array  $values      Columns to update.
	 * @return bool Whether the row was updated.
	 */
	private function finish(int $delivery_id, string $lock, array $values): bool
	{
		$values['locked_at'] = null;

		try {
			$affected = Deliveries::where('id', $delivery_id)
				->where('status', Deliveries::STATUS_RUNNING)
				->where('locked_at', $lock)
				->update($values);
		} catch (\Exception $e) {
			self::log('Could not update delivery ' . $delivery_id . ': ' . $e->getMessage());
			return false;
		}

		return 1 === (int) $affected;
	}

	/**
	 * @param int            $delivery_id Delivery ID.
	 * @param int            $attempt     Attempt number.
	 * @param string         $dispatch    Dispatch path.
	 * @param string         $started_at  UTC start time.
	 * @param int            $duration_ms Duration.
	 * @param DeliveryResult $result      Result.
	 * @return void
	 */
	private function record_attempt(int $delivery_id, int $attempt, string $dispatch, string $started_at, int $duration_ms, DeliveryResult $result): void
	{
		$this->insert_attempt(array(
			'delivery_id' => $delivery_id,
			'attempt'     => $attempt,
			'dispatch'    => $dispatch,
			'started_at'  => $started_at,
			'duration_ms' => max(0, $duration_ms),
			'success'     => $result->is_success(),
			'retryable'   => $result->is_retryable(),
			'code'        => self::limit($result->get_code(), 100),
			'error'       => $result->is_success() ? null : $result->get_message(),
			'request'     => self::storable($result->get_request()),
			'response'    => self::storable($result->get_response()),
		));
	}

	/**
	 * @param array $values Attempt row.
	 * @return void
	 */
	private function insert_attempt(array $values): void
	{
		try {
			DeliveryAttempts::create($values);
		} catch (\Exception $e) {
			self::log('Could not record attempt of delivery ' . $values['delivery_id'] . ': ' . $e->getMessage());
		}
	}

	/**
	 * @param int                  $delivery_id Delivery ID.
	 * @param DeliveryResult       $result      Result.
	 * @param DeliveryContext|null $ctx         Context.
	 * @return void
	 */
	private function fire_failed(int $delivery_id, DeliveryResult $result, ?DeliveryContext $ctx): void
	{
		/**
		 * Fires after a delivery failed for good (final error or no attempts left).
		 *
		 * @param int                  $delivery_id Delivery ID.
		 * @param DeliveryResult       $result      Result of the last attempt.
		 * @param DeliveryContext|null $ctx         Context, if one was built.
		 */
		do_action('streamery-forms/delivery_failed', $delivery_id, $result, $ctx);
	}

	/**
	 * Makes request/response data safe for a JSON column: invalid UTF-8 is
	 * replaced instead of making the whole encode fail.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private static function storable(array $data): array
	{
		if (empty($data)) {
			return array();
		}

		$json = wp_json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
		if (false === $json) {
			return array('_error' => 'not_serializable');
		}

		$decoded = json_decode($json, true);

		return is_array($decoded) ? $decoded : array();
	}

	/**
	 * @param string $value Value.
	 * @param int    $max   Maximum characters.
	 * @return string
	 */
	private static function limit(string $value, int $max): string
	{
		return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
	}

	/**
	 * @param int $timestamp Unix time.
	 * @return string UTC datetime as stored in the delivery tables.
	 */
	public static function format_time(int $timestamp): string
	{
		return gmdate('Y-m-d H:i:s', $timestamp);
	}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	private static function log(string $message): void
	{
		Debug::log('Streamery Forms Delivery: ' . $message);
	}
}
