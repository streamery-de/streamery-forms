<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\SystemStatus\FallbackRule;

/**
 * The decision for and against safe mode (concept section 7), without WordPress.
 */
class FallbackRuleTest extends TestCase
{
	private const NOW = 1000000;

	/**
	 * @return array<string, array{int, int, bool}>
	 */
	public function heartbeat_provider(): array
	{
		return array(
			'fresh'                           => array(self::NOW - 60, self::NOW - 90000, false),
			'exactly 30 minutes is not stale' => array(self::NOW - 1800, 0, false),
			'31 minutes is stale'             => array(self::NOW - 1801, 0, true),
			'never ran, just scheduled'       => array(0, self::NOW - 600, false),
			'never ran, scheduled 31 min ago' => array(0, self::NOW - 1801, true),
			'never scheduled'                 => array(0, 0, false),
			'the last run counts, not since'  => array(self::NOW - 100, self::NOW - 99999, false),
		);
	}

	/**
	 * @dataProvider heartbeat_provider
	 */
	public function test_heartbeat_age(int $last_run, int $since, bool $stale)
	{
		$this->assertSame($stale, FallbackRule::is_heartbeat_stale($last_run, $since, self::NOW));
	}

	public function test_queue_that_never_ran_is_unproven_without_grace_period()
	{
		$this->assertTrue(FallbackRule::is_queue_unproven(0, self::NOW - 60, self::NOW));
		$this->assertTrue(FallbackRule::is_queue_unproven(0, 0, self::NOW));
		$this->assertTrue(FallbackRule::is_queue_unproven(self::NOW - 1801, 0, self::NOW));
		$this->assertFalse(FallbackRule::is_queue_unproven(self::NOW - 60, 0, self::NOW));
	}

	/**
	 * @return array<string, array{bool, bool, ?bool, ?bool, string}>
	 */
	public function reason_provider(): array
	{
		$none = '';
		$path = FallbackRule::REASON_NO_PATH;

		return array(
			'healthy'                                   => array(true, false, true, true, $none),
			'no Action Scheduler'                       => array(false, false, true, true, FallbackRule::REASON_NO_SCHEDULER),
			'no Action Scheduler beats everything'      => array(false, true, true, true, FallbackRule::REASON_NO_SCHEDULER),
			'stale, inline works: stay in background'   => array(true, true, true, false, $none),
			'stale, loopback works: stay in background' => array(true, true, false, true, $none),
			'stale, both work'                          => array(true, true, true, true, $none),
			'stale, neither works: safe mode'           => array(true, true, false, false, $path),
			'not stale, neither works: still fine'      => array(true, false, false, false, $none),
			'stale, inline unknown, loopback fails'     => array(true, true, null, false, $none),
			'stale, inline fails, loopback not tested'  => array(true, true, false, null, $none),
			'stale, nothing known'                      => array(true, true, null, null, $none),
		);
	}

	/**
	 * @dataProvider reason_provider
	 */
	public function test_reason(bool $scheduler, bool $stale, ?bool $inline, ?bool $loopback, string $expected)
	{
		$this->assertSame($expected, FallbackRule::reason($scheduler, $stale, $inline, $loopback));
	}
}
