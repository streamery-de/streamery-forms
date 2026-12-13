<?php
/**
 * Seeds Gravity Forms tables and a page with embeds from the test fixture,
 * for trying the import by hand on a local site (wp-env). Never run it on a
 * real site.
 *
 *   npx wp-env run cli wp eval-file wp-content/plugins/streamery-forms/tests/gravityforms/seed.php
 *   npx wp-env run cli wp eval-file wp-content/plugins/streamery-forms/tests/gravityforms/seed.php clean
 *
 * @package StreameryForms
 */

defined('ABSPATH') || exit;

if ('local' !== wp_get_environment_type()) {
	WP_CLI::error('Only for local sites (WP_ENVIRONMENT_TYPE=local).');
}

global $wpdb;
$p = $wpdb->prefix;

if (isset($args[0]) && 'clean' === $args[0]) {
	$wpdb->query("DROP TABLE IF EXISTS {$p}gf_form, {$p}gf_form_meta, {$p}gf_entry");
	foreach (get_posts(array('post_type' => 'page', 'title' => 'Gravity embeds (test)', 'post_status' => 'any', 'numberposts' => -1)) as $page) {
		wp_delete_post($page->ID, true);
	}
	delete_option('streamery_forms_gf_import_notice');
	delete_transient('streamery_forms_gf_form_count');
	WP_CLI::success('Removed seeded Gravity Forms data.');
	return;
}

$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}gf_form (id mediumint unsigned NOT NULL AUTO_INCREMENT, title varchar(150) NOT NULL, is_active tinyint(1) NOT NULL DEFAULT 1, is_trash tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}gf_form_meta (form_id mediumint unsigned NOT NULL, display_meta longtext, entries_grid_meta longtext, confirmations longtext, notifications longtext, PRIMARY KEY (form_id))");
$wpdb->query("CREATE TABLE IF NOT EXISTS {$p}gf_entry (id int unsigned NOT NULL AUTO_INCREMENT, form_id mediumint unsigned NOT NULL, status varchar(20) NOT NULL DEFAULT 'active', PRIMARY KEY (id))");

$raw = json_decode(file_get_contents(__DIR__ . '/fixtures/export.json'), true);
unset($raw['version']);
foreach ($raw as $form) {
	$notifications = $form['notifications'];
	$confirmations = $form['confirmations'];
	unset($form['notifications'], $form['confirmations']);
	$wpdb->replace($p . 'gf_form', array('id' => $form['id'], 'title' => $form['title']));
	$wpdb->replace(
		$p . 'gf_form_meta',
		array(
			'form_id'       => $form['id'],
			'display_meta'  => wp_json_encode($form),
			'notifications' => wp_json_encode($notifications),
			'confirmations' => wp_json_encode($confirmations),
		)
	);
}
$wpdb->insert($p . 'gf_entry', array('form_id' => 3));

delete_option('streamery_forms_gf_import_notice');
delete_transient('streamery_forms_gf_form_count');

$page_id = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_title'   => 'Gravity embeds (test)',
		'post_content' => "<!-- wp:paragraph -->\n<p>Block:</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:gravityforms/form {\"formId\":\"3\",\"title\":false} /-->\n\n<!-- wp:paragraph -->\n<p>Inline: [gravityform id=\"7\" title=\"false\"]</p>\n<!-- /wp:paragraph -->",
	)
);

WP_CLI::success("Seeded Gravity Forms forms 3 and 7 and page #{$page_id}.");
