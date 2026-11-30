<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Delivery\Worker;

/**
 * Error texts are made safe for the database before they are written.
 */
class WorkerTextTest extends TestCase
{
	public function test_invalid_utf8_is_replaced(): void
	{
		$latin1 = "Empf\xE4nger unbekannt"; // ISO-8859-1 "ä"
		$clean  = Worker::clean_text($latin1, 100);

		$this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
		$this->assertStringStartsWith('Empf', $clean);
		$this->assertStringEndsWith('nger unbekannt', $clean);
	}

	public function test_control_characters_are_removed_but_line_breaks_kept(): void
	{
		$this->assertSame("a\nb\tc", Worker::clean_text("a\x00\nb\tc\x1B", 100));
	}

	public function test_length_is_limited_by_characters(): void
	{
		$clean = Worker::clean_text(str_repeat('ä', 50), 10);

		$this->assertSame(10, mb_strlen($clean));
		$this->assertTrue(mb_check_encoding($clean, 'UTF-8'));
	}

	public function test_valid_text_is_unchanged(): void
	{
		$this->assertSame('Endpoint returned HTTP 503 – später', Worker::clean_text('Endpoint returned HTTP 503 – später', 100));
	}
}
