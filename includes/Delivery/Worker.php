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

defined( 'ABSPATH' ) || exit;

/**
 * Class Worker
 *
 * Every dispatch path (inline after the response, loopback, Action Scheduler,
 * synchronous, manual retry) ends up in process(). The atomic claim makes it
 * safe for several paths to trigger the same delivery: only the request that
 * flips the row from pending to running sends anything.
 *
 * Every state change of a delivery row is a conditional UPDATE through $wpdb
 * whose affected-row count decides what happens next. Eloquent's update()
 * cannot be used for that: wp-eloquent reports count($wpdb->last_result),
 * which is always 0 for an UPDATE.
 *
 * Only the delivery ID goes into the Action Scheduler tables; no personal
 * data.
 */
final class Worker {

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
	 * Allowed values for the dispatch column.
	 */
	public const DISPATCHES = array( 'inline', 'loopback', 'queue', 'sync', 'manual' );

	/**
	 * Maximum length of a result code (last_code, attempt code).
	 */
	private const MAX_CODE = 100;

	/**
	 * Maximum length of last_error on the delivery row.
	 */
	private const MAX_LAST_ERROR = 2000;

	/**
	 * Maximum length of the error stored with an attempt.
	 */
	private const MAX_ATTEMPT_ERROR = 10000;

	/**
	 * Maximum number of hung runs reset per call.
	 */
	private const STALE_BATCH = 50;

	/**
	 * Registers the Action Scheduler hook.
	 *
	 * @return void
	 */
	public function init() {
		add_action( self::HOOK, array( $this, 'handle_action' ), 10, 1 );
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param mixed $delivery_id Delivery ID.
	 * @return void
	 */
	public function handle_action( $delivery_id ) {
		try {
			$this->reset_stale_runs();
		} catch ( \Throwable $e ) {
			// Never let housekeeping keep this action from doing its own job.
			self::log( 'Resetting hung deliveries failed: ' . $e->getMessage() );
		}

		$this->process( absint( $delivery_id ), 'queue' );
	}

	/**
	 * Queues a delivery in the Action Scheduler.
	 *
	 * Deliberately not "unique": the Action Scheduler counts an in-progress
	 * action as a duplicate, so a retry scheduled from inside the running
	 * action would be dropped. A surplus action is harmless -- the claim in
	 * process() lets only a due, pending delivery through.
	 *
	 * When this returns false the delivery stays pending with its
	 * next_attempt_at and needs a sweep to pick it up again.
	 *
	 * @param int      $delivery_id Delivery ID.
	 * @param int|null $timestamp   Unix time of the attempt; null = as soon as possible.
	 * @return bool Whether an action was queued.
	 */
	public static function enqueue( int $delivery_id, ?int $timestamp = null ): bool {
		if ( $delivery_id <= 0 ) {
			return false;
		}

		$args = array( $delivery_id );

		try {
			if ( null !== $timestamp && $timestamp > time() ) {
				$queued = function_exists( 'as_schedule_single_action' )
					? (int) as_schedule_single_action( $timestamp, self::HOOK, $args, self::GROUP )
					: 0;
			} else {
				$queued = function_exists( 'as_enqueue_async_action' )
					? (int) as_enqueue_async_action( self::HOOK, $args, self::GROUP )
					: 0;
			}
		} catch ( \Throwable $e ) {
			self::log( 'Could not queue delivery ' . $delivery_id . ': ' . $e->getMessage() );
			return false;
		}

		if ( $queued <= 0 ) {
			self::log( 'Could not queue delivery ' . $delivery_id . ' (Action Scheduler unavailable or refused); it stays pending.' );
			return false;
		}

		return true;
	}

	/**
	 * Runs one attempt of a delivery, if it is due and nobody else is on it.
	 *
	 * Once the row is claimed, every error -- including ones from loading
	 * the entry, building the settings, or provider code -- is recorded as a
	 * retryable attempt, so the row never stays running and nothing is
	 * thrown back to the dispatch path.
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param string $dispatch    Dispatch path, one of self::DISPATCHES.
	 * @return DeliveryResult|null The result, or null if the delivery was not
	 *                             claimed (not due, already running or done)
	 *                             or was cancelled.
	 */
	public function process( int $delivery_id, string $dispatch = 'queue' ): ?DeliveryResult {
		if ( $delivery_id <= 0 ) {
			return null;
		}

		if ( ! in_array( $dispatch, self::DISPATCHES, true ) ) {
			$dispatch = 'queue';
		}

		$lock = self::format_time( time() );

		if ( ! $this->claim( $delivery_id, $dispatch, $lock ) ) {
			return null;
		}

		$started = microtime( true );
		$state   = null;
		$ctx     = null;

		try {
			$state = $this->read_state( $delivery_id );
			if ( null === $state ) {
				// Row deleted between claim and read: nothing left to release.
				return null;
			}

			$prepared = $this->prepare( $delivery_id, $state, $dispatch );

			if ( is_string( $prepared ) ) {
				// Entry or feed is gone: nothing to deliver, and not an error.
				$this->update_if(
					$delivery_id,
					array(
						'status'         => Deliveries::STATUS_CANCELLED,
						'attempts'       => max( 0, $state['attempts'] - 1 ),
						'locked_at'      => null,
						'last_code'      => $prepared,
						'last_error'     => null,
						'date_completed' => self::format_time( time() ),
					),
					$this->own_lock( $lock )
				);
				return null;
			}

			if ( $prepared instanceof DeliveryResult ) {
				$result = $prepared;
			} else {
				list($provider, $ctx) = $prepared;
				$result               = $this->deliver_in_locale( $provider, $ctx );
			}
		} catch ( \Throwable $e ) {
			$result = DeliveryResult::retry( 'exception', get_class( $e ) . ': ' . $e->getMessage() );
		}

		if ( null === $state ) {
			// Could not even read the row: hand it back so it is retried.
			$state = array(
				'attempts'      => 1,
				'max_attempts'  => RetryPolicy::DEFAULT_MAX_ATTEMPTS,
				'provider_type' => '',
			);
		}

		$duration_ms = (int) round( ( microtime( true ) - $started ) * 1000 );

		$this->record_attempt( $delivery_id, $state['attempts'], $dispatch, $lock, $duration_ms, $result );
		$this->apply_result( $delivery_id, $state['attempts'], $state['max_attempts'], $lock, $result, $ctx );
		$this->drop_traces_if_erased( $delivery_id );

		return $result;
	}

	/**
	 * Runs the provider in the locale of the submission, so texts it
	 * translates (subjects, labels) match what the visitor saw -- a cron
	 * request otherwise runs in the site locale.
	 *
	 * @param AbstractProvider $provider Provider.
	 * @param DeliveryContext  $ctx      Context.
	 * @return DeliveryResult
	 */
	private function deliver_in_locale( AbstractProvider $provider, DeliveryContext $ctx ): DeliveryResult {
		$locale   = (string) $ctx->get_meta( 'locale', '' );
		$switched = '' !== $locale && function_exists( 'switch_to_locale' ) && $locale !== determine_locale() && switch_to_locale( $locale );

		try {
			return $provider->deliver( $ctx );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Atomically claims a due, pending delivery for this worker.
	 *
	 * Of several concurrent callers, exactly one gets an affected row. The
	 * attempt counter is raised in the same statement, so a run that crashes
	 * still counts against max_attempts.
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param string $dispatch    Dispatch path.
	 * @param string $lock        Current UTC time (Y-m-d H:i:s), stored as locked_at.
	 * @return bool
	 */
	public function claim( int $delivery_id, string $dispatch, string $lock ): bool {
		global $wpdb;

		$table = self::table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is an internal constant.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic compare-and-set, must not be cached.
		$affected = $wpdb->query(
			$wpdb->prepare(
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
		// phpcs:enable

		return 1 === (int) $affected;
	}

	/**
	 * Resets deliveries that have been running for longer than STALE_AFTER
	 * (PHP fatal, timeout, killed process) so they get another attempt.
	 *
	 * The hung run counts as an attempt; if that was the last one, the
	 * delivery fails instead. Pending rows whose queue action got lost are
	 * not handled here (that needs a periodic sweep).
	 *
	 * @param int|null $now Current Unix time; for tests.
	 * @return int Number of deliveries reset or failed.
	 */
	public function reset_stale_runs( ?int $now = null ): int {
		$now    = null !== $now ? $now : time();
		$cutoff = self::format_time( $now - self::STALE_AFTER );
		$count  = 0;

		try {
			$rows = Deliveries::where( 'status', Deliveries::STATUS_RUNNING )
				->where( 'locked_at', '<', $cutoff )
				->orderBy( 'locked_at', 'ASC' )
				->limit( self::STALE_BATCH )
				->get();
		} catch ( \Throwable $e ) {
			self::log( 'Could not look up hung deliveries: ' . $e->getMessage() );
			return 0;
		}

		$message = __( 'The attempt did not finish within 10 minutes.', 'streamery-forms' );

		foreach ( $rows as $row ) {
			$delivery_id = (int) $row->id;
			$attempt     = (int) $row->attempts;
			$final       = $attempt >= (int) $row->max_attempts;

			$values = array(
				'status'     => $final ? Deliveries::STATUS_FAILED : Deliveries::STATUS_PENDING,
				'locked_at'  => null,
				'last_code'  => 'stale_run',
				'last_error' => $message,
			);

			if ( $final ) {
				$values['date_completed'] = self::format_time( $now );
			} else {
				$values['next_attempt_at'] = self::format_time( $now );
			}

			// Same condition as the lookup, so a run that finishes right now wins.
			$reset = $this->update_if(
				$delivery_id,
				$values,
				array(
					'sql'  => 'status = %s AND locked_at < %s',
					'args' => array( Deliveries::STATUS_RUNNING, $cutoff ),
				)
			);

			if ( ! $reset ) {
				continue;
			}

			++$count;

			$this->insert_attempt(
				array(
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
				)
			);

			if ( $final ) {
				$this->fire_failed( $delivery_id, DeliveryResult::fail( 'stale_run', $message ), null );
			} else {
				self::enqueue( $delivery_id );
			}
		}

		return $count;
	}

	/**
	 * Reads the columns of a claimed delivery that the worker needs.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @return array|null
	 */
	private function read_state( int $delivery_id ): ?array {
		$delivery = Deliveries::find( $delivery_id );
		if ( ! $delivery ) {
			return null;
		}

		return array(
			'model'         => $delivery,
			'attempts'      => (int) $delivery->attempts,
			'max_attempts'  => max( 1, (int) $delivery->max_attempts ),
			'provider_type' => (string) $delivery->provider_type,
		);
	}

	/**
	 * Loads entry, feed and provider and builds the context.
	 *
	 * May throw; process() records that as a retryable attempt.
	 *
	 * @param int    $delivery_id Delivery ID.
	 * @param array  $state       Result of read_state().
	 * @param string $dispatch    Dispatch path.
	 * @return array{0: AbstractProvider, 1: DeliveryContext}|DeliveryResult|string
	 *         Provider and context; a DeliveryResult if the attempt fails
	 *         before the provider runs; or a cancel code.
	 */
	private function prepare( int $delivery_id, array $state, string $dispatch ) {
		$delivery = $state['model'];
		$entry    = Entries::find( (int) $delivery->entry_id );
		$feed     = Providers::find( (int) $delivery->feed_id );

		if ( ! $entry ) {
			return 'entry_deleted';
		}

		// Feed settings are read now, not at submit time: a corrected URL is
		// used by the next attempt. A deleted or deactivated feed cancels.
		if ( ! $feed ) {
			return 'feed_deleted';
		}

		if ( ! $feed->is_active ) {
			return 'feed_inactive';
		}

		$provider_type = $state['provider_type'];
		$provider      = Registry::get_instance()->get_provider( $provider_type );

		if ( ! $provider ) {
			// The plugin that adds this provider may only be deactivated for now.
			return DeliveryResult::retry(
				'provider_missing',
				sprintf(
					/* translators: %s: provider slug. */
					__( 'Provider "%s" not found.', 'streamery-forms' ),
					$provider_type
				)
			);
		}

		$meta            = is_array( $delivery->context ) ? $delivery->context : array();
		$form_identifier = (string) ( $entry->form_identifier ?? '' );
		$form            = FormRegistry::get_instance()->get_form_config( $form_identifier );
		$config          = is_array( $form['config'] ?? null ) ? $form['config'] : array();

		if ( isset( $meta['form_title'] ) && '' !== (string) $meta['form_title'] ) {
			$config['form_title'] = (string) $meta['form_title'];
		}

		// Overrides captured at submit time win over the form's current ones.
		if ( is_array( $meta['overrides'] ?? null ) ) {
			$overrides = $meta['overrides'];
		} else {
			$overrides = is_array( $config['provider_overrides'] ?? null ) ? $config['provider_overrides'] : array();
		}

		$feed_id  = (int) $feed->id;
		$override = isset( $overrides[ $feed_id ] ) && is_array( $overrides[ $feed_id ] ) ? $overrides[ $feed_id ] : array();
		$post_id  = (int) ( $meta['wp_post_id'] ?? ( $entry->wp_post_id ?? ( $form['post_id'] ?? 0 ) ) );

		$settings = ( new Handler() )->build_settings( $provider, $feed, $override, $config, $post_id, $feed_id, $form_identifier );

		$ctx = new DeliveryContext(
			array(
				'delivery_id'     => $delivery_id,
				'attempt'         => $state['attempts'],
				'entry_id'        => (int) $delivery->entry_id,
				'feed_id'         => $feed_id,
				'provider_type'   => $provider_type,
				'action_type'     => $delivery->action_type,
				'form_identifier' => $form_identifier,
				'submission_data' => is_array( $entry->data ) ? $entry->data : array(),
				'settings'        => $settings,
				'meta'            => $meta,
				'dispatch'        => $dispatch,
			)
		);

		return array( $provider, $ctx );
	}

	/**
	 * Updates the delivery after an attempt and releases the claim.
	 *
	 * @param int                  $delivery_id  Delivery ID.
	 * @param int                  $attempt      Attempt number.
	 * @param int                  $max_attempts Maximum attempts of this delivery.
	 * @param string               $lock         Lock value of this run.
	 * @param DeliveryResult       $result       Result.
	 * @param DeliveryContext|null $ctx          Context, if one was built.
	 * @return void
	 */
	private function apply_result( int $delivery_id, int $attempt, int $max_attempts, string $lock, DeliveryResult $result, ?DeliveryContext $ctx ): void {
		$now   = time();
		$code  = self::clean_text( $result->get_code(), self::MAX_CODE );
		$error = $result->is_success() ? null : self::clean_text( $result->get_message(), self::MAX_LAST_ERROR );

		if ( $result->is_success() ) {
			$updated = $this->update_if(
				$delivery_id,
				array(
					'status'          => Deliveries::STATUS_SUCCESS,
					'locked_at'       => null,
					'last_code'       => $code,
					'last_error'      => null,
					'next_attempt_at' => null,
					'date_completed'  => self::format_time( $now ),
				),
				$this->own_lock( $lock )
			);

			if ( $updated ) {
				/**
				 * Fires after a delivery succeeded.
				 *
				 * @param int                  $delivery_id Delivery ID.
				 * @param DeliveryResult       $result      Result.
				 * @param DeliveryContext|null $ctx         Context.
				 */
				do_action( 'streamery-forms/delivery_succeeded', $delivery_id, $result, $ctx ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
			}
			return;
		}

		if ( $result->is_retryable() && $attempt < $max_attempts ) {
			$next = $now + RetryPolicy::delay( $attempt, $result->get_retry_after() );

			$updated = $this->update_if(
				$delivery_id,
				array(
					'status'          => Deliveries::STATUS_PENDING,
					'locked_at'       => null,
					'last_code'       => $code,
					'last_error'      => $error,
					'next_attempt_at' => self::format_time( $next ),
				),
				$this->own_lock( $lock )
			);

			if ( $updated ) {
				self::enqueue( $delivery_id, $next );
			}
			return;
		}

		$updated = $this->update_if(
			$delivery_id,
			array(
				'status'          => Deliveries::STATUS_FAILED,
				'locked_at'       => null,
				'last_code'       => $code,
				'last_error'      => $error,
				'next_attempt_at' => null,
				'date_completed'  => self::format_time( $now ),
			),
			$this->own_lock( $lock )
		);

		if ( $updated ) {
			$this->fire_failed( $delivery_id, $result, $ctx );
		}
	}

	/**
	 * Condition: this run still holds the claim. If the run was declared
	 * hung and taken over meanwhile, its late result is not written.
	 *
	 * @param string $lock Lock value of this run.
	 * @return array{sql: string, args: array}
	 */
	private function own_lock( string $lock ): array {
		return array(
			'sql'  => 'status = %s AND locked_at = %s',
			'args' => array( Deliveries::STATUS_RUNNING, $lock ),
		);
	}

	/**
	 * Conditional UPDATE of one delivery row.
	 *
	 * @param int   $delivery_id Delivery ID.
	 * @param array $values      Column => value (null writes NULL, ints are bound as %d).
	 * @param array $condition   array('sql' => 'status = %s AND ...', 'args' => array(...)).
	 * @return bool Whether exactly this row was updated.
	 */
	private function update_if( int $delivery_id, array $values, array $condition ): bool {
		global $wpdb;

		$sets = array();
		$args = array();

		foreach ( $values as $column => $value ) {
			// Column names come from this class only; refuse anything else.
			if ( ! preg_match( '/^[a-z_]+$/', (string) $column ) ) {
				return false;
			}

			if ( null === $value ) {
				$sets[] = "`{$column}` = NULL";
			} elseif ( is_int( $value ) ) {
				$sets[] = "`{$column}` = %d";
				$args[] = $value;
			} else {
				$sets[] = "`{$column}` = %s";
				$args[] = (string) $value;
			}
		}

		$table = self::table();
		$sql   = "UPDATE `{$table}` SET " . implode( ', ', $sets ) . ' WHERE id = %d AND ' . $condition['sql'];
		$args  = array_merge( $args, array( $delivery_id ), $condition['args'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- conditional state change, prepared right here; columns are whitelisted above.
		$affected = $wpdb->query( $wpdb->prepare( $sql, $args ) );

		if ( false === $affected ) {
			self::log( 'Could not update delivery ' . $delivery_id . ': ' . $wpdb->last_error );
			return false;
		}

		return 1 === (int) $affected;
	}

	/**
	 * Records one attempt.
	 *
	 * @param int            $delivery_id Delivery ID.
	 * @param int            $attempt     Attempt number.
	 * @param string         $dispatch    Dispatch path.
	 * @param string         $started_at  UTC start time.
	 * @param int            $duration_ms Duration.
	 * @param DeliveryResult $result      Result.
	 * @return void
	 */
	private function record_attempt( int $delivery_id, int $attempt, string $dispatch, string $started_at, int $duration_ms, DeliveryResult $result ): void {
		// Retention of 0 days: request and response are never written.
		$keep_details = Cleanup::details_days() > 0;

		$this->insert_attempt(
			array(
				'delivery_id' => $delivery_id,
				'attempt'     => $attempt,
				'dispatch'    => $dispatch,
				'started_at'  => $started_at,
				'duration_ms' => max( 0, $duration_ms ),
				'success'     => $result->is_success(),
				'retryable'   => $result->is_retryable(),
				'code'        => $result->get_code(),
				'error'       => $result->is_success() ? null : $result->get_message(),
				'request'     => $keep_details ? self::storable( $result->get_request() ) : array(),
				'response'    => $keep_details ? self::storable( $result->get_response() ) : array(),
			)
		);
	}

	/**
	 * The entry may have been erased while the delivery ran: the attempt (and
	 * mail log) written afterwards must not outlive it.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @return void
	 */
	private function drop_traces_if_erased( int $delivery_id ): void {
		try {
			if ( ! Deliveries::find( $delivery_id ) ) {
				Cleanup::delete_traces( $delivery_id );
			}
		} catch ( \Throwable $e ) {
			// The daily orphan cleanup removes them later.
			self::log( 'Could not clean up after delivery ' . $delivery_id . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Inserts an attempt row. Never throws: a missing log row must not keep
	 * the delivery from being released.
	 *
	 * @param array $values Attempt row.
	 * @return void
	 */
	private function insert_attempt( array $values ): void {
		$values['code'] = self::clean_text( (string) $values['code'], self::MAX_CODE );
		if ( null !== $values['error'] ) {
			$values['error'] = self::clean_text( (string) $values['error'], self::MAX_ATTEMPT_ERROR );
		}

		try {
			DeliveryAttempts::create( $values );
		} catch ( \Throwable $e ) {
			self::log( 'Could not record attempt of delivery ' . $values['delivery_id'] . ': ' . $e->getMessage() );
		}
	}

	/**
	 * Fires the final-failure hook.
	 *
	 * @param int                  $delivery_id Delivery ID.
	 * @param DeliveryResult       $result      Result.
	 * @param DeliveryContext|null $ctx         Context.
	 * @return void
	 */
	private function fire_failed( int $delivery_id, DeliveryResult $result, ?DeliveryContext $ctx ): void {
		/**
		 * Fires after a delivery failed for good (final error or no attempts left).
		 *
		 * @param int                  $delivery_id Delivery ID.
		 * @param DeliveryResult       $result      Result of the last attempt.
		 * @param DeliveryContext|null $ctx         Context, if one was built.
		 */
		do_action( 'streamery-forms/delivery_failed', $delivery_id, $result, $ctx ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
	}

	/**
	 * Makes request/response data safe for a JSON column: invalid UTF-8 is
	 * replaced instead of making the whole encode fail.
	 *
	 * @param array $data Data.
	 * @return array
	 */
	private static function storable( array $data ): array {
		if ( empty( $data ) ) {
			return array();
		}

		$json = wp_json_encode( $data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );
		if ( false === $json ) {
			return array( '_error' => 'not_serializable' );
		}

		$decoded = json_decode( $json, true );

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Makes free text (error messages from SMTP servers, APIs, exceptions)
	 * safe for a utf8mb4 column: invalid UTF-8 is replaced, control
	 * characters other than line breaks and tabs are removed, and the length
	 * is limited.
	 *
	 * @param string $value Text.
	 * @param int    $max   Maximum characters.
	 * @return string
	 */
	public static function clean_text( string $value, int $max ): string {
		// Invalid byte sequences become "?" instead of failing the whole write.
		$value = function_exists( 'mb_scrub' ) ? mb_scrub( $value, 'UTF-8' ) : wp_check_invalid_utf8( $value, true );

		$value = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value );

		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max ) : substr( $value, 0, $max );
	}

	/**
	 * Formats a Unix time as stored in the delivery tables.
	 *
	 * @param int $timestamp Unix time.
	 * @return string UTC datetime.
	 */
	public static function format_time( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp );
	}

	/**
	 * Full name of the deliveries table.
	 *
	 * @return string
	 */
	private static function table(): string {
		global $wpdb;

		return $wpdb->prefix . 'streamery_forms_deliveries';
	}

	/**
	 * Writes to the plugin's debug log.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private static function log( string $message ): void {
		Debug::log( 'Streamery Forms Delivery: ' . $message );
	}
}
