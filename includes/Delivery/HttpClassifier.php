<?php

/**
 * HTTP Classifier
 *
 * Turns a wp_remote_request() result into a DeliveryResult.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

defined( 'ABSPATH' ) || exit;

/**
 * Class HttpClassifier
 *
 * Retryable: network errors, timeouts, 5xx, 408 and 429 (Retry-After is
 * passed on). Final: every other non-2xx status. Final errors that happen
 * before a request is made (invalid or private URL, missing recipient) are
 * the provider's business and returned with DeliveryResult::fail().
 */
final class HttpClassifier {

	/**
	 * Maximum response body stored with an attempt.
	 */
	public const MAX_BODY_BYTES = 65536;

	/**
	 * Response headers worth keeping with an attempt.
	 */
	private const KEPT_HEADERS = array( 'content-type', 'retry-after', 'location', 'x-request-id' );

	/**
	 * @param array|\WP_Error   $response Result of wp_remote_request().
	 * @param array             $request  Request data to store with the attempt.
	 * @param array<int,string> $secrets  Secret values to mask in the stored
	 *                                    response (before it is cut, so a
	 *                                    secret at the cut is not left half).
	 * @return DeliveryResult
	 */
	public static function classify( $response, array $request = array(), array $secrets = array() ): DeliveryResult {
		if ( is_wp_error( $response ) ) {
			$message = Redactor::text( $response->get_error_message(), $secrets );
			$code    = self::is_timeout_message( $message ) ? 'timeout' : 'network_error';

			return DeliveryResult::retry( $code, $message, $request, array( 'error' => $message ) );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = self::response_data( $response, $status, $secrets );

		if ( $status <= 0 ) {
			return DeliveryResult::retry( 'network_error', __( 'No HTTP status received.', 'streamery-forms' ), $request, $data );
		}

		if ( $status >= 200 && $status < 300 ) {
			return DeliveryResult::ok( (string) $status, '', $request, $data );
		}

		$code    = 'http_' . $status;
		$message = sprintf(
			/* translators: %d: HTTP status code returned by the receiving endpoint. */
			__( 'Endpoint returned HTTP %d.', 'streamery-forms' ),
			$status
		);

		if ( self::is_retryable_status( $status ) ) {
			$retry_after = RetryPolicy::parse_retry_after( wp_remote_retrieve_header( $response, 'retry-after' ) );

			return DeliveryResult::retry( $code, $message, $request, $data, $retry_after );
		}

		return DeliveryResult::fail( $code, $message, $request, $data );
	}

	/**
	 * Whether a non-2xx status is worth another attempt.
	 *
	 * @param int $status HTTP status.
	 * @return bool
	 */
	public static function is_retryable_status( int $status ): bool {
		return 408 === $status || 429 === $status || $status >= 500;
	}

	/**
	 * @param string $message WP_Error message.
	 * @return bool
	 */
	private static function is_timeout_message( string $message ): bool {
		return (bool) preg_match( '/cURL error 28|timed out|timeout/i', $message );
	}

	/**
	 * Builds the JSON-serializable response data stored with the attempt.
	 *
	 * @param array             $response wp_remote_request() result.
	 * @param int               $status   HTTP status.
	 * @param array<int,string> $secrets  Secret values to mask.
	 * @return array
	 */
	private static function response_data( $response, int $status, array $secrets = array() ): array {
		$headers = array();
		foreach ( self::KEPT_HEADERS as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( is_array( $value ) ) {
				$value = implode( ', ', $value );
			}
			if ( '' !== (string) $value ) {
				$headers[ $name ] = (string) $value;
			}
		}

		$headers   = Redactor::headers( $headers, $secrets );
		$body      = Redactor::text( (string) wp_remote_retrieve_body( $response ), $secrets );
		$truncated = strlen( $body ) > self::MAX_BODY_BYTES;

		return array(
			'status'         => $status,
			'headers'        => $headers,
			'body'           => $truncated ? self::cut( $body, self::MAX_BODY_BYTES ) : $body,
			'body_truncated' => $truncated,
		);
	}

	/**
	 * Cuts a string to a byte length without splitting a UTF-8 character.
	 *
	 * @param string $value String.
	 * @param int    $bytes Maximum length in bytes.
	 * @return string
	 */
	private static function cut( string $value, int $bytes ): string {
		return function_exists( 'mb_strcut' ) ? mb_strcut( $value, 0, $bytes, 'UTF-8' ) : substr( $value, 0, $bytes );
	}
}
