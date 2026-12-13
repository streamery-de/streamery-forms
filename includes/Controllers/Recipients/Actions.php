<?php

/**
 * Recipients Actions Controller
 *
 * REST API for the recipient list (see Core\Recipients) and the global
 * retention period of entries (see Core\Retention).
 *
 * @package StreameryForms\Controllers\Recipients
 * @since 1.2.0
 */

namespace StreameryForms\Controllers\Recipients;

use StreameryForms\Core\Capabilities;
use StreameryForms\Core\Recipients;
use StreameryForms\Core\Retention;

defined( 'ABSPATH' ) || exit;

/**
 * Class Actions
 */
class Actions {

	/**
	 * The recipient list of the admin, plus the entries themes add.
	 *
	 * @return array
	 */
	public function get_list() {
		$from_filter = array();
		foreach ( Recipients::choices() as $choice ) {
			if ( 'settings' !== $choice['source'] ) {
				$from_filter[] = $choice;
			}
		}

		return array(
			'success'     => true,
			'recipients'  => Recipients::get_list(),
			'from_filter' => $from_filter,
		);
	}

	/**
	 * Saves the recipient list.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function save_list( \WP_REST_Request $request ) {
		$nonce_error = $this->check_nonce( $request );
		if ( null !== $nonce_error ) {
			return $nonce_error;
		}

		$params = $request->get_json_params();
		$rows   = isset( $params['recipients'] ) && is_array( $params['recipients'] ) ? $params['recipients'] : array();
		$saved  = Recipients::save_list( $rows );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return array(
			'success'    => true,
			'message'    => __( 'Recipient list saved.', 'streamery-forms' ),
			'recipients' => $saved,
		);
	}

	/**
	 * Recipients a form block may pick (for the block editor).
	 *
	 * @param \WP_REST_Request $request Request (optional form_identifier).
	 * @return array
	 */
	public function get_choices( \WP_REST_Request $request ) {
		$form_identifier = sanitize_text_field( (string) ( $request->get_param( 'form_identifier' ) ?? '' ) );

		// Authors may pick a recipient, but only admins see the addresses.
		$show_email = Capabilities::can_manage_settings();

		$choices = array();
		foreach ( Recipients::choices( $form_identifier ) as $choice ) {
			$item = array(
				'ref'   => $choice['ref'],
				'label' => $choice['label'],
			);
			if ( $show_email ) {
				$item['email'] = $choice['email'];
			}
			$choices[] = $item;
		}

		return array(
			'success' => true,
			'choices' => $choices,
		);
	}

	/**
	 * Global retention period of entries.
	 *
	 * @return array
	 */
	public function get_retention() {
		return array(
			'success'   => true,
			'days'      => Retention::default_days(),
			'suggested' => Retention::SUGGESTED_DAYS,
			'max'       => Retention::MAX_DAYS,
		);
	}

	/**
	 * Saves the global retention period of entries.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array|\WP_Error
	 */
	public function save_retention( \WP_REST_Request $request ) {
		$nonce_error = $this->check_nonce( $request );
		if ( null !== $nonce_error ) {
			return $nonce_error;
		}

		$params = $request->get_json_params();
		$days   = isset( $params['days'] ) && is_numeric( $params['days'] ) ? (int) $params['days'] : -1;

		if ( ! Retention::set_default_days( $days ) ) {
			return new \WP_Error(
				'invalid_retention',
				sprintf(
					/* translators: %d: largest number of days. */
					__( 'Enter a number of days between 0 and %d.', 'streamery-forms' ),
					Retention::MAX_DAYS
				),
				array( 'status' => 400 )
			);
		}

		return array(
			'success' => true,
			'message' => __( 'Retention period saved.', 'streamery-forms' ),
			'days'    => Retention::default_days(),
		);
	}

	/**
	 * Same nonce check as the other settings routes.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Error|null
	 */
	private function check_nonce( \WP_REST_Request $request ): ?\WP_Error {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! $nonce || ! wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Security check failed.', 'streamery-forms' ),
				array( 'status' => 403 )
			);
		}

		return null;
	}
}
