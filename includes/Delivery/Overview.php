<?php

/**
 * Delivery Overview
 *
 * Read-only figures from the delivery tables for the admin UI: failed
 * deliveries in the inbox and per-feed statistics.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Models\Deliveries;

defined( 'ABSPATH' ) || exit;

/**
 * Class Overview
 *
 * "Failed" always means a delivery that failed for good (status failed); a
 * delivery still waiting for its next attempt does not count. Entries in the
 * trash are left out of the entry counter.
 *
 * Every method returns an empty result instead of throwing: these figures
 * decorate pages that must keep working, e.g. before the tables exist.
 */
final class Overview {

	/**
	 * Period of the per-feed failure count, in seconds.
	 */
	public const FAILURE_PERIOD = 7 * DAY_IN_SECONDS;

	/**
	 * Number of entries outside the trash with at least one failed delivery,
	 * across all mailboxes.
	 *
	 * @return int
	 */
	public static function failed_entry_count(): int {
		global $wpdb;

		$deliveries = $wpdb->prefix . 'streamery_forms_deliveries';
		$entries    = $wpdb->prefix . 'streamery_forms_entries';
		$suppress   = $wpdb->suppress_errors( true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are internal constants.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- shown live; a cached count would outlive a retry.
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT d.entry_id) FROM `{$deliveries}` d
				INNER JOIN `{$entries}` e ON e.id = d.entry_id
				WHERE d.status = %s AND (e.status IS NULL OR e.status <> %s)",
				Deliveries::STATUS_FAILED,
				'trash'
			)
		);
		// phpcs:enable

		$wpdb->suppress_errors( $suppress );

		return (int) $count;
	}

	/**
	 * Failed deliveries per entry.
	 *
	 * @param array<int, int> $entry_ids Entry IDs.
	 * @return array<int, int> Entry ID => number of failed deliveries; entries without any are missing.
	 */
	public static function failed_per_entry( array $entry_ids ): array {
		if ( empty( $entry_ids ) ) {
			return array();
		}

		try {
			$rows = Deliveries::selectRaw( 'entry_id, COUNT(*) as failed' )
				->where( 'status', Deliveries::STATUS_FAILED )
				->whereIn( 'entry_id', array_map( 'intval', $entry_ids ) )
				->groupBy( 'entry_id' )
				->get();
		} catch ( \Throwable $e ) {
			return array();
		}

		$counts = array();
		foreach ( $rows as $row ) {
			$counts[ (int) $row->entry_id ] = (int) $row->failed;
		}

		return $counts;
	}

	/**
	 * Last attempt and failures of the last 7 days per feed.
	 *
	 * @param array<int, int> $feed_ids Feed IDs.
	 * @param int|null        $now      Current Unix time; for tests.
	 * @return array<int, array{last_delivery: array|null, failed_last_7_days: int}>
	 *         One item per requested feed.
	 */
	public static function feed_stats( array $feed_ids, ?int $now = null ): array {
		global $wpdb;

		$feed_ids = array_values( array_unique( array_filter( array_map( 'intval', $feed_ids ) ) ) );
		$stats    = array();

		foreach ( $feed_ids as $feed_id ) {
			$stats[ $feed_id ] = array(
				'last_delivery'      => null,
				'failed_last_7_days' => 0,
			);
		}

		if ( empty( $feed_ids ) ) {
			return $stats;
		}

		$deliveries   = $wpdb->prefix . 'streamery_forms_deliveries';
		$attempts     = $wpdb->prefix . 'streamery_forms_delivery_attempts';
		$placeholders = implode( ',', array_fill( 0, count( $feed_ids ), '%d' ) );
		$since        = Worker::format_time( ( null !== $now ? $now : time() ) - self::FAILURE_PERIOD );
		$suppress     = $wpdb->suppress_errors( true );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names are internal constants; one %d per feed ID.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin settings page, shown live.
		$last = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.feed_id, a.started_at, a.success, a.code FROM `{$attempts}` a
				INNER JOIN `{$deliveries}` d ON d.id = a.delivery_id
				WHERE a.id IN (
					SELECT MAX(a2.id) FROM `{$attempts}` a2
					INNER JOIN `{$deliveries}` d2 ON d2.id = a2.delivery_id
					WHERE d2.feed_id IN ({$placeholders})
					GROUP BY d2.feed_id
				)",
				$feed_ids
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin settings page, shown live.
		$failed = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT feed_id, COUNT(*) AS failed FROM `{$deliveries}`
				WHERE feed_id IN ({$placeholders}) AND status = %s AND date_completed >= %s
				GROUP BY feed_id",
				array_merge( $feed_ids, array( Deliveries::STATUS_FAILED, $since ) )
			)
		);
		// phpcs:enable

		$wpdb->suppress_errors( $suppress );

		foreach ( (array) $last as $row ) {
			$stats[ (int) $row->feed_id ]['last_delivery'] = array(
				'time'    => self::iso( $row->started_at ),
				'success' => (bool) $row->success,
				'code'    => (string) $row->code,
			);
		}

		foreach ( (array) $failed as $row ) {
			$stats[ (int) $row->feed_id ]['failed_last_7_days'] = (int) $row->failed;
		}

		return $stats;
	}

	/**
	 * Turns a stored UTC datetime into ISO 8601 with a time zone, so the
	 * browser does not read it as local time.
	 *
	 * @param mixed $value Stored value (Y-m-d H:i:s) or null.
	 * @return string|null
	 */
	public static function iso( $value ): ?string {
		if ( empty( $value ) ) {
			return null;
		}

		return str_replace( ' ', 'T', (string) $value ) . 'Z';
	}
}
