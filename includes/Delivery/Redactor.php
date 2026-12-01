<?php

/**
 * Redactor
 *
 * Makes request data safe to store with a delivery attempt: secrets are
 * masked, bodies are cut to 64 KB.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

defined( 'ABSPATH' ) || exit;

/**
 * Class Redactor
 *
 * Masks three kinds of secrets:
 * - headers whose name says they carry credentials (Authorization, tokens,
 *   signatures, API keys, cookies) and any header the caller names;
 * - every occurrence of a known secret value (the feed's is_secret settings,
 *   decrypted) in header values, URLs and bodies, wherever it ended up;
 * - the password part of a URL (https://user:pass@host).
 *
 * Pure PHP, no WordPress calls, so it can be unit-tested directly.
 */
final class Redactor {

	/**
	 * Replacement for masked values.
	 */
	public const MASK = '********';

	/**
	 * Maximum stored body length in bytes (concept section 8).
	 */
	public const MAX_BODY_BYTES = 65536;

	/**
	 * Secret values shorter than this are not searched for in free text:
	 * masking every "1" or "ab" in a body would destroy the record.
	 */
	private const MIN_SECRET_LENGTH = 4;

	/**
	 * Header names that carry credentials.
	 */
	private const SENSITIVE_HEADER_PATTERN = '/(authorization|auth|token|secret|signature|password|passwd|api[-_]?key|cookie|session)/i';

	/**
	 * Masks credential headers and known secret values in header values.
	 *
	 * @param array<string, mixed> $headers       Header name => value.
	 * @param array<int, string>   $secrets       Known secret values.
	 * @param array<int, string>   $extra_headers Additional header names to mask (case-insensitive).
	 * @return array<string, string>
	 */
	public static function headers( array $headers, array $secrets = array(), array $extra_headers = array() ): array {
		$extra  = array_map( 'strtolower', array_filter( array_map( 'strval', $extra_headers ) ) );
		$masked = array();

		foreach ( $headers as $name => $value ) {
			$name  = (string) $name;
			$value = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;

			if ( self::is_sensitive_header( $name ) || in_array( strtolower( $name ), $extra, true ) ) {
				$masked[ $name ] = self::MASK;
				continue;
			}

			$masked[ $name ] = self::text( $value, $secrets );
		}

		return $masked;
	}

	/**
	 * Whether a header name looks like it carries credentials.
	 *
	 * @param string $name Header name.
	 * @return bool
	 */
	public static function is_sensitive_header( string $name ): bool {
		return 1 === preg_match( self::SENSITIVE_HEADER_PATTERN, $name );
	}

	/**
	 * Replaces every occurrence of a known secret in a string, including its
	 * URL- and JSON-encoded forms (a token can end up in a query string or a
	 * JSON body).
	 *
	 * @param string             $value   Text.
	 * @param array<int, string> $secrets Known secret values.
	 * @return string
	 */
	public static function text( string $value, array $secrets ): string {
		if ( '' === $value ) {
			return $value;
		}

		$needles = array();
		foreach ( $secrets as $secret ) {
			$secret = (string) $secret;
			if ( strlen( $secret ) < self::MIN_SECRET_LENGTH ) {
				continue;
			}

			$needles[] = $secret;
			$needles[] = rawurlencode( $secret );
			$needles[] = urlencode( $secret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- form-encoded bodies (http_build_query) use this encoding.

			// JSON forms: wp_json_encode() escapes non-ASCII as \uXXXX and "/" as "\/" by default.
			foreach ( array( 0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) as $flags ) {
				$json = json_encode( $secret, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- pure class, no WordPress.
				if ( is_string( $json ) && strlen( $json ) > 2 ) {
					$needles[] = substr( $json, 1, -1 );
				}
			}
		}

		$needles = array_unique( $needles );

		// Longest first, so a secret that contains another one is masked whole.
		usort(
			$needles,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		return empty( $needles ) ? $value : str_replace( $needles, self::MASK, $value );
	}

	/**
	 * Masks the password of a URL's userinfo and known secrets in it.
	 *
	 * @param string             $url     URL.
	 * @param array<int, string> $secrets Known secret values.
	 * @return string
	 */
	public static function url( string $url, array $secrets = array() ): string {
		// The userinfo runs up to the last "@" before the path: a raw "@" in a
		// password must not leave a remainder. user:password keeps the user
		// name; a lone user name is often a token itself and is masked whole.
		if ( preg_match( '#^([a-z][a-z0-9+.-]*://)([^/?\#\s]*)@#i', $url, $match ) ) {
			$userinfo = $match[2];
			$colon    = strpos( $userinfo, ':' );
			$masked   = false === $colon ? self::MASK : substr( $userinfo, 0, $colon ) . ':' . self::MASK;
			$url      = $match[1] . $masked . '@' . substr( $url, strlen( $match[0] ) );
		}

		return self::text( $url, $secrets );
	}

	/**
	 * Cuts a body to MAX_BODY_BYTES without splitting a UTF-8 character.
	 *
	 * @param string $body  Body.
	 * @param int    $limit Maximum bytes.
	 * @return array{body: string, truncated: bool, bytes: int}
	 */
	public static function body( string $body, int $limit = self::MAX_BODY_BYTES ): array {
		$bytes = strlen( $body );

		if ( $bytes <= $limit ) {
			return array(
				'body'      => $body,
				'truncated' => false,
				'bytes'     => $bytes,
			);
		}

		$cut = function_exists( 'mb_strcut' ) ? mb_strcut( $body, 0, $limit, 'UTF-8' ) : substr( $body, 0, $limit );

		return array(
			'body'      => $cut,
			'truncated' => true,
			'bytes'     => $bytes,
		);
	}
}
