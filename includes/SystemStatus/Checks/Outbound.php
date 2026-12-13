<?php

/**
 * System status checks: outgoing requests
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Models\Providers;
use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Outbound
 */
final class Outbound extends Check {

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Outgoing requests', 'streamery-forms' );
	}

	/**
	 * Blocked external requests and missing extensions; only a problem when
	 * webhook feeds are active.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$problems = array();

		if ( defined( 'WP_HTTP_BLOCK_EXTERNAL' ) && WP_HTTP_BLOCK_EXTERNAL ) {
			$problems[] = 'WP_HTTP_BLOCK_EXTERNAL';
		}
		if ( ! function_exists( 'curl_version' ) ) {
			$problems[] = 'cURL';
		}
		if ( ! extension_loaded( 'openssl' ) ) {
			$problems[] = 'OpenSSL';
		}

		$webhooks = $problems && Providers::where( 'provider_type', 'webhook' )->where( 'is_active', 1 )->count() > 0;
		$status   = self::OK;

		if ( $webhooks ) {
			// With an allow list, the webhook hosts may well be reachable.
			$status = array( 'WP_HTTP_BLOCK_EXTERNAL' ) === $problems && defined( 'WP_ACCESSIBLE_HOSTS' ) ? self::RECOMMENDED : self::CRITICAL;
		}

		return array(
			$this->result(
				'outbound',
				__( 'Webhook requirements', 'streamery-forms' ),
				$status,
				$problems
					? sprintf(
						/* translators: %s: list of blocking settings or missing extensions. */
						__( 'Blocked or missing: %s', 'streamery-forms' ),
						implode( ', ', $problems )
					)
					: __( 'Outgoing requests are possible.', 'streamery-forms' ),
				__( 'Add the webhook hosts to WP_ACCESSIBLE_HOSTS, or ask your host to enable cURL and OpenSSL.', 'streamery-forms' )
			),
		);
	}
}
