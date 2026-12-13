<?php

/**
 * Class Actions
 *
 * REST endpoints for the deliveries of an inbox entry.
 *
 * @package StreameryForms\Controllers\Deliveries
 * @since 1.1.0
 */

namespace StreameryForms\Controllers\Deliveries;

use StreameryForms\Core\Capabilities;
use StreameryForms\Delivery\ManualRetry;
use StreameryForms\Delivery\Overview;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\DeliveryAttempts;
use StreameryForms\Models\Entries;

defined( 'ABSPATH' ) || exit;

/**
 * Class Actions
 *
 * Request and response of an attempt can show how a feed is set up (webhook
 * URL, headers, recipients). Like the feed settings themselves they are only
 * returned to users who may manage the plugin settings; others get status,
 * code, error and timing. Secrets are already masked when an attempt is
 * stored (see Delivery\Redactor).
 *
 * @package StreameryForms\Controllers\Deliveries
 */
class Actions {

	/**
	 * Lists the deliveries of an entry with their attempts.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array|\WP_Error
	 */
	public function get_for_entry( \WP_REST_Request $request ) {
		$entry_id = absint( $request->get_param( 'id' ) );

		if ( ! Entries::find( $entry_id ) ) {
			return $this->not_found( __( 'Entry not found.', 'streamery-forms' ) );
		}

		return array(
			'success' => true,
			'data'    => $this->deliveries_of( $entry_id ),
		);
	}

	/**
	 * Sends one delivery again.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array|\WP_Error
	 */
	public function retry( \WP_REST_Request $request ) {
		$nonce_error = $this->check_nonce( $request );
		if ( $nonce_error ) {
			return $nonce_error;
		}

		$delivery = Deliveries::find( absint( $request->get_param( 'id' ) ) );
		if ( ! $delivery ) {
			return $this->not_found( __( 'Delivery not found.', 'streamery-forms' ) );
		}

		$outcome = ManualRetry::run( array( (int) $delivery->id ) );

		if ( 0 === $outcome['rearmed'] ) {
			return new \WP_Error(
				'delivery_not_retryable',
				__( 'This delivery cannot be sent again right now.', 'streamery-forms' ),
				array( 'status' => 409 )
			);
		}

		return array(
			'success' => true,
			'retried' => $outcome['rearmed'],
			'data'    => $this->deliveries_of( (int) $delivery->entry_id ),
		);
	}

	/**
	 * Sends all failed deliveries of an entry again.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array|\WP_Error
	 */
	public function retry_failed( \WP_REST_Request $request ) {
		$nonce_error = $this->check_nonce( $request );
		if ( $nonce_error ) {
			return $nonce_error;
		}

		$entry_id = absint( $request->get_param( 'id' ) );

		if ( ! Entries::find( $entry_id ) ) {
			return $this->not_found( __( 'Entry not found.', 'streamery-forms' ) );
		}

		$ids = Deliveries::where( 'entry_id', $entry_id )
			->where( 'status', Deliveries::STATUS_FAILED )
			->pluck( 'id' )
			->all();

		$outcome = ManualRetry::run( array_map( 'intval', $ids ) );

		return array(
			'success' => true,
			'retried' => $outcome['rearmed'],
			'data'    => $this->deliveries_of( $entry_id ),
		);
	}

	/**
	 * Deliveries of an entry as the inbox shows them.
	 *
	 * @param int $entry_id Entry ID.
	 * @return array<int, array>
	 */
	private function deliveries_of( int $entry_id ): array {
		$show_details = Capabilities::can_manage_settings();
		$can_retry    = Capabilities::can_manage_entries();

		$rows = Deliveries::where( 'entry_id', $entry_id )
			->with( 'attempts_log' )
			->orderBy( 'id', 'ASC' )
			->get();

		$deliveries = array();

		foreach ( $rows as $row ) {
			$deliveries[] = $this->format_delivery( $row, $show_details, $can_retry );
		}

		return $deliveries;
	}

	/**
	 * One delivery with its attempts.
	 *
	 * @param Deliveries $row          Delivery with attempts_log loaded.
	 * @param bool       $show_details Whether to include request and response of the attempts.
	 * @param bool       $can_retry    Whether the current user may send deliveries again.
	 * @return array
	 */
	private function format_delivery( Deliveries $row, bool $show_details, bool $can_retry ): array {
		$attempts = array();

		foreach ( $row->attempts_log as $attempt ) {
			$attempts[] = $this->format_attempt( $attempt, $show_details );
		}

		return array(
			'id'                 => (int) $row->id,
			'entry_id'           => $row->entry_id,
			'feed_id'            => $row->feed_id,
			'feed_name'          => $row->feed_name,
			'provider_type'      => $row->provider_type,
			'action_type'        => $row->action_type,
			'status'             => $row->status,
			'skip_reason'        => $row->skip_reason,
			'dispatch'           => $row->dispatch,
			'attempts'           => $row->attempts,
			'max_attempts'       => (int) $row->max_attempts,
			'next_attempt_at'    => Deliveries::STATUS_PENDING === $row->status ? Overview::iso( $row->next_attempt_at ) : null,
			'last_code'          => $row->last_code,
			'last_error'         => $row->last_error,
			'date_created'       => Overview::iso( $row->date_created ),
			'date_completed'     => Overview::iso( $row->date_completed ),
			'can_retry'          => $can_retry && in_array( $row->status, ManualRetry::RETRYABLE_STATUSES, true ),
			'attempts_log'       => $attempts,
			// The page sent a recipient token that was not valid (forged,
			// for another form, or no longer in the list).
			'recipient_rejected' => is_array( $row->context ) && ! empty( $row->context['recipient_rejected'] ),
		);
	}

	/**
	 * One attempt of a delivery.
	 *
	 * @param DeliveryAttempts $attempt      Attempt.
	 * @param bool             $show_details Whether to include request and response.
	 * @return array
	 */
	private function format_attempt( DeliveryAttempts $attempt, bool $show_details ): array {
		$item = array(
			'id'          => (int) $attempt->id,
			'attempt'     => $attempt->attempt,
			'dispatch'    => $attempt->dispatch,
			'started_at'  => Overview::iso( $attempt->started_at ),
			'duration_ms' => $attempt->duration_ms,
			'success'     => $attempt->success,
			'retryable'   => $attempt->retryable,
			'code'        => $attempt->code,
			'error'       => $attempt->error,
		);

		if ( $show_details ) {
			$item['request']  = $attempt->request;
			$item['response'] = $attempt->response;
		}

		return $item;
	}

	/**
	 * Sending again causes outgoing mail and requests, so it requires the
	 * REST nonce explicitly.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return \WP_Error|null
	 */
	private function check_nonce( \WP_REST_Request $request ): ?\WP_Error {
		$nonce = $request->get_header( 'X-WP-Nonce' );

		if ( $nonce && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return null;
		}

		return new \WP_Error(
			'rest_forbidden',
			__( 'Security check failed.', 'streamery-forms' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * 404 error.
	 *
	 * @param string $message Message.
	 * @return \WP_Error
	 */
	private function not_found( string $message ): \WP_Error {
		return new \WP_Error( 'not_found', $message, array( 'status' => 404 ) );
	}
}
