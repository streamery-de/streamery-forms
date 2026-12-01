<?php

/**
 * System Status Controller
 *
 * @package StreameryForms\Controllers\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\Controllers\SystemStatus;

use StreameryForms\Core\Install;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Delivery\FailureMailer;
use StreameryForms\Delivery\FeedHealth;
use StreameryForms\SystemStatus\Monitor;
use StreameryForms\SystemStatus\Notices;

defined( 'ABSPATH' ) || exit;

/**
 * Class Actions
 *
 * Every route requires the manage-settings capability (Routes\Api).
 */
class Actions {

	/**
	 * GET system-status: runs all checks, as opening the page should.
	 *
	 * @return array
	 */
	public function get() {
		return $this->response( Monitor::get_instance()->run_checks() );
	}

	/**
	 * POST system-status/refresh: "check again".
	 *
	 * @return array
	 */
	public function refresh() {
		return $this->get();
	}

	/**
	 * GET system-status/broken-feeds.
	 *
	 * @return array
	 */
	public function broken_feeds() {
		return array(
			'success'  => true,
			'feed_ids' => array_keys( FeedHealth::broken_feeds() ),
		);
	}

	/**
	 * POST system-status/migrate: runs the database migrations again.
	 *
	 * @return array
	 */
	public function migrate() {
		delete_option( 'streamery_forms_db_version' );
		Install::get_instance()->maybe_upgrade_database();

		return $this->get();
	}

	/**
	 * POST system-status/test-mail: sends a test mail to the current user.
	 *
	 * @return array|\WP_Error
	 */
	public function test_mail() {
		$user = wp_get_current_user();
		$to   = is_email( $user->user_email ) ? $user->user_email : get_option( 'admin_email' );

		$sent = wp_mail(
			$to,
			__( 'Streamery Forms: test e-mail', 'streamery-forms' ),
			__( 'This test e-mail shows that your site can send mail.', 'streamery-forms' )
		);

		if ( ! $sent ) {
			return new \WP_Error( 'test_mail_failed', __( 'The test e-mail could not be sent.', 'streamery-forms' ), array( 'status' => 502 ) );
		}

		return array(
			'success' => true,
			'message' => sprintf(
				/* translators: %s: e-mail address. */
				__( 'Test e-mail sent to %s.', 'streamery-forms' ),
				$to
			),
		);
	}

	/**
	 * POST system-status/notifications: switches the failure mail.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function update_notifications( \WP_REST_Request $request ) {
		$params = $request->get_json_params();

		if ( ! isset( $params['failure_emails'] ) || ! is_bool( $params['failure_emails'] ) ) {
			return new \WP_Error( 'invalid_value', __( 'Invalid value.', 'streamery-forms' ), array( 'status' => 400 ) );
		}

		FailureMailer::set_enabled( $params['failure_emails'] );

		return array(
			'success'        => true,
			'failure_emails' => FailureMailer::is_enabled(),
		);
	}

	/**
	 * Response of the status routes.
	 *
	 * @param array $report Report.
	 * @return array
	 */
	private function response( array $report ): array {
		return array(
			'success'        => true,
			'checked_at'     => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $report['checked_at'] ),
			'results'        => $report['results'],
			'safe_mode'      => Notices::safe_mode_text(),
			'mode'           => Dispatcher::get_mode(),
			'effective'      => Dispatcher::effective_mode(),
			'failure_emails' => FailureMailer::is_enabled(),
		);
	}
}
