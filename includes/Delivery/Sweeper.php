<?php

/**
 * Sweeper
 *
 * Periodic safety net for deliveries nobody is going to pick up anymore.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Models\Deliveries;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class Sweeper
 *
 * 1. resets hung runs (Worker::reset_stale_runs()),
 * 2. queues due pending deliveries that have no Action Scheduler action
 *    (enqueue failed, action deleted or failed, scheduler was missing).
 *
 * Queueing too much is harmless: the claim in Worker::process() lets a
 * delivery through only once.
 */
final class Sweeper {

	use Base;

	/**
	 * Rows looked at per sweep.
	 */
	public const BATCH = 100;

	/**
	 * Seconds a delivery must be due before it counts as forgotten, so a
	 * submission that is being dispatched right now is left alone.
	 */
	public const GRACE = 60;

	/**
	 * Option: last delivery ID looked at. Sweeps walk through the due rows in
	 * turns, so a backlog that still has its actions cannot hide the rows
	 * behind it forever.
	 */
	public const CURSOR_OPTION = 'streamery_forms_sweep_cursor';

	/**
	 * Runs one sweep.
	 *
	 * @param int|null $now Unix time; for tests.
	 * @return array{stale: int, requeued: int}
	 */
	public function sweep( ?int $now = null ): array {
		$now      = null !== $now ? $now : time();
		$stale    = Worker::get_instance()->reset_stale_runs( $now );
		$requeued = 0;

		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return array(
				'stale'    => $stale,
				'requeued' => 0,
			);
		}

		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$ids    = $this->due_ids( $now, $cursor );

		if ( empty( $ids ) && $cursor > 0 ) {
			$ids = $this->due_ids( $now, 0 );
		}

		foreach ( $ids as $id ) {
			// True for a pending and for a running action.
			if ( as_has_scheduled_action( Worker::HOOK, array( $id ), Worker::GROUP ) ) {
				continue;
			}

			if ( Worker::enqueue( $id ) ) {
				++$requeued;
			}
		}

		update_option( self::CURSOR_OPTION, count( $ids ) === self::BATCH ? (int) end( $ids ) : 0, false );

		return array(
			'stale'    => $stale,
			'requeued' => $requeued,
		);
	}

	/**
	 * IDs of due pending deliveries after the cursor.
	 *
	 * @param int $now    Unix time.
	 * @param int $cursor Delivery ID to start after.
	 * @return array<int, int>
	 */
	private function due_ids( int $now, int $cursor ): array {
		$cutoff = Worker::format_time( $now - self::GRACE );

		$rows = Deliveries::where( 'status', Deliveries::STATUS_PENDING )
			->where( 'id', '>', $cursor )
			->where(
				function ( $query ) use ( $cutoff ) {
					$query->where( 'next_attempt_at', '<=', $cutoff )
						->orWhere(
							function ( $never_scheduled ) use ( $cutoff ) {
								$never_scheduled->whereNull( 'next_attempt_at' )->where( 'date_created', '<=', $cutoff );
							}
						);
				}
			)
			->orderBy( 'id', 'ASC' )
			->limit( self::BATCH )
			->get( array( 'id' ) );

		$ids = array();
		foreach ( $rows as $row ) {
			$ids[] = (int) $row->id;
		}

		return $ids;
	}
}
