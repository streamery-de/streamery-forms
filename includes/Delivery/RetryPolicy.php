<?php

/**
 * Retry Policy
 *
 * Backoff schedule, jitter and Retry-After handling for delivery attempts.
 *
 * @package StreameryForms\Delivery
 * @since 1.1.0
 */

namespace StreameryForms\Delivery;

defined( 'ABSPATH' ) || exit;

/**
 * Class RetryPolicy
 *
 * Wait 1 min, 5 min, 30 min, 2 h, 12 h between attempts, each +/- 20 % so a
 * burst of failures does not come back all at the same second. Six attempts
 * by default -- the first one plus one retry per step, so the 12 h step is
 * actually reached (filter streamery-forms/delivery/max_attempts).
 */
final class RetryPolicy {

	/**
	 * Default maximum number of attempts per delivery: the first attempt plus
	 * one retry for each step of SCHEDULE.
	 */
	public const DEFAULT_MAX_ATTEMPTS = 6;

	/**
	 * Delay in seconds after the 1st, 2nd, ... failed attempt. The last value
	 * repeats if more attempts are allowed by filter.
	 */
	public const SCHEDULE = array( 60, 300, 1800, 7200, 43200 );

	/**
	 * Jitter as a fraction of the delay (0.2 = +/- 20 %).
	 */
	public const JITTER = 0.2;

	/**
	 * Upper bound for a receiver's Retry-After, so a bogus value cannot park a
	 * delivery for months.
	 */
	public const MAX_RETRY_AFTER = DAY_IN_SECONDS;

	/**
	 * Maximum number of attempts for a delivery.
	 *
	 * @param string $provider_type Provider slug (passed to the filter).
	 * @return int At least 1.
	 */
	public static function max_attempts( string $provider_type = '' ): int {
		/**
		 * Filters how many attempts a delivery gets before it fails for good.
		 *
		 * @param int    $max_attempts  Default 6.
		 * @param string $provider_type Provider slug.
		 */
		$max = (int) apply_filters( 'streamery-forms/delivery/max_attempts', self::DEFAULT_MAX_ATTEMPTS, $provider_type ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.

		return max( 1, $max );
	}

	/**
	 * Base delay (without jitter) after the given failed attempt.
	 *
	 * @param int $attempt 1-based number of the attempt that just failed.
	 * @return int Seconds.
	 */
	public static function base_delay( int $attempt ): int {
		$index = max( 0, min( $attempt - 1, count( self::SCHEDULE ) - 1 ) );

		return self::SCHEDULE[ $index ];
	}

	/**
	 * Delay before the next attempt.
	 *
	 * The receiver's Retry-After is honored as a lower bound: we never come
	 * back earlier than asked, but also never earlier than our own backoff.
	 *
	 * @param int           $attempt     1-based number of the attempt that just failed.
	 * @param int|null      $retry_after Seconds from a Retry-After header.
	 * @param callable|null $random      Returns a float in [0, 1]; for tests. Defaults to wp_rand().
	 * @return int Seconds, at least 1.
	 */
	public static function delay( int $attempt, ?int $retry_after = null, ?callable $random = null ): int {
		$base = self::base_delay( $attempt );

		$fraction = null !== $random ? (float) call_user_func( $random ) : wp_rand( 0, 1000000 ) / 1000000;
		$fraction = max( 0.0, min( 1.0, $fraction ) );

		// Map [0, 1] onto [-JITTER, +JITTER].
		$factor = 1 + ( ( ( $fraction * 2 ) - 1 ) * self::JITTER );
		$delay  = (int) round( $base * $factor );

		if ( null !== $retry_after && $retry_after > 0 ) {
			$delay = max( $delay, min( $retry_after, self::MAX_RETRY_AFTER ) );
		}

		return max( 1, $delay );
	}

	/**
	 * Parses a Retry-After header value (delta-seconds or an HTTP date).
	 *
	 * @param mixed    $value Header value.
	 * @param int|null $now   Current Unix time; for tests.
	 * @return int|null Seconds to wait, or null if absent or unparseable.
	 */
	public static function parse_retry_after( $value, ?int $now = null ): ?int {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}

		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}

		// Anything else must look like an HTTP date: IMF-fixdate / RFC 850
		// ("Wed, 21 Oct 2015 07:28:00 GMT", "Wednesday, 21-Oct-15 ...") or
		// asctime ("Wed Oct 21 07:28:00 2015"). strtotime() alone would also
		// accept e.g. "-5" as a timezone offset.
		if ( ! preg_match( '/^[A-Za-z]{3,9},? +\d/', $value ) && ! preg_match( '/^[A-Za-z]{3} [A-Za-z]{3} +\d/', $value ) ) {
			return null;
		}

		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return null;
		}

		$now = null !== $now ? $now : time();

		return max( 0, $timestamp - $now );
	}
}
