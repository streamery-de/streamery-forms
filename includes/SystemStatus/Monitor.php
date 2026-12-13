<?php

/**
 * Monitor
 *
 * Keeps the stored system status current: the safe mode flag the Dispatcher
 * reads, the loopback test result and the cached check report.
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus;

use StreameryForms\Core\Debug;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Delivery\Loopback;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class Monitor
 *
 * Two stored options:
 * - streamery_forms_system_status (autoloaded, small): safe_mode,
 *   safe_mode_reason, safe_mode_since, evaluated_at, inline, loopback.
 *   The Dispatcher only reads safe_mode.
 * - streamery_forms_system_report: results of the last full check run.
 *
 * Who updates the safe mode: the heartbeat, the status page, and -- because a
 * dead cron also stops the heartbeat -- a watchdog on ordinary requests. The
 * watchdog runs at most every WATCHDOG_INTERVAL seconds and only looks at
 * stored facts. The one exception is a stopped heartbeat on a server without
 * early response: then it needs the loopback result and tests it, at most once
 * per LOOPBACK_TTL.
 */
final class Monitor {

	use Base;

	public const REPORT_OPTION = 'streamery_forms_system_report';

	/**
	 * Seconds between two watchdog evaluations.
	 */
	public const WATCHDOG_INTERVAL = 300;

	/**
	 * Seconds a loopback test result and a check report stay valid.
	 */
	public const LOOPBACK_TTL = 3600;

	public const REPORT_TTL = 3600;

	/**
	 * Timeout in seconds of the loopback test the watchdog runs on an
	 * ordinary request; shorter than the one of the status page.
	 */
	private const WATCHDOG_LOOPBACK_TIMEOUT = 3;

	/**
	 * Transient that keeps concurrent requests -- and the loopback test's own
	 * request -- from evaluating at the same time.
	 */
	private const LOCK = 'streamery_forms_status_lock';

	/**
	 * A delivery ID that never exists: the loopback test is a real signed
	 * request that finds nothing to send.
	 */
	private const PROBE_ID = 2147483647;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		// After the Action Scheduler has initialized (init, priority 1).
		add_action( 'init', array( $this, 'watchdog' ), 20 );
		add_action( 'admin_init', array( $this, 'maybe_refresh_report' ) );
	}

	/**
	 * Stored status.
	 *
	 * @return array
	 */
	public static function status(): array {
		$status = get_option( Dispatcher::STATUS_OPTION, array() );

		return is_array( $status ) ? $status : array();
	}

	/**
	 * Merges values into the stored status.
	 *
	 * @param array $values Values.
	 * @return void
	 */
	private function save_status( array $values ): void {
		update_option( Dispatcher::STATUS_OPTION, array_merge( self::status(), $values ), true );
	}

	/**
	 * Whether the Action Scheduler can be used.
	 *
	 * @return bool
	 */
	public static function scheduler_available(): bool {
		$available = function_exists( 'as_enqueue_async_action' )
			&& class_exists( '\ActionScheduler' )
			&& \ActionScheduler::is_initialized();

		/**
		 * Filters whether the Action Scheduler counts as available.
		 *
		 * @param bool $available Detected value.
		 */
		return (bool) apply_filters( 'streamery-forms/system_status/scheduler_available', $available ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
	}

	/**
	 * Whether the response can be finished early on the web server.
	 *
	 * The command line (WP-CLI run by a real cron) never has the function, so
	 * there the value last seen by a web request is used.
	 *
	 * @return bool|null Null = no web request has looked yet.
	 */
	public static function inline_available(): ?bool {
		if ( ! self::is_cli() ) {
			return Dispatcher::get_instance()->can_finish_request();
		}

		$status = self::status();

		return isset( $status['inline'] ) ? (bool) $status['inline'] : null;
	}

	/**
	 * Whether this is a command line request.
	 *
	 * @return bool
	 */
	private static function is_cli(): bool {
		/**
		 * Filters whether the current request counts as command line.
		 *
		 * @param bool $cli Detected value.
		 */
		return (bool) apply_filters( 'streamery-forms/system_status/is_cli', 'cli' === PHP_SAPI ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
	}

	/**
	 * Result of the last loopback test.
	 *
	 * @return array|null Keys: ok, code, duration_ms, error, at.
	 */
	public static function loopback_result(): ?array {
		$status = self::status();

		return isset( $status['loopback']['ok'] ) ? $status['loopback'] : null;
	}

	/**
	 * Whether the last loopback test passed.
	 *
	 * @return bool|null Null = not tested yet.
	 */
	public static function loopback_ok(): ?bool {
		$test = self::loopback_result();

		return null === $test ? null : (bool) $test['ok'];
	}

	/**
	 * Sends a blocking, signed request to the loopback endpoint and stores the
	 * outcome.
	 *
	 * @param int $timeout Seconds.
	 * @return array Keys: ok, code, duration_ms, error, at.
	 */
	public function test_loopback( int $timeout = 5 ): array {
		$started  = microtime( true );
		$response = wp_remote_post(
			Loopback::url(),
			array(
				'timeout'     => $timeout,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, as in spawn_cron().
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode( Loopback::create_payload( array( self::PROBE_ID ) ) ),
			)
		);

		$code  = 0;
		$ok    = false;
		$error = '';

		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			// Only our own answer counts: a login page or a CDN answering 200 does not.
			$ok = 200 === $code && is_array( $body ) && ! empty( $body['success'] );
			if ( ! $ok ) {
				$error = 'HTTP ' . $code;
			}
		}

		$result = array(
			'ok'          => $ok,
			'code'        => $code,
			'duration_ms' => (int) round( ( microtime( true ) - $started ) * 1000 ),
			'error'       => substr( $error, 0, 300 ),
			'at'          => time(),
		);

		$this->save_status( array( 'loopback' => $result ) );

		return $result;
	}

	/**
	 * Applies the fallback rule to the current facts and stores the result.
	 *
	 * @param int|null $now Unix time; for tests.
	 * @return string Reason for safe mode, or empty.
	 */
	public function evaluate( ?int $now = null ): string {
		$now    = null !== $now ? $now : time();
		$beat   = Heartbeat::data();
		$inline = self::inline_available();
		$reason = FallbackRule::reason(
			self::scheduler_available(),
			FallbackRule::is_queue_unproven( $beat['last_run'], $beat['since'], $now ),
			$inline,
			self::loopback_ok()
		);

		$status = self::status();
		$was    = ! empty( $status['safe_mode'] );
		$values = array(
			'safe_mode'        => '' !== $reason,
			'safe_mode_reason' => $reason,
			'safe_mode_since'  => '' === $reason ? 0 : ( $was ? (int) ( $status['safe_mode_since'] ?? $now ) : $now ),
			'evaluated_at'     => $now,
		);

		if ( ! self::is_cli() ) {
			$values['inline'] = (bool) $inline;
		}

		$this->save_status( $values );

		if ( $was !== ( '' !== $reason ) ) {
			// Notices and menu dot must not keep showing the old picture.
			delete_option( self::REPORT_OPTION );
			Debug::log( 'Streamery Forms: safe mode ' . ( '' !== $reason ? 'on (' . $reason . ').' : 'off.' ) );
		}

		return $reason;
	}

	/**
	 * Throttled evaluation on ordinary requests.
	 *
	 * @return void
	 */
	public function watchdog(): void {
		$status = self::status();
		$now    = time();

		if ( $now - (int) ( $status['evaluated_at'] ?? 0 ) < self::WATCHDOG_INTERVAL ) {
			return;
		}

		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, MINUTE_IN_SECONDS );

		try {
			Heartbeat::ensure_scheduled();

			if ( $this->needs_loopback_test( $now ) ) {
				$this->test_loopback( self::WATCHDOG_LOOPBACK_TIMEOUT );
			}

			$this->evaluate( $now );
		} catch ( \Throwable $e ) {
			Debug::log( 'Streamery Forms: system status watchdog failed: ' . $e->getMessage() );
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Whether the safe mode decision depends on a loopback result that is
	 * missing or old: heartbeat stopped and no early response.
	 *
	 * @param int $now Unix time.
	 * @return bool
	 */
	private function needs_loopback_test( int $now ): bool {
		$beat = Heartbeat::data();

		if ( ! FallbackRule::is_queue_unproven( $beat['last_run'], $beat['since'], $now ) ) {
			return false;
		}

		if ( false !== self::inline_available() ) {
			return false;
		}

		$test = self::loopback_result();

		return null === $test || $now - (int) $test['at'] >= self::LOOPBACK_TTL;
	}

	/**
	 * Runs every check, including a fresh loopback test, and caches the report.
	 *
	 * @return array{checked_at: int, results: array<int, array>}
	 */
	public function run_checks(): array {
		// The lock also covers the loopback test's own request.
		set_transient( self::LOCK, 1, MINUTE_IN_SECONDS );

		try {
			Heartbeat::ensure_scheduled();
			$this->test_loopback();
			$this->evaluate();

			$report = array(
				'checked_at' => time(),
				'results'    => CheckRunner::run(),
			);
		} finally {
			delete_transient( self::LOCK );
		}

		update_option( self::REPORT_OPTION, $report, false );

		return $report;
	}

	/**
	 * Cached report, without computing one.
	 *
	 * @return array|null
	 */
	public static function cached_report(): ?array {
		$report = get_option( self::REPORT_OPTION );

		return is_array( $report ) && isset( $report['results'] ) ? $report : null;
	}

	/**
	 * Cached report, computed again when missing or older than REPORT_TTL.
	 *
	 * @return array
	 */
	public function report(): array {
		$report = self::cached_report();

		if ( null !== $report && time() - (int) $report['checked_at'] < self::REPORT_TTL ) {
			return $report;
		}

		return $this->run_checks();
	}

	/**
	 * Keeps the report behind notices and the menu dot at most an hour old.
	 *
	 * @return void
	 */
	public function maybe_refresh_report(): void {
		if ( wp_doing_ajax() || wp_doing_cron() || ! current_user_can( 'manage_options' ) || get_transient( self::LOCK ) ) {
			return;
		}

		try {
			$this->report();
		} catch ( \Throwable $e ) {
			Debug::log( 'Streamery Forms: system status check failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Replaces the queue results of the cached report with current ones. Used
	 * by the heartbeat; cheap compared to a full run.
	 *
	 * @return void
	 */
	public function refresh_queue_results(): void {
		$report = self::cached_report();
		if ( null === $report ) {
			return;
		}

		$queue = CheckRunner::run( array( Checks\Queue::class ) );
		$fresh = array_column( $queue, null, 'id' );

		foreach ( $report['results'] as $i => $result ) {
			if ( isset( $fresh[ $result['id'] ] ) ) {
				$report['results'][ $i ] = $fresh[ $result['id'] ];
			}
		}

		update_option( self::REPORT_OPTION, $report, false );
	}
}
