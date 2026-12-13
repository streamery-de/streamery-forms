<?php

/**
 * System status checks: e-mail
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Models\EmailLogs;
use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Mail
 */
final class Mail extends Check {

	/**
	 * The error rate is a problem from one failed e-mail in this many on.
	 */
	private const FAILURE_ONE_IN = 5;

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'E-mail', 'streamery-forms' );
	}

	/**
	 * SMTP setup and error rate of the last 24 hours.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$settings = get_option( 'streamery_forms_smtp_settings', array() );
		$sender   = self::detect_sender( $settings );

		$results = array(
			$this->result(
				'mail_transport',
				__( 'Mail transport', 'streamery-forms' ),
				'' !== $sender ? self::OK : self::RECOMMENDED,
				'' !== $sender
					? $sender
					: __( 'No SMTP plugin or mailbox detected. WordPress sends through the server, which often ends up as spam.', 'streamery-forms' ),
				__( 'Configure SMTP under Settings → SMTP or install an SMTP plugin.', 'streamery-forms' ),
				'test_mail'
			),
		);

		$label = __( 'E-mail errors (24 hours)', 'streamery-forms' );

		if ( empty( $settings['email_logging'] ) ) {
			$results[] = $this->result( 'mail_errors', $label, self::OK, __( 'E-mail logging is off, so there is no error rate.', 'streamery-forms' ) );
			return $results;
		}

		// The e-mail log stores local time.
		$since  = wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		$total  = (int) EmailLogs::where( 'date_created', '>=', $since )->count();
		$failed = (int) EmailLogs::where( 'date_created', '>=', $since )->where( 'status', 'failed' )->count();

		$results[] = $this->result(
			'mail_errors',
			$label,
			$failed > 0 && $failed * self::FAILURE_ONE_IN >= $total ? self::RECOMMENDED : self::OK,
			sprintf(
				/* translators: 1: failed e-mails, 2: all e-mails. */
				__( '%1$d of %2$d e-mails failed.', 'streamery-forms' ),
				$failed,
				$total
			),
			__( 'Check the e-mail log under Settings → SMTP.', 'streamery-forms' )
		);

		return $results;
	}

	/**
	 * Name of the detected SMTP setup.
	 *
	 * @param mixed $settings SMTP settings of the plugin.
	 * @return string Empty if none.
	 */
	private static function detect_sender( $settings ): string {
		if ( ! empty( $settings['enabled'] ) && ! empty( $settings['host'] ) ) {
			return __( 'SMTP of Streamery Forms is active.', 'streamery-forms' );
		}

		$plugins = array(
			'WP Mail SMTP' => defined( 'WPMS_PLUGIN_VER' ),
			'FluentSMTP'   => defined( 'FLUENTMAIL_PLUGIN_VERSION' ) || defined( 'FLUENTMAIL' ),
			'Post SMTP'    => defined( 'POST_SMTP_VER' ),
			'Easy WP SMTP' => defined( 'EasyWPSMTP_PLUGIN_VERSION' ) || class_exists( '\EasyWPSMTP' ),
			'SureMail'     => defined( 'SUREMAILS_VERSION' ),
		);

		$found = array_keys( array_filter( $plugins ) );

		/**
		 * Filters the detected mail transport; lets hosts with their own
		 * delivery service report it.
		 *
		 * @param string $sender Description; empty = none detected.
		 */
		return (string) apply_filters( 'streamery-forms/system_status/mail_transport', implode( ', ', $found ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.
	}
}
