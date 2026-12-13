<?php
/**
 * REST controller for the Gravity Forms import.
 *
 * @package StreameryForms\Controllers\Import
 */

namespace StreameryForms\Controllers\Import;

use StreameryForms\Import\GravityForms\Converter;
use StreameryForms\Import\GravityForms\Embeds;
use StreameryForms\Import\GravityForms\Importer;
use StreameryForms\Import\GravityForms\Notice;
use StreameryForms\Import\GravityForms\Source;

defined('ABSPATH') || exit;

class GravityForms
{
	/**
	 * What is there to import.
	 */
	public function status(\WP_REST_Request $request)
	{
		$forms = Source::list_from_database();

		return array(
			'success' => true,
			'data'    => array(
				'has_tables'     => Source::has_tables(),
				'gravity_active' => class_exists('GFForms'),
				'forms'          => array_map(array($this, 'with_import_state'), $forms),
			),
		);
	}

	/**
	 * Converts forms (dry run, nothing is saved).
	 *
	 * Body: source ("database"|"file"), ids (int[]), file (export JSON as text).
	 */
	public function convert(\WP_REST_Request $request)
	{
		$source = (string) $request->get_param('source');
		$ids    = array_map('absint', (array) ($request->get_param('ids') ?? array()));

		if ('file' === $source) {
			$forms = Source::parse_export((string) $request->get_param('file'));
			if (is_wp_error($forms)) {
				$forms->add_data(array('status' => 400));
				return $forms;
			}
			if (! empty($ids)) {
				$forms = array_values(
					array_filter(
						$forms,
						static function ($form) use ($ids) {
							return in_array((int) $form['id'], $ids, true);
						}
					)
				);
			}
		} else {
			$forms = Source::read_database($ids);
		}

		$plans = array();
		foreach ($forms as $form) {
			$plan            = ( new Converter($form, 'file' !== $source) )->convert();
			$plan['summary'] = $this->with_import_state(Source::summary($form));
			$plans[]         = $plan;
		}

		return array(
			'success' => true,
			'data'    => array('forms' => $plans),
		);
	}

	/**
	 * Saves one converted form.
	 *
	 * Body: plan (from convert), content (serialized blocks), force (bool).
	 */
	public function save(\WP_REST_Request $request)
	{
		$plan    = $request->get_param('plan');
		$content = (string) $request->get_param('content');

		if (! is_array($plan) || '' === $content) {
			return new \WP_Error('streamery_forms_gf_bad_request', __('Plan or content missing.', 'streamery-forms'), array('status' => 400));
		}

		$result = ( new Importer() )->save($plan, $content, (bool) $request->get_param('force'));
		if (is_wp_error($result)) {
			return $result;
		}

		Notice::mark_done();

		return array(
			'success' => true,
			'data'    => $result,
		);
	}

	/**
	 * Pages that embed a Gravity form.
	 */
	public function embeds(\WP_REST_Request $request)
	{
		return array(
			'success' => true,
			'data'    => array('posts' => Embeds::get_instance()->scan()),
		);
	}

	/**
	 * Replaces embeds with pattern references. Body: dry_run (bool).
	 */
	public function replace_embeds(\WP_REST_Request $request)
	{
		return array(
			'success' => true,
			'data'    => Embeds::get_instance()->replace((bool) $request->get_param('dry_run')),
		);
	}

	/**
	 * Hides the "Gravity Forms found" notice.
	 */
	public function dismiss(\WP_REST_Request $request)
	{
		Notice::dismiss();
		return array('success' => true);
	}

	/**
	 * Adds the pattern of an earlier import to a form summary.
	 *
	 * @param array $summary Form summary.
	 */
	private function with_import_state(array $summary): array
	{
		$pattern = Importer::find_pattern((int) $summary['id']);

		$summary['imported'] = $pattern
			? array(
				'pattern_id' => $pattern->ID,
				'title'      => $pattern->post_title,
				'edit_link'  => get_edit_post_link($pattern->ID, 'raw'),
				'modified'   => Importer::is_modified($pattern),
			)
			: null;

		return $summary;
	}
}
