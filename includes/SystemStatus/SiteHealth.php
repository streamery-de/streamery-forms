<?php

/**
 * Shows the system status checks under Tools → Site Health.
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus;

use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class SiteHealth
 */
final class SiteHealth {

	use Base;

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'site_status_tests', array( $this, 'register' ) );
	}

	/**
	 * Adds one direct test per result of the report.
	 *
	 * WordPress also applies this filter in its weekly background check, so
	 * only the cached report is used here.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public function register( $tests ) {
		$report = Monitor::cached_report();

		foreach ( null === $report ? array() : $report['results'] as $result ) {
			$tests['direct'][ 'streamery_forms_' . $result['id'] ] = array(
				'label' => 'Streamery Forms: ' . $result['label'],
				'test'  => static function () use ( $result ) {
					return self::format( $result );
				},
			);
		}

		return $tests;
	}

	/**
	 * Converts a result into the Site Health format.
	 *
	 * @param array $result Result of a check.
	 * @return array
	 */
	public static function format( array $result ): array {
		$status = array(
			Check::OK          => 'good',
			Check::RECOMMENDED => 'recommended',
			Check::CRITICAL    => 'critical',
		);

		$description = '<p>' . esc_html( $result['message'] ) . '</p>';
		if ( '' !== $result['fix'] ) {
			$description .= '<p>' . esc_html( $result['fix'] ) . '</p>';
		}

		return array(
			'label'       => 'Streamery Forms: ' . $result['label'],
			'status'      => $status[ $result['status'] ] ?? 'recommended',
			'badge'       => array(
				'label' => 'Streamery Forms',
				'color' => 'blue',
			),
			'description' => $description,
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( Notices::status_url() ),
				esc_html__( 'Open system status', 'streamery-forms' )
			),
			'test'        => 'streamery_forms_' . $result['id'],
		);
	}
}
