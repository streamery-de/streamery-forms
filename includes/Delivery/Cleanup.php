<?php

/**
 * Delivery Cleanup
 *
 * Privacy and data volume of the delivery records: they are deleted together
 * with their entry, and request/response details expire after a configurable
 * number of days (concept section 8).
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Core\Debug;
use StreameryForms\Core\Retention;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class Cleanup
 *
 * A delivery, its attempts and the e-mail log rows it wrote all hold data of
 * the submission. Every code path that deletes entries calls
 * delete_for_entries() first; delete_orphans() catches what slips through
 * (an attempt finishing during the deletion, rows removed by other code).
 */
final class Cleanup {

	use Base;

	/**
	 * Option: days request and response of an attempt are kept.
	 */
	public const DETAILS_OPTION = 'streamery_forms_delivery_detail_retention';

	/**
	 * Selectable retention periods in days. 0 stores no details at all.
	 */
	public const DETAILS_CHOICES = array( 0, 7, 30, 90 );

	/**
	 * Default retention of request and response in days.
	 */
	public const DETAILS_DEFAULT = 30;

	/**
	 * Entry IDs handled per query.
	 */
	private const CHUNK = 500;

	/**
	 * Runs the housekeeping with the daily retention cron job.
	 *
	 * @return void
	 */
	public function init() {
		add_action( Retention::CRON_HOOK, array( $this, 'run_daily' ) );
	}

	/**
	 * Daily housekeeping. Never throws, so the cron run completes.
	 *
	 * @return void
	 */
	public function run_daily() {
		try {
			self::purge_details();
			self::delete_orphans();
		} catch ( \Throwable $e ) {
			Debug::log( 'Streamery Forms Delivery cleanup: ' . $e->getMessage() );
		}
	}

	/**
	 * Days request and response are kept.
	 *
	 * @return int One of DETAILS_CHOICES.
	 */
	public static function details_days(): int {
		$days = (int) get_option( self::DETAILS_OPTION, self::DETAILS_DEFAULT );

		return in_array( $days, self::DETAILS_CHOICES, true ) ? $days : self::DETAILS_DEFAULT;
	}

	/**
	 * Saves the retention period.
	 *
	 * @param int $days Days.
	 * @return bool False for a value that is not offered.
	 */
	public static function set_details_days( int $days ): bool {
		if ( ! in_array( $days, self::DETAILS_CHOICES, true ) ) {
			return false;
		}

		update_option( self::DETAILS_OPTION, $days, false );

		return true;
	}

	/**
	 * Deletes deliveries, attempts and linked e-mail log rows of entries.
	 *
	 * Call it before deleting the entries: if it throws, the entries stay and
	 * the deletion can be repeated.
	 *
	 * @param array $entry_ids Entry IDs.
	 * @return void
	 * @throws \RuntimeException If a query fails.
	 */
	public static function delete_for_entries( array $entry_ids ): void {
		global $wpdb;

		$deliveries = $wpdb->prefix . 'streamery_forms_deliveries';
		$attempts   = $wpdb->prefix . 'streamery_forms_delivery_attempts';
		$email_logs = $wpdb->prefix . 'streamery_forms_email_logs';
		$entry_ids  = array_filter( array_map( 'absint', $entry_ids ) );

		foreach ( array_chunk( $entry_ids, self::CHUNK ) as $chunk ) {
			// Only integers, see absint() above.
			$in = implode( ',', $chunk );

			self::query( "DELETE FROM `{$attempts}` WHERE delivery_id IN (SELECT id FROM `{$deliveries}` WHERE entry_id IN ({$in}))" );
			self::query( "DELETE FROM `{$email_logs}` WHERE delivery_id IN (SELECT id FROM `{$deliveries}` WHERE entry_id IN ({$in}))" );
			self::query( "DELETE FROM `{$deliveries}` WHERE entry_id IN ({$in})" );
		}
	}

	/**
	 * Removes attempts and mail logs of one delivery whose row is gone.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @return void
	 */
	public static function delete_traces( int $delivery_id ): void {
		global $wpdb;

		foreach ( array( 'streamery_forms_delivery_attempts', 'streamery_forms_email_logs' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- privacy cleanup.
			$wpdb->delete( $wpdb->prefix . $table, array( 'delivery_id' => $delivery_id ), array( '%d' ) );
		}
	}

	/**
	 * Empties request and response of attempts older than the retention
	 * period. Status, code, error and duration stay.
	 *
	 * @param int|null $now Current Unix time; for tests.
	 * @return void
	 * @throws \RuntimeException If the query fails.
	 */
	public static function purge_details( ?int $now = null ): void {
		global $wpdb;

		$now      = null !== $now ? $now : time();
		$attempts = $wpdb->prefix . 'streamery_forms_delivery_attempts';
		// started_at holds UTC.
		$cutoff = Worker::format_time( $now - self::details_days() * DAY_IN_SECONDS );

		self::query(
			$wpdb->prepare(
				"UPDATE `{$attempts}` SET request = NULL, response = NULL WHERE started_at <= %s AND (request IS NOT NULL OR response IS NOT NULL)", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
				$cutoff
			)
		);
	}

	/**
	 * Deletes delivery data whose entry or delivery no longer exists.
	 *
	 * @return void
	 * @throws \RuntimeException If a query fails.
	 */
	public static function delete_orphans(): void {
		global $wpdb;

		$entries    = $wpdb->prefix . 'streamery_forms_entries';
		$deliveries = $wpdb->prefix . 'streamery_forms_deliveries';
		$attempts   = $wpdb->prefix . 'streamery_forms_delivery_attempts';
		$email_logs = $wpdb->prefix . 'streamery_forms_email_logs';

		self::query( "DELETE FROM `{$deliveries}` WHERE entry_id NOT IN (SELECT id FROM `{$entries}`)" );
		self::query( "DELETE FROM `{$attempts}` WHERE delivery_id NOT IN (SELECT id FROM `{$deliveries}`)" );
		self::query( "DELETE FROM `{$email_logs}` WHERE delivery_id IS NOT NULL AND delivery_id NOT IN (SELECT id FROM `{$deliveries}`)" );
	}

	/**
	 * @param string $sql SQL without unescaped input.
	 * @return void
	 * @throws \RuntimeException If the query fails.
	 */
	private static function query( string $sql ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- internal table names and integer lists, or prepared by the caller.
		if ( false === $wpdb->query( $sql ) ) {
			throw new \RuntimeException( esc_html( 'Delivery cleanup query failed: ' . $wpdb->last_error ) );
		}
	}
}
