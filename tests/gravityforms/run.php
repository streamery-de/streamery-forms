<?php
/**
 * Tests for the Gravity Forms import.
 *
 * Run inside WordPress with the plugin active:
 *   npx wp-env run cli wp eval-file wp-content/plugins/streamery-forms/tests/gravityforms/run.php
 *
 * Covers the converter (field mapping, conditions, notifications,
 * confirmations), reading Gravity Forms tables, saving (pattern, feeds,
 * re-import, edited patterns) and embed replacement. It creates temporary
 * Gravity Forms tables and removes everything it created at the end.
 *
 * Exits with code 1 if a check fails.
 *
 * @package StreameryForms
 */

use StreameryForms\Import\GravityForms\Converter;
use StreameryForms\Import\GravityForms\Embeds;
use StreameryForms\Import\GravityForms\Importer;
use StreameryForms\Import\GravityForms\Source;
use StreameryForms\Models\Providers;

defined('ABSPATH') || exit;

$GLOBALS['sf_gf_failures'] = 0;
$GLOBALS['sf_gf_checks']   = 0;

function sf_gf_check($condition, string $message): void
{
	++$GLOBALS['sf_gf_checks'];
	if ($condition) {
		return;
	}
	++$GLOBALS['sf_gf_failures'];
	WP_CLI::warning('FAIL: ' . $message);
}

/** Depth-first list of blocks in a tree. */
function sf_gf_flatten(array $nodes): array
{
	$out = array();
	foreach ($nodes as $node) {
		$out[] = $node;
		$out   = array_merge($out, sf_gf_flatten($node['innerBlocks'] ?? array()));
	}
	return $out;
}

function sf_gf_find(array $nodes, string $name, ?string $field_name = null): ?array
{
	foreach (sf_gf_flatten($nodes) as $node) {
		if ($node['name'] === $name && (null === $field_name || ($node['attributes']['name'] ?? null) === $field_name)) {
			return $node;
		}
	}
	return null;
}

function sf_gf_report_has(array $plan, string $level, string $needle): bool
{
	foreach ($plan['report'] as $line) {
		if ($line['level'] === $level && false !== stripos($line['subject'] . ' ' . $line['message'], $needle)) {
			return true;
		}
	}
	return false;
}

/** PHP stand-in for the browser serialization: fine for testing the save step. */
function sf_gf_to_parsed(array $node): array
{
	$inner = array_map('sf_gf_to_parsed', $node['innerBlocks'] ?? array());
	$open  = '<div data-test-block="' . esc_attr($node['name']) . '">';
	return array(
		'blockName'    => $node['name'],
		'attrs'        => $node['attributes'] ?? array(),
		'innerBlocks'  => $inner,
		'innerHTML'    => $open . '</div>',
		'innerContent' => array_merge(array($open), array_fill(0, count($inner), null), array('</div>')),
	);
}

// The save tests create and delete the pattern of form 3: never touch a real one.
if (Importer::find_pattern(3) || Importer::find_pattern(7)) {
	WP_CLI::error('Gravity form 3 or 7 is already imported on this site. Delete those patterns (and their feeds) or use a clean site.');
}

$json  = file_get_contents(__DIR__ . '/fixtures/export.json');
$forms = Source::parse_export($json);

/* ---------------------------------------------------------------- Source */

sf_gf_check(! is_wp_error($forms) && 2 === count($forms), 'export with two forms is parsed');
sf_gf_check(is_wp_error(Source::parse_export('nope')), 'invalid JSON is rejected');
sf_gf_check(is_wp_error(Source::parse_export('{"version":"2.8"}')), 'export without forms is rejected');

$single = Source::parse_export(wp_json_encode(json_decode($json, true)['1']));
sf_gf_check(! is_wp_error($single) && 1 === count($single) && 7 === (int) $single[0]['id'], 'a single form object is accepted');

$contact = $forms[0];
$wizard  = $forms[1];
sf_gf_check(is_array($contact['notifications']) && 5 === count($contact['notifications']), 'notifications become a list');

/* ------------------------------------------------------- Converter: form 3 */

$plan  = ( new Converter($contact, false) )->convert();
$tree  = $plan['blocks'];
$form  = $tree[0];
$attrs = $form['attributes'];

sf_gf_check('gf-3-kontakt-baustoffe' === $plan['form_identifier'], 'form identifier is gf-<id>-<slug>: ' . $plan['form_identifier']);
sf_gf_check('streamery-forms/form' === $form['name'] && 'Kontakt Baustoffe' === $attrs['formTitle'], 'root is the form block with the title');
sf_gf_check('Danke, ! Wir melden uns.' === $attrs['successMessage'], 'merge tags are removed from the confirmation: ' . ($attrs['successMessage'] ?? ''));
sf_gf_check(sf_gf_report_has($plan, Converter::SKIPPED, 'Conditional confirmations'), 'extra confirmation is reported');

$first = sf_gf_find($tree, 'streamery-forms/input', 'vorname');
$last  = sf_gf_find($tree, 'streamery-forms/input', 'nachname');
sf_gf_check($first && $last && ! sf_gf_find($tree, 'streamery-forms/input', 'anrede'), 'name field becomes visible parts only');
sf_gf_check($first && true === $first['attributes']['required'] && 'sf-gf3-1-3' === $first['attributes']['id'] && true === $first['attributes']['useCustomId'], 'name part keeps required and gets a custom id');

$email = sf_gf_find($tree, 'streamery-forms/input', 'e-mail');
sf_gf_check($email && 'email' === $email['attributes']['type'] && true === $email['attributes']['isPrimaryMail'], 'first e-mail field is primary mail');

$phone = sf_gf_find($tree, 'streamery-forms/input', 'telefon');
sf_gf_check($phone && 'tel' === $phone['attributes']['type'] && 'half first' === $phone['attributes']['className'] && 'Für Rückfragen' === $phone['attributes']['help'], 'phone: type tel, css class, description as help');

$inputs = array_values(
	array_map(
		static function ($n) {
			return $n['attributes']['name'];
		},
		array_filter(
			sf_gf_flatten($tree),
			static function ($n) {
				return 'streamery-forms/input' === $n['name'];
			}
		)
	)
);
$street = array_search('strasse-und-hausnummer', $inputs, true);
sf_gf_check(false !== $street && array_slice($inputs, $street, 3) === array('strasse-und-hausnummer', 'plz', 'ort'), 'address in German order: ' . implode(',', $inputs));

$select = sf_gf_find($tree, 'streamery-forms/select', 'anliegen');
sf_gf_check($select && 3 === count($select['attributes']['options']) && 'angebot' === $select['attributes']['defaultValue'], 'select options and preselection');

$textarea = sf_gf_find($tree, 'streamery-forms/textarea', 'lieferhinweis');
sf_gf_check(
	$textarea && 3 === $textarea['attributes']['rows']
	&& array('logic' => 'and', 'conditions' => array(array('sourceFieldName' => 'anliegen', 'operator' => 'equals', 'value' => 'lieferung'))) === $textarea['attributes']['conditionalShow'],
	'show-if condition'
);

$checkbox = sf_gf_find($tree, 'streamery-forms/checkbox', 'interessen');
sf_gf_check(
	$checkbox && array('logic' => 'and', 'conditions' => array(array('sourceFieldName' => 'anliegen', 'operator' => 'notEquals', 'value' => 'reklamation'))) === ($checkbox['attributes']['conditionalShow'] ?? null),
	'hide-if-any is turned into show-if-all with negated rules'
);

$number = sf_gf_find($tree, 'streamery-forms/input', 'menge');
sf_gf_check($number && ! isset($number['attributes']['conditionalShow']) && sf_gf_report_has($plan, Converter::APPROX, 'operator not supported'), 'unsupported operator: field always shown and reported');

$file = sf_gf_find($tree, 'streamery-forms/file', 'plaene');
sf_gf_check($file && '.pdf,.jpg,.png' === $file['attributes']['acceptTypes'] && 3 === $file['attributes']['maxFiles'] && true === $file['attributes']['multiple'], 'file upload settings');

sf_gf_check(! sf_gf_find($tree, 'streamery-forms/input', 'quelle') && sf_gf_report_has($plan, Converter::SKIPPED, 'Hidden fields'), 'hidden field skipped and reported');
sf_gf_check(sf_gf_report_has($plan, Converter::SKIPPED, '"list"'), 'list field reported as unsupported');
sf_gf_check(! sf_gf_find($tree, 'streamery-forms/input', 'intern'), 'administrative field skipped');

$consent = sf_gf_find($tree, 'streamery-forms/checkbox', 'datenschutz');
sf_gf_check($consent && true === $consent['attributes']['isConsent'] && 'agreed' === $consent['attributes']['options'][0]['value'] && 'Ich stimme der Datenschutzerklärung zu.' === $consent['attributes']['options'][0]['label'], 'consent checkbox');

sf_gf_check((bool) sf_gf_find($tree, 'core/heading') && (bool) sf_gf_find($tree, 'core/paragraph'), 'section and HTML become heading and paragraph');
sf_gf_check((bool) sf_gf_find($tree, 'streamery-forms/captcha'), 'captcha block');
sf_gf_check((bool) sf_gf_find($tree, 'streamery-forms/honeypot'), 'honeypot always added');
$submit = sf_gf_find($tree, 'streamery-forms/submit');
sf_gf_check($submit && 'Anfrage senden' === $submit['attributes']['label'], 'submit label from the form button');

/* Feeds: n1 → 2 addresses, n2 → field, n3 → 2 routes (third has unsupported operator), n4 inactive, n5 other event. */
$feeds = $plan['feeds'];
$to    = array_map(
	static function ($f) {
		return $f['settings']['to_email'];
	},
	$feeds
);
sf_gf_check(5 === count($feeds), 'five e-mail feeds: ' . implode(', ', $to));
sf_gf_check(in_array(get_option('admin_email'), $to, true) && in_array('verkauf@example.org', $to, true), '{admin_email} and a second address become separate feeds');
sf_gf_check(in_array('{e-mail}', $to, true), 'field recipient becomes a placeholder');
sf_gf_check('Neue Anfrage von {vorname} {nachname}' === $feeds[0]['settings']['subject'], 'merge tags in subject: ' . $feeds[0]['settings']['subject']);
sf_gf_check(false !== strpos($feeds[0]['settings']['body'], 'Name: {vorname} {nachname}') && false !== strpos($feeds[0]['settings']['body'], '{date}'), 'parent merge tag and date in body');
sf_gf_check(sf_gf_report_has($plan, Converter::APPROX, '{entry_url}'), 'unknown merge tag reported');
sf_gf_check(sf_gf_report_has($plan, Converter::APPROX, 'Reply-To'), 'reply-to reported');
$routes = array_values(
	array_filter(
		$feeds,
		static function ($f) {
			return 'Routing' === $f['name'];
		}
	)
);
sf_gf_check(2 === count($routes) && 'reklamation@example.org' === $routes[0]['settings']['to_email'] && 'equals' === $routes[0]['conditional_show']['conditions'][0]['operator'], 'routing becomes feeds with conditions');
sf_gf_check(sf_gf_report_has($plan, Converter::SKIPPED, 'inactive') && sf_gf_report_has($plan, Converter::SKIPPED, 'complete_payment'), 'inactive notification and other event reported');

/* ------------------------------------------------------- Converter: form 7 */

$plan7 = ( new Converter($wizard, true) )->convert();
$tree7 = $plan7['blocks'];
$steps = array_values(
	array_filter(
		$tree7[0]['innerBlocks'],
		static function ($n) {
			return 'streamery-forms/step' === $n['name'];
		}
	)
);
sf_gf_check('streamery-forms/progress' === $tree7[0]['innerBlocks'][0]['name'], 'multi-page form starts with progress');
sf_gf_check(2 === count($steps) && 'Kontakt' === $steps[0]['attributes']['title'] && 'Termin' === $steps[1]['attributes']['title'], 'pages become titled steps');
sf_gf_check(isset($steps[1]['attributes']['conditionalShow']) && 'ja' === $steps[1]['attributes']['conditionalShow']['conditions'][0]['value'], 'page condition goes to the step');
$nav1 = sf_gf_find($steps[0]['innerBlocks'], 'streamery-forms/step-navigation');
$nav2 = sf_gf_find($steps[1]['innerBlocks'], 'streamery-forms/step-navigation');
sf_gf_check($nav1 && 'Weiter zum Termin' === $nav1['attributes']['nextLabel'] && false === $nav1['attributes']['showPrev'], 'first step navigation');
sf_gf_check($nav2 && 'Zurück zum Kontakt' === $nav2['attributes']['prevLabel'] && 'Absenden' === $nav2['attributes']['submitLabel'], 'last step navigation');
sf_gf_check((bool) sf_gf_find($steps[1]['innerBlocks'], 'streamery-forms/save-progress') && (bool) sf_gf_find($steps[1]['innerBlocks'], 'streamery-forms/honeypot'), 'save & continue and honeypot on the last step');
$name = sf_gf_find($tree7, 'streamery-forms/input', 'name');
sf_gf_check($name && true === $name['attributes']['hideLabel'], 'hidden label');
sf_gf_check((bool) sf_gf_find($tree7, 'streamery-forms/input', 'name-2'), 'duplicate labels get unique names');
$radio = sf_gf_find($tree7, 'streamery-forms/radio');
sf_gf_check($radio && true === $radio['attributes']['allowCustomOption'], 'radio with "other"');
$date = sf_gf_find($tree7, 'streamery-forms/date-time', 'datum');
sf_gf_check($date && 'date' === $date['attributes']['mode'] && ! isset($date['attributes']['placeholder']), 'date field');
sf_gf_check(empty($plan7['feeds']) && sf_gf_report_has($plan7, Converter::APPROX, 'only go to the inbox'), 'no notifications reported');
sf_gf_check(! isset($tree7[0]['attributes']['redirectUrl']) && sf_gf_report_has($plan7, Converter::APPROX, 'not on this site'), 'missing confirmation page reported');

/* ------------------------------------------------------ Database source */

global $wpdb;
$created_tables = false;
if (! Source::has_tables()) {
	$created_tables = true;
	$wpdb->query("CREATE TABLE {$wpdb->prefix}gf_form (id mediumint unsigned NOT NULL AUTO_INCREMENT, title varchar(150) NOT NULL, is_active tinyint(1) NOT NULL DEFAULT 1, is_trash tinyint(1) NOT NULL DEFAULT 0, PRIMARY KEY (id))");
	$wpdb->query("CREATE TABLE {$wpdb->prefix}gf_form_meta (form_id mediumint unsigned NOT NULL, display_meta longtext, entries_grid_meta longtext, confirmations longtext, notifications longtext, PRIMARY KEY (form_id))");
	$wpdb->query("CREATE TABLE {$wpdb->prefix}gf_entry (id int unsigned NOT NULL AUTO_INCREMENT, form_id mediumint unsigned NOT NULL, status varchar(20) NOT NULL DEFAULT 'active', PRIMARY KEY (id))");

	$raw = json_decode($json, true);
	foreach (array($raw['0'], $raw['1']) as $i => $f) {
		$notifications = $f['notifications'];
		$confirmations = $f['confirmations'];
		unset($f['notifications'], $f['confirmations']);
		$wpdb->insert($wpdb->prefix . 'gf_form', array('id' => $f['id'], 'title' => $f['title']));
		$wpdb->insert(
			$wpdb->prefix . 'gf_form_meta',
			array(
				'form_id'       => $f['id'],
				'display_meta'  => wp_json_encode($f),
				'notifications' => wp_json_encode($notifications),
				'confirmations' => wp_json_encode($confirmations),
			)
		);
	}
	$wpdb->insert($wpdb->prefix . 'gf_form', array('id' => 9, 'title' => 'Gelöscht', 'is_trash' => 1));
	$wpdb->insert($wpdb->prefix . 'gf_form_meta', array('form_id' => 9, 'display_meta' => '{"id":9,"title":"Gelöscht","fields":[]}'));
	$wpdb->insert($wpdb->prefix . 'gf_entry', array('form_id' => 3));
	$wpdb->insert($wpdb->prefix . 'gf_entry', array('form_id' => 3));
	$wpdb->insert($wpdb->prefix . 'gf_entry', array('form_id' => 3, 'status' => 'trash'));
}

$list = Source::list_from_database();
sf_gf_check($created_tables ? 2 === count($list) : true, 'trashed forms are not listed');
if ($created_tables) {
	sf_gf_check(2 === $list[0]['entry_count'] && 3 === $list[0]['id'], 'active entries are counted');
	$db = Source::read_database(array(3));
	sf_gf_check(1 === count($db) && 5 === count($db[0]['notifications']) && 'Anfrage senden' === $db[0]['button']['text'], 'read_database returns the form with notifications');
	$db_plan = ( new Converter($db[0], true) )->convert();
	sf_gf_check(sf_gf_report_has($db_plan, Converter::SKIPPED, '2 entries'), 'entry count reported');
}

/* ------------------------------------------------------------- Importer */

$created_posts = array();
$old_feed_ids  = array();
$importer      = new Importer();
$content       = serialize_blocks(array_map('sf_gf_to_parsed', $tree));


$result = $importer->save($plan, $content);
sf_gf_check(is_array($result) && 'created' === $result['status'] && 5 === $result['feeds'], 'save creates pattern and five feeds');

if (is_array($result) && ! empty($result['pattern_id'])) {
	$pattern_id      = $result['pattern_id'];
	$created_posts[] = $pattern_id;
	$pattern         = get_post($pattern_id);
	$parsed          = parse_blocks($pattern->post_content);
	$form_attrs      = $parsed[0]['attrs'];
	$feed_ids        = get_post_meta($pattern_id, Importer::META_FEEDS, true);
	$old_feed_ids    = $feed_ids;

	sf_gf_check('wp_block' === $pattern->post_type && 'gravityforms:3' === get_post_meta($pattern_id, Importer::META_SOURCE, true), 'pattern with source meta');
	sf_gf_check($form_attrs['providerIds'] === $feed_ids && 5 === count($feed_ids), 'feed ids written into the form block');
	sf_gf_check(2 === count($form_attrs['providerOverrides'] ?? array()), 'routing conditions written as provider overrides');
	$feed = Providers::find($feed_ids[0]);
	sf_gf_check($feed && 'email' === $feed->provider_type && 'gf-3-kontakt-baustoffe' === $feed->form_identifier, 'feed is an e-mail provider for the form');

	// Re-import replaces feeds and keeps the pattern.
	$again = $importer->save($plan, $content);
	sf_gf_check(is_array($again) && 'updated' === $again['status'] && $again['pattern_id'] === $pattern_id, 're-import updates the same pattern');
	sf_gf_check(0 === Providers::whereIn('id', $old_feed_ids)->count(), 'old feeds removed on re-import');

	// Edited patterns are skipped unless forced.
	wp_update_post(array('ID' => $pattern_id, 'post_content' => get_post($pattern_id)->post_content . "\n<!-- edited -->"));
	$skipped = $importer->save($plan, $content);
	sf_gf_check(is_array($skipped) && 'skipped_modified' === $skipped['status'], 'edited pattern is skipped');
	$forced = $importer->save($plan, $content, true);
	sf_gf_check(is_array($forced) && 'updated' === $forced['status'], 'force overwrites an edited pattern');

	/* ------------------------------------------------------------ Embeds */

	$page_id         = wp_insert_post(
		array(
			'post_type'    => 'page',
			'post_status'  => 'draft',
			'post_title'   => 'GF embed test',
			'post_content' => "<!-- wp:gravityforms/form {\"formId\":\"3\",\"title\":false} /-->\n\n<!-- wp:shortcode -->\n[gravityform id=\"3\" title=\"false\"]\n<!-- /wp:shortcode -->\n\n<!-- wp:paragraph -->\n<p>[gravityform id=3]</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Text davor [gravityform id=\"3\"] und danach</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:shortcode -->\n[gravityform id=\"42\"]\n<!-- /wp:shortcode -->",
		)
	);
	$created_posts[] = $page_id;

	$embeds = new Embeds();
	$ids    = $embeds->gravity_ids_in(get_post($page_id)->post_content);
	sort($ids);
	sf_gf_check(array(3, 42) === $ids, 'embedded form IDs found');

	$replaced = $embeds->replace_in(get_post($page_id)->post_content);
	sf_gf_check(3 === $replaced['replaced'], 'block, shortcode block and shortcode-only paragraph replaced: ' . $replaced['replaced']);
	sf_gf_check(2 === $replaced['kept'] && array(42) === $replaced['missing'], 'inline shortcode and unknown form kept');
	sf_gf_check(3 === substr_count($replaced['content'], '<!-- wp:block {"ref":' . $pattern_id . '} /-->'), 'pattern references inserted');

	$rendered = $embeds->shortcode(array('id' => 3));
	sf_gf_check(false !== strpos($rendered, 'data-test-block="streamery-forms/form"') && false !== strpos(do_shortcode('[gravityform id="3" title="false"]'), 'data-test-block'), 'shortcode renders the imported pattern');
	sf_gf_check('' === $embeds->shortcode(array('id' => 42)), 'shortcode for a form that was not imported renders nothing');
}

/* -------------------------------------------------------------- Cleanup */

foreach ($created_posts as $post_id) {
	$ids = (array) get_post_meta($post_id, Importer::META_FEEDS, true);
	if ($ids) {
		Providers::whereIn('id', array_map('absint', $ids))->delete();
	}
	wp_delete_post($post_id, true);
}
if ($created_tables) {
	$wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}gf_form, {$wpdb->prefix}gf_form_meta, {$wpdb->prefix}gf_entry");
}

if ($GLOBALS['sf_gf_failures'] > 0) {
	WP_CLI::error(sprintf('%d of %d checks failed.', $GLOBALS['sf_gf_failures'], $GLOBALS['sf_gf_checks']));
}
WP_CLI::success(sprintf('All %d checks passed.', $GLOBALS['sf_gf_checks']));
