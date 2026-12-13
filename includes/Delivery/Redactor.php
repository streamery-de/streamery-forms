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
 * - the userinfo of a URL (the password in https://user:pass@host, the
 *   token in https://token@host).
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
	 * Query parameter names whose values carry credentials.
	 */
	private const SENSITIVE_QUERY_PATTERN = '/(token|secret|signature|passw|auth|api[-_]?key|access[-_]?key|session|^key$|^sig$|^pwd$)/i';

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

			// With and without \uXXXX and \/ escaping: wp_json_encode() and many
			// receivers escape, others do not.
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
	 * Masks the password of a URL's userinfo (or the whole userinfo if it has
	 * none: then it is usually a token) and known secrets in it.
	 *
	 * @param string             $url     URL.
	 * @param array<int, string> $secrets Known secret values.
	 * @return string
	 */
	public static function url( string $url, array $secrets = array() ): string {
		// scheme://user:password@host -> scheme://user:********@host
		// scheme://token@host         -> scheme://********@host
		// The userinfo reaches to the last "@" of the authority, so an
		// unencoded "@" in a password is masked too.
		$url = (string) preg_replace_callback(
			'#^([a-z][a-z0-9+.-]*://)([^/?\#\s]*)@#i',
			function ( $matches ) {
				$colon = strpos( $matches[2], ':' );
				$user  = false === $colon ? '' : substr( $matches[2], 0, $colon + 1 );

				return $matches[1] . $user . self::MASK . '@';
			},
			$url
		);

		return self::text( self::query_values( $url ), $secrets );
	}

	/**
	 * Masks the values of query parameters that look like credentials
	 * (?api_key=..., &token=...). Also works on URLs inside a longer text.
	 *
	 * @param string $text URL or text.
	 * @return string
	 */
	private static function query_values( string $text ): string {
		return (string) preg_replace_callback(
			'/([?&])([^=&#?\s"\']+)=([^&#\s"\'<>]+)/',
			function ( $matches ) {
				return 1 === preg_match( self::SENSITIVE_QUERY_PATTERN, rawurldecode( $matches[2] ) )
					? $matches[1] . $matches[2] . '=' . self::MASK
					: $matches[0];
			},
			$text
		);
	}

	/**
	 * Cuts a body to $limit bytes (default MAX_BODY_BYTES) without splitting
	 * a UTF-8 character.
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
