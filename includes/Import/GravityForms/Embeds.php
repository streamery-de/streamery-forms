<?php
/**
 * Gravity Forms import: embedded forms.
 *
 * Two parts:
 * - Compatibility: while Gravity Forms is not active, the [gravityform]
 *   shortcode and the gravityforms/form block render the imported pattern,
 *   so pages keep working right after the import (classic content, widgets,
 *   page builders included).
 * - Replacement: scan() lists every place a Gravity form is embedded,
 *   replace() swaps the safe cases (Gravity block, shortcode block, a
 *   paragraph that holds only the shortcode) for a reference to the pattern.
 *   Everything else stays a shortcode and is served by the compatibility part.
 *
 * @package StreameryForms\Import\GravityForms
 */

namespace StreameryForms\Import\GravityForms;

use StreameryForms\Traits\Base;

defined('ABSPATH') || exit;

class Embeds
{
	use Base;

	/** @var array<int,int>|null */
	private $map = null;

	public function init()
	{
		if (class_exists('GFForms')) {
			return;
		}

		add_action('init', array($this, 'register_shortcodes'), 20);
		add_filter('render_block', array($this, 'render_gravity_block'), 10, 2);
		add_filter('streamery-forms/frontend/has_form', array($this, 'page_has_gravity_embed'), 5);
	}

	public function register_shortcodes()
	{
		if (! shortcode_exists('gravityform')) {
			add_shortcode('gravityform', array($this, 'shortcode'));
		}
		if (! shortcode_exists('gravityforms')) {
			add_shortcode('gravityforms', array($this, 'shortcode'));
		}
	}

	/**
	 * [gravityform id="3"] → imported pattern.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function shortcode($atts): string
	{
		$atts = shortcode_atts(array('id' => 0, 'action' => 'form'), $atts, 'gravityform');
		if ('form' !== $atts['action']) {
			return '';
		}
		return $this->render_pattern((int) $atts['id']);
	}

	/**
	 * Gravity Forms block (unregistered while Gravity Forms is off) → pattern.
	 *
	 * @param string $content Block output.
	 * @param array  $block   Parsed block.
	 */
	public function render_gravity_block($content, $block)
	{
		if ('gravityforms/form' !== ($block['blockName'] ?? '')) {
			return $content;
		}
		$form_id = (int) ($block['attrs']['formId'] ?? 0);
		return $form_id ? $this->render_pattern($form_id) : $content;
	}

	/**
	 * Loads the form scripts on pages that embed an imported Gravity form.
	 *
	 * @param mixed $has_form Earlier decision.
	 */
	public function page_has_gravity_embed($has_form)
	{
		if (true === $has_form || ! is_singular()) {
			return $has_form;
		}
		$post = get_post();
		if ($post && ! empty($this->gravity_ids_in((string) $post->post_content))) {
			return true;
		}
		return $has_form;
	}

	private function render_pattern(int $gf_form_id): string
	{
		$map = $this->map();
		if (empty($map[ $gf_form_id ])) {
			return '';
		}
		return do_blocks('<!-- wp:block {"ref":' . (int) $map[ $gf_form_id ] . '} /-->');
	}

	private function map(): array
	{
		if (null === $this->map) {
			$this->map = Importer::imported_map();
		}
		return $this->map;
	}

	/**
	 * Gravity form IDs embedded in a text.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public function gravity_ids_in(string $content): array
	{
		$ids = array();
		if (false === strpos($content, 'gravityform')) {
			return $ids;
		}
		if (preg_match_all('/\[gravityforms?\b[^\]]*\bid=["\']?(\d+)/i', $content, $m)) {
			$ids = array_merge($ids, $m[1]);
		}
		if (preg_match_all('/<!--\s+wp:gravityforms\/form\s+(\{.*?\})\s+\/?-->/s', $content, $m)) {
			foreach ($m[1] as $json) {
				$attrs = json_decode($json, true);
				if (! empty($attrs['formId'])) {
					$ids[] = $attrs['formId'];
				}
			}
		}
		return array_values(array_unique(array_map('intval', $ids)));
	}

	/**
	 * Lists all posts that embed a Gravity form.
	 *
	 * @return array<int, array{post_id:int,title:string,post_type:string,edit_link:string,forms:int[],replaceable:int,kept:int}>
	 */
	public function scan(): array
	{
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- admin tool, one query.
		$rows = $wpdb->get_results(
			"SELECT ID FROM {$wpdb->posts}
			WHERE post_status NOT IN ('trash','auto-draft','inherit')
			AND post_type NOT IN ('revision','nav_menu_item','customize_changeset','oembed_cache')
			AND (post_content LIKE '%[gravityform%' OR post_content LIKE '%wp:gravityforms/form%')"
		);

		$out = array();
		foreach ((array) $rows as $row) {
			$post = get_post((int) $row->ID);
			if (! $post) {
				continue;
			}
			$result = $this->replace_in($post->post_content, true);
			$out[]  = array(
				'post_id'     => (int) $post->ID,
				'title'       => get_the_title($post) ?: sprintf('#%d', $post->ID),
				'post_type'   => $post->post_type,
				'edit_link'   => (string) get_edit_post_link($post->ID, 'raw'),
				'forms'       => $this->gravity_ids_in($post->post_content),
				'replaceable' => $result['replaced'],
				'kept'        => $result['kept'],
			);
		}
		return $out;
	}

	/**
	 * Replaces embeds in all posts (a revision is saved first).
	 *
	 * @param bool $dry_run Only count.
	 * @return array{posts:int,replaced:int,kept:int,missing:int[]}
	 */
	public function replace(bool $dry_run = false): array
	{
		$summary = array('posts' => 0, 'replaced' => 0, 'kept' => 0, 'missing' => array());

		foreach ($this->scan() as $item) {
			$post   = get_post($item['post_id']);
			$result = $this->replace_in($post->post_content, $dry_run);

			$summary['kept']    += $result['kept'];
			$summary['missing'] = array_values(array_unique(array_merge($summary['missing'], $result['missing'])));

			if ($result['replaced'] > 0) {
				++$summary['posts'];
				$summary['replaced'] += $result['replaced'];
				if (! $dry_run) {
					wp_save_post_revision($post->ID);
					wp_update_post(
						array(
							'ID'           => $post->ID,
							'post_content' => wp_slash($result['content']),
						)
					);
				}
			}
		}

		return $summary;
	}

	/**
	 * Replaces the safe embed forms in one text.
	 *
	 * @param string $content Post content.
	 * @param bool   $dry_run Unused for the text itself; kept for symmetry.
	 * @return array{content:string,replaced:int,kept:int,missing:int[]}
	 */
	public function replace_in(string $content, bool $dry_run = false): array
	{
		$map      = $this->map();
		$replaced = 0;
		$missing  = array();

		$to_ref = function ($gf_id) use ($map, &$replaced, &$missing) {
			$gf_id = (int) $gf_id;
			if (empty($map[ $gf_id ])) {
				$missing[] = $gf_id;
				return null;
			}
			++$replaced;
			return '<!-- wp:block {"ref":' . (int) $map[ $gf_id ] . '} /-->';
		};

		// Gravity Forms block.
		$content = preg_replace_callback(
			'/<!--\s+wp:gravityforms\/form\s+(\{.*?\})\s+\/-->/s',
			function ($m) use ($to_ref) {
				$attrs = json_decode($m[1], true);
				$ref   = $to_ref($attrs['formId'] ?? 0);
				return $ref ? $ref : $m[0];
			},
			$content
		);

		// Shortcode block or a paragraph holding nothing but the shortcode.
		$content = preg_replace_callback(
			'/<!--\s+wp:(shortcode|paragraph)(?:\s+\{[^}]*\})?\s+-->\s*(?:<p>)?\s*\[gravityforms?\b[^\]]*\bid=["\']?(\d+)[^\]]*\]\s*(?:<\/p>)?\s*<!--\s+\/wp:\1\s+-->/s',
			function ($m) use ($to_ref) {
				$ref = $to_ref($m[2]);
				return $ref ? $ref : $m[0];
			},
			$content
		);

		$kept = preg_match_all('/\[gravityforms?\b[^\]]*\bid=/i', $content);

		return array(
			'content'  => $content,
			'replaced' => $replaced,
			'kept'     => (int) $kept,
			'missing'  => array_values(array_unique($missing)),
		);
	}
}
