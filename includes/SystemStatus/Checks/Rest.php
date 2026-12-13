<?php

/**
 * System status checks: REST API
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Rest
 */
final class Rest extends Check {

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'REST API', 'streamery-forms' );
	}

	/**
	 * Submit route registered. Whether the server can reach the REST API is
	 * what the loopback check shows.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$routes     = rest_get_server()->get_routes();
		$registered = isset( $routes[ '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/submit' ] );

		return array(
			$this->result(
				'rest_submit',
				__( 'Submit route', 'streamery-forms' ),
				$registered ? self::OK : self::CRITICAL,
				$registered
					? __( 'The submit route is registered.', 'streamery-forms' )
					: __( 'The submit route is not registered. Forms cannot be sent.', 'streamery-forms' ),
				__( 'Check whether a plugin disables or restricts the REST API.', 'streamery-forms' )
			),
		);
	}
}
