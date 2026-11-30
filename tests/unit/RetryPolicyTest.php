<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Delivery\RetryPolicy;

/**
 * Backoff schedule, jitter and Retry-After.
 */
class RetryPolicyTest extends TestCase
{
	protected function tearDown(): void
	{
		remove_all_filters('streamery-forms/delivery/max_attempts');
		parent::tearDown();
	}

	/**
	 * @return array<string, array{int, int}>
	 */
	public function schedule_provider(): array
	{
		return array(
			'after 1st attempt: 1 min'   => array(1, 60),
			'after 2nd attempt: 5 min'   => array(2, 300),
			'after 3rd attempt: 30 min'  => array(3, 1800),
			'after 4th attempt: 2 h'     => array(4, 7200),
			'after 5th attempt: 12 h'    => array(5, 43200),
			'beyond schedule: last step' => array(9, 43200),
			'nonsense attempt 0: first'  => array(0, 60),
		);
	}

	/**
	 * @dataProvider schedule_provider
	 */
	public function test_base_delay_follows_schedule(int $attempt, int $expected): void
	{
		$this->assertSame($expected, RetryPolicy::base_delay($attempt));
	}

	public function test_jitter_stays_within_twenty_percent(): void
	{
		$low  = function () {
			return 0.0;
		};
		$mid  = function () {
			return 0.5;
		};
		$high = function () {
			return 1.0;
		};

		$this->assertSame(240, RetryPolicy::delay(2, null, $low));
		$this->assertSame(300, RetryPolicy::delay(2, null, $mid));
		$this->assertSame(360, RetryPolicy::delay(2, null, $high));
	}

	public function test_random_jitter_is_bounded_and_varies(): void
	{
		$seen = array();
		for ($i = 0; $i < 200; $i++) {
			$delay = RetryPolicy::delay(3);
			$this->assertGreaterThanOrEqual(1440, $delay);
			$this->assertLessThanOrEqual(2160, $delay);
			$seen[$delay] = true;
		}

		$this->assertGreaterThan(1, count($seen), 'Jitter should spread retries.');
	}

	public function test_out_of_range_random_is_clamped(): void
	{
		$this->assertSame(72, RetryPolicy::delay(1, null, function () {
			return 7.0;
		}));
		$this->assertSame(48, RetryPolicy::delay(1, null, function () {
			return -3.0;
		}));
	}

	public function test_retry_after_is_a_lower_bound(): void
	{
		$mid = function () {
			return 0.5;
		};

		// Receiver asks for longer than our backoff: honor it.
		$this->assertSame(600, RetryPolicy::delay(1, 600, $mid));
		// Receiver asks for less: keep our own backoff.
		$this->assertSame(60, RetryPolicy::delay(1, 5, $mid));
	}

	public function test_retry_after_is_capped(): void
	{
		$mid = function () {
			return 0.5;
		};

		$this->assertSame(RetryPolicy::MAX_RETRY_AFTER, RetryPolicy::delay(1, 10 * DAY_IN_SECONDS, $mid));
	}

	public function test_parse_retry_after_seconds(): void
	{
		$this->assertSame(120, RetryPolicy::parse_retry_after('120'));
		$this->assertSame(0, RetryPolicy::parse_retry_after('0'));
		$this->assertSame(30, RetryPolicy::parse_retry_after(array('30', '60')));
	}

	public function test_parse_retry_after_http_date(): void
	{
		$now = gmmktime(12, 0, 0, 11, 30, 2026);

		$this->assertSame(90, RetryPolicy::parse_retry_after('Mon, 30 Nov 2026 12:01:30 GMT', $now));
		// A date in the past means "now".
		$this->assertSame(0, RetryPolicy::parse_retry_after('Mon, 30 Nov 2026 11:00:00 GMT', $now));
	}

	public function test_parse_retry_after_asctime_and_rfc850(): void
	{
		$now = gmmktime(12, 0, 0, 11, 30, 2026);

		$this->assertSame(60, RetryPolicy::parse_retry_after('Mon Nov 30 12:01:00 2026', $now));
		$this->assertSame(60, RetryPolicy::parse_retry_after('Monday, 30-Nov-26 12:01:00 GMT', $now));
	}

	public function test_default_schedule_reaches_every_step(): void
	{
		$mid    = function () {
			return 0.5;
		};
		$delays = array();

		// Every failed attempt except the last one schedules a retry.
		for ($attempt = 1; $attempt < RetryPolicy::DEFAULT_MAX_ATTEMPTS; $attempt++) {
			$delays[] = RetryPolicy::delay($attempt, null, $mid);
		}

		$this->assertSame(RetryPolicy::SCHEDULE, $delays);
	}

	public function test_parse_retry_after_rejects_garbage(): void
	{
		$this->assertNull(RetryPolicy::parse_retry_after(''));
		$this->assertNull(RetryPolicy::parse_retry_after(null));
		$this->assertNull(RetryPolicy::parse_retry_after('soon-ish'));
		$this->assertNull(RetryPolicy::parse_retry_after('-5'));
	}

	public function test_max_attempts_default_and_filter(): void
	{
		$this->assertSame(6, RetryPolicy::max_attempts('webhook'));

		add_filter('streamery-forms/delivery/max_attempts', function ($max, $type) {
			return 'webhook' === $type ? 8 : 0;
		}, 10, 2);

		$this->assertSame(8, RetryPolicy::max_attempts('webhook'));
		// Never less than one attempt.
		$this->assertSame(1, RetryPolicy::max_attempts('email'));
	}
}
