<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Delivery\Loopback;

/**
 * Signature and shape checks of the loopback request (token store and the
 * REST handler are covered by the integration tests).
 */
class LoopbackTest extends TestCase
{
	private const KEY = 'test-key';

	private const NOW = 1764576000;

	/**
	 * @param array $ids Delivery IDs.
	 * @param int   $ts  Signing time.
	 * @return array
	 */
	private function payload(array $ids = array(3, 1, 2), int $ts = self::NOW): array
	{
		$token = str_repeat('a', 32);

		return array(
			'ids'   => $ids,
			'ts'    => $ts,
			'token' => $token,
			'sig'   => Loopback::sign($ids, $ts, $token, self::KEY),
		);
	}

	public function test_valid_request_passes(): void
	{
		$this->assertSame('', Loopback::verify($this->payload(), self::KEY, self::NOW + 10));
	}

	public function test_ids_are_signed_in_normalized_order(): void
	{
		$payload        = $this->payload(array(3, 1, 2));
		$payload['ids'] = array(1, 2, 3);

		$this->assertSame('', Loopback::verify($payload, self::KEY, self::NOW));
	}

	public function test_expired_request_is_refused(): void
	{
		$this->assertSame('expired', Loopback::verify($this->payload(), self::KEY, self::NOW + Loopback::TTL + 1));
	}

	public function test_request_from_the_future_is_refused(): void
	{
		$this->assertSame('expired', Loopback::verify($this->payload(array(1), self::NOW + 60), self::KEY, self::NOW));
	}

	public function test_changed_ids_break_the_signature(): void
	{
		$payload        = $this->payload(array(1, 2));
		$payload['ids'] = array(1, 2, 99);

		$this->assertSame('bad_signature', Loopback::verify($payload, self::KEY, self::NOW));
	}

	public function test_changed_token_breaks_the_signature(): void
	{
		$payload          = $this->payload();
		$payload['token'] = str_repeat('c', 32);

		$this->assertSame('bad_signature', Loopback::verify($payload, self::KEY, self::NOW));
	}

	public function test_changed_timestamp_breaks_the_signature(): void
	{
		$payload       = $this->payload();
		$payload['ts'] = self::NOW + 1;

		$this->assertSame('bad_signature', Loopback::verify($payload, self::KEY, self::NOW));
	}

	public function test_other_key_breaks_the_signature(): void
	{
		$this->assertSame('bad_signature', Loopback::verify($this->payload(), 'other-key', self::NOW));
	}

	/**
	 * @dataProvider malformed_provider
	 */
	public function test_malformed_requests_are_refused(array $change): void
	{
		$payload = array_merge($this->payload(), $change);

		$this->assertSame('malformed', Loopback::verify($payload, self::KEY, self::NOW));
	}

	public function malformed_provider(): array
	{
		return array(
			'ids missing'      => array(array('ids' => null)),
			'ids empty'        => array(array('ids' => array())),
			'id not numeric'   => array(array('ids' => array('1; DROP'))),
			'duplicate ids'    => array(array('ids' => array(1, 1))),
			'too many ids'     => array(array('ids' => range(1, Loopback::MAX_IDS + 1))),
			'token too short'  => array(array('token' => 'abc')),
			'sig not hex'      => array(array('sig' => str_repeat('z', 64))),
			'ts not a number'  => array(array('ts' => 'yesterday')),
		);
	}

	public function test_normalize_ids_keeps_positive_ints_sorted_and_unique(): void
	{
		$this->assertSame(array(1, 2, 7), Loopback::normalize_ids(array('7', 2, 2, 0, -3, 'x', 1)));
	}
}
