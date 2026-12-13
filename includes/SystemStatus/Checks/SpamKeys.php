<?php

/**
 * System status checks: spam protection
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Models\Forms;
use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class SpamKeys
 */
final class SpamKeys extends Check {

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Spam protection', 'streamery-forms' );
	}

	/**
	 * If a CAPTCHA is used, its keys are set.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$settings   = get_option( 'streamery_forms_captcha_settings', array() );
		$incomplete = array();
		$complete   = false;

		foreach ( array(
			'recaptcha'       => 'reCAPTCHA',
			'friendlycaptcha' => 'FriendlyCaptcha',
		) as $key => $name ) {
			if ( empty( $settings[ $key ]['enabled'] ) ) {
				continue;
			}
			if ( empty( $settings[ $key ]['site_key'] ) || empty( $settings[ $key ]['secret_key'] ) ) {
				$incomplete[] = $name;
			} else {
				$complete = true;
			}
		}

		$used = false;
		if ( ! $complete && ! $incomplete ) {
			foreach ( Forms::all() as $form ) {
				if ( ! empty( $form->config['has_captcha_block'] ) ) {
					$used = true;
					break;
				}
			}
		}

		if ( $incomplete ) {
			$message = sprintf(
				/* translators: %s: CAPTCHA service names. */
				__( 'Keys are missing for: %s', 'streamery-forms' ),
				implode( ', ', $incomplete )
			);
		} elseif ( $used ) {
			$message = __( 'A form has a CAPTCHA block, but no CAPTCHA service is set up.', 'streamery-forms' );
		} else {
			$message = $complete ? __( 'CAPTCHA keys are set.', 'streamery-forms' ) : __( 'No CAPTCHA in use.', 'streamery-forms' );
		}

		return array(
			$this->result(
				'captcha_keys',
				__( 'CAPTCHA keys', 'streamery-forms' ),
				$incomplete || $used ? self::CRITICAL : self::OK,
				$message,
				__( 'Enter site key and secret key under Settings → CAPTCHA.', 'streamery-forms' )
			),
		);
	}
}
