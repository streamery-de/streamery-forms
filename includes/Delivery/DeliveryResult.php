<?php

/**
 * Delivery Result
 *
 * Outcome of one delivery attempt, returned by AbstractProvider::deliver().
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

defined( 'ABSPATH' ) || exit;

/**
 * Class DeliveryResult
 *
 * Immutable value object. Use the factories:
 *
 * - ok()    the provider delivered the submission.
 * - fail()  final error, retrying cannot help (4xx, invalid URL, no recipient).
 * - retry() temporary error, the worker schedules another attempt with backoff
 *           (network error, timeout, 5xx, 408, 429, wp_mail() returning false).
 */
final class DeliveryResult {

	/**
	 * @var bool
	 */
	private $success;

	/**
	 * @var bool
	 */
	private $retryable;

	/**
	 * Short machine-readable code, e.g. "200", "http_500", "wp_mail_failed".
	 *
	 * @var string
	 */
	private $code;

	/**
	 * Human-readable message.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * What was sent (JSON-serializable).
	 *
	 * @var array
	 */
	private $request;

	/**
	 * What came back (JSON-serializable).
	 *
	 * @var array
	 */
	private $response;

	/**
	 * Seconds the receiver asked us to wait (Retry-After), if any.
	 *
	 * @var int|null
	 */
	private $retry_after;

	/**
	 * @param bool     $success     Success.
	 * @param bool     $retryable   Whether another attempt may succeed.
	 * @param string   $code        Short code.
	 * @param string   $message     Message.
	 * @param array    $request     Request data.
	 * @param array    $response    Response data.
	 * @param int|null $retry_after Retry-After in seconds.
	 */
	private function __construct( bool $success, bool $retryable, string $code, string $message, array $request, array $response, ?int $retry_after ) {
		$this->success     = $success;
		$this->retryable   = $success ? false : $retryable;
		$this->code        = $code;
		$this->message     = $message;
		$this->request     = $request;
		$this->response    = $response;
		$this->retry_after = ( null !== $retry_after && $retry_after > 0 ) ? $retry_after : null;
	}

	/**
	 * Delivered successfully.
	 *
	 * @param string $code     Short code (e.g. the HTTP status).
	 * @param string $message  Message.
	 * @param array  $request  Request data.
	 * @param array  $response Response data.
	 * @return self
	 */
	public static function ok( string $code = 'ok', string $message = '', array $request = array(), array $response = array() ): self {
		return new self( true, false, $code, $message, $request, $response, null );
	}

	/**
	 * Final error: no further attempts.
	 *
	 * @param string $code     Short code.
	 * @param string $message  Message.
	 * @param array  $request  Request data.
	 * @param array  $response Response data.
	 * @return self
	 */
	public static function fail( string $code, string $message = '', array $request = array(), array $response = array() ): self {
		return new self( false, false, $code, $message, $request, $response, null );
	}

	/**
	 * Temporary error: try again later.
	 *
	 * @param string   $code        Short code.
	 * @param string   $message     Message.
	 * @param array    $request     Request data.
	 * @param array    $response    Response data.
	 * @param int|null $retry_after Seconds the receiver asked to wait (Retry-After).
	 * @return self
	 */
	public static function retry( string $code, string $message = '', array $request = array(), array $response = array(), ?int $retry_after = null ): self {
		return new self( false, true, $code, $message, $request, $response, $retry_after );
	}

	/**
	 * Copy with different response data, e.g. after masking secrets an
	 * endpoint echoed back.
	 *
	 * @param array $response Response data.
	 * @return self
	 */
	public function with_response( array $response ): self {
		return new self( $this->success, $this->retryable, $this->code, $this->message, $this->request, $response, $this->retry_after );
	}

	/**
	 * @return bool
	 */
	public function is_success(): bool {
		return $this->success;
	}

	/**
	 * @return bool
	 */
	public function is_retryable(): bool {
		return $this->retryable;
	}

	/**
	 * @return string
	 */
	public function get_code(): string {
		return $this->code;
	}

	/**
	 * @return string
	 */
	public function get_message(): string {
		return $this->message;
	}

	/**
	 * @return array
	 */
	public function get_request(): array {
		return $this->request;
	}

	/**
	 * @return array
	 */
	public function get_response(): array {
		return $this->response;
	}

	/**
	 * @return int|null
	 */
	public function get_retry_after(): ?int {
		return $this->retry_after;
	}

	/**
	 * @return array
	 */
	public function to_array(): array {
		return array(
			'success'     => $this->success,
			'retryable'   => $this->retryable,
			'code'        => $this->code,
			'message'     => $this->message,
			'request'     => $this->request,
			'response'    => $this->response,
			'retry_after' => $this->retry_after,
		);
	}
}
