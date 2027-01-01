<?php
/**
 * Gravity Forms import: converting one form.
 *
 * Turns a normalized Gravity Forms form (see Source) into a plan:
 * - `blocks`: a block tree (name, attributes, innerBlocks) for one
 *   streamery-forms/form block. The browser turns it into post content with
 *   the real block code (createBlock + serialize), because the blocks are
 *   static and their saved HTML must match what the editor produces.
 * - `feeds`: e-mail provider feeds made from the notifications.
 * - `report`: what was taken over, approximated or left out, and why.
 *
 * Pure data in, data out: no database writes, so it can run for a dry run.
 *
 * @package StreameryForms\Import\GravityForms
 */

namespace StreameryForms\Import\GravityForms;

defined('ABSPATH') || exit;

class Converter
{
	const OK      = 'ok';
	const APPROX  = 'approx';
	const SKIPPED = 'skipped';

	/** Field types that are not form inputs but layout. */
	const LAYOUT_TYPES = array('page', 'section', 'html');

	/** Field types that cannot be mapped to a block. */
	const UNSUPPORTED_TYPES = array(
		'list', 'product', 'option', 'shipping', 'total', 'quantity', 'calculation', 'singleproduct',
		'singleshipping', 'donation', 'price', 'creditcard', 'stripe_creditcard', 'square_creditcard',
		'paypal', 'post_title', 'post_content', 'post_excerpt', 'post_tags', 'post_category', 'post_image',
		'post_custom_field', 'signature', 'survey', 'quiz', 'poll', 'likert', 'rank', 'rating',
		'chainedselect', 'password', 'username', 'repeater', 'form', 'image_choice', 'multiple_choice',
	);

	/** @var array */
	private $form;

	/** @var array<string, string> Gravity input ID ("3", "1.3") → field name. */
	private $names = array();

	/** @var array<string, string> Gravity field ID → placeholder text for merge tags. */
	private $merge = array();

	/** @var array<string, string> Gravity field ID → block type of the field. */
	private $kinds = array();

	/** @var array<int, array> */
	private $report = array();

	/** @var bool */
	private $has_primary_mail = false;

	/** @var bool Whether page IDs refer to this site (database source). */
	private $same_site;

	/**
	 * @param array $form      Normalized Gravity Forms form.
	 * @param bool  $same_site True when the form comes from this site's tables.
	 */
	public function __construct(array $form, bool $same_site = true)
	{
		$this->form      = $form;
		$this->same_site = $same_site;
	}

	/**
	 * Builds the import plan.
	 */
	public function convert(): array
	{
		$form_id = (int) $this->form['id'];
		$title   = (string) $this->form['title'];

		$this->assign_names();

		$form_attrs = array(
			'formTitle' => $title,
			'formId'    => self::form_identifier($form_id, $title),
		);
		$form_attrs = array_merge($form_attrs, $this->confirmation_attributes());

		$blocks = $this->build_inner_blocks();
		$feeds  = $this->build_feeds();

		$this->note_form_settings();

		return array(
			'source_id'       => $form_id,
			'title'           => $title,
			'form_identifier' => $form_attrs['formId'],
			'blocks'          => array(
				array(
					'name'        => 'streamery-forms/form',
					'attributes'  => $form_attrs,
					'innerBlocks' => $blocks,
				),
			),
			'feeds'           => $feeds,
			'report'          => $this->report,
			'counts'          => $this->count_report(),
		);
	}

	/**
	 * Stable form identifier: gf-<id>-<slug>.
	 *
	 * @param int    $form_id Gravity form ID.
	 * @param string $title   Form title.
	 */
	public static function form_identifier(int $form_id, string $title): string
	{
		$slug = self::slug($title);
		$slug = substr($slug, 0, 40);

		return rtrim('gf-' . $form_id . '-' . $slug, '-');
	}

	/* ------------------------------------------------------------------ */
	/* Names                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Gives every field (and visible sub-input) a unique name first, so
	 * conditions and merge tags can point at fields that come later.
	 */
	private function assign_names(): void
	{
		$used = array();

		foreach ($this->form['fields'] as $field) {
			$type = $this->type($field);
			$id   = (string) ($field['id'] ?? '');

			if (in_array($type, self::LAYOUT_TYPES, true) || '' === $id) {
				continue;
			}

			$this->kinds[ $id ] = $this->block_kind($type);

			$inputs = $this->visible_sub_inputs($field);
			if (! empty($inputs)) {
				$parts = array();
				foreach ($inputs as $input) {
					$name = $this->unique_name($this->sub_label($field, $input), $used);
					$this->names[ (string) $input['id'] ] = $name;
					$this->merge[ (string) $input['id'] ] = '{' . $name . '}';
					$parts[] = '{' . $name . '}';
				}
				// {Name:1} means the whole field: all visible parts.
				$this->merge[ $id ] = implode(' ', $parts);
				continue;
			}

			$base = '' !== trim((string) ($field['adminLabel'] ?? '')) ? $field['adminLabel'] : ($field['label'] ?? $type);
			$name = $this->unique_name((string) $base, $used);

			$this->names[ $id ] = $name;
			$this->merge[ $id ] = '{' . $name . '}';

			// Checkbox merge tags may point at single choices (5.1, 5.2 …).
			if ('checkbox' === $type) {
				foreach ((array) ($field['inputs'] ?? array()) as $input) {
					if (isset($input['id'])) {
						$this->merge[ (string) $input['id'] ] = '{' . $name . '}';
					}
				}
			}
		}
	}

	/**
	 * @param string $label Wanted label.
	 * @param array  $used  Names in use (by reference).
	 */
	private function unique_name(string $label, array &$used): string
	{
		$base = self::slug($label);
		if ('' === $base) {
			$base = 'field';
		}

		$name = $base;
		$i    = 2;
		while (isset($used[ $name ])) {
			$name = $base . '-' . $i;
			++$i;
		}
		$used[ $name ] = true;

		return $name;
	}

	/**
	 * ASCII slug with hyphens, close to the editor's cleanForSlug.
	 *
	 * @param string $text Text.
	 */
	public static function slug(string $text): string
	{
		$text = wp_strip_all_tags($text);
		$text = strtr($text, array('ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'ae', 'Ö' => 'oe', 'Ü' => 'ue', 'ß' => 'ss'));
		$text = remove_accents($text);
		$text = strtolower($text);
		$text = preg_replace('/[^a-z0-9]+/', '-', $text);

		return trim((string) $text, '-');
	}

	/* ------------------------------------------------------------------ */
	/* Blocks                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Builds the content of the form block: fields, steps, honeypot, submit.
	 */
	private function build_inner_blocks(): array
	{
		$pages       = array(array());
		$page_fields = array();

		foreach ($this->form['fields'] as $field) {
			$type = $this->type($field);

			if ('page' === $type) {
				$page_fields[] = $field;
				$pages[]       = array();
				continue;
			}

			$blocks = $this->field_blocks($field);
			foreach ($blocks as $block) {
				$pages[ count($pages) - 1 ][] = $block;
			}
		}

		// Name and IDs are set here because the editor would fill them in on
		// first load otherwise, and the pattern would count as edited.
		$form_key = 'sf-gf' . (int) $this->form['id'];
		$honeypot = array(
			'name'       => 'streamery-forms/honeypot',
			'attributes' => array('name' => 'website', 'id' => $form_key . '-honeypot'),
		);
		if (empty($this->form['enableHoneypot'])) {
			$this->add(self::OK, __('Spam protection', 'streamery-forms'), __('A honeypot field was added (it was off in Gravity Forms).', 'streamery-forms'));
		}

		$button_text = $this->button_text($this->form['button'] ?? array(), __('Submit', 'streamery-forms'));

		$save_progress = null;
		if (! empty($this->form['save']['enabled'])) {
			$save_progress = array(
				'name'       => 'streamery-forms/save-progress',
				'attributes' => array('label' => $this->button_text($this->form['save']['button'] ?? array(), __('Save & Continue Later', 'streamery-forms'))),
			);
		}

		// One page: fields, honeypot, (save), submit.
		if (count($pages) === 1) {
			$blocks   = $pages[0];
			$blocks[] = $honeypot;
			if ($save_progress) {
				$blocks[] = $save_progress;
			}
			$blocks[] = array(
				'name'       => 'streamery-forms/submit',
				'attributes' => array('label' => $button_text, 'id' => $form_key . '-submit'),
			);

			return $blocks;
		}

		// Several pages: progress, one step per page with navigation.
		$titles = isset($this->form['pagination']['pages']) && is_array($this->form['pagination']['pages']) ? $this->form['pagination']['pages'] : array();
		$blocks = array();

		$progress_type = $this->form['pagination']['type'] ?? 'percentage';
		if ('none' !== $progress_type) {
			$blocks[] = array(
				'name'       => 'streamery-forms/progress',
				'attributes' => array(),
			);
		}

		$last = count($pages) - 1;
		foreach ($pages as $index => $content) {
			$next_field = $page_fields[ $index ] ?? null;       // Page field that ends this step.
			$prev_field = $page_fields[ $index - 1 ] ?? null;   // Page field that starts it.

			$navigation = array(
				'showPrev'     => $index > 0,
				'submitLabel'  => $button_text,
			);
			if ($next_field) {
				$navigation['nextLabel'] = $this->button_text($next_field['nextButton'] ?? array(), __('Next', 'streamery-forms'));
			}
			if ($prev_field) {
				$navigation['prevLabel'] = $this->button_text($prev_field['previousButton'] ?? array(), __('Back', 'streamery-forms'));
			}
			if ($index === $last && isset($this->form['lastPageButton'])) {
				$navigation['prevLabel'] = $this->button_text($this->form['lastPageButton'], $navigation['prevLabel'] ?? __('Back', 'streamery-forms'));
			}

			if ($index === $last) {
				$content[] = $honeypot;
				if ($save_progress) {
					$content[] = $save_progress;
				}
			}
			$content[] = array(
				'name'       => 'streamery-forms/step-navigation',
				'attributes' => $navigation,
			);

			$title = isset($titles[ $index ]) && '' !== trim((string) $titles[ $index ])
				? (string) $titles[ $index ]
				/* translators: %d: step number. */
				: sprintf(__('Step %d', 'streamery-forms'), $index + 1);

			$step_attrs = array(
				'title'  => $title,
				'stepId' => 'step-' . ($index + 1),
			);

			if ($prev_field && ! empty($prev_field['conditionalLogic'])) {
				$condition = $this->condition($prev_field['conditionalLogic'], $title);
				if ($condition) {
					$step_attrs['conditionalShow'] = $condition;
				}
			}

			$blocks[] = array(
				'name'        => 'streamery-forms/step',
				'attributes'  => $step_attrs,
				'innerBlocks' => $content,
			);
		}

		$this->add(self::OK, __('Pages', 'streamery-forms'), sprintf(
			/* translators: %d: number of steps. */
			__('%d pages became steps with navigation.', 'streamery-forms'),
			count($pages)
		));

		return $blocks;
	}

	/**
	 * Blocks for one Gravity Forms field (some fields become several blocks).
	 *
	 * @param array $field Gravity field.
	 * @return array<int, array>
	 */
	private function field_blocks(array $field): array
	{
		$type  = $this->type($field);
		$label = $this->label($field);
		$id    = (string) ($field['id'] ?? '');

		$visibility = $field['visibility'] ?? 'visible';
		if (in_array($visibility, array('hidden', 'administrative'), true)) {
			$this->add(self::SKIPPED, $label, __('Field is hidden or administrative in Gravity Forms and was not taken over.', 'streamery-forms'));
			return array();
		}

		if (in_array($type, self::UNSUPPORTED_TYPES, true)) {
			/* translators: %s: Gravity Forms field type. */
			$this->add(self::SKIPPED, $label, sprintf(__('Field type "%s" has no counterpart in Streamery Forms.', 'streamery-forms'), $type));
			return array();
		}

		switch ($type) {
			case 'section':
				$blocks = array(
					array(
						'name'       => 'core/heading',
						'attributes' => array('level' => 3, 'content' => esc_html($label)),
					),
				);
				$description = trim((string) ($field['description'] ?? ''));
				if ('' !== $description) {
					$blocks[] = array(
						'name'       => 'core/paragraph',
						'attributes' => array('content' => wp_kses_post($description)),
					);
				}
				return $blocks;

			case 'html':
				$content = trim((string) ($field['content'] ?? ''));
				if ('' === $content) {
					return array();
				}
				if (preg_match('/<(div|table|ul|ol|h[1-6]|p|iframe|script|form)\b/i', $content)) {
					$this->add(self::APPROX, $label, __('HTML content was put into a paragraph; check the formatting.', 'streamery-forms'));
				}
				return array(
					array(
						'name'       => 'core/paragraph',
						'attributes' => array('content' => wp_kses_post($content)),
					),
				);

			case 'hidden':
				$this->add(self::SKIPPED, $label, __('Hidden fields are not supported yet; the value was not taken over.', 'streamery-forms'));
				return array();

			case 'captcha':
				$this->add(self::APPROX, $label, __('CAPTCHA block added; choose and configure the provider under Settings → CAPTCHA.', 'streamery-forms'));
				return array(
					array(
						'name'       => 'streamery-forms/captcha',
						'attributes' => array('label' => $label, 'name' => $this->names[ $id ] ?? 'captcha', 'id' => $this->block_id($id), 'useCustomName' => true, 'useCustomId' => true),
					),
				);

			case 'name':
			case 'address':
				return $this->composite_blocks($field);
		}

		$block = $this->simple_block($field);
		if (null === $block) {
			/* translators: %s: Gravity Forms field type. */
			$this->add(self::SKIPPED, $label, sprintf(__('Field type "%s" has no counterpart in Streamery Forms.', 'streamery-forms'), $type));
			return array();
		}

		if (! empty($field['conditionalLogic'])) {
			$condition = $this->condition($field['conditionalLogic'], $label);
			if ($condition) {
				$block['attributes']['conditionalShow'] = $condition;
			}
		}

		return array($block);
	}

	/**
	 * One block for a single-value field, or null if the type is unknown.
	 *
	 * @param array $field Gravity field.
	 */
	private function simple_block(array $field): ?array
	{
		$type  = $this->type($field);
		$id    = (string) $field['id'];
		$label = $this->label($field);

		$attrs = $this->common_attributes($field, $this->names[ $id ] ?? self::slug($label), $this->block_id($id));

		switch ($type) {
			case 'text':
			case 'email':
			case 'phone':
			case 'number':
			case 'website':
				$map           = array('text' => 'text', 'email' => 'email', 'phone' => 'tel', 'number' => 'number', 'website' => 'url');
				$attrs['type'] = $map[ $type ];
				if ('email' === $type && ! $this->has_primary_mail) {
					$attrs['isPrimaryMail'] = true;
					$this->has_primary_mail = true;
				}
				if ('email' === $type && ! empty($field['emailConfirmEnabled'])) {
					$this->add(self::APPROX, $label, __('The second "confirm e-mail" field was left out.', 'streamery-forms'));
				}
				if ('number' === $type && ('' !== (string) ($field['rangeMin'] ?? '') || '' !== (string) ($field['rangeMax'] ?? ''))) {
					$this->add(self::APPROX, $label, __('Minimum and maximum of the number field were not taken over.', 'streamery-forms'));
				}
				$this->add(self::OK, $label, __('Input field', 'streamery-forms'));
				return array('name' => 'streamery-forms/input', 'attributes' => $attrs);

			case 'textarea':
				$rows          = array('small' => 3, 'medium' => 5, 'large' => 8);
				$attrs['rows'] = $rows[ $field['size'] ?? 'medium' ] ?? 5;
				$this->add(self::OK, $label, __('Text area', 'streamery-forms'));
				return array('name' => 'streamery-forms/textarea', 'attributes' => $attrs);

			case 'select':
				$attrs['options'] = $this->options($field);
				$attrs            = $this->preselect($attrs, $field);
				$this->add(self::OK, $label, __('Dropdown', 'streamery-forms'));
				return array('name' => 'streamery-forms/select', 'attributes' => $attrs);

			case 'multiselect':
				$attrs['options'] = $this->options($field);
				$attrs            = $this->preselect($attrs, $field);
				$this->add(self::APPROX, $label, __('Multi-select became a checkbox group.', 'streamery-forms'));
				return array('name' => 'streamery-forms/checkbox', 'attributes' => $attrs);

			case 'radio':
				$attrs['options'] = $this->options($field);
				$attrs            = $this->preselect($attrs, $field);
				if (! empty($field['enableOtherChoice'])) {
					$attrs['allowCustomOption'] = true;
				}
				$this->add(self::OK, $label, __('Radio buttons', 'streamery-forms'));
				return array('name' => 'streamery-forms/radio', 'attributes' => $attrs);

			case 'checkbox':
				$attrs['options'] = $this->options($field);
				$attrs            = $this->preselect($attrs, $field);
				if (! empty($field['enableOtherChoice'])) {
					$attrs['allowCustomOption'] = true;
				}
				$this->add(self::OK, $label, __('Checkboxes', 'streamery-forms'));
				return array('name' => 'streamery-forms/checkbox', 'attributes' => $attrs);

			case 'consent':
				$text = trim(wp_strip_all_tags((string) ($field['checkboxLabel'] ?? ''))) ?: $label;
				$attrs['isConsent']  = true;
				$attrs['presetName'] = 'consent';
				$attrs['options']    = array(array('label' => $text, 'value' => 'agreed'));
				$this->add(self::OK, $label, __('Consent checkbox', 'streamery-forms'));
				return array('name' => 'streamery-forms/checkbox', 'attributes' => $attrs);

			case 'date':
			case 'time':
				$attrs['mode'] = $type;
				unset($attrs['placeholder']);
				$this->add(self::OK, $label, 'date' === $type ? __('Date field', 'streamery-forms') : __('Time field', 'streamery-forms'));
				return array('name' => 'streamery-forms/date-time', 'attributes' => $attrs);

			case 'fileupload':
				$extensions = array_filter(array_map('trim', explode(',', (string) ($field['allowedExtensions'] ?? ''))));
				if (! empty($extensions)) {
					$attrs['acceptTypes'] = implode(
						',',
						array_map(
							static function ($ext) {
								return '.' . ltrim(strtolower($ext), '.');
							},
							$extensions
						)
					);
				}
				if (! empty($field['maxFileSize'])) {
					$attrs['maxFileSize'] = (float) $field['maxFileSize'];
				}
				if (! empty($field['multipleFiles'])) {
					$attrs['multiple'] = true;
					if (! empty($field['maxFiles'])) {
						$attrs['maxFiles'] = (int) $field['maxFiles'];
					}
				}
				unset($attrs['placeholder'], $attrs['defaultValue']);
				$this->add(self::OK, $label, __('File upload', 'streamery-forms'));
				return array('name' => 'streamery-forms/file', 'attributes' => $attrs);
		}

		return null;
	}

	/**
	 * Name and address fields: one input per visible part.
	 *
	 * @param array $field Gravity field.
	 */
	private function composite_blocks(array $field): array
	{
		$label  = $this->label($field);
		$blocks = array();
		$inputs = $this->visible_sub_inputs($field);

		if (empty($inputs)) {
			$this->add(self::SKIPPED, $label, __('No visible parts.', 'streamery-forms'));
			return array();
		}

		// German order for addresses: street, line 2, ZIP, city, state, country.
		if ('address' === $this->type($field)) {
			$order = array('1' => 1, '2' => 2, '5' => 3, '3' => 4, '4' => 5, '6' => 6);
			usort(
				$inputs,
				static function ($a, $b) use ($order) {
					$pa = $order[ self::sub_key($a['id']) ] ?? 9;
					$pb = $order[ self::sub_key($b['id']) ] ?? 9;
					return $pa <=> $pb;
				}
			);
		}

		$required_parts = 'name' === $this->type($field) ? array('3', '6') : array('1', '3', '5', '6');

		foreach ($inputs as $input) {
			$input_id = (string) $input['id'];
			$attrs    = $this->common_attributes($field, $this->names[ $input_id ], $this->block_id($input_id));

			$attrs['label']       = $this->sub_label($field, $input);
			$attrs['type']        = 'text';
			$attrs['required']    = ! empty($field['isRequired']) && in_array(self::sub_key($input_id), $required_parts, true);
			$attrs['placeholder'] = (string) ($input['placeholder'] ?? '');
			$attrs['defaultValue'] = $this->default_value((string) ($input['defaultValue'] ?? ''), $label);
			unset($attrs['help']);

			if (! empty($field['conditionalLogic'])) {
				$condition = $this->condition($field['conditionalLogic'], $label);
				if ($condition) {
					$attrs['conditionalShow'] = $condition;
				}
			}

			$blocks[] = array('name' => 'streamery-forms/input', 'attributes' => array_filter($attrs, array($this, 'keep_attribute')));
		}

		$description = trim(wp_strip_all_tags((string) ($field['description'] ?? '')));
		if ('' !== $description && ! empty($blocks)) {
			$blocks[ count($blocks) - 1 ]['attributes']['help'] = $description;
		}

		/* translators: %d: number of input fields. */
		$this->add(self::APPROX, $label, sprintf(__('Split into %d separate input fields.', 'streamery-forms'), count($blocks)));

		return $blocks;
	}

	/**
	 * Attributes all field blocks share.
	 *
	 * @param array  $field Gravity field.
	 * @param string $name  Field name.
	 * @param string $id    Block ID.
	 */
	private function common_attributes(array $field, string $name, string $id): array
	{
		$label = $this->label($field);

		$attrs = array(
			'label'         => $label,
			'name'          => $name,
			'id'            => $id,
			'useCustomName' => true,
			'useCustomId'   => true,
			'required'      => ! empty($field['isRequired']),
			'help'          => trim(wp_strip_all_tags((string) ($field['description'] ?? ''))),
			'placeholder'   => trim((string) ($field['placeholder'] ?? '')),
			'defaultValue'  => $this->default_value((string) ($field['defaultValue'] ?? ''), $label),
		);

		if ('hidden_label' === ($field['labelPlacement'] ?? '')) {
			$attrs['hideLabel'] = true;
		}

		$css = trim((string) ($field['cssClass'] ?? ''));
		if ('' !== $css) {
			$attrs['className'] = implode(' ', array_map('sanitize_html_class', preg_split('/\s+/', $css)));
		}

		return array_filter($attrs, array($this, 'keep_attribute'));
	}

	/**
	 * Drops empty strings and false so the block uses its defaults.
	 *
	 * @param mixed $value Attribute value.
	 */
	public function keep_attribute($value): bool
	{
		return '' !== $value && false !== $value && null !== $value;
	}

	/**
	 * Default values with merge tags (e.g. {user:email}) cannot be filled.
	 *
	 * @param string $value Default value.
	 * @param string $label Field label for the report.
	 */
	private function default_value(string $value, string $label): string
	{
		if (false !== strpos($value, '{')) {
			$this->add(self::APPROX, $label, __('The default value uses a merge tag and was removed.', 'streamery-forms'));
			return '';
		}
		return $value;
	}

	/**
	 * Choices → options.
	 *
	 * @param array $field Gravity field.
	 */
	private function options(array $field): array
	{
		$options = array();
		foreach ((array) ($field['choices'] ?? array()) as $choice) {
			if (! is_array($choice)) {
				continue;
			}
			$text  = trim(wp_strip_all_tags((string) ($choice['text'] ?? '')));
			$value = isset($choice['value']) && '' !== (string) $choice['value'] ? (string) $choice['value'] : $text;
			if ('' === $text && '' === $value) {
				continue;
			}
			$options[] = array('label' => '' !== $text ? $text : $value, 'value' => $value);
		}
		return $options;
	}

	/**
	 * Preselected choice → defaultValue (one value only).
	 *
	 * @param array $attrs Block attributes.
	 * @param array $field Gravity field.
	 */
	private function preselect(array $attrs, array $field): array
	{
		$selected = array();
		foreach ((array) ($field['choices'] ?? array()) as $choice) {
			if (is_array($choice) && ! empty($choice['isSelected'])) {
				$selected[] = isset($choice['value']) && '' !== (string) $choice['value'] ? (string) $choice['value'] : (string) ($choice['text'] ?? '');
			}
		}
		if (! empty($selected)) {
			$attrs['defaultValue'] = $selected[0];
			if (count($selected) > 1) {
				$this->add(self::APPROX, $this->label($field), __('Only the first preselected choice was kept.', 'streamery-forms'));
			}
		}
		return $attrs;
	}

	/* ------------------------------------------------------------------ */
	/* Conditional logic                                                  */
	/* ------------------------------------------------------------------ */

	/**
	 * Gravity Forms conditional logic → conditionalShow.
	 *
	 * "hide" is turned into "show" by negating every rule and swapping
	 * and/or (De Morgan); that only works when every rule can be negated.
	 *
	 * @param mixed  $logic   Gravity conditional logic.
	 * @param string $subject Report subject.
	 * @return array|null
	 */
	private function condition($logic, string $subject): ?array
	{
		if (! is_array($logic) || empty($logic['rules']) || ! is_array($logic['rules'])) {
			return null;
		}

		$hide       = 'hide' === ($logic['actionType'] ?? 'show');
		$any        = 'any' === ($logic['logicType'] ?? 'all');
		$conditions = array();

		foreach ($logic['rules'] as $rule) {
			$converted = $this->rule($rule, $hide);
			if (null === $converted) {
				$this->add(self::APPROX, $subject, __('A condition could not be taken over (operator not supported); the element is always shown.', 'streamery-forms'));
				return null;
			}
			$conditions[] = $converted;
		}

		$logic_name = $any ? 'or' : 'and';
		if ($hide) {
			$logic_name = $any ? 'and' : 'or';
		}

		return array(
			'logic'      => $logic_name,
			'conditions' => $conditions,
		);
	}

	/**
	 * One rule; null when it cannot be expressed.
	 *
	 * @param mixed $rule   Gravity rule.
	 * @param bool  $negate Negate the rule (for "hide").
	 */
	private function rule($rule, bool $negate): ?array
	{
		if (! is_array($rule)) {
			return null;
		}

		$field_id = (string) ($rule['fieldId'] ?? '');
		// A rule on a checkbox choice (5.2) targets the checkbox field (5).
		$name = $this->names[ $field_id ] ?? ($this->names[ (string) (int) $field_id ] ?? null);
		if (null === $name) {
			return null;
		}

		$value    = (string) ($rule['value'] ?? '');
		$operator = (string) ($rule['operator'] ?? 'is');
		$kind     = $this->kinds[ (string) (int) $field_id ] ?? '';

		switch ($operator) {
			case 'is':
				$op = '' === $value ? 'isEmpty' : ('checkbox' === $kind ? 'contains' : 'equals');
				break;
			case 'isnot':
				$op = '' === $value ? 'isNotEmpty' : ('checkbox' === $kind ? null : 'notEquals');
				break;
			case 'contains':
				$op = 'contains';
				break;
			default:
				$op = null;
		}

		if (null === $op) {
			return null;
		}

		if ($negate) {
			$negations = array(
				'equals'     => 'notEquals',
				'notEquals'  => 'equals',
				'isEmpty'    => 'isNotEmpty',
				'isNotEmpty' => 'isEmpty',
			);
			if (! isset($negations[ $op ])) {
				return null;
			}
			$op = $negations[ $op ];
		}

		$converted = array(
			'sourceFieldName' => $name,
			'operator'        => $op,
		);
		if (! in_array($op, array('isEmpty', 'isNotEmpty'), true)) {
			$converted['value'] = $value;
		}

		return $converted;
	}

	/* ------------------------------------------------------------------ */
	/* Notifications and confirmations                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Notifications → e-mail feeds.
	 */
	private function build_feeds(): array
	{
		$feeds = array();

		foreach ($this->form['notifications'] as $notification) {
			$name = trim((string) ($notification['name'] ?? '')) ?: __('Notification', 'streamery-forms');

			if (isset($notification['isActive']) && ! $notification['isActive']) {
				$this->add(self::SKIPPED, $name, __('Notification is inactive in Gravity Forms.', 'streamery-forms'));
				continue;
			}

			$event = (string) ($notification['event'] ?? 'form_submission');
			if ('form_submission' !== $event) {
				/* translators: %s: Gravity Forms notification event. */
				$this->add(self::SKIPPED, $name, sprintf(__('Event "%s" is not supported (only "form submitted").', 'streamery-forms'), $event));
				continue;
			}

			$subject = $this->merge_tags((string) ($notification['subject'] ?? ''), $name);
			$body    = $this->merge_tags((string) ($notification['message'] ?? '{all_fields}'), $name);
			$from    = $this->merge_tags((string) ($notification['from'] ?? ''), $name);

			$settings = array(
				'subject'        => '' !== $subject ? $subject : __('New Form Submission: {form_title}', 'streamery-forms'),
				'body'           => '' !== trim(wp_strip_all_tags($body)) ? $body : '{all_fields}',
				'from_email'     => is_email($from) ? $from : get_option('admin_email'),
				'from_name'      => $this->merge_tags((string) ($notification['fromName'] ?? ''), $name) ?: \StreameryForms\Core\SiteName::plain(),
				'email_template' => '',
			);

			if ('' !== $from && ! is_email($from)) {
				$this->add(self::APPROX, $name, __('Sender address was not a fixed address; the site address is used.', 'streamery-forms'));
			}

			foreach (array('replyTo' => 'Reply-To', 'cc' => 'CC', 'bcc' => 'BCC') as $key => $header) {
				if ('' !== trim((string) ($notification[ $key ] ?? ''))) {
					/* translators: %s: e-mail header name. */
					$this->add(self::APPROX, $name, sprintf(__('%s is not supported by the e-mail provider yet and was left out.', 'streamery-forms'), $header));
				}
			}

			$notification_condition = null;
			if (! empty($notification['conditionalLogic'])) {
				$notification_condition = $this->condition($notification['conditionalLogic'], $name);
			}

			foreach ($this->recipients($notification, $name) as $recipient) {
				$condition = $this->combine($notification_condition, $recipient['condition'], $name);
				$feeds[]   = array(
					'name'              => $name,
					'settings'          => array_merge($settings, array('to_email' => $recipient['to'])),
					'conditional_show'  => $condition,
				);
			}
		}

		if (empty($feeds)) {
			$this->add(self::APPROX, __('Notifications', 'streamery-forms'), __('No e-mail notification was created; submissions only go to the inbox.', 'streamery-forms'));
		}

		return $feeds;
	}

	/**
	 * Recipients of a notification: one entry per address (the provider
	 * sends to one address), routing rules become conditions.
	 *
	 * @param array  $notification Gravity notification.
	 * @param string $name         Report subject.
	 * @return array<int, array{to:string, condition:?array}>
	 */
	private function recipients(array $notification, string $name): array
	{
		$type = (string) ($notification['toType'] ?? 'email');

		if ('field' === $type) {
			$field_id = (string) ($notification['toField'] ?? ($notification['to'] ?? ''));
			if (! isset($this->names[ $field_id ])) {
				$this->add(self::SKIPPED, $name, __('The recipient field no longer exists; notification left out.', 'streamery-forms'));
				return array();
			}
			return array(array('to' => '{' . $this->names[ $field_id ] . '}', 'condition' => null));
		}

		if ('routing' === $type) {
			$out = array();
			foreach ((array) ($notification['routing'] ?? array()) as $route) {
				$rule = $this->rule($route, false);
				if (null === $rule) {
					$this->add(self::APPROX, $name, __('A routing rule could not be taken over; that recipient was left out.', 'streamery-forms'));
					continue;
				}
				foreach ($this->split_addresses((string) ($route['email'] ?? ''), $name) as $to) {
					$out[] = array('to' => $to, 'condition' => array('logic' => 'and', 'conditions' => array($rule)));
				}
			}
			if (! empty($out)) {
				/* translators: %d: number of e-mail feeds. */
				$this->add(self::OK, $name, sprintf(__('Routing became %d e-mail feeds with conditions.', 'streamery-forms'), count($out)));
			}
			return $out;
		}

		return array_map(
			static function ($to) {
				return array('to' => $to, 'condition' => null);
			},
			$this->split_addresses((string) ($notification['to'] ?? ''), $name)
		);
	}

	/**
	 * Splits "a@x.de, b@x.de" and resolves {admin_email}.
	 *
	 * @param string $list Addresses.
	 * @param string $name Report subject.
	 * @return string[]
	 */
	private function split_addresses(string $list, string $name): array
	{
		$list = str_replace('{admin_email}', (string) get_option('admin_email'), $list);
		$out  = array();

		foreach (preg_split('/[,;]+/', $list) as $address) {
			$address = trim($address);
			if ('' === $address) {
				continue;
			}
			$converted = $this->merge_tags($address, $name);
			if (is_email($converted) || preg_match('/^\{[a-z0-9-]+\}$/', $converted)) {
				$out[] = $converted;
			} else {
				/* translators: %s: recipient as written in Gravity Forms. */
				$this->add(self::SKIPPED, $name, sprintf(__('Recipient "%s" is not an e-mail address and was left out.', 'streamery-forms'), $address));
			}
		}

		if (count($out) > 1) {
			/* translators: %d: number of recipients. */
			$this->add(self::APPROX, $name, sprintf(__('%d recipients became one e-mail feed each.', 'streamery-forms'), count($out)));
		}

		return $out;
	}

	/**
	 * Joins a notification condition with a routing condition.
	 *
	 * @param array|null $a    Notification condition.
	 * @param array|null $b    Routing condition.
	 * @param string     $name Report subject.
	 */
	private function combine(?array $a, ?array $b, string $name): ?array
	{
		if (! $a) {
			return $b;
		}
		if (! $b) {
			return $a;
		}
		if ('and' === $a['logic']) {
			return array('logic' => 'and', 'conditions' => array_merge($a['conditions'], $b['conditions']));
		}
		$this->add(self::APPROX, $name, __('Notification condition ("any") and routing could not be combined; only the routing rule applies.', 'streamery-forms'));
		return $b;
	}

	/**
	 * Gravity merge tags → Streamery placeholders. Unknown tags stay and are
	 * reported.
	 *
	 * @param string $text    Text with merge tags.
	 * @param string $subject Report subject.
	 */
	private function merge_tags(string $text, string $subject): string
	{
		if (false === strpos($text, '{')) {
			return $text;
		}

		$simple = array(
			'{all_fields}'  => '{all_fields}',
			'{form_title}'  => '{form_title}',
			'{date_mdy}'    => '{date}',
			'{date_dmy}'    => '{date}',
			'{ip}'          => '{ip_address}',
			'{admin_email}' => (string) get_option('admin_email'),
		);

		$unknown = array();
		$text    = preg_replace_callback(
			'/\{([^{}]*)\}/',
			function ($m) use ($simple, &$unknown) {
				$tag = $m[0];
				$key = strtolower(preg_replace('/:.*$/', '', $tag));
				if (isset($simple[ $tag ])) {
					return $simple[ $tag ];
				}
				if (preg_match('/^\{all_fields(:[^}]*)?\}$/', $tag)) {
					return '{all_fields}';
				}
				// {Label:3} or {Label:3.6} or {Label:3:value}.
				if (preg_match('/^\{[^{}:]*:(\d+(?:\.\d+)?)(?::[^{}]*)?\}$/', $tag, $id)) {
					if (isset($this->merge[ $id[1] ])) {
						return $this->merge[ $id[1] ];
					}
				}
				if (isset($simple[ $key . '}' ])) {
					return $simple[ $key . '}' ];
				}
				$unknown[] = $tag;
				return $tag;
			},
			$text
		);

		if (! empty($unknown)) {
			/* translators: %s: list of merge tags. */
			$this->add(self::APPROX, $subject, sprintf(__('Unknown merge tags left as they are: %s', 'streamery-forms'), implode(', ', array_unique($unknown))));
		}

		return (string) $text;
	}

	/**
	 * Default confirmation → successMessage or redirectUrl.
	 */
	private function confirmation_attributes(): array
	{
		$confirmations = $this->form['confirmations'];
		if (empty($confirmations)) {
			return array();
		}

		$default = null;
		foreach ($confirmations as $confirmation) {
			if (! empty($confirmation['isDefault'])) {
				$default = $confirmation;
			} elseif (! empty($confirmation['isActive']) || ! isset($confirmation['isActive'])) {
				$name = (string) ($confirmation['name'] ?? __('Confirmation', 'streamery-forms'));
				$this->add(self::SKIPPED, $name, __('Conditional confirmations are not supported; only the default confirmation was taken over.', 'streamery-forms'));
			}
		}
		if (null === $default) {
			$default = $confirmations[0];
		}

		$subject = __('Confirmation', 'streamery-forms');
		$type    = (string) ($default['type'] ?? 'message');

		if ('page' === $type) {
			$page_id = (int) ($default['pageId'] ?? 0);
			$url     = $this->same_site && $page_id ? get_permalink($page_id) : '';
			if (! $url) {
				$this->add(self::APPROX, $subject, __('The confirmation page is not on this site; set the redirect URL by hand.', 'streamery-forms'));
				return array();
			}
			$this->add(self::OK, $subject, __('Redirect to the confirmation page.', 'streamery-forms'));
			return array('redirectUrl' => $url);
		}

		if ('redirect' === $type) {
			$url = (string) ($default['url'] ?? '');
			if ('' !== trim((string) ($default['queryString'] ?? ''))) {
				$this->add(self::APPROX, $subject, __('The query string of the redirect was left out.', 'streamery-forms'));
			}
			$this->add(self::OK, $subject, __('Redirect after sending.', 'streamery-forms'));
			return '' !== $url ? array('redirectUrl' => esc_url_raw($url)) : array();
		}

		$message = (string) ($default['message'] ?? '');
		if (preg_match('/\{[^{}]+\}/', $message)) {
			$this->add(self::APPROX, $subject, __('The confirmation text contained merge tags; they were removed.', 'streamery-forms'));
			$message = preg_replace('/\{[^{}]+\}/', '', $message);
		}
		$message = trim(preg_replace('/\s+/', ' ', wp_strip_all_tags((string) $message)));
		if ('' === $message) {
			return array();
		}
		$this->add(self::OK, $subject, __('Confirmation text taken over (as plain text).', 'streamery-forms'));
		return array('successMessage' => $message);
	}

	/**
	 * Form settings without a counterpart.
	 */
	private function note_form_settings(): void
	{
		$subject = __('Form settings', 'streamery-forms');
		if (! empty($this->form['limitEntries'])) {
			$this->add(self::SKIPPED, $subject, __('Entry limit is not supported.', 'streamery-forms'));
		}
		if (! empty($this->form['scheduleForm'])) {
			$this->add(self::SKIPPED, $subject, __('Form schedule is not supported.', 'streamery-forms'));
		}
		if (! empty($this->form['requireLogin'])) {
			$this->add(self::SKIPPED, $subject, __('"Require login" is not supported.', 'streamery-forms'));
		}
		if (! empty($this->form['entry_count'])) {
			/* translators: %d: number of entries. */
			$this->add(self::SKIPPED, __('Entries', 'streamery-forms'), sprintf(__('%d entries stay in Gravity Forms; entries are not imported.', 'streamery-forms'), (int) $this->form['entry_count']));
		}
	}

	/* ------------------------------------------------------------------ */
	/* Helpers                                                            */
	/* ------------------------------------------------------------------ */

	private function type(array $field): string
	{
		$type = (string) ($field['type'] ?? '');
		// Add-on fields keep their base type in inputType.
		if (! in_array($type, array('consent', 'name', 'address'), true) && ! empty($field['inputType']) && 'post_custom_field' !== $type) {
			$input_type = (string) $field['inputType'];
			if (in_array($input_type, array('text', 'textarea', 'select', 'multiselect', 'radio', 'checkbox', 'number', 'email', 'phone', 'website', 'date', 'time', 'fileupload', 'hidden'), true)) {
				return $input_type;
			}
		}
		return $type;
	}

	private function label(array $field): string
	{
		$label = trim(wp_strip_all_tags((string) ($field['label'] ?? '')));
		return '' !== $label ? $label : ucfirst((string) ($field['type'] ?? __('Field', 'streamery-forms')));
	}

	private function block_kind(string $type): string
	{
		return in_array($type, array('checkbox', 'multiselect'), true) ? 'checkbox' : $type;
	}

	/**
	 * Visible parts of a name/address field, otherwise empty.
	 *
	 * @param array $field Gravity field.
	 */
	private function visible_sub_inputs(array $field): array
	{
		if (! in_array($this->type($field), array('name', 'address'), true) || empty($field['inputs']) || ! is_array($field['inputs'])) {
			return array();
		}
		return array_values(
			array_filter(
				$field['inputs'],
				static function ($input) {
					return is_array($input) && isset($input['id']) && empty($input['isHidden']);
				}
			)
		);
	}

	private function sub_label(array $field, array $input): string
	{
		$label = trim((string) ($input['customLabel'] ?? ''));
		if ('' === $label) {
			$label = trim((string) ($input['label'] ?? ''));
		}
		return '' !== $label ? $label : $this->label($field);
	}

	private static function sub_key($input_id): string
	{
		$parts = explode('.', (string) $input_id);
		return $parts[1] ?? '';
	}

	private function block_id(string $gf_id): string
	{
		return 'sf-gf' . (int) $this->form['id'] . '-' . str_replace('.', '-', $gf_id);
	}

	private function button_text($button, string $fallback): string
	{
		$text = is_array($button) ? trim((string) ($button['text'] ?? '')) : '';
		return '' !== $text ? $text : $fallback;
	}

	private function add(string $level, string $subject, string $message): void
	{
		$this->report[] = array(
			'level'   => $level,
			'subject' => $subject,
			'message' => $message,
		);
	}

	private function count_report(): array
	{
		$counts = array(self::OK => 0, self::APPROX => 0, self::SKIPPED => 0);
		foreach ($this->report as $line) {
			++$counts[ $line['level'] ];
		}
		return $counts;
	}
}
