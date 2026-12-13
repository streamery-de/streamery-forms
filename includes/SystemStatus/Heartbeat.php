<?php

/**
 * Heartbeat
 *
 * A recurring Action Scheduler job that proves the queue runs. It also does
 * the periodic housekeeping of the deliveries.
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus;

use StreameryForms\Core\Debug;
use StreameryForms\Delivery\Sweeper;
use StreameryForms\Delivery\Worker;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class Heartbeat
 */
final class Heartbeat {

	use Base;

	public const HOOK = 'streamery_forms_heartbeat';

	public const INTERVAL = 300;

	/**
	 * Option: last_run (Unix time of the last run), since (first attempt to
	 * schedule the job).
	 */
	public const OPTION = 'streamery_forms_heartbeat';

	/**
	 * Queue runs started by someone using wp-admin. They prove nothing about
	 * what happens when nobody is there: the Action Scheduler starts its own
	 * async runner from admin requests only, so counting them would show a
	 * running queue exactly while somebody looks at the status page.
	 */
	private const ATTENDED = array( 'Async Request', 'Admin List Table' );

	/**
	 * Who started the action being executed, as the Action Scheduler reports it.
	 *
	 * @var string
	 */
	private $context = '';

	/**
	 * Registers the job.
	 *
	 * @return void
	 */
	public function init() {
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( 'action_scheduler_before_execute', array( $this, 'remember_context' ), 10, 2 );
		// After the queue has been processed (priority 10).
		add_action( 'action_scheduler_run_queue', array( $this, 'on_queue_run' ), 20 );
	}

	/**
	 * Stores the context of the action about to run.
	 *
	 * @param mixed $action_id Action ID.
	 * @param mixed $context   Context.
	 * @return void
	 */
	public function remember_context( $action_id, $context = '' ) {
		$this->context = (string) $context;
	}

	/**
	 * A queue run by WP-Cron counts, too. Without this, a busy administrator's
	 * async runner could keep taking the heartbeat job away from a working
	 * cron, which would then look stopped.
	 *
	 * @param mixed $context Who started the run.
	 * @return void
	 */
	public function on_queue_run( $context = 'WP Cron' ) {
		if ( 'WP Cron' === $context && time() - self::data()['last_run'] >= MINUTE_IN_SECONDS ) {
			self::record_run();

			// The way back should not wait for the next evaluation.
			if ( ! empty( Monitor::status()['safe_mode'] ) ) {
				Monitor::get_instance()->evaluate();
			}
		}
	}

	/**
	 * Stores that the queue ran just now.
	 *
	 * @return void
	 */
	private static function record_run(): void {
		$data             = self::data();
		$data['last_run'] = time();
		update_option( self::OPTION, $data, true );
	}

	/**
	 * Stored heartbeat data.
	 *
	 * @return array{last_run: int, since: int}
	 */
	public static function data(): array {
		$data = get_option( self::OPTION, array() );
		$data = is_array( $data ) ? $data : array();

		return array(
			'last_run' => (int) ( $data['last_run'] ?? 0 ),
			'since'    => (int) ( $data['since'] ?? 0 ),
		);
	}

	/**
	 * Schedules the recurring job if it is not there.
	 *
	 * "since" is stored even if scheduling fails: a queue that cannot take the
	 * job must count as stopped after 30 minutes, too.
	 *
	 * @return void
	 */
	public static function ensure_scheduled(): void {
		$data = self::data();
		if ( $data['since'] <= 0 ) {
			$data['since'] = time();
			update_option( self::OPTION, $data, true );
		}

		if ( ! Monitor::scheduler_available() || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		try {
			if ( ! as_has_scheduled_action( self::HOOK, array(), Worker::GROUP ) ) {
				as_schedule_recurring_action( time(), self::INTERVAL, self::HOOK, array(), Worker::GROUP, true );
			}
		} catch ( \Throwable $e ) {
			Debug::log( 'Streamery Forms: could not schedule the heartbeat: ' . $e->getMessage() );
		}
	}

	/**
	 * Removes the job (plugin deactivation).
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) && class_exists( '\ActionScheduler' ) && \ActionScheduler::is_initialized() ) {
			as_unschedule_all_actions( self::HOOK, array(), Worker::GROUP );
		}

		// A later reactivation gets a new 30 minute grace period.
		delete_option( self::OPTION );
	}

	/**
	 * The job: record an unattended run, leave safe mode if the queue is back, then
	 * catch up on deliveries.
	 *
	 * An exception in one step must not fail the action (the Action Scheduler
	 * stops repeating a job that keeps failing) nor skip the others.
	 *
	 * @return void
	 */
	public function run(): void {
		if ( ! in_array( $this->context, self::ATTENDED, true ) ) {
			self::record_run();
		}
		$this->context = '';

		$steps = array(
			'evaluate' => array( Monitor::get_instance(), 'evaluate' ),
			'sweep'    => array( Sweeper::get_instance(), 'sweep' ),
			'report'   => array( Monitor::get_instance(), 'refresh_queue_results' ),
		);

		foreach ( $steps as $name => $step ) {
			try {
				call_user_func( $step );
			} catch ( \Throwable $e ) {
				Debug::log( 'Streamery Forms: heartbeat step ' . $name . ' failed: ' . $e->getMessage() );
			}
		}
	}
}
