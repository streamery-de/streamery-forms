<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Core\BlockScanner;

/**
 * Field schema of date/time blocks with a range.
 */
class BlockScannerDateRangeTest extends TestCase
{
	public function test_range_adds_an_end_field_with_the_same_rules()
	{
		$fields = BlockScanner::extract_field_schema(array(
			$this->block('date-time', array('name' => 'stay', 'range' => true, 'required' => true, 'conditionalShow' => array('logic' => 'and'))),
		));

		$this->assertSame(array('stay', 'stay_end'), array_keys($fields));
		$this->assertSame('stay_end', $fields['stay_end']['key']);
		$this->assertSame('stay_end', $fields['stay_end']['name']);
		$this->assertSame('date-time', $fields['stay_end']['type']);
		$this->assertTrue($fields['stay_end']['required']);
		$this->assertTrue($fields['stay_end']['conditional']);
	}

	public function test_end_field_inherits_the_condition_of_its_container()
	{
		$fields = BlockScanner::extract_field_schema(array(
			array(
				'blockName'   => 'streamery-forms/step',
				'attrs'       => array('conditionalShow' => array('logic' => 'and')),
				'innerBlocks' => array($this->block('date-time', array('name' => 'stay', 'range' => true))),
			),
		));

		$this->assertTrue($fields['stay_end']['conditional']);
		$this->assertFalse($fields['stay_end']['required']);
	}

	public function test_only_date_time_blocks_with_a_range_get_an_end_field()
	{
		$fields = BlockScanner::extract_field_schema(array(
			$this->block('date-time', array('name' => 'day')),
			$this->block('date-time', array('name' => 'off', 'range' => false)),
			$this->block('input', array('name' => 'text', 'range' => true)),
		));

		$this->assertSame(array('day', 'off', 'text'), array_keys($fields));
	}

	public function test_a_separate_field_with_the_end_name_keeps_its_entry()
	{
		$range = $this->block('date-time', array('name' => 'stay', 'range' => true));
		$input = $this->block('input', array('name' => 'stay_end', 'type' => 'email'));

		foreach (array(array($range, $input), array($input, $range)) as $blocks) {
			$this->assertSame('input', BlockScanner::extract_field_schema($blocks)['stay_end']['type']);
		}
	}

	/**
	 * @param string $type  Block name without namespace.
	 * @param array  $attrs Block attributes.
	 * @return array Parsed block.
	 */
	private function block(string $type, array $attrs): array
	{
		return array('blockName' => 'streamery-forms/' . $type, 'attrs' => $attrs, 'innerBlocks' => array());
	}
}
