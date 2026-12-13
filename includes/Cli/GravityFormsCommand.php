<?php
/**
 * WP-CLI: Gravity Forms import.
 *
 * @package StreameryForms\Cli
 */

namespace StreameryForms\Cli;

use StreameryForms\Import\GravityForms\Converter;
use StreameryForms\Import\GravityForms\Embeds;
use StreameryForms\Import\GravityForms\Importer;
use StreameryForms\Import\GravityForms\Source;

defined('ABSPATH') || exit;

/**
 * Lists Gravity Forms forms, shows what an import would do and replaces
 * embedded forms.
 *
 * The import itself runs in the admin (Streamery Forms → Import): the form
 * blocks are saved by the block editor code in the browser, so their HTML is
 * exactly what the editor would write.
 */
class GravityFormsCommand
{
	/**
	 * Lists the Gravity Forms forms and whether they were imported.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<file>]
	 * : Gravity Forms export file (JSON) instead of this site's tables.
	 *
	 * [--format=<format>]
	 * : table, json or csv. Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp streamery-forms import gravityforms list
	 *     wp streamery-forms import gravityforms list --file=gravityforms-export.json
	 *
	 * @subcommand list
	 */
	public function list_($args, $assoc)
	{
		$forms = $this->load($assoc);
		$rows  = array();
		foreach ($forms as $form) {
			$summary = Source::summary($form);
			$pattern = Importer::find_pattern((int) $form['id']);
			$rows[]  = array(
				'id'       => $summary['id'],
				'title'    => $summary['title'],
				'fields'   => $summary['field_count'],
				'entries'  => null === $summary['entry_count'] ? '–' : $summary['entry_count'],
				'imported' => $pattern ? ('#' . $pattern->ID . (Importer::is_modified($pattern) ? ' (edited)' : '')) : '–',
			);
		}

		\WP_CLI\Utils\format_items($assoc['format'] ?? 'table', $rows, array('id', 'title', 'fields', 'entries', 'imported'));
	}

	/**
	 * Shows the import report without saving anything.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<file>]
	 * : Gravity Forms export file (JSON) instead of this site's tables.
	 *
	 * [--form=<ids>]
	 * : Comma-separated Gravity form IDs. Default: all.
	 *
	 * [--format=<format>]
	 * : table or json (json includes the block tree). Default: table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp streamery-forms import gravityforms report --form=3
	 */
	public function report($args, $assoc)
	{
		$from_file = ! empty($assoc['file']);
		$plans     = array();

		foreach ($this->load($assoc) as $form) {
			$plans[] = ( new Converter($form, ! $from_file) )->convert();
		}

		if ('json' === ($assoc['format'] ?? 'table')) {
			\WP_CLI::line(wp_json_encode($plans, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
			return;
		}

		$labels = array(
			Converter::OK      => 'ok',
			Converter::APPROX  => 'approximated',
			Converter::SKIPPED => 'left out',
		);

		foreach ($plans as $plan) {
			\WP_CLI::line('');
			\WP_CLI::line(\WP_CLI::colorize(sprintf('%%B#%d %s%%n  → %s, %d e-mail feed(s)', $plan['source_id'], $plan['title'], $plan['form_identifier'], count($plan['feeds']))));
			$rows = array();
			foreach ($plan['report'] as $line) {
				$rows[] = array(
					'result'  => $labels[ $line['level'] ],
					'subject' => $line['subject'],
					'message' => $line['message'],
				);
			}
			\WP_CLI\Utils\format_items('table', $rows, array('result', 'subject', 'message'));
		}

		\WP_CLI::line('');
		\WP_CLI::line('To import, open Streamery Forms → Import in the admin.');
	}

	/**
	 * Replaces embedded Gravity forms with the imported patterns.
	 *
	 * Gravity Forms blocks, shortcode blocks and paragraphs that only hold
	 * the shortcode become pattern references. Other shortcodes stay; while
	 * Gravity Forms is inactive, Streamery Forms renders them.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only count.
	 *
	 * @subcommand replace-embeds
	 */
	public function replace_embeds($args, $assoc)
	{
		$dry    = ! empty($assoc['dry-run']);
		$result = Embeds::get_instance()->replace($dry);

		\WP_CLI::log(sprintf('%s %d embed(s) in %d post(s); %d shortcode(s) kept.', $dry ? 'Would replace' : 'Replaced', $result['replaced'], $result['posts'], $result['kept']));
		if (! empty($result['missing'])) {
			\WP_CLI::warning('Not imported yet: Gravity form(s) ' . implode(', ', $result['missing']));
		}
	}

	/**
	 * @param array $assoc CLI options.
	 * @return array Normalized forms.
	 */
	private function load(array $assoc): array
	{
		$ids = array();
		if (! empty($assoc['form'])) {
			$ids = array_map('absint', explode(',', (string) $assoc['form']));
		}

		if (! empty($assoc['file'])) {
			$file = (string) $assoc['file'];
			if (! is_readable($file)) {
				\WP_CLI::error("Cannot read {$file}.");
			}
			$forms = Source::parse_export((string) file_get_contents($file)); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local CLI file.
			if (is_wp_error($forms)) {
				\WP_CLI::error($forms->get_error_message());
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
			return $forms;
		}

		if (! Source::has_tables()) {
			\WP_CLI::error('No Gravity Forms tables on this site. Use --file=<export.json>.');
		}

		return Source::read_database($ids);
	}
}
