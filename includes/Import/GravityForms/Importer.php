<?php
/**
 * Gravity Forms import: saving one converted form.
 *
 * Receives the post content the browser serialized from the Converter's block
 * tree, creates the e-mail feeds, writes their IDs into the form block and
 * saves everything as a synced pattern (wp_block). Saving the pattern lets
 * FormRegistry index the form like any form built in the editor.
 *
 * Running it again for the same Gravity form updates the pattern and its
 * feeds instead of creating new ones, unless the pattern was edited since.
 *
 * @package StreameryForms\Import\GravityForms
 */

namespace StreameryForms\Import\GravityForms;

use StreameryForms\Models\Providers;

defined('ABSPATH') || exit;

class Importer
{
	const META_SOURCE = '_streamery_import_source';
	const META_HASH   = '_streamery_import_hash';
	const META_FEEDS  = '_streamery_import_feeds';

	/**
	 * Source key stored on the pattern.
	 *
	 * @param int $gf_form_id Gravity form ID.
	 */
	public static function source_key(int $gf_form_id): string
	{
		return 'gravityforms:' . $gf_form_id;
	}

	/**
	 * Pattern created by an earlier import of this Gravity form.
	 *
	 * @param int $gf_form_id Gravity form ID.
	 */
	public static function find_pattern(int $gf_form_id): ?\WP_Post
	{
		$posts = get_posts(
			array(
				'post_type'      => 'wp_block',
				'post_status'    => array('publish', 'draft', 'private'),
				'posts_per_page' => 1,
				'meta_key'       => self::META_SOURCE, // phpcs:ignore WordPress.DB.SlowDBQuery -- admin-only, small table.
				'meta_value'     => self::source_key($gf_form_id), // phpcs:ignore WordPress.DB.SlowDBQuery
				'no_found_rows'  => true,
			)
		);

		return $posts ? $posts[0] : null;
	}

	/**
	 * Map of all imported Gravity form IDs to pattern IDs.
	 *
	 * @return array<int, int>
	 */
	public static function imported_map(): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- simple lookup.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s AND p.post_type = 'wp_block' AND p.post_status <> 'trash'",
				self::META_SOURCE
			),
			ARRAY_A
		);

		$map = array();
		foreach ((array) $rows as $row) {
			if (preg_match('/^gravityforms:(\d+)$/', (string) $row['meta_value'], $m)) {
				$map[ (int) $m[1] ] = (int) $row['post_id'];
			}
		}

		return $map;
	}

	/**
	 * Whether a pattern was changed by hand after the import.
	 *
	 * @param \WP_Post $pattern Pattern.
	 */
	public static function is_modified(\WP_Post $pattern): bool
	{
		$hash = (string) get_post_meta($pattern->ID, self::META_HASH, true);
		return '' !== $hash && md5($pattern->post_content) !== $hash;
	}

	/**
	 * Saves one form.
	 *
	 * @param array  $plan    Plan from the Converter (source_id, title, form_identifier, feeds).
	 * @param string $content Serialized block markup of the form.
	 * @param bool   $force   Overwrite a pattern that was edited after the import.
	 * @return array|\WP_Error
	 */
	public function save(array $plan, string $content, bool $force = false)
	{
		$source_id = isset($plan['source_id']) ? (int) $plan['source_id'] : 0;
		$title     = isset($plan['title']) ? sanitize_text_field((string) $plan['title']) : '';

		if ($source_id <= 0) {
			return new \WP_Error('streamery_forms_gf_invalid_plan', __('Missing Gravity Forms form ID.', 'streamery-forms'), array('status' => 400));
		}

		$blocks    = parse_blocks($content);
		$form_path = $this->find_form_path($blocks);
		if (null === $form_path) {
			return new \WP_Error('streamery_forms_gf_no_form', __('The content does not contain a form block.', 'streamery-forms'), array('status' => 400));
		}

		$existing = self::find_pattern($source_id);
		if ($existing && ! $force && self::is_modified($existing)) {
			return array(
				'status'     => 'skipped_modified',
				'pattern_id' => $existing->ID,
				'edit_link'  => get_edit_post_link($existing->ID, 'raw'),
				'title'      => $existing->post_title,
			);
		}

		// Replace the feeds of an earlier import.
		if ($existing) {
			$old = (array) get_post_meta($existing->ID, self::META_FEEDS, true);
			if (! empty($old)) {
				Providers::whereIn('id', array_map('absint', $old))->delete();
			}
		}

		$form_attrs  = $this->get_attrs($blocks, $form_path);
		$identifier  = isset($form_attrs['formId']) ? (string) $form_attrs['formId'] : '';
		$feed_ids    = array();
		$overrides   = array();

		foreach ((array) ($plan['feeds'] ?? array()) as $feed) {
			$feed_id = $this->create_feed($feed, $identifier, $title);
			if (! $feed_id) {
				continue;
			}
			$feed_ids[] = $feed_id;
			if (! empty($feed['conditional_show']) && is_array($feed['conditional_show'])) {
				$overrides[ (string) $feed_id ] = array(
					'useProviderLayout' => true,
					'content'           => '',
					'conditionalShow'   => $this->clean_condition($feed['conditional_show']),
				);
			}
		}

		// Leave defaults out, as the editor does.
		if (! empty($feed_ids)) {
			$form_attrs['providerIds'] = $feed_ids;
		} else {
			unset($form_attrs['providerIds']);
		}
		if (! empty($overrides)) {
			$form_attrs['providerOverrides'] = $overrides;
		} else {
			unset($form_attrs['providerOverrides']);
		}
		$blocks = $this->set_attrs($blocks, $form_path, $form_attrs);

		$postarr = array(
			'post_type'    => 'wp_block',
			'post_status'  => 'publish',
			/* translators: %s: form title. */
			'post_title'   => sprintf(__('Form: %s', 'streamery-forms'), $title),
			'post_content' => wp_slash(serialize_blocks($blocks)),
		);
		if ($existing) {
			$postarr['ID'] = $existing->ID;
		}

		$post_id = wp_insert_post($postarr, true);
		if (is_wp_error($post_id)) {
			return $post_id;
		}

		$saved = get_post($post_id);
		update_post_meta($post_id, self::META_SOURCE, self::source_key($source_id));
		update_post_meta($post_id, self::META_HASH, md5($saved ? $saved->post_content : ''));
		update_post_meta($post_id, self::META_FEEDS, $feed_ids);

		return array(
			'status'     => $existing ? 'updated' : 'created',
			'pattern_id' => (int) $post_id,
			'edit_link'  => get_edit_post_link($post_id, 'raw'),
			'title'      => get_the_title($post_id),
			'feeds'      => count($feed_ids),
		);
	}

	/**
	 * Creates one e-mail feed.
	 *
	 * @param mixed  $feed       Feed from the plan.
	 * @param string $identifier Form identifier.
	 * @param string $title      Form title.
	 */
	private function create_feed($feed, string $identifier, string $title): int
	{
		if (! is_array($feed) || empty($feed['settings']) || ! is_array($feed['settings'])) {
			return 0;
		}

		$s        = $feed['settings'];
		$to       = trim((string) ($s['to_email'] ?? ''));
		$is_field = (bool) preg_match('/^\{[a-z0-9-]+\}$/', $to);
		if (! $is_field && ! is_email($to)) {
			return 0;
		}

		$settings = array(
			'to_email'       => $is_field ? $to : sanitize_email($to),
			'subject'        => sanitize_text_field((string) ($s['subject'] ?? '')),
			'body'           => wp_kses_post((string) ($s['body'] ?? '{all_fields}')),
			'from_email'     => sanitize_email((string) ($s['from_email'] ?? get_option('admin_email'))),
			'from_name'      => sanitize_text_field((string) ($s['from_name'] ?? \StreameryForms\Core\SiteName::plain())),
			'email_template' => sanitize_key((string) ($s['email_template'] ?? '')),
		);

		$provider                  = new Providers();
		/* translators: 1: form title, 2: notification name. */
		$provider->name            = sprintf(__('%1$s – %2$s', 'streamery-forms'), $title, sanitize_text_field((string) ($feed['name'] ?? 'E-Mail')));
		$provider->provider_type   = 'email';
		$provider->form_identifier = $identifier;
		$provider->settings        = $settings;
		$provider->is_active       = true;
		$provider->date_created    = current_time('mysql');
		$provider->save();

		return (int) $provider->id;
	}

	/**
	 * Keeps only the keys conditionalShow understands.
	 *
	 * @param array $condition Condition from the plan.
	 */
	private function clean_condition(array $condition): array
	{
		$rules = array();
		foreach ((array) ($condition['conditions'] ?? array()) as $rule) {
			if (! is_array($rule) || empty($rule['sourceFieldName'])) {
				continue;
			}
			$clean = array(
				'sourceFieldName' => sanitize_key((string) $rule['sourceFieldName']),
				'operator'        => in_array($rule['operator'] ?? '', array('equals', 'notEquals', 'isEmpty', 'isNotEmpty', 'contains'), true) ? $rule['operator'] : 'equals',
			);
			if (isset($rule['value'])) {
				$clean['value'] = sanitize_text_field((string) $rule['value']);
			}
			$rules[] = $clean;
		}

		return array(
			'logic'      => 'or' === ($condition['logic'] ?? 'and') ? 'or' : 'and',
			'conditions' => $rules,
		);
	}

	/**
	 * Path (list of innerBlocks indexes) to the first form block.
	 *
	 * @param array $blocks Parsed blocks.
	 */
	private function find_form_path(array $blocks, array $path = array()): ?array
	{
		foreach ($blocks as $i => $block) {
			if ('streamery-forms/form' === ($block['blockName'] ?? '')) {
				return array_merge($path, array($i));
			}
			if (! empty($block['innerBlocks'])) {
				$found = $this->find_form_path($block['innerBlocks'], array_merge($path, array($i)));
				if (null !== $found) {
					return $found;
				}
			}
		}
		return null;
	}

	private function get_attrs(array $blocks, array $path): array
	{
		$block = array('innerBlocks' => $blocks);
		foreach ($path as $i) {
			$block = $block['innerBlocks'][ $i ];
		}
		return is_array($block['attrs'] ?? null) ? $block['attrs'] : array();
	}

	private function set_attrs(array $blocks, array $path, array $attrs): array
	{
		$i = array_shift($path);
		if (empty($path)) {
			$blocks[ $i ]['attrs'] = $attrs;
		} else {
			$blocks[ $i ]['innerBlocks'] = $this->set_attrs($blocks[ $i ]['innerBlocks'], $path, $attrs);
		}
		return $blocks;
	}
}
