<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Core\BlockScanner;

/**
 * Field blocks of add-ons in the field schema (filter streamery-forms/field_blocks).
 */
class FieldBlocksTest extends TestCase
{
	private const HOOK = 'streamery-forms/field_blocks';

	protected function tearDown(): void
	{
		remove_all_filters(self::HOOK);
		parent::tearDown();
	}

	public function test_without_a_filter_only_the_built_in_blocks_count()
	{
		$this->assertSame(BlockScanner::FIELD_BLOCKS, BlockScanner::field_blocks());
		$this->assertArrayNotHasKey('rating', BlockScanner::extract_field_schema($this->blocks()));
		$this->assertSame(1, BlockScanner::count_field_blocks($this->blocks()));
	}

	public function test_a_registered_block_is_part_of_the_schema()
	{
		add_filter(self::HOOK, function ($blocks) {
			$blocks['acme/rating'] = 'acme-rating';
			return $blocks;
		});

		$schema = BlockScanner::extract_field_schema($this->blocks());

		$this->assertSame(
			array(
				'key'         => 'rating',
				'name'        => 'rating',
				'type'        => 'acme-rating',
				'multi'       => false,
				'required'    => true,
				'conditional' => false,
			),
			$schema['rating'],
			'Nested in a group, with the attributes every field shares.'
		);
		$this->assertSame(2, BlockScanner::count_field_blocks($this->blocks()));
	}

	public function test_a_registered_block_can_be_conditional()
	{
		add_filter(self::HOOK, function ($blocks) {
			return $blocks + array('acme/rating' => 'acme-rating');
		});

		$blocks = $this->blocks();
		$blocks[1]['attrs']['conditionalShow'] = array('sourceFieldName' => 'email', 'operator' => 'isNotEmpty');

		$this->assertTrue(BlockScanner::extract_field_schema($blocks)['rating']['conditional']);
	}

	/**
	 * @dataProvider broken_filter_results
	 *
	 * @param mixed $result Filter result.
	 */
	public function test_built_in_blocks_survive_a_broken_filter($result)
	{
		add_filter(self::HOOK, function () use ($result) {
			return $result;
		});

		$this->assertSame(BlockScanner::FIELD_BLOCKS, BlockScanner::field_blocks());
	}

	public function broken_filter_results(): array
	{
		return array(
			'null'            => array(null),
			'removed'         => array(array()),
			'overridden type' => array(array('streamery-forms/input' => 'file')),
			'list of names'   => array(array('acme/rating')),
			'type is no string' => array(array('acme/rating' => array('type' => 'x'))),
		);
	}

	private function blocks(): array
	{
		return array(
			array('blockName' => 'streamery-forms/input', 'attrs' => array('name' => 'email', 'type' => 'email')),
			array(
				'blockName'   => 'core/group',
				'attrs'       => array(),
				'innerBlocks' => array(
					array('blockName' => 'acme/rating', 'attrs' => array('name' => 'rating', 'required' => true)),
				),
			),
		);
	}
}
