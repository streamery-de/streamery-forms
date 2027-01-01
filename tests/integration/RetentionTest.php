<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Core\FormRegistry;
use StreameryForms\Core\Privacy;
use StreameryForms\Core\Retention;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Forms;

/**
 * Retention period per form with a global default.
 */
class RetentionTest extends \WP_UnitTestCase
{
	public function tear_down()
	{
		delete_option(Retention::DEFAULT_OPTION);
		update_option('timezone_string', '');
		update_option('gmt_offset', 0);
		parent::tear_down();
	}

	public function test_entries_of_removed_forms_use_the_global_period()
	{
		$orphan = $this->entry('deleted-form', 400);
		$young  = $this->entry('deleted-form', 10);

		$this->assertSame(0, (new Retention())->purge_expired_entries(), 'Nothing while the global period is "forever".');

		Retention::set_default_days(365);
		$this->form('forever-form', 0);
		$kept = $this->entry('forever-form', 400);

		$this->assertSame(1, (new Retention())->purge_expired_entries());
		$this->assertNull(Entries::find($orphan));
		$this->assertNotNull(Entries::find($young));
		$this->assertNotNull(Entries::find($kept), 'A form that keeps entries forever is not an orphan.');
	}

	public function test_uploaded_files_are_deleted_with_the_entry()
	{
		Retention::set_default_days(30);
		$this->form('file-form', null);

		$file    = $this->upload('cv.pdf');
		$foreign = $this->foreign_file();
		$entry   = $this->entry('file-form', 40, array(
			'cv'    => array(array('url' => $file['url'], 'name' => 'cv.pdf')),
			// Must never be touched: outside uploads/streamery-forms/.
			'other' => array(array('url' => $foreign['url'], 'name' => 'logo.png')),
			// Path traversal out of the folder.
			'trick' => array(array('url' => wp_upload_dir()['baseurl'] . '/streamery-forms/../2026/12/logo.png', 'name' => 'x')),
		));

		$this->assertSame(1, (new Retention())->purge_expired_entries());
		$this->assertNull(Entries::find($entry));
		$this->assertFileDoesNotExist($file['path']);
		$this->assertFileExists($foreign['path']);
	}

	public function test_privacy_erasure_deletes_uploaded_files()
	{
		$file = $this->upload('id.png');
		$this->entry('erase-form', 1, array(
			'email' => 'erase-me@example.org',
			'scan'  => array(array('url' => $file['url'], 'name' => 'id.png')),
		));

		$result = Privacy::get_instance()->erase_entries('erase-me@example.org');

		$this->assertSame(1, $result['items_removed']);
		$this->assertFileDoesNotExist($file['path']);
	}

	public function test_cutoff_uses_the_site_time_zone()
	{
		// UTC-5: local time is five hours behind UTC.
		update_option('timezone_string', 'America/New_York');
		$this->form('tz-form', 1);

		$now     = time();
		$fresh   = $this->entry_at('tz-form', wp_date('Y-m-d H:i:s', $now - 23 * HOUR_IN_SECONDS));
		$expired = $this->entry_at('tz-form', wp_date('Y-m-d H:i:s', $now - 25 * HOUR_IN_SECONDS));

		$this->assertSame(1, (new Retention())->purge_expired_entries($now));
		$this->assertNotNull(Entries::find($fresh), 'Only 23 hours old: kept.');
		$this->assertNull(Entries::find($expired));
	}

	public function test_old_rows_that_cannot_be_refreshed_use_the_global_period()
	{
		Retention::set_default_days(30);

		$form                  = new Forms();
		$form->form_identifier = 'gone-form';
		$form->post_id         = 999999;
		$form->config          = array('settings' => array('privacy' => array('retention_days' => 0)));
		$form->save();

		$old = $this->entry('gone-form', 40);

		$this->assertSame(1, (new Retention())->purge_expired_entries());
		$this->assertNull(Entries::find($old));
	}

	public function test_zero_of_a_later_index_version_keeps_entries_when_it_cannot_be_refreshed()
	{
		Retention::set_default_days(30);

		// Since index version 2 an empty period is null, so 0 is a choice.
		$form                  = new Forms();
		$form->form_identifier = 'gone-forever-form';
		$form->post_id         = 999999;
		$form->config          = array(
			'settings'      => array('privacy' => array('retention_days' => 0)),
			'index_version' => 2,
		);
		$form->save();

		$old = $this->entry('gone-forever-form', 40);

		$this->assertSame(0, (new Retention())->purge_expired_entries());
		$this->assertNotNull(Entries::find($old));
	}

	public function test_negative_period_means_global()
	{
		Retention::set_default_days(30);

		self::factory()->post->create(array(
			'post_content' => '<!-- wp:streamery-forms/form {"formId":"negative-form","formSettings":{"privacy":{"retentionDays":-5}}} --><form class="wp-block-streamery-forms-form"></form><!-- /wp:streamery-forms/form -->',
		));
		$config = FormRegistry::get_instance()->get_form_config('negative-form')['config'];

		$this->assertNull($config['settings']['privacy']['retention_days']);
		$this->assertSame(array('days' => 30, 'source' => 'global'), Retention::for_config($config));
		$this->assertSame('global', Retention::for_config(array('settings' => array('privacy' => array('retention_days' => -5))))['source']);
	}

	public function test_default_keeps_entries_forever()
	{
		$this->assertSame(0, Retention::default_days());

		$this->form('keep-form', null);
		$old = $this->entry('keep-form', 400);

		$this->assertSame(0, (new Retention())->purge_expired_entries());
		$this->assertNotNull(Entries::find($old));
	}

	public function test_forms_without_own_period_use_the_global_one()
	{
		Retention::set_default_days(365);
		$this->form('global-form', null);

		$old      = $this->entry('global-form', 400);
		$new      = $this->entry('global-form', 10);
		$delivery = $this->delivery($old);

		$this->assertSame(1, (new Retention())->purge_expired_entries());
		$this->assertNull(Entries::find($old));
		$this->assertNull(Deliveries::find($delivery), 'Deliveries go with their entry.');
		$this->assertNotNull(Entries::find($new));
	}

	public function test_own_period_wins_and_zero_keeps_forever()
	{
		Retention::set_default_days(30);
		$this->form('own-form', 365);
		$this->form('forever-form', 0);

		$kept    = $this->entry('own-form', 100);
		$expired = $this->entry('own-form', 400);
		$forever = $this->entry('forever-form', 1000);

		$this->assertSame(1, (new Retention())->purge_expired_entries());
		$this->assertNotNull(Entries::find($kept));
		$this->assertNull(Entries::find($expired));
		$this->assertNotNull(Entries::find($forever));
	}

	public function test_empty_field_in_the_block_means_global()
	{
		Retention::set_default_days(90);

		$post_id = self::factory()->post->create(array(
			'post_content' => '<!-- wp:streamery-forms/form {"formId":"block-form","formSettings":{"privacy":{"storeIp":false}}} --><form class="wp-block-streamery-forms-form"></form><!-- /wp:streamery-forms/form -->',
		));
		$config  = FormRegistry::get_instance()->get_form_config('block-form');

		$this->assertSame($post_id, $config['post_id']);
		$this->assertNull($config['config']['settings']['privacy']['retention_days']);
		$this->assertSame(array('days' => 90, 'source' => 'global'), Retention::for_config($config['config']));
	}

	public function test_rows_of_an_older_index_are_refreshed_before_purging()
	{
		Retention::set_default_days(30);

		self::factory()->post->create(array(
			'post_content' => '<!-- wp:streamery-forms/form {"formId":"legacy-form"} --><form class="wp-block-streamery-forms-form"></form><!-- /wp:streamery-forms/form -->',
		));

		// As written by 1.1.0: no index version, empty period stored as 0.
		$row    = Forms::where('form_identifier', 'legacy-form')->first();
		$config = $row->config;
		unset($config['index_version']);
		$config['settings']['privacy']['retention_days'] = 0;
		$row->config = $config;
		$row->save();

		$old = $this->entry('legacy-form', 40);

		$this->assertSame(1, (new Retention())->purge_expired_entries());
		$this->assertNull(Entries::find($old));
		$this->assertSame(FormRegistry::INDEX_VERSION, Forms::where('form_identifier', 'legacy-form')->first()->config['index_version']);
	}

	public function test_global_period_is_range_checked()
	{
		$this->assertFalse(Retention::set_default_days(-1));
		$this->assertFalse(Retention::set_default_days(Retention::MAX_DAYS + 1));
		$this->assertTrue(Retention::set_default_days(365));
		$this->assertSame(365, Retention::default_days());
	}

	public function test_global_period_over_rest()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));

		$this->assertSame(200, $this->post_days(365)->get_status());
		$this->assertSame(365, Retention::default_days());
		$this->assertSame(400, $this->post_days(99999)->get_status());

		$get = rest_do_request(new \WP_REST_Request('GET', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/settings/entry-retention'));
		$this->assertSame(365, $get->get_data()['days']);
		$this->assertSame(Retention::SUGGESTED_DAYS, $get->get_data()['suggested']);
	}

	/**
	 * @param int $days Days.
	 * @return \WP_REST_Response
	 */
	private function post_days(int $days)
	{
		$request = new \WP_REST_Request('POST', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/settings/entry-retention');
		$request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
		$request->set_header('Content-Type', 'application/json');
		$request->set_body(wp_json_encode(array('days' => $days)));

		return rest_do_request($request);
	}

	/**
	 * Index row of a form in the current format.
	 *
	 * @param string   $identifier Form identifier.
	 * @param int|null $days       Own period, null for the global one.
	 * @return void
	 */
	private function form(string $identifier, ?int $days): void
	{
		$form                  = new Forms();
		$form->form_identifier = $identifier;
		$form->post_id         = 0;
		$form->config          = array(
			'settings'      => array('privacy' => array('retention_days' => $days)),
			'index_version' => FormRegistry::INDEX_VERSION,
		);
		$form->save();
	}

	/**
	 * Entry created $age_days ago, in the site's time zone like real entries.
	 *
	 * @param string $identifier Form identifier.
	 * @param int    $age_days   Age of the entry.
	 * @param array  $data       Entry data.
	 * @return int Entry ID.
	 */
	private function entry(string $identifier, int $age_days, array $data = array('email' => 'visitor@example.org')): int
	{
		return $this->entry_at($identifier, wp_date('Y-m-d H:i:s', time() - $age_days * DAY_IN_SECONDS), $data);
	}

	/**
	 * @param string $identifier Form identifier.
	 * @param string $created    date_created (local time).
	 * @param array  $data       Entry data.
	 * @return int Entry ID.
	 */
	private function entry_at(string $identifier, string $created, array $data = array('email' => 'visitor@example.org')): int
	{
		global $wpdb;

		$entry = Entries::create(array(
			'mailbox_id'      => 1,
			'form_identifier' => $identifier,
			'data'            => $data,
			'date_created'    => $created,
		));
		$wpdb->update($wpdb->prefix . 'streamery_forms_entries', array('date_created' => $created), array('id' => $entry->id));

		return (int) $entry->id;
	}

	/**
	 * A file in uploads/streamery-forms/ as the upload route writes it.
	 *
	 * @param string $name File name.
	 * @return array{path: string, url: string, base: string}
	 */
	private function upload(string $name): array
	{
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/streamery-forms/2026/12';
		wp_mkdir_p($dir);
		$path = $dir . '/' . wp_unique_filename($dir, $name);
		file_put_contents($path, 'test'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return array(
			'path' => $path,
			'url'  => $uploads['baseurl'] . '/streamery-forms/2026/12/' . basename($path),
			'base' => $uploads['baseurl'] . '/streamery-forms/2026/12/',
		);
	}

	/**
	 * A file outside the plugin's folder.
	 *
	 * @return array{path: string, url: string}
	 */
	private function foreign_file(): array
	{
		$uploads = wp_upload_dir();
		$dir     = $uploads['basedir'] . '/2026/12';
		wp_mkdir_p($dir);
		$path = $dir . '/logo.png';
		file_put_contents($path, 'logo'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return array(
			'path' => $path,
			'url'  => $uploads['baseurl'] . '/2026/12/logo.png',
		);
	}

	/**
	 * @param int $entry_id Entry ID.
	 * @return int Delivery ID.
	 */
	private function delivery(int $entry_id): int
	{
		$delivery = Deliveries::create(array(
			'entry_id'      => $entry_id,
			'feed_id'       => 1,
			'provider_type' => 'email',
			'feed_name'     => 'Mail',
			'status'        => Deliveries::STATUS_SUCCESS,
			'context'       => array('recipient' => array('email' => 'sales@example.com')),
			'date_created'  => gmdate('Y-m-d H:i:s'),
		));

		return (int) $delivery->id;
	}
}
