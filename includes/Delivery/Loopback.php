<?php

/**
 * Loopback
 *
 * Signed, non-blocking request to this site that runs deliveries right after
 * a submission when the response cannot be finished early (no
 * fastcgi_finish_request()/litespeed_finish_request()).
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

use StreameryForms\Core\Debug;

defined( 'ABSPATH' ) || exit;

/**
 * Class Loopback
 *
 * Modelled on spawn_cron(): the request carries
 * - ids:   the delivery IDs to run (nothing else, no personal data),
 * - ts:    the Unix time it was signed,
 * - token: a random one-time token, stored server-side until used,
 * - sig:   HMAC-SHA256 over version, ts, token and the sorted IDs, keyed
 *          from the site's auth salt.
 *
 * The endpoint accepts a request only if the signature matches, it is at
 * most TTL seconds old, and its token is still stored -- consuming the token
 * is what makes a captured request useless a second time. Even an accepted
 * request can only make the worker claim deliveries that are pending and
 * due, so it cannot send anything twice.
 */
final class Loopback {

	/**
	 * REST route below the plugin's namespace.
	 */
	public const ROUTE = '/deliveries/run';

	/**
	 * Seconds a signed request stays valid.
	 */
	public const TTL = 60;

	/**
	 * Maximum IDs per request.
	 */
	public const MAX_IDS = 50;

	/**
	 * Prefix of the transient that holds an unused token.
	 */
	private const TOKEN_PREFIX = 'streamery_forms_lb_';

	/**
	 * Signature version, part of the signed message.
	 */
	private const VERSION = 'v1';

	/**
	 * Length of the one-time token (letters and digits).
	 */
	private const TOKEN_LENGTH = 32;

	/**
	 * Format of a token, see TOKEN_LENGTH.
	 */
	private const TOKEN_PATTERN = '/^[A-Za-z0-9]{32}$/';

	/**
	 * Seconds a request may be dated in the future, for clock skew between
	 * web servers behind a balancer.
	 */
	private const CLOCK_SKEW = 5;

	/**
	 * Normalizes a list of delivery IDs: positive ints, unique, sorted.
	 *
	 * @param array $ids Raw IDs.
	 * @return array<int, int>
	 */
	public static function normalize_ids( array $ids ): array {
		$clean = array();
		foreach ( $ids as $id ) {
			if ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) {
				$id = (int) $id;
				if ( $id > 0 ) {
					$clean[ $id ] = $id;
				}
			}
		}

		ksort( $clean );

		return array_values( $clean );
	}

	/**
	 * Signs a request.
	 *
	 * @param array<int, int> $ids   Delivery IDs.
	 * @param int             $ts    Unix time.
	 * @param string          $token One-time token.
	 * @param string          $key   Signing key.
	 * @return string Hex HMAC.
	 */
	public static function sign( array $ids, int $ts, string $token, string $key ): string {
		$message = self::VERSION . '|' . $ts . '|' . $token . '|' . implode( ',', self::normalize_ids( $ids ) );

		return hash_hmac( 'sha256', $message, $key );
	}

	/**
	 * Checks shape, age and signature of a request. Does not touch the token
	 * store (see consume_token()).
	 *
	 * @param array  $payload Request body: ids, ts, token, sig.
	 * @param string $key     Signing key.
	 * @param int    $now     Current Unix time.
	 * @return string Empty string if valid, else an error code:
	 *                malformed, expired, bad_signature.
	 */
	public static function verify( array $payload, string $key, int $now ): string {
		$ids   = isset( $payload['ids'] ) && is_array( $payload['ids'] ) ? $payload['ids'] : null;
		$ts    = isset( $payload['ts'] ) && is_scalar( $payload['ts'] ) && ctype_digit( (string) $payload['ts'] ) ? (int) $payload['ts'] : null;
		$token = isset( $payload['token'] ) && is_string( $payload['token'] ) ? $payload['token'] : '';
		$sig   = isset( $payload['sig'] ) && is_string( $payload['sig'] ) ? $payload['sig'] : '';

		if ( null === $ids || null === $ts || ! preg_match( self::TOKEN_PATTERN, $token ) || ! preg_match( '/^[a-f0-9]{64}$/', $sig ) ) {
			return 'malformed';
		}

		$normalized = self::normalize_ids( $ids );
		if ( empty( $normalized ) || count( $normalized ) > self::MAX_IDS || count( $normalized ) !== count( $ids ) ) {
			return 'malformed';
		}

		// Signature before age: an attacker learns nothing about timing.
		if ( ! hash_equals( self::sign( $normalized, $ts, $token, $key ), $sig ) ) {
			return 'bad_signature';
		}

		if ( $ts > $now + self::CLOCK_SKEW || $now - $ts > self::TTL ) {
			return 'expired';
		}

		return '';
	}

	/**
	 * Signing key, derived from the auth salt so it differs per site and
	 * changes when the salts are rotated.
	 *
	 * @return string
	 */
	public static function key(): string {
		return hash_hmac( 'sha256', 'streamery-forms-loopback', wp_salt( 'auth' ) );
	}

	/**
	 * Builds a signed payload and stores its one-time token.
	 *
	 * @param array<int, int> $ids Delivery IDs.
	 * @param int|null        $now Unix time; for tests.
	 * @return array{ids: array<int, int>, ts: int, token: string, sig: string}
	 */
	public static function create_payload( array $ids, ?int $now = null ): array {
		$ids   = array_slice( self::normalize_ids( $ids ), 0, self::MAX_IDS );
		$ts    = null !== $now ? $now : time();
		$token = wp_generate_password( self::TOKEN_LENGTH, false, false );

		// Twice the TTL: the transient must outlive the signature, not the other way round.
		set_transient( self::TOKEN_PREFIX . $token, 1, 2 * self::TTL );

		return array(
			'ids'   => $ids,
			'ts'    => $ts,
			'token' => $token,
			'sig'   => self::sign( $ids, $ts, $token, self::key() ),
		);
	}

	/**
	 * Uses up a token. Of two concurrent requests with the same token only
	 * one gets true: delete_option()/wp_cache_delete() report whether they
	 * actually removed something.
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public static function consume_token( string $token ): bool {
		if ( ! preg_match( self::TOKEN_PATTERN, $token ) ) {
			return false;
		}

		if ( false === get_transient( self::TOKEN_PREFIX . $token ) ) {
			return false;
		}

		return (bool) delete_transient( self::TOKEN_PREFIX . $token );
	}

	/**
	 * Fires the non-blocking request.
	 *
	 * @param array<int, int> $ids Delivery IDs.
	 * @return bool Whether the request was sent (not whether it was accepted:
	 *              a non-blocking request gets no answer).
	 */
	public static function send( array $ids ): bool {
		$ids = self::normalize_ids( $ids );
		if ( empty( $ids ) ) {
			return false;
		}

		$sent = true;

		foreach ( array_chunk( $ids, self::MAX_IDS ) as $chunk ) {
			$payload = self::create_payload( $chunk );

			$response = wp_remote_post(
				self::url(),
				array(
					'blocking'  => false,
					'timeout'   => 0.01,
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core filter, as in spawn_cron().
					'headers'   => array( 'Content-Type' => 'application/json' ),
					'body'      => wp_json_encode( $payload ),
				)
			);

			if ( is_wp_error( $response ) ) {
				Debug::log( 'Streamery Forms Delivery: loopback request failed: ' . $response->get_error_message() );
				$sent = false;
			}
		}

		return $sent;
	}

	/**
	 * URL of the endpoint.
	 *
	 * @return string
	 */
	public static function url(): string {
		$prefix = defined( 'STREAMERY_FORMS_ROUTE_PREFIX' ) ? STREAMERY_FORMS_ROUTE_PREFIX : 'streamery-forms/v1';

		return rest_url( $prefix . self::ROUTE );
	}

	/**
	 * REST callback. Public route; everything is checked here.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle( \WP_REST_Request $request ) {
		$payload = $request->get_json_params();
		if ( ! is_array( $payload ) ) {
			$payload = $request->get_body_params();
		}
		$payload = is_array( $payload ) ? $payload : array();

		$error = self::verify( $payload, self::key(), time() );

		if ( '' === $error && ! self::consume_token( (string) $payload['token'] ) ) {
			$error = 'token_used';
		}

		if ( '' !== $error ) {
			// One code for every refusal: the reason goes to the debug log only.
			Debug::log( 'Streamery Forms Delivery: loopback request refused (' . $error . ').' );

			return new \WP_Error(
				'streamery_forms_loopback_refused',
				__( 'Request refused.', 'streamery-forms' ),
				array( 'status' => 403 )
			);
		}

		// The caller does not wait for an answer and closes the connection.
		ignore_user_abort( true );

		$processed = Dispatcher::get_instance()->run( self::normalize_ids( $payload['ids'] ), 'loopback' );

		return new \WP_REST_Response(
			array(
				'success'   => true,
				'processed' => $processed,
			),
			200
		);
	}
}
