<?php

/**
 * Failure Mailer
 *
 * E-mail to the site administrator about deliveries that failed for good.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Core\Debug;
use StreameryForms\Models\Deliveries;
use StreameryForms\SystemStatus\FallbackRule;
use StreameryForms\SystemStatus\Heartbeat;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class FailureMailer
 *
 * One collected mail per feed and hour at most. Failures within the hour are
 * counted in the next mail: it is sent by a queued action when the hour is
 * over, or -- if the queue is not running -- together with the next failure
 * after that hour.
 */
final class FailureMailer {

	use Base;

	public const HOOK = 'streamery_forms_failure_mail';

	public const ENABLED_OPTION = 'streamery_forms_failure_emails';

	/**
	 * Prefix of the per-feed option holding the time of the last mail.
	 */
	public const SENT_PREFIX = 'streamery_forms_failmail_';

	public const INTERVAL = 3600;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'streamery-forms/delivery_failed', array( $this, 'on_failed' ), 10, 1 );
		add_action( self::HOOK, array( $this, 'send' ), 10, 1 );
	}

	/**
	 * Whether the mail is switched on (default: yes).
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return 'no' !== get_option( self::ENABLED_OPTION, 'yes' );
	}

	/**
	 * Switches the mail on or off.
	 *
	 * @param bool $enabled Enabled.
	 * @return void
	 */
	public static function set_enabled( bool $enabled ): void {
		update_option( self::ENABLED_OPTION, $enabled ? 'yes' : 'no', false );
	}

	/**
	 * A delivery failed for good. Never throws: this runs inside the worker.
	 *
	 * @param mixed $delivery_id Delivery ID.
	 * @return void
	 */
	public function on_failed( $delivery_id ) {
		try {
			if ( ! self::is_enabled() ) {
				return;
			}

			$delivery = Deliveries::find( absint( $delivery_id ) );
			if ( ! $delivery ) {
				return;
			}

			$feed_id = (int) $delivery->feed_id;
			$due     = max( time(), (int) get_option( self::SENT_PREFIX . $feed_id, 0 ) + self::INTERVAL );
			$beat    = Heartbeat::data();

			// Queue it only if the queue has proven to run; this also keeps a
			// slow mail server out of a synchronous submission.
			$queue_runs = $beat['last_run'] > 0 && ! FallbackRule::is_heartbeat_stale( $beat['last_run'], $beat['since'], time() );

			if ( $queue_runs && function_exists( 'as_schedule_single_action' ) ) {
				if ( as_has_scheduled_action( self::HOOK, array( $feed_id ), Worker::GROUP )
					|| as_schedule_single_action( $due, self::HOOK, array( $feed_id ), Worker::GROUP ) ) {
					return;
				}
			}

			if ( $due <= time() ) {
				$this->send( $feed_id );
			}
		} catch ( \Throwable $e ) {
			Debug::log( 'Streamery Forms Delivery: failure mail not prepared: ' . $e->getMessage() );
		}
	}

	/**
	 * Sends the collected mail of one feed, if its hour is over.
	 *
	 * @param mixed $feed_id Feed ID.
	 * @return bool Whether a mail was sent.
	 */
	public function send( $feed_id ): bool {
		$feed_id = absint( $feed_id );

		if ( $feed_id <= 0 || ! self::is_enabled() ) {
			return false;
		}

		$now      = time();
		$previous = $this->claim( $feed_id, $now );
		if ( null === $previous ) {
			return false;
		}

		// Everything since the last mail; for the first one, the last hour.
		$since = $previous > 0 ? $previous : $now - self::INTERVAL;
		$query = Deliveries::where( 'feed_id', $feed_id )
			->where( 'status', Deliveries::STATUS_FAILED )
			->where( 'date_completed', '>=', Worker::format_time( $since ) );
		$count = (int) ( clone $query )->count();

		if ( $count <= 0 ) {
			return false;
		}

		$last = $query->orderBy( 'id', 'DESC' )->first();
		$name = '' !== (string) $last->feed_name ? (string) $last->feed_name : (string) $last->provider_type;

		$subject = sprintf(
			/* translators: 1: site name, 2: feed name. */
			__( '[%1$s] Delivery failed: %2$s', 'streamery-forms' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$name
		);

		$body = implode(
			"\n\n",
			array(
				sprintf(
					/* translators: 1: number of failed deliveries, 2: feed name. */
					_n( '%1$d delivery of the feed "%2$s" failed for good.', '%1$d deliveries of the feed "%2$s" failed for good.', $count, 'streamery-forms' ),
					$count,
					$name
				),
				sprintf(
					/* translators: %s: error message. */
					__( 'Last error: %s', 'streamery-forms' ),
					trim( $last->last_code . ' ' . $last->last_error )
				),
				__( 'The submissions are saved. Open the inbox to check them and send them again:', 'streamery-forms' )
					. "\n" . self::inbox_url(),
				__( 'You receive this e-mail at most once per hour and feed. You can switch it off under Settings → System status.', 'streamery-forms' ),
			)
		);

		return (bool) wp_mail( get_option( 'admin_email' ), $subject, $body );
	}

	/**
	 * Link to the inbox, filtered to failed deliveries.
	 *
	 * @return string
	 */
	public static function inbox_url(): string {
		/**
		 * Filters the link to the inbox filtered to failed deliveries.
		 *
		 * @param string $url Admin URL.
		 */
		return (string) apply_filters( 'streamery-forms/delivery/failed_inbox_url', admin_url( 'admin.php?page=streamery-forms#/inbox?delivery=failed' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
	}

	/**
	 * Atomically takes the hourly slot of a feed.
	 *
	 * @param int $feed_id Feed ID.
	 * @param int $now     Unix time.
	 * @return int|null Time of the previous mail (0 = none), or null if the
	 *                  slot is taken.
	 */
	private function claim( int $feed_id, int $now ): ?int {
		global $wpdb;

		$name = self::SENT_PREFIX . $feed_id;
		self::forget_cached_option( $name );
		$previous = (int) get_option( $name, 0 );

		if ( $previous <= 0 ) {
			// add_option() would overwrite a row added concurrently; INSERT IGNORE does not.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic claim.
			$won = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $name, (string) $now ) );
		} elseif ( $previous + self::INTERVAL > $now ) {
			return null;
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- atomic compare-and-set.
			$won = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", (string) $now, $name, (string) $previous ) );
		}

		self::forget_cached_option( $name );

		return 1 === (int) $won ? $previous : null;
	}

	/**
	 * Drops an option from the object cache, so the next read and the
	 * direct queries in claim() agree with the database.
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	private static function forget_cached_option( string $name ): void {
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}
