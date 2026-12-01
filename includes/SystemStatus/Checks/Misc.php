<?php

/**
 * System status checks: other settings
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Misc
 */
final class Misc extends Check {

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Other', 'streamery-forms' );
	}

	/**
	 * Time zone set.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$set = '' !== (string) get_option( 'timezone_string' ) || 0.0 !== (float) get_option( 'gmt_offset' );

		return array(
			$this->result(
				'timezone',
				__( 'Time zone', 'streamery-forms' ),
				$set ? self::OK : self::RECOMMENDED,
				wp_timezone_string(),
				__( 'Choose a city under Settings → General. It is used for timestamps and deletion periods.', 'streamery-forms' )
			),
		);
	}
}
