<?php

/**
 * Retention
 *
 * Deletes stored entries once they pass the retention period configured for
 * their form. Entries used to be kept forever with no way to change that,
 * which is a problem for anyone with a GDPR deletion policy.
 *
 * @package StreameryForms\Core
 * @since 1.0.0
 */

namespace StreameryForms\Core;

use StreameryForms\Delivery\Cleanup;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Forms;
use StreameryForms\Traits\Base;

defined('ABSPATH') || exit;

/**
 * Class Retention
 */
class Retention
{
	use Base;

	/**
	 * Cron hook name.
	 */
	public const CRON_HOOK = 'streamery_forms_purge_expired_entries';

	/**
	 * Option: retention period in days for forms that do not set their own.
	 * 0 keeps entries forever.
	 */
	public const DEFAULT_OPTION = 'streamery_forms_entry_retention_days';

	/**
	 * First index version that stores an empty period as null. In older rows
	 * 0 may also mean "not set". Fixed; does not follow INDEX_VERSION.
	 */
	private const NULL_PERIOD_INDEX_VERSION = 2;

	/**
	 * Suggested retention period in days (shown in the admin).
	 */
	public const SUGGESTED_DAYS = 365;

	/**
	 * Longest retention period that can be set (ten years).
	 */
	public const MAX_DAYS = 3650;

	/**
	 * Registers the cron schedule and handler.
	 *
	 * @return void
	 */
	public function init()
	{
		add_action(self::CRON_HOOK, array($this, 'purge_expired_entries'));

		if (! wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
		}
	}

	/**
	 * Clears the schedule (called on deactivation).
	 *
	 * @return void
	 */
	public static function unschedule(): void
	{
		$timestamp = wp_next_scheduled(self::CRON_HOOK);
		if ($timestamp) {
			wp_unschedule_event($timestamp, self::CRON_HOOK);
		}
	}

	/**
	 * Retention period in days for forms without their own (0 = forever).
	 *
	 * @return int
	 */
	public static function default_days(): int
	{
		return min(absint(get_option(self::DEFAULT_OPTION, 0)), self::MAX_DAYS);
	}

	/**
	 * Saves the global retention period.
	 *
	 * @param int $days Days, 0 keeps entries forever.
	 * @return bool False if the value is out of range.
	 */
	public static function set_default_days(int $days): bool
	{
		if ($days < 0 || $days > self::MAX_DAYS) {
			return false;
		}

		update_option(self::DEFAULT_OPTION, $days, false);

		return true;
	}

	/**
	 * Retention period of a form config and where it comes from.
	 *
	 * @param array $config Indexed form config (see FormRegistry).
	 * @return array{days: int, source: string} source is "form" or "global".
	 */
	public static function for_config(array $config): array
	{
		$days = $config['settings']['privacy']['retention_days'] ?? null;

		// Unset, empty or invalid (negative) all mean "use the global period".
		if (null === $days || '' === $days || ! is_numeric($days) || (int) $days < 0) {
			return array(
				'days'   => self::default_days(),
				'source' => 'global',
			);
		}

		return array(
			'days'   => min(absint($days), self::MAX_DAYS),
			'source' => 'form',
		);
	}

	/**
	 * Deletes entries older than their form's retention period, together
	 * with their deliveries, attempts and linked mail logs.
	 *
	 * A form without its own period uses the global one. A period of 0
	 * keeps entries forever, which stays the default: deletion is opt-in.
	 *
	 * @param int|null $now Current Unix time; for tests.
	 * @return int Number of deleted entries.
	 */
	public function purge_expired_entries(?int $now = null): int
	{
		$deleted = 0;
		$now     = null !== $now ? $now : time();

		try {
			$forms = Forms::all();
		} catch (\Exception $e) {
			$this->log('Could not read the form index: ' . $e->getMessage());
			return 0;
		}

		$global  = self::default_days();
		$indexed = array();

		foreach ($forms as $form) {
			$identifier = (string) $form->form_identifier;
			$config     = is_array($form->config) ? $form->config : array();
			$indexed[]  = $identifier;

			// Rows indexed by an older version are refreshed first, so an
			// empty period is read as "global" and not as "forever".
			if ((int) ($config['index_version'] ?? 1) < FormRegistry::INDEX_VERSION) {
				$fresh  = FormRegistry::get_instance()->get_form_config($identifier);
				$config = is_array($fresh['config'] ?? null) ? $fresh['config'] : $config;
			}

			// Could not be refreshed (post gone): before 1.2.0 an empty field
			// was stored as 0, so 0 cannot be told apart from "global" here.
			if ((int) ($config['index_version'] ?? 1) < self::NULL_PERIOD_INDEX_VERSION
				&& 0 === (int) ($config['settings']['privacy']['retention_days'] ?? 0)) {
				$config['settings']['privacy']['retention_days'] = null;
			}

			$days = self::for_config($config)['days'];

			if ($days <= 0) {
				continue;
			}

			try {
				$ids = Entries::where('form_identifier', $identifier)
					->where('date_created', '<', self::cutoff($now, $days))
					->pluck('id')
					->all();

				$deleted += $this->delete_entries($ids);
			} catch (\Throwable $e) {
				$this->log('Failed to purge entries for "' . $identifier . '": ' . $e->getMessage());
			}
		}

		// Entries of forms that are no longer in the index (deleted page or
		// form) have no period of their own: the global one applies.
		if ($global > 0) {
			try {
				$query = Entries::where('date_created', '<', self::cutoff($now, $global));
				if (! empty($indexed)) {
					$query = $query->whereNotIn('form_identifier', $indexed);
				}

				$deleted += $this->delete_entries($query->pluck('id')->all());
			} catch (\Throwable $e) {
				$this->log('Failed to purge entries of removed forms: ' . $e->getMessage());
			}
		}

		if ($deleted > 0) {
			$this->log(sprintf('Purged %d expired entries.', $deleted));
		}

		return $deleted;
	}

	/**
	 * Oldest creation time that is kept. Entries store date_created in the
	 * site's time zone (current_time('mysql')), so the cutoff is local too.
	 *
	 * @param int $now  Unix time.
	 * @param int $days Retention period.
	 * @return string
	 */
	public static function cutoff(int $now, int $days): string
	{
		return wp_date('Y-m-d H:i:s', $now - ($days * DAY_IN_SECONDS));
	}

	/**
	 * Deletes entries with their files, deliveries, attempts and mail logs.
	 *
	 * @param array $ids Entry IDs.
	 * @return int Number of deleted entries.
	 */
	private function delete_entries(array $ids): int
	{
		$deleted = 0;

		foreach (array_chunk($ids, 500) as $chunk) {
			EntryFiles::delete_for_entries($chunk);
			// Deliveries first: they must not outlive their entry.
			Cleanup::delete_for_entries($chunk);
			Entries::whereIn('id', $chunk)->delete();
			$deleted += count($chunk);
		}

		return $deleted;
	}

	/**
	 * @param string $message Message.
	 * @return void
	 */
	private function log(string $message): void
	{
		Debug::log('Streamery Forms Retention: ' . $message);
	}
}
