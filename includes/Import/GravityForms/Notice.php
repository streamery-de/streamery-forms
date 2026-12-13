<?php
/**
 * Gravity Forms import: "forms found" notice.
 *
 * After installing Streamery Forms on a site that has Gravity Forms data, a
 * notice offers the import. It goes away once something was imported or the
 * notice was dismissed.
 *
 * @package StreameryForms\Import\GravityForms
 */

namespace StreameryForms\Import\GravityForms;

use StreameryForms\Core\Capabilities;
use StreameryForms\Traits\Base;

defined('ABSPATH') || exit;

class Notice
{
	use Base;

	const OPTION    = 'streamery_forms_gf_import_notice';
	const TRANSIENT = 'streamery_forms_gf_form_count';

	public function init()
	{
		add_action('admin_notices', array($this, 'render'));
	}

	public static function dismiss(): void
	{
		update_option(self::OPTION, 'dismissed', false);
	}

	public static function mark_done(): void
	{
		update_option(self::OPTION, 'done', false);
	}

	public function render()
	{
		if (! Capabilities::can_manage_settings() || in_array(get_option(self::OPTION), array('dismissed', 'done'), true)) {
			return;
		}

		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		if (! $screen || ! in_array($screen->id, array('dashboard', 'plugins', 'toplevel_page_streamery-forms', 'streamery-forms_page_streamery-forms-forms-usage', 'streamery-forms_page_streamery-forms-settings'), true)) {
			return;
		}

		$count = get_transient(self::TRANSIENT);
		if (false === $count) {
			$count = count(Source::list_from_database());
			set_transient(self::TRANSIENT, $count, HOUR_IN_SECONDS);
		}
		if ((int) $count <= 0) {
			return;
		}

		$url = admin_url('admin.php?page=streamery-forms-import#/import');
		printf(
			'<div class="notice notice-info is-dismissible" data-streamery-gf-notice><p><strong>%1$s</strong> %2$s</p><p><a class="button button-primary" href="%3$s">%4$s</a></p></div>',
			esc_html__('Streamery Forms:', 'streamery-forms'),
			esc_html(
				sprintf(
					/* translators: %d: number of Gravity Forms forms. */
					_n('%d Gravity Forms form found on this site. You can import it as a Streamery form.', '%d Gravity Forms forms found on this site. You can import them as Streamery forms.', (int) $count, 'streamery-forms'),
					(int) $count
				)
			),
			esc_url($url),
			esc_html__('Review and import', 'streamery-forms')
		);

		// Dismissing the notice is remembered.
		wp_print_inline_script_tag(
			sprintf(
				'document.addEventListener("click",function(e){var n=e.target.closest("[data-streamery-gf-notice] .notice-dismiss");if(!n)return;fetch(%s,{method:"POST",credentials:"same-origin",headers:{"X-WP-Nonce":%s}});});',
				wp_json_encode(rest_url(STREAMERY_FORMS_ROUTE_PREFIX . '/import/gravityforms/dismiss')),
				wp_json_encode(wp_create_nonce('wp_rest'))
			)
		);
	}
}
