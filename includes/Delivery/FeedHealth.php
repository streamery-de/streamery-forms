<?php

/**
 * Feed Health
 *
 * Finds feeds whose deliveries keep failing.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Models\Deliveries;
use StreameryForms\Models\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Class FeedHealth
 *
 * A feed "seems broken" when its last BROKEN_AFTER finished deliveries all
 * failed for good. Computed from the deliveries table, so one success clears
 * it. Such a feed is never deactivated: that would hold back data.
 */
final class FeedHealth {

	public const BROKEN_AFTER = 10;

	/**
	 * Whether a feed seems broken.
	 *
	 * @param int $feed_id Feed ID.
	 * @return bool
	 */
	public static function is_broken( int $feed_id ): bool {
		$rows = Deliveries::where( 'feed_id', $feed_id )
			->whereIn( 'status', array( Deliveries::STATUS_SUCCESS, Deliveries::STATUS_FAILED ) )
			->orderBy( 'date_completed', 'DESC' )
			->orderBy( 'id', 'DESC' )
			->limit( self::BROKEN_AFTER )
			->get( array( 'status' ) );

		if ( count( $rows ) < self::BROKEN_AFTER ) {
			return false;
		}

		foreach ( $rows as $row ) {
			if ( Deliveries::STATUS_FAILED !== $row->status ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Active feeds that seem broken.
	 *
	 * @return array<int, string> Feed ID => feed name.
	 */
	public static function broken_feeds(): array {
		$broken = array();

		foreach ( Providers::where( 'is_active', 1 )->get( array( 'id', 'name' ) ) as $feed ) {
			if ( self::is_broken( (int) $feed->id ) ) {
				$broken[ (int) $feed->id ] = (string) $feed->name;
			}
		}

		return $broken;
	}
}
