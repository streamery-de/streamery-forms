<?php

/**
 * System status checks: sending right after the response
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Delivery\Loopback;
use StreameryForms\SystemStatus\Check;
use StreameryForms\SystemStatus\Monitor;

defined( 'ABSPATH' ) || exit;

/**
 * Class InstantDelivery
 *
 * Reads the stored loopback result; Monitor::run_checks() tests it first.
 */
final class InstantDelivery extends Check {

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Instant sending', 'streamery-forms' );
	}

	/**
	 * Early response and loopback.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$inline = Monitor::inline_available();
		$test   = Monitor::loopback_result();

		$results = array(
			$this->result(
				'finish_request',
				__( 'Send after the response', 'streamery-forms' ),
				false === $inline ? self::RECOMMENDED : self::OK,
				false === $inline
					? __( 'fastcgi_finish_request() and litespeed_finish_request() are not available.', 'streamery-forms' )
					: __( 'The response can be finished before the deliveries are sent.', 'streamery-forms' ),
				__( 'PHP-FPM or LiteSpeed provide this. Without it, the loopback request is used instead.', 'streamery-forms' )
			),
		);

		$label = __( 'Loopback request', 'streamery-forms' );
		$fix   = sprintf(
			/* translators: %s: URL of the endpoint. */
			__( 'The server must be allowed to call itself at %s. Check firewall, password protection, security plugins and DNS.', 'streamery-forms' ),
			Loopback::url()
		);

		if ( null === $test ) {
			$results[] = $this->result( 'loopback', $label, self::OK, __( 'Not tested yet.', 'streamery-forms' ) );
		} elseif ( $test['ok'] ) {
			$results[] = $this->result(
				'loopback',
				$label,
				self::OK,
				sprintf(
					/* translators: 1: HTTP status code, 2: duration in milliseconds. */
					__( 'Status %1$d in %2$d ms', 'streamery-forms' ),
					$test['code'],
					$test['duration_ms']
				)
			);
		} else {
			$results[] = $this->result(
				'loopback',
				$label,
				false === $inline ? self::CRITICAL : self::RECOMMENDED,
				sprintf(
					/* translators: %s: error message. */
					__( 'The request failed: %s', 'streamery-forms' ),
					$test['error']
				),
				$fix
			);
		}

		return $results;
	}
}
