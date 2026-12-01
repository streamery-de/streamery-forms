<?php

/**
 * Manual Retry
 *
 * "Send again" from the inbox: makes a delivery due again and runs it in the
 * request, so the user sees the outcome right away.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Models\Deliveries;

defined( 'ABSPATH' ) || exit;

/**
 * Class ManualRetry
 *
 * The attempt counter is never reset, so the attempt log stays unambiguous.
 * A delivery that has used up its attempts gets exactly one more; one that
 * still has attempts left keeps its automatic retries.
 *
 * Sending goes through Worker::process(), so its atomic claim also protects
 * a manual retry against a queue run at the same moment.
 */
final class ManualRetry {

	/**
	 * Statuses that can be sent again. Not running (somebody is sending right
	 * now) and not skipped (the form's condition said not to send).
	 */
	public const RETRYABLE_STATUSES = array(
		Deliveries::STATUS_PENDING,
		Deliveries::STATUS_SUCCESS,
		Deliveries::STATUS_FAILED,
		Deliveries::STATUS_CANCELLED,
	);

	/**
	 * Sends the given deliveries again, one after another.
	 *
	 * Every delivery also gets a queued action first. Whatever does not fit
	 * into the time budget of this request is then sent in the background.
	 *
	 * @param array<int, int> $ids Delivery IDs.
	 * @return array{rearmed: int, sent: int} How many were made due again,
	 *                                        and how many ran in this request.
	 */
	public static function run( array $ids ): array {
		$rearmed = array();

		foreach ( Loopback::normalize_ids( $ids ) as $id ) {
			if ( self::rearm( $id ) ) {
				$rearmed[] = $id;
			}
		}

		if ( empty( $rearmed ) ) {
			return array(
				'rearmed' => 0,
				'sent'    => 0,
			);
		}

		foreach ( $rearmed as $id ) {
			Worker::enqueue( $id );
		}

		$sent = Dispatcher::get_instance()->run( $rearmed, 'manual' );

		return array(
			'rearmed' => count( $rearmed ),
			'sent'    => $sent,
		);
	}

	/**
	 * Makes one delivery pending and due now, with at least one attempt left.
	 *
	 * @param int $delivery_id Delivery ID.
	 * @return bool False if the delivery does not exist or cannot be sent again.
	 */
	private static function rearm( int $delivery_id ): bool {
		global $wpdb;

		$table        = $wpdb->prefix . 'streamery_forms_deliveries';
		$placeholders = implode( ',', array_fill( 0, count( self::RETRYABLE_STATUSES ), '%s' ) );
		$args         = array_merge(
			array( Deliveries::STATUS_PENDING, Worker::format_time( time() ), $delivery_id ),
			self::RETRYABLE_STATUSES
		);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name is an internal constant; one %s per status.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- conditional state change.
		$affected = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `{$table}`
				SET status = %s, next_attempt_at = %s, locked_at = NULL, date_completed = NULL,
					max_attempts = GREATEST(max_attempts, attempts + 1)
				WHERE id = %d AND status IN ({$placeholders})",
				$args
			)
		);
		// phpcs:enable

		if ( false === $affected ) {
			return false;
		}

		if ( 1 === (int) $affected ) {
			return true;
		}

		// MySQL reports 0 rows when nothing changed: a delivery that was
		// already pending and due within the same second is fine too.
		$delivery = Deliveries::find( $delivery_id );

		return $delivery && Deliveries::STATUS_PENDING === $delivery->status;
	}
}
