<?php

/**
 * System status checks: queue, heartbeat and cron
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\SystemStatus\Check;
use StreameryForms\SystemStatus\FallbackRule;
use StreameryForms\SystemStatus\Heartbeat;
use StreameryForms\SystemStatus\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Class Queue
 */
final class Queue extends Check {

	/**
	 * A delivery is overdue when it has been due for this many seconds.
	 */
	public const OVERDUE_AFTER = 900;

	/**
	 * From this many overdue deliveries or failed jobs on, it is a problem.
	 */
	private const MANY_OVERDUE = 25;

	private const MANY_FAILED_JOBS = 10;

	/**
	 * Tables of the Action Scheduler, without prefix.
	 */
	private const SCHEDULER_TABLES = array( 'actionscheduler_actions', 'actionscheduler_claims', 'actionscheduler_groups', 'actionscheduler_logs' );

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Queue', 'streamery-forms' );
	}

	/**
	 * Action Scheduler, heartbeat, cron, overdue deliveries and failed jobs.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$instant = self::has_instant_path();
		$results = array( $this->scheduler(), $this->heartbeat( $instant ), $this->cron( $instant ), $this->overdue( $instant ) );

		$failed = $this->failed_jobs();
		if ( null !== $failed ) {
			$results[] = $failed;
		}

		return $results;
	}

	/**
	 * Whether deliveries can start right after a submission.
	 *
	 * @return bool
	 */
	private static function has_instant_path(): bool {
		$test = Monitor::loopback_result();

		return FallbackRule::has_instant_path( Monitor::inline_available(), null === $test ? null : (bool) $test['ok'] );
	}

	/**
	 * Action Scheduler loaded, and its tables.
	 *
	 * @return array
	 */
	private function scheduler(): array {
		global $wpdb;

		$label = __( 'Action Scheduler', 'streamery-forms' );
		$fix   = __( 'Reinstall Streamery Forms from an official release package. If the tables are missing, deactivate and activate the plugin.', 'streamery-forms' );

		if ( ! Monitor::scheduler_available() ) {
			return $this->result( 'action_scheduler', $label, self::CRITICAL, __( 'The Action Scheduler is not loaded.', 'streamery-forms' ), $fix );
		}

		foreach ( self::SCHEDULER_TABLES as $table ) {
			if ( ! Database::table_exists( $wpdb->prefix . $table ) ) {
				return $this->result(
					'action_scheduler',
					$label,
					self::CRITICAL,
					sprintf(
						/* translators: %s: list of table names. */
						__( 'Missing tables: %s', 'streamery-forms' ),
						$wpdb->prefix . $table
					),
					$fix
				);
			}
		}

		$version = class_exists( '\ActionScheduler_Versions' ) ? (string) \ActionScheduler_Versions::instance()->latest_version() : '?';
		$file    = (string) ( new \ReflectionClass( '\ActionScheduler' ) )->getFileName();

		return $this->result(
			'action_scheduler',
			$label,
			self::OK,
			sprintf(
				/* translators: 1: version number, 2: folder the code was loaded from. */
				__( 'Version %1$s, loaded from %2$s', 'streamery-forms' ),
				$version,
				str_replace( wp_normalize_path( WP_CONTENT_DIR ), 'wp-content', wp_normalize_path( dirname( $file, 3 ) ) )
			)
		);
	}

	/**
	 * Last successful run of the test job.
	 *
	 * @param bool $instant Whether deliveries can start without the queue.
	 * @return array
	 */
	private function heartbeat( bool $instant ): array {
		$beat  = Heartbeat::data();
		$label = __( 'Queue heartbeat', 'streamery-forms' );
		$stale = FallbackRule::is_heartbeat_stale( $beat['last_run'], $beat['since'], time() );

		$message = $beat['last_run'] > 0
			? sprintf(
				/* translators: %s: date and time. */
				__( 'Last successful run: %s', 'streamery-forms' ),
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $beat['last_run'] )
			)
			: __( 'No run yet.', 'streamery-forms' );

		if ( ! $stale ) {
			if ( $beat['last_run'] <= 0 ) {
				$message .= ' ' . __( 'The first run is expected within a few minutes.', 'streamery-forms' );
			}
			return $this->result( 'heartbeat', $label, self::OK, $message );
		}

		$message .= ' ' . ( $instant
			? __( 'Deliveries are still sent right after a submission, but failed ones are not retried automatically.', 'streamery-forms' )
			: __( 'The queue is not running and there is no other way to send in the background.', 'streamery-forms' ) );

		return $this->result( 'heartbeat', $label, $instant ? self::RECOMMENDED : self::CRITICAL, $message, self::cron_fix() );
	}

	/**
	 * DISABLE_WP_CRON without a real cron.
	 *
	 * @param bool $instant Whether deliveries can start without the queue.
	 * @return array
	 */
	private function cron( bool $instant ): array {
		$label    = __( 'WP-Cron', 'streamery-forms' );
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;

		if ( ! $disabled ) {
			return $this->result( 'cron', $label, self::OK, __( 'WP-Cron is enabled. It only runs when the site is visited.', 'streamery-forms' ) );
		}

		$beat = Heartbeat::data();

		if ( FallbackRule::is_heartbeat_stale( $beat['last_run'], $beat['since'], time() ) ) {
			return $this->result(
				'cron',
				$label,
				$instant ? self::RECOMMENDED : self::CRITICAL,
				__( 'DISABLE_WP_CRON is set, but no real cron job seems to run.', 'streamery-forms' ),
				self::cron_fix()
			);
		}

		return $this->result( 'cron', $label, self::OK, __( 'DISABLE_WP_CRON is set and the queue is running.', 'streamery-forms' ) );
	}

	/**
	 * Instructions for a real cron job.
	 *
	 * @return string
	 */
	private static function cron_fix(): string {
		return sprintf(
			/* translators: %s: example crontab line. */
			__( 'Set up a real cron job that calls WordPress every 5 minutes, for example: %s', 'streamery-forms' ),
			'*/5 * * * * curl -fsS "' . site_url( 'wp-cron.php?doing_wp_cron' ) . '" >/dev/null'
		);
	}

	/**
	 * Pending deliveries that have been due for a while.
	 *
	 * @param bool $instant Whether deliveries can start without the queue.
	 * @return array
	 */
	private function overdue( bool $instant ): array {
		$cutoff = Worker::format_time( time() - self::OVERDUE_AFTER );
		$count  = (int) Deliveries::where( 'status', Deliveries::STATUS_PENDING )
			->where(
				function ( $query ) use ( $cutoff ) {
					$query->where( 'next_attempt_at', '<', $cutoff )
						->orWhere(
							function ( $never_scheduled ) use ( $cutoff ) {
								$never_scheduled->whereNull( 'next_attempt_at' )->where( 'date_created', '<', $cutoff );
							}
						);
				}
			)
			->count();

		$status = self::OK;
		if ( $count > 0 ) {
			$status = ( $count >= self::MANY_OVERDUE && ! $instant ) ? self::CRITICAL : self::RECOMMENDED;
		}

		return $this->result(
			'overdue',
			__( 'Overdue deliveries', 'streamery-forms' ),
			$status,
			sprintf(
				/* translators: %d: number of deliveries. */
				__( 'Deliveries due for more than 15 minutes: %d', 'streamery-forms' ),
				$count
			),
			__( 'Check the queue heartbeat and the cron job above.', 'streamery-forms' )
		);
	}

	/**
	 * Failed Action Scheduler jobs of the plugin in the last 24 hours.
	 *
	 * @return array|null Null without an Action Scheduler.
	 */
	private function failed_jobs(): ?array {
		if ( ! Monitor::scheduler_available() ) {
			return null;
		}

		$ids = as_get_scheduled_actions(
			array(
				'group'        => Worker::GROUP,
				'status'       => 'failed',
				'date'         => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'date_compare' => '>=',
				'per_page'     => self::MANY_FAILED_JOBS,
			),
			'ids'
		);

		$count  = count( $ids );
		$status = self::OK;
		if ( $count > 0 ) {
			$status = $count >= self::MANY_FAILED_JOBS ? self::CRITICAL : self::RECOMMENDED;
		}

		return $this->result(
			'failed_jobs',
			__( 'Failed queue jobs (24 hours)', 'streamery-forms' ),
			$status,
			$count >= self::MANY_FAILED_JOBS ? $count . '+' : (string) $count,
			__( 'See Tools → Scheduled Actions, group "streamery-forms", for the error messages.', 'streamery-forms' )
		);
	}
}
