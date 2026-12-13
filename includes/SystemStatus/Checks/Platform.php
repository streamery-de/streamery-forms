<?php

/**
 * System status checks: platform
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Platform
 */
final class Platform extends Check {

	/**
	 * Below this PHP version the plugin does not run.
	 */
	private const PHP_MINIMUM = '7.4';

	/**
	 * Below this PHP version an update is recommended.
	 */
	private const PHP_RECOMMENDED = '8.1';

	/**
	 * Same minimum as the plugin header ("Requires at least"); "-alpha" lets
	 * pre-releases of that version pass.
	 */
	private const WP_MINIMUM = '6.9-alpha';

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Platform', 'streamery-forms' );
	}

	/**
	 * PHP and WordPress version.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		if ( version_compare( PHP_VERSION, self::PHP_MINIMUM, '<' ) ) {
			$php = self::CRITICAL;
		} else {
			$php = version_compare( PHP_VERSION, self::PHP_RECOMMENDED, '<' ) ? self::RECOMMENDED : self::OK;
		}

		$wp_version = get_bloginfo( 'version' );
		$wp         = version_compare( $wp_version, self::WP_MINIMUM, '<' ) ? self::CRITICAL : self::OK;

		return array(
			$this->result( 'php_version', __( 'PHP version', 'streamery-forms' ), $php, PHP_VERSION, __( 'Ask your host to switch to PHP 8.1 or newer.', 'streamery-forms' ) ),
			$this->result( 'wp_version', __( 'WordPress version', 'streamery-forms' ), $wp, $wp_version, __( 'Update WordPress to 6.9 or newer.', 'streamery-forms' ) ),
		);
	}
}
