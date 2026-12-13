<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Core\FormRegistry;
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
		parent::tear_down();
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
	 * @param string $identifier Form identifier.
	 * @param int    $age_days   Age of the entry.
	 * @return int Entry ID.
	 */
	private function entry(string $identifier, int $age_days): int
	{
		global $wpdb;

		$created = gmdate('Y-m-d H:i:s', time() - $age_days * DAY_IN_SECONDS);
		$entry   = Entries::create(array(
			'mailbox_id'      => 1,
			'form_identifier' => $identifier,
			'data'            => array('email' => 'visitor@example.org'),
			'date_created'    => $created,
		));
		$wpdb->update($wpdb->prefix . 'streamery_forms_entries', array('date_created' => $created), array('id' => $entry->id));

		return (int) $entry->id;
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
