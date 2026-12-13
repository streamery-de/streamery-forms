<?php

/**
 * Fallback Rule
 *
 * Decides whether deliveries have to be sent synchronously ("safe mode").
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Class FallbackRule
 *
 * Pure functions, no WordPress calls (concept section 7). Safe mode when
 * - the Action Scheduler is missing, or
 * - the heartbeat is older than 30 minutes AND neither the inline send after
 *   the response nor the loopback works.
 *
 * A missing cron alone never triggers it: with an instant path the deliveries
 * still go out, only the automatic retries are missing.
 *
 * "Unknown" (null) never triggers safe mode: only a failed check does.
 */
final class FallbackRule {

	/**
	 * Seconds after which the heartbeat counts as stopped.
	 */
	public const HEARTBEAT_MAX_AGE = 1800;

	public const REASON_NO_SCHEDULER = 'no_scheduler';

	public const REASON_NO_PATH = 'no_path';

	/**
	 * Whether the queue heartbeat has stopped.
	 *
	 * Until the first run, the time the heartbeat was first scheduled counts,
	 * so a fresh installation has 30 minutes before it is considered stopped.
	 *
	 * @param int $last_run Unix time of the last run; 0 = never.
	 * @param int $since    Unix time scheduling was first attempted; 0 = not yet.
	 * @param int $now      Current Unix time.
	 * @return bool
	 */
	public static function is_heartbeat_stale( int $last_run, int $since, int $now ): bool {
		$reference = $last_run > 0 ? $last_run : $since;

		if ( $reference <= 0 ) {
			return false;
		}

		return $now - $reference > self::HEARTBEAT_MAX_AGE;
	}

	/**
	 * Whether the queue has not proven that it runs: the heartbeat is stale,
	 * or it has never run at all. Only for the decision about safe mode, where
	 * waiting out the grace period would leave submissions unsent if no
	 * instant path works either. The checks in the settings keep using
	 * is_heartbeat_stale() and its grace period.
	 *
	 * @param int $last_run Time of the last heartbeat run, 0 if none.
	 * @param int $since    Time the heartbeat was first scheduled, 0 if never.
	 * @param int $now      Current time.
	 * @return bool
	 */
	public static function is_queue_unproven( int $last_run, int $since, int $now ): bool {
		return $last_run <= 0 || self::is_heartbeat_stale( $last_run, $since, $now );
	}

	/**
	 * Whether something can start deliveries right after a submission.
	 *
	 * @param bool|null $inline   Response can be finished early; null = unknown.
	 * @param bool|null $loopback Loopback test passed; null = not tested.
	 * @return bool False only if both are known to fail.
	 */
	public static function has_instant_path( ?bool $inline, ?bool $loopback ): bool {
		return ! ( false === $inline && false === $loopback );
	}

	/**
	 * Applies the rule.
	 *
	 * @param bool      $scheduler       Action Scheduler is loaded and ready.
	 * @param bool      $heartbeat_stale See is_heartbeat_stale().
	 * @param bool|null $inline          See has_instant_path().
	 * @param bool|null $loopback        See has_instant_path().
	 * @return string Empty = background delivery is fine; otherwise the reason
	 *                for safe mode (one of the REASON_* constants).
	 */
	public static function reason( bool $scheduler, bool $heartbeat_stale, ?bool $inline, ?bool $loopback ): string {
		if ( ! $scheduler ) {
			return self::REASON_NO_SCHEDULER;
		}

		if ( $heartbeat_stale && ! self::has_instant_path( $inline, $loopback ) ) {
			return self::REASON_NO_PATH;
		}

		return '';
	}
}
