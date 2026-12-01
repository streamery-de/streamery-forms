<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Core\Privacy;
use StreameryForms\Core\Retention;
use StreameryForms\Database\Migrations\RemoveWebhookLastDelivery;
use StreameryForms\Delivery\Cleanup;
use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\DeliveryAttempts;
use StreameryForms\Models\EmailLogs;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Forms;
use StreameryForms\Models\Providers;
use StreameryForms\Tests\Integration\Fixtures\TestProvider;

/**
 * Deletion with the entry, expiry of request and response, privacy tools and
 * the removal of last_delivery.
 */
class CleanupTest extends \WP_UnitTestCase
{
	private const EMAIL = 'visitor@example.org';

	/**
	 * @var int
	 */
	private $feed_id;

	public function set_up()
	{
		parent::set_up();
		TestProvider::reset();

		$feed                = new Providers();
		$feed->name          = 'Test feed';
		$feed->provider_type = TestProvider::SLUG;
		$feed->settings      = array();
		$feed->is_active     = 1;
		$feed->date_created  = current_time('mysql');
		$feed->save();
		$this->feed_id = (int) $feed->id;
	}

	public function tear_down()
	{
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(Worker::HOOK, null, Worker::GROUP);
		}
		parent::tear_down();
	}

	public function test_privacy_eraser_removes_deliveries_attempts_and_email_logs()
	{
		$gone = $this->delivered_entry(self::EMAIL);
		$kept = $this->delivered_entry('other@example.org');

		$result = (new Privacy())->erase_entries(self::EMAIL);

		$this->assertSame(1, $result['items_removed']);
		$this->assert_delivery_data($gone, 0);
		$this->assert_delivery_data($kept, 1);
	}

	public function test_privacy_exporter_includes_the_delivery()
	{
		$this->delivered_entry(self::EMAIL);

		$export = (new Privacy())->export_entries(self::EMAIL);

		$groups = array_column($export['data'], 'group_id');
		$this->assertSame(array('streamery-forms-entries', 'streamery-forms-deliveries'), $groups);

		$values = implode('|', array_column($export['data'][1]['data'], 'value'));
		$this->assertStringContainsString('203.0.113.9', $values);
		$this->assertStringContainsString('sent-payload', $values);
		// The receiver's answer is not personal data of the submitter.
		$this->assertStringNotContainsString('received-payload', $values);
	}

	public function test_retention_deletes_delivery_data_with_expired_entries()
	{
		$old = $this->delivered_entry(self::EMAIL, gmdate('Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS));
		$new = $this->delivered_entry(self::EMAIL);

		$form                  = new Forms();
		$form->form_identifier = 'cleanup-form';
		$form->config          = array('settings' => array('privacy' => array('retention_days' => 5)));
		$form->save();

		$this->assertSame(1, (new Retention())->purge_expired_entries());

		$this->assert_delivery_data($old, 0);
		$this->assert_delivery_data($new, 1);
	}

	public function test_expired_details_are_emptied_but_status_and_code_stay()
	{
		$delivery = $this->delivered_entry(self::EMAIL);

		Cleanup::purge_details(time() + 29 * DAY_IN_SECONDS);
		$this->assertNotEmpty($this->attempt_of($delivery)->request);

		Cleanup::purge_details(time() + 31 * DAY_IN_SECONDS);

		$attempt = $this->attempt_of($delivery);
		$this->assertEmpty($attempt->request);
		$this->assertEmpty($attempt->response);
		$this->assertSame('http_200', $attempt->code);
		$this->assertSame('success', Deliveries::find($delivery)->status);
	}

	public function test_zero_days_stores_no_details()
	{
		Cleanup::set_details_days(0);

		$attempt = $this->attempt_of($this->delivered_entry(self::EMAIL));

		$this->assertEmpty($attempt->request);
		$this->assertEmpty($attempt->response);
		$this->assertSame('http_200', $attempt->code);
	}

	public function test_only_offered_periods_are_accepted()
	{
		$this->assertSame(30, Cleanup::details_days());
		$this->assertFalse(Cleanup::set_details_days(14));
		$this->assertTrue(Cleanup::set_details_days(90));
		$this->assertSame(90, Cleanup::details_days());
	}

	public function test_retention_setting_over_rest()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));

		$this->assertSame(200, $this->post_retention(7)->get_status());
		$this->assertSame(7, Cleanup::details_days());
		$this->assertSame(400, $this->post_retention(14)->get_status());
		$this->assertSame(7, Cleanup::details_days());
	}

	private function post_retention(int $days)
	{
		$request = new \WP_REST_Request('POST', '/streamery-forms/v1/settings/delivery-details');
		$request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
		$request->set_header('Content-Type', 'application/json');
		$request->set_body(wp_json_encode(array('days' => $days)));

		return rest_do_request($request);
	}

	public function test_orphans_are_removed()
	{
		$delivery = $this->delivered_entry(self::EMAIL);
		Entries::where('id', Deliveries::find($delivery)->entry_id)->delete();

		Cleanup::delete_orphans();

		$this->assert_delivery_data($delivery, 0);
	}

	public function test_migration_removes_last_delivery_only()
	{
		$feed           = Providers::find($this->feed_id);
		$feed->settings = array('url' => 'https://example.com', 'last_delivery' => array('status' => 500));
		$feed->save();

		RemoveWebhookLastDelivery::up();

		$this->assertSame(array('url' => 'https://example.com'), Providers::find($this->feed_id)->settings);
	}

	/**
	 * An entry with one successful delivery and a linked e-mail log row.
	 *
	 * @param string      $email   Address in the submission.
	 * @param string|null $created Creation date of the entry.
	 * @return int Delivery ID.
	 */
	private function delivered_entry(string $email, ?string $created = null): int
	{
		$entry = Entries::create(array(
			'mailbox_id'      => 1,
			'form_identifier' => 'cleanup-form',
			'data'            => array('email' => $email),
			'date_created'    => $created ?: gmdate('Y-m-d H:i:s'),
		));
		if ($created) {
			global $wpdb;
			$wpdb->update($wpdb->prefix . 'streamery_forms_entries', array('date_created' => $created), array('id' => $entry->id));
		}

		$delivery = Deliveries::create(array(
			'entry_id'      => (int) $entry->id,
			'feed_id'       => $this->feed_id,
			'provider_type' => TestProvider::SLUG,
			'feed_name'     => 'Test feed',
			'status'        => Deliveries::STATUS_PENDING,
			'context'       => array('ip' => '203.0.113.9'),
			'date_created'  => gmdate('Y-m-d H:i:s'),
		));

		TestProvider::$next = DeliveryResult::ok('http_200', '', array('body' => 'sent-payload'), array('body' => 'received-payload'));
		Worker::get_instance()->process((int) $delivery->id, 'queue');

		EmailLogs::create(array(
			'to_email'    => $email,
			'status'      => 'sent',
			'date_sent'   => gmdate('Y-m-d H:i:s'),
			'delivery_id' => (int) $delivery->id,
		));

		return (int) $delivery->id;
	}

	private function attempt_of(int $delivery_id)
	{
		return DeliveryAttempts::where('delivery_id', $delivery_id)->first();
	}

	private function assert_delivery_data(int $delivery_id, int $expected): void
	{
		$this->assertSame($expected, Deliveries::where('id', $delivery_id)->count(), 'deliveries');
		$this->assertSame($expected, DeliveryAttempts::where('delivery_id', $delivery_id)->count(), 'attempts');
		$this->assertSame($expected, EmailLogs::where('delivery_id', $delivery_id)->count(), 'email logs');
	}
}
