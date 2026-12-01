<?php

/**
 * Dispatcher
 *
 * Decides how freshly created deliveries are started: synchronously in the
 * request, or in the background (inline after the response, signed loopback,
 * Action Scheduler).
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Core\Debug;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class Dispatcher
 *
 * Background mode (concept section 5):
 * 1. every delivery gets an Action Scheduler action -- the safety net, and the
 *    path for all retries;
 * 2. after the response, the deliveries run in the same PHP process if the
 *    connection can be closed early (fastcgi_finish_request() or
 *    litespeed_finish_request()), within a time budget;
 * 3. otherwise a signed, non-blocking loopback request runs them.
 * Whichever path claims a delivery first sends it; the others find it no
 * longer pending (see Worker::claim()).
 *
 * Sync mode runs the deliveries in the request before the response, with the
 * same delivery and attempt records. A failure stays pending with a queued
 * retry, exactly as in background mode.
 *
 * Setting "delivery mode" (option streamery_forms_delivery_mode):
 * - auto (default): background, unless the stored system status says safe
 *   mode (option streamery_forms_system_status, key safe_mode). The status is
 *   only read here, never computed per request; it is written by the system
 *   status checks (phase 4). Until then, auto means background.
 * - background: always background.
 * - sync: always in the request.
 */
final class Dispatcher {

	use Base;

	public const MODE_OPTION = 'streamery_forms_delivery_mode';

	public const STATUS_OPTION = 'streamery_forms_system_status';

	public const MODE_AUTO = 'auto';

	public const MODE_BACKGROUND = 'background';

	public const MODE_SYNC = 'sync';

	/**
	 * Default time budget in seconds for running deliveries after the response.
	 */
	public const INLINE_BUDGET = 20;

	/**
	 * Delay in seconds of the safety action in sync mode, so the queue does
	 * not take a delivery away from the request that is about to send it.
	 */
	public const SYNC_SAFETY_DELAY = 300;

	/**
	 * Deliveries secure() has queued and dispatch() has not started yet.
	 *
	 * @var array<int, bool>
	 */
	private $secured = array();

	/**
	 * Delivery IDs to start after the response of this request.
	 *
	 * @var array<int, int>
	 */
	private $after_response = array();

	/**
	 * Whether the shutdown callback is registered.
	 *
	 * @var bool
	 */
	private $hooked = false;

	/**
	 * Valid values of the setting.
	 *
	 * @return array<int, string>
	 */
	public static function modes(): array {
		return array( self::MODE_AUTO, self::MODE_BACKGROUND, self::MODE_SYNC );
	}

	/**
	 * Stored setting.
	 *
	 * @return string One of modes().
	 */
	public static function get_mode(): string {
		$mode = get_option( self::MODE_OPTION, self::MODE_AUTO );

		return in_array( $mode, self::modes(), true ) ? $mode : self::MODE_AUTO;
	}

	/**
	 * Saves the setting.
	 *
	 * @param string $mode One of modes().
	 * @return bool Whether the value is valid (and now stored).
	 */
	public static function set_mode( string $mode ): bool {
		if ( ! in_array( $mode, self::modes(), true ) ) {
			return false;
		}

		update_option( self::MODE_OPTION, $mode, false );

		return true;
	}

	/**
	 * Mode that applies to the current submission: background or sync.
	 *
	 * @return string self::MODE_BACKGROUND or self::MODE_SYNC.
	 */
	public static function effective_mode(): string {
		$mode = self::get_mode();

		if ( self::MODE_AUTO === $mode ) {
			$status = get_option( self::STATUS_OPTION, array() );
			$mode   = is_array( $status ) && ! empty( $status['safe_mode'] ) ? self::MODE_SYNC : self::MODE_BACKGROUND;
		}

		/**
		 * Filters the delivery mode of the current submission.
		 *
		 * @param string $mode    background or sync.
		 * @param string $setting Stored setting: auto, background or sync.
		 */
		$mode = apply_filters( 'streamery-forms/delivery/mode', $mode, self::get_mode() ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.

		return self::MODE_SYNC === $mode ? self::MODE_SYNC : self::MODE_BACKGROUND;
	}

	/**
	 * Queues the safety action of a delivery as soon as its row exists, so it
	 * is still sent if the request dies before dispatch().
	 *
	 * @param int    $id   Delivery ID.
	 * @param string $mode background or sync.
	 * @return void
	 */
	public function secure( int $id, string $mode ): void {
		$timestamp = self::MODE_SYNC === $mode ? time() + self::SYNC_SAFETY_DELAY : null;

		if ( Worker::enqueue( $id, $timestamp ) ) {
			$this->secured[ $id ] = true;
		}
	}

	/**
	 * Starts freshly created deliveries.
	 *
	 * @param array<int, int> $ids  Delivery IDs.
	 * @param string|null     $mode background or sync; null = effective_mode().
	 * @return array<int, DeliveryResult|null> Sync mode: result per delivery
	 *                                         (null if not claimed). Background: empty.
	 */
	public function dispatch( array $ids, ?string $mode = null ): array {
		$ids = Loopback::normalize_ids( $ids );
		if ( empty( $ids ) ) {
			return array();
		}

		$mode = null !== $mode ? $mode : self::effective_mode();

		if ( self::MODE_SYNC === $mode ) {
			$results = array();
			foreach ( $ids as $id ) {
				$results[ $id ] = Worker::get_instance()->process( $id, 'sync' );
			}
			return $results;
		}

		foreach ( $ids as $id ) {
			if ( empty( $this->secured[ $id ] ) ) {
				Worker::enqueue( $id );
			}
			unset( $this->secured[ $id ] );
		}

		foreach ( $ids as $id ) {
			$this->after_response[ $id ] = $id;
		}

		if ( ! $this->hooked ) {
			// Late, after WordPress has flushed its output buffers (priority 1).
			add_action( 'shutdown', array( $this, 'on_shutdown' ), 100 );
			$this->hooked = true;
		}

		return array();
	}

	/**
	 * Whether the response can be finished before the deliveries run.
	 *
	 * @return bool
	 */
	public function can_finish_request(): bool {
		$available = function_exists( 'fastcgi_finish_request' ) || function_exists( 'litespeed_finish_request' );

		/**
		 * Filters whether deliveries run in the same process after the
		 * response has been finished. Returning false forces the loopback.
		 *
		 * @param bool $available Whether fastcgi_finish_request() or litespeed_finish_request() exists.
		 */
		return (bool) apply_filters( 'streamery-forms/delivery/can_finish_request', $available ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
	}

	/**
	 * Shutdown callback: inline run or loopback for the deliveries of this request.
	 *
	 * @return void
	 */
	public function on_shutdown(): void {
		$ids                  = array_values( $this->after_response );
		$this->after_response = array();
		$this->hooked         = false;

		if ( empty( $ids ) ) {
			return;
		}

		try {
			if ( $this->can_finish_request() ) {
				$this->finish_request();
				$this->run( $ids, 'inline' );
				return;
			}

			Loopback::send( $ids );
		} catch ( \Throwable $e ) {
			// The queued Action Scheduler actions still pick these up.
			Debug::log( 'Streamery Forms Delivery: starting deliveries after the response failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Runs deliveries one after another until the time budget is used up.
	 * Whatever is left keeps its queued action.
	 *
	 * @param array<int, int> $ids      Delivery IDs.
	 * @param string          $dispatch inline or loopback.
	 * @param float|null      $budget   Seconds; null = filtered INLINE_BUDGET.
	 * @return int Number of deliveries this call actually ran.
	 */
	public function run( array $ids, string $dispatch, ?float $budget = null ): int {
		if ( null === $budget ) {
			/**
			 * Filters the time budget in seconds for running deliveries after
			 * the response (inline) or in the loopback request. A delivery
			 * is only started while budget is left; a started one runs to
			 * its own timeout.
			 *
			 * @param int    $budget   Seconds.
			 * @param string $dispatch inline or loopback.
			 */
			$budget = (float) apply_filters( 'streamery-forms/delivery/time_budget', self::INLINE_BUDGET, $dispatch ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
		}

		ignore_user_abort( true );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( (int) ceil( $budget ) + 30 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- may be disabled on shared hosts.
		}

		$started = microtime( true );
		$ran     = 0;

		foreach ( Loopback::normalize_ids( $ids ) as $id ) {
			if ( microtime( true ) - $started >= $budget ) {
				break;
			}

			if ( null !== Worker::get_instance()->process( $id, $dispatch ) ) {
				++$ran;
			}
		}

		return $ran;
	}

	/**
	 * Delivery IDs waiting for the end of this request.
	 *
	 * @return array<int, int>
	 */
	public function pending_after_response(): array {
		return array_values( $this->after_response );
	}

	/**
	 * Forgets deliveries waiting for the end of the request; for tests.
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->after_response = array();
		$this->secured        = array();
		if ( $this->hooked ) {
			remove_action( 'shutdown', array( $this, 'on_shutdown' ), 100 );
			$this->hooked = false;
		}
	}

	/**
	 * Sends the response to the visitor and closes the connection, so the
	 * deliveries that follow do not delay them.
	 *
	 * @return void
	 */
	private function finish_request(): void {
		ignore_user_abort( true );

		if ( ! headers_sent() && function_exists( 'session_write_close' ) && PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
	}
}
