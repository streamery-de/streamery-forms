<?php

/**
 * Delivery Context
 *
 * Everything a provider needs to deliver one entry to one feed, without
 * access to the original request.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

defined( 'ABSPATH' ) || exit;

/**
 * Class DeliveryContext
 *
 * Built by the worker for every attempt. The feed settings are read at the
 * time of the attempt (so a corrected URL is used on "retry"), while the
 * request-bound data (submitted_at, ip, user_id, locale, page_url, ...) comes
 * from the context captured when the form was submitted.
 */
final class DeliveryContext {

	/**
	 * @var int
	 */
	private $delivery_id;

	/**
	 * 1-based number of the current attempt.
	 *
	 * @var int
	 */
	private $attempt;

	/**
	 * @var int
	 */
	private $entry_id;

	/**
	 * @var int
	 */
	private $feed_id;

	/**
	 * @var string
	 */
	private $provider_type;

	/**
	 * @var string|null
	 */
	private $action_type;

	/**
	 * @var string
	 */
	private $form_identifier;

	/**
	 * @var array
	 */
	private $submission_data;

	/**
	 * Provider settings as passed to process_submission().
	 *
	 * @var array
	 */
	private $settings;

	/**
	 * Data captured at submit time (submitted_at, ip, user_id, locale, ...).
	 *
	 * @var array
	 */
	private $meta;

	/**
	 * Path of this attempt: inline, loopback, queue, sync, manual.
	 *
	 * @var string
	 */
	private $dispatch;

	/**
	 * @param array $args {
	 *     @type int         $delivery_id
	 *     @type int         $attempt
	 *     @type int         $entry_id
	 *     @type int         $feed_id
	 *     @type string      $provider_type
	 *     @type string|null $action_type
	 *     @type string      $form_identifier
	 *     @type array       $submission_data
	 *     @type array       $settings
	 *     @type array       $meta
	 *     @type string      $dispatch
	 * }
	 */
	public function __construct( array $args ) {
		$this->delivery_id     = (int) ( $args['delivery_id'] ?? 0 );
		$this->attempt         = max( 1, (int) ( $args['attempt'] ?? 1 ) );
		$this->entry_id        = (int) ( $args['entry_id'] ?? 0 );
		$this->feed_id         = (int) ( $args['feed_id'] ?? 0 );
		$this->provider_type   = (string) ( $args['provider_type'] ?? '' );
		$this->action_type     = isset( $args['action_type'] ) && '' !== $args['action_type'] ? (string) $args['action_type'] : null;
		$this->form_identifier = (string) ( $args['form_identifier'] ?? '' );
		$this->submission_data = is_array( $args['submission_data'] ?? null ) ? $args['submission_data'] : array();
		$this->settings        = is_array( $args['settings'] ?? null ) ? $args['settings'] : array();
		$this->meta            = is_array( $args['meta'] ?? null ) ? $args['meta'] : array();
		$this->dispatch        = (string) ( $args['dispatch'] ?? 'queue' );
	}

	/**
	 * @return int
	 */
	public function get_delivery_id(): int {
		return $this->delivery_id;
	}

	/**
	 * @return int
	 */
	public function get_attempt(): int {
		return $this->attempt;
	}

	/**
	 * @return int
	 */
	public function get_entry_id(): int {
		return $this->entry_id;
	}

	/**
	 * @return int
	 */
	public function get_feed_id(): int {
		return $this->feed_id;
	}

	/**
	 * @return string
	 */
	public function get_provider_type(): string {
		return $this->provider_type;
	}

	/**
	 * @return string|null
	 */
	public function get_action_type(): ?string {
		return $this->action_type;
	}

	/**
	 * @return string
	 */
	public function get_form_identifier(): string {
		return $this->form_identifier;
	}

	/**
	 * @return array
	 */
	public function get_submission_data(): array {
		return $this->submission_data;
	}

	/**
	 * @return array
	 */
	public function get_settings(): array {
		return $this->settings;
	}

	/**
	 * All captured submit-time data, or a single key of it.
	 *
	 * @param string|null $key      Key, e.g. "submitted_at", "ip", "locale".
	 * @param mixed       $fallback Returned for a missing key.
	 * @return mixed
	 */
	public function get_meta( ?string $key = null, $fallback = null ) {
		if ( null === $key ) {
			return $this->meta;
		}

		return array_key_exists( $key, $this->meta ) ? $this->meta[ $key ] : $fallback;
	}

	/**
	 * @return string
	 */
	public function get_dispatch(): string {
		return $this->dispatch;
	}
}
