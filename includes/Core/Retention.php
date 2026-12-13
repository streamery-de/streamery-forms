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

		if (null === $days || '' === $days) {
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

		foreach ($forms as $form) {
			$identifier = (string) $form->form_identifier;
			$config     = is_array($form->config) ? $form->config : array();

			// Rows indexed by an older version are refreshed first, so an
			// empty period is read as "global" and not as "forever".
			if ((int) ($config['index_version'] ?? 1) < FormRegistry::INDEX_VERSION) {
				$fresh  = FormRegistry::get_instance()->get_form_config($identifier);
				$config = is_array($fresh['config'] ?? null) ? $fresh['config'] : $config;
			}

			$days = self::for_config($config)['days'];

			if ($days <= 0) {
				continue;
			}

			$cutoff = gmdate('Y-m-d H:i:s', $now - ($days * DAY_IN_SECONDS));

			try {
				$ids = Entries::where('form_identifier', $identifier)
					->where('date_created', '<', $cutoff)
					->pluck('id')
					->all();

				foreach (array_chunk($ids, 500) as $chunk) {
					// Deliveries first: they must not outlive their entry.
					Cleanup::delete_for_entries($chunk);
					Entries::whereIn('id', $chunk)->delete();
					$deleted += count($chunk);
				}
			} catch (\Throwable $e) {
				$this->log('Failed to purge entries for "' . $identifier . '": ' . $e->getMessage());
			}
		}

		if ($deleted > 0) {
			$this->log(sprintf('Purged %d expired entries.', $deleted));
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
