<?php

/**
 * Block Scanner
 *
 * Shared recursion helpers for walking parsed block trees. Previously these
 * lived as private methods on Controllers\Forms\Actions; FormRegistry needs
 * the exact same traversal, so they're extracted here rather than duplicated.
 *
 * @package StreameryForms\Core
 * @since 1.0.0
 */

namespace StreameryForms\Core;

defined('ABSPATH') || exit;

/**
 * Class BlockScanner
 */
class BlockScanner
{
	/**
	 * Block names that count as "form fields", mapped to the field type stored
	 * in the schema.
	 *
	 * @var array<string, string>
	 */
	public const FIELD_BLOCKS = array(
		'streamery-forms/input'     => 'input',
		'streamery-forms/textarea'  => 'textarea',
		'streamery-forms/select'    => 'select',
		'streamery-forms/checkbox'  => 'checkbox',
		'streamery-forms/radio'     => 'radio',
		'streamery-forms/date-time' => 'date-time',
		'streamery-forms/slider'    => 'slider',
		'streamery-forms/file'      => 'file',
	);

	/**
	 * All field blocks: the built-in ones plus those registered by add-ons.
	 *
	 * @return array<string, string> Block name => field type.
	 */
	public static function field_blocks(): array
	{
		/**
		 * Registers field blocks of add-ons, so their values are part of the
		 * form's server-side field schema. Values of blocks that are not
		 * listed here are dropped when a form is submitted.
		 *
		 * The block needs a "name" attribute (the submitted field name) and
		 * may use "required" and "conditionalShow". Built-in field blocks
		 * cannot be changed or removed.
		 *
		 * @param array<string, string> $field_blocks Block name => field type.
		 */
		$filtered = apply_filters('streamery-forms/field_blocks', self::FIELD_BLOCKS);

		$added = array();
		foreach (is_array($filtered) ? $filtered : array() as $block_name => $type) {
			if (is_string($block_name) && '' !== $block_name && is_string($type) && '' !== $type) {
				$added[$block_name] = $type;
			}
		}

		return self::FIELD_BLOCKS + $added;
	}

	/**
	 * Recursively find all streamery-forms/form blocks in a block list.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array List of form block data (attrs + inner_blocks + field_count).
	 */
	public static function find_form_blocks(array $blocks): array
	{
		$found = array();

		foreach ($blocks as $block) {
			$name = isset($block['blockName']) ? $block['blockName'] : '';

			if ('streamery-forms/form' === $name) {
				$inner   = isset($block['innerBlocks']) ? $block['innerBlocks'] : array();
				$found[] = array(
					'attrs'        => isset($block['attrs']) ? $block['attrs'] : array(),
					'inner_blocks' => $inner,
					'field_count'  => self::count_field_blocks($inner),
					'has_captcha'  => self::contains_block($inner, 'streamery-forms/captcha'),
				);
			}

			if (! empty($block['innerBlocks'])) {
				$found = array_merge($found, self::find_form_blocks($block['innerBlocks']));
			}
		}

		return $found;
	}

	/**
	 * Whether a block of the given name appears anywhere in a block list.
	 *
	 * @param array  $blocks     Parsed blocks.
	 * @param string $block_name Block name, e.g. streamery-forms/captcha.
	 * @return bool
	 */
	public static function contains_block(array $blocks, string $block_name): bool
	{
		foreach ($blocks as $block) {
			if (isset($block['blockName']) && $block_name === $block['blockName']) {
				return true;
			}

			if (! empty($block['innerBlocks']) && self::contains_block($block['innerBlocks'], $block_name)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Recursively count blocks that are form fields.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return int
	 */
	public static function count_field_blocks(array $blocks): int
	{
		$count        = 0;
		$field_blocks = self::field_blocks();

		foreach ($blocks as $block) {
			$name = isset($block['blockName']) ? $block['blockName'] : '';

			if (isset($field_blocks[$name])) {
				++$count;
			}

			if (! empty($block['innerBlocks'])) {
				$count += self::count_field_blocks($block['innerBlocks']);
			}
		}

		return $count;
	}

	/**
	 * Recursively collect all core/block ref IDs found in a block list.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return array<int> List of wp_block post IDs that are referenced.
	 */
	public static function find_block_refs(array $blocks): array
	{
		$refs = array();

		foreach ($blocks as $block) {
			$name = isset($block['blockName']) ? $block['blockName'] : '';

			if ('core/block' === $name && ! empty($block['attrs']['ref'])) {
				$refs[] = (int) $block['attrs']['ref'];
			}

			if (! empty($block['innerBlocks'])) {
				$refs = array_merge($refs, self::find_block_refs($block['innerBlocks']));
			}
		}

		return $refs;
	}

	/**
	 * Recursively build the server-side field schema for one form.
	 *
	 * The key of each entry is the name the field actually submits under --
	 * which for a multi-value checkbox group is "name[]", matching what the
	 * markup renders and therefore what arrives in submission_data.
	 *
	 * @param array $blocks          Parsed inner blocks of a streamery-forms/form block.
	 * @param bool  $in_conditional  Whether an ancestor block (step, group, …)
	 *                               carries conditional logic.
	 * @return array<string, array>
	 */
	public static function extract_field_schema(array $blocks, bool $in_conditional = false): array
	{
		$fields       = array();
		$field_blocks = self::field_blocks();

		foreach ($blocks as $block) {
			$block_name = isset($block['blockName']) ? $block['blockName'] : '';
			$attrs      = isset($block['attrs']) ? $block['attrs'] : array();

			if (isset($field_blocks[$block_name])) {
				$name = isset($attrs['name']) ? (string) $attrs['name'] : '';

				if ('' !== $name) {
					$field = self::build_field($field_blocks[$block_name], $attrs, $name);
					// A field inside a conditionally hidden container may be
					// missing from the submission just like a conditional field.
					$field['conditional'] = $field['conditional'] || $in_conditional;
					$fields[$field['key']] = $field;

					// A date range renders a second input, "{name}_end", with the
					// same rules (see src/blocks/date-time/save.tsx). A separate
					// field that already has this name keeps its own entry.
					$end_name = $name . '_end';
					if ('date-time' === $field['type'] && ! empty($attrs['range']) && ! isset($fields[$end_name])) {
						$fields[$end_name] = array_merge($field, array('key' => $end_name, 'name' => $end_name));
					}
				}
			}

			if (! empty($block['innerBlocks'])) {
				// Nested fields (steps, groups, columns) merge into the same flat schema.
				$fields = array_merge(
					$fields,
					self::extract_field_schema(
						$block['innerBlocks'],
						$in_conditional || ! empty($attrs['conditionalShow'])
					)
				);
			}
		}

		return $fields;
	}

	/**
	 * Builds a single field schema entry.
	 *
	 * @param string $type  Field type (see field_blocks()).
	 * @param array  $attrs Block attributes.
	 * @param string $name  Field name attribute.
	 * @return array
	 */
	private static function build_field(string $type, array $attrs, string $name): array
	{
		$is_consent = ! empty($attrs['isConsent']);

		// Checkbox groups render as name[]; a consent checkbox renders as name.
		$multi = ('checkbox' === $type && ! $is_consent);
		$key   = $multi ? $name . '[]' : $name;

		$field = array(
			'key'      => $key,
			'name'     => $name,
			'type'     => $type,
			'multi'    => $multi,
			'required' => ! empty($attrs['required']),
		);

		if ('input' === $type) {
			$field['input_type'] = isset($attrs['type']) ? (string) $attrs['type'] : 'text';
		}

		// Value allowlist for the choice fields.
		if (in_array($type, array('select', 'radio', 'checkbox'), true)) {
			$field['options'] = self::extract_option_values($attrs);

			// Radio/checkbox groups may offer a free-text "custom option".
			if (in_array($type, array('radio', 'checkbox'), true) && ! $is_consent) {
				$field['allow_custom'] = ! empty($attrs['allowCustomOption']);
			}

			// A select whose options are populated at render time from another
			// source has no fixed allowlist we can enforce.
			if ('select' === $type && ! empty($attrs['optionsPopulated'])) {
				$field['options']            = array();
				$field['options_populated']  = true;
			}
		}

		if ('file' === $type) {
			$field['accept']     = isset($attrs['acceptTypes']) ? (string) $attrs['acceptTypes'] : '';
			$field['max_size']   = isset($attrs['maxFileSize']) ? (int) $attrs['maxFileSize'] : 0;
			$field['max_files']  = isset($attrs['maxFiles']) ? (int) $attrs['maxFiles'] : 1;
			$field['multiple']   = ! empty($attrs['multiple']);
		}

		// A field hidden by unmet conditional logic must not be treated as a
		// missing required field, so record that it is conditional.
		$field['conditional'] = ! empty($attrs['conditionalShow']);

		return $field;
	}

	/**
	 * Pulls the value allowlist out of an options attribute.
	 *
	 * @param array $attrs Block attributes.
	 * @return array<string>
	 */
	private static function extract_option_values(array $attrs): array
	{
		if (empty($attrs['options']) || ! is_array($attrs['options'])) {
			return array();
		}

		$values = array();
		foreach ($attrs['options'] as $option) {
			if (is_array($option) && isset($option['value'])) {
				$values[] = (string) $option['value'];
			}
		}

		return $values;
	}
}
