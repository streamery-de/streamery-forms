<?php
/**
 * Gravity Forms import: reading forms.
 *
 * Reads forms either from the Gravity Forms tables of this site (they stay in
 * the database when Gravity Forms is deactivated) or from a Gravity Forms
 * export file (Forms → Import/Export → Export Forms). Gravity Forms itself
 * does not have to be active.
 *
 * Both sources return the same normalized shape: the form's display meta with
 * `notifications` and `confirmations` as lists.
 *
 * @package StreameryForms\Import\GravityForms
 */

namespace StreameryForms\Import\GravityForms;

defined('ABSPATH') || exit;

class Source
{
	/**
	 * Whether the Gravity Forms tables exist on this site.
	 */
	public static function has_tables(): bool
	{
		global $wpdb;

		$table = $wpdb->prefix . 'gf_form_meta';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off schema check.
		return $table === $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
	}

	/**
	 * Lists the forms in the Gravity Forms tables (without trashed forms).
	 *
	 * @return array<int, array{id:int,title:string,is_active:bool,field_count:int,entry_count:int}>
	 */
	public static function list_from_database(): array
	{
		global $wpdb;

		if (! self::has_tables()) {
			return array();
		}

		$forms = array();
		foreach (self::read_database() as $form) {
			$forms[] = self::summary($form);
		}

		return $forms;
	}

	/**
	 * Reads full forms from the Gravity Forms tables.
	 *
	 * @param int[] $ids Form IDs; empty for all forms.
	 * @return array<int, array> Normalized forms.
	 */
	public static function read_database(array $ids = array()): array
	{
		global $wpdb;

		if (! self::has_tables()) {
			return array();
		}

		$form_table = $wpdb->prefix . 'gf_form';
		$meta_table = $wpdb->prefix . 'gf_form_meta';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table names come from $wpdb->prefix.
		$rows = $wpdb->get_results(
			"SELECT f.id, f.title, f.is_active, f.is_trash, m.display_meta, m.notifications, m.confirmations
			FROM {$form_table} f INNER JOIN {$meta_table} m ON m.form_id = f.id
			WHERE f.is_trash = 0 ORDER BY f.id",
			ARRAY_A
		);
		// phpcs:enable

		$forms = array();
		foreach ((array) $rows as $row) {
			$id = (int) $row['id'];
			if (! empty($ids) && ! in_array($id, $ids, true)) {
				continue;
			}

			$form = json_decode((string) $row['display_meta'], true);
			if (! is_array($form)) {
				continue;
			}

			$form['id']            = $id;
			$form['title']         = isset($form['title']) && '' !== $form['title'] ? $form['title'] : $row['title'];
			$form['is_active']     = (bool) $row['is_active'];
			$form['notifications'] = json_decode((string) $row['notifications'], true);
			$form['confirmations'] = json_decode((string) $row['confirmations'], true);
			$form['entry_count']   = self::count_entries($id);

			$forms[] = self::normalize($form);
		}

		return $forms;
	}

	/**
	 * Parses a Gravity Forms export file.
	 *
	 * The export is a JSON object whose numeric keys hold the forms, plus a
	 * "version" key. Older exports are a plain list of forms.
	 *
	 * @param string $json File content.
	 * @return array<int, array>|\WP_Error Normalized forms.
	 */
	public static function parse_export(string $json)
	{
		$data = json_decode($json, true);

		if (! is_array($data)) {
			return new \WP_Error('streamery_forms_gf_invalid_file', __('The file is not a Gravity Forms export (invalid JSON).', 'streamery-forms'));
		}

		// A single form object instead of a list.
		if (isset($data['fields']) && is_array($data['fields'])) {
			$data = array($data);
		}

		$forms = array();
		foreach ($data as $key => $form) {
			if ('version' === $key || ! is_array($form) || ! isset($form['fields']) || ! is_array($form['fields'])) {
				continue;
			}
			$form['id']        = isset($form['id']) ? (int) $form['id'] : count($forms) + 1;
			$form['is_active'] = ! isset($form['is_active']) || (bool) $form['is_active'];
			$forms[]           = self::normalize($form);
		}

		if (empty($forms)) {
			return new \WP_Error('streamery_forms_gf_no_forms', __('The file does not contain any Gravity Forms forms.', 'streamery-forms'));
		}

		return $forms;
	}

	/**
	 * Short description of a form for lists.
	 *
	 * @param array $form Normalized form.
	 */
	public static function summary(array $form): array
	{
		$field_count = 0;
		foreach ($form['fields'] as $field) {
			if (! in_array($field['type'] ?? '', array('page', 'section', 'html'), true)) {
				++$field_count;
			}
		}

		return array(
			'id'          => (int) $form['id'],
			'title'       => (string) $form['title'],
			'is_active'   => (bool) $form['is_active'],
			'field_count' => $field_count,
			'entry_count' => isset($form['entry_count']) ? (int) $form['entry_count'] : null,
		);
	}

	/**
	 * Brings a form into one shape: fields as arrays, notifications and
	 * confirmations as lists (Gravity Forms keys them by random IDs).
	 *
	 * @param array $form Raw form.
	 */
	public static function normalize(array $form): array
	{
		$form['title']  = isset($form['title']) ? (string) $form['title'] : '';
		$form['fields'] = array_values(
			array_filter(
				array_map(
					static function ($field) {
						return is_object($field) ? (array) $field : $field;
					},
					(array) ($form['fields'] ?? array())
				),
				'is_array'
			)
		);

		foreach (array('notifications', 'confirmations') as $key) {
			$list = isset($form[ $key ]) && is_array($form[ $key ]) ? $form[ $key ] : array();
			$form[ $key ] = array_values(array_filter($list, 'is_array'));
		}

		return $form;
	}

	/**
	 * Counts the entries of a form (for the "also import entries" decision).
	 *
	 * @param int $form_id Form ID.
	 */
	private static function count_entries(int $form_id): int
	{
		global $wpdb;

		$table = $wpdb->prefix . 'gf_entry';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- schema check.
		if ($table !== $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)))) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name from $wpdb->prefix.
		return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE form_id = %d AND status = 'active'", $form_id));
	}
}
