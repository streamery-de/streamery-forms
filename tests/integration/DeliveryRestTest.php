<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Delivery\Overview;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Providers;
use StreameryForms\Tests\Integration\Fixtures\TestProvider;

/**
 * Inbox REST endpoints of the deliveries, list filter and figures.
 */
class DeliveryRestTest extends \WP_UnitTestCase
{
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

		$this->log_in('administrator');
	}

	public function tear_down()
	{
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(Worker::HOOK, null, Worker::GROUP);
		}
		parent::tear_down();
	}

	public function test_lists_deliveries_with_attempts_and_details()
	{
		$delivery = $this->failed_delivery();

		$response = $this->call('GET', 'entries/' . $delivery->entry_id . '/deliveries');

		$this->assertSame(200, $response->get_status());
		$item = $response->get_data()['data'][0];
		$this->assertSame('failed', $item['status']);
		$this->assertTrue($item['can_retry']);
		$this->assertSame('http_400', $item['attempts_log'][0]['code']);
		$this->assertSame(array('url' => 'https://example.com'), $item['attempts_log'][0]['request']);
		$this->assertStringEndsWith('Z', $item['attempts_log'][0]['started_at']);
	}

	public function test_editor_sees_the_status_but_not_request_and_response()
	{
		$delivery = $this->failed_delivery();
		$this->log_in('editor');

		$item = $this->call('GET', 'entries/' . $delivery->entry_id . '/deliveries')->get_data()['data'][0];

		$this->assertArrayNotHasKey('request', $item['attempts_log'][0]);
		$this->assertArrayNotHasKey('response', $item['attempts_log'][0]);
	}

	public function test_visitors_and_subscribers_are_refused()
	{
		$delivery = $this->failed_delivery();
		$routes   = array(
			array('GET', 'entries/' . $delivery->entry_id . '/deliveries'),
			array('POST', 'deliveries/' . $delivery->id . '/retry'),
			array('POST', 'entries/' . $delivery->entry_id . '/deliveries/retry-failed'),
		);

		foreach (array('', 'subscriber') as $role) {
			$this->log_in($role);
			foreach ($routes as $route) {
				$this->assertContains($this->call($route[0], $route[1])->get_status(), array(401, 403), $role . ' ' . $route[1]);
			}
		}
		$this->assertCount(1, TestProvider::$calls, 'Only the initial attempt ran.');
	}

	public function test_retry_requires_the_nonce()
	{
		$delivery = $this->failed_delivery();

		$this->assertSame(403, $this->call('POST', 'deliveries/' . $delivery->id . '/retry', false)->get_status());
		$this->assertSame(403, $this->call('POST', 'entries/' . $delivery->entry_id . '/deliveries/retry-failed', false)->get_status());
		$this->assertCount(1, TestProvider::$calls);
	}

	public function test_retry_sends_an_exhausted_delivery_exactly_once_more()
	{
		$delivery = $this->failed_delivery();
		global $wpdb;
		$wpdb->update($wpdb->prefix . 'streamery_forms_deliveries', array('max_attempts' => 1), array('id' => $delivery->id));

		TestProvider::$next = DeliveryResult::retry('http_503', 'down');
		$response           = $this->call('POST', 'deliveries/' . $delivery->id . '/retry');

		$this->assertSame(200, $response->get_status());
		$item = $response->get_data()['data'][0];
		$this->assertSame('failed', $item['status']);
		$this->assertSame(2, $item['attempts']);
		$this->assertSame(2, $item['max_attempts']);
		$this->assertSame('manual', $item['attempts_log'][1]['dispatch']);
	}

	public function test_retry_succeeds_and_clears_the_failure()
	{
		$delivery = $this->failed_delivery();
		$this->assertSame(1, Overview::failed_entry_count());

		TestProvider::$next = DeliveryResult::ok();
		$item               = $this->call('POST', 'deliveries/' . $delivery->id . '/retry')->get_data()['data'][0];

		$this->assertSame('success', $item['status']);
		$this->assertSame(0, Overview::failed_entry_count());
	}

	public function test_a_running_or_skipped_delivery_is_not_sent_again()
	{
		$delivery = $this->failed_delivery();

		foreach (array('running', 'skipped') as $status) {
			global $wpdb;
			$wpdb->update($wpdb->prefix . 'streamery_forms_deliveries', array('status' => $status), array('id' => $delivery->id));

			$this->assertSame(409, $this->call('POST', 'deliveries/' . $delivery->id . '/retry')->get_status(), $status);
		}
		$this->assertCount(1, TestProvider::$calls);
	}

	public function test_retry_failed_sends_only_the_failed_deliveries_of_the_entry()
	{
		$first  = $this->failed_delivery();
		$second = $this->failed_delivery((int) $first->entry_id);
		$other  = $this->failed_delivery();
		$done   = $this->delivery((int) $first->entry_id, DeliveryResult::ok());

		TestProvider::reset();
		$response = $this->call('POST', 'entries/' . $first->entry_id . '/deliveries/retry-failed');

		$this->assertSame(2, $response->get_data()['retried']);
		$this->assertCount(2, TestProvider::$calls);
		$this->assertSame('success', Deliveries::find($second->id)->status);
		$this->assertSame(1, Deliveries::find($done->id)->attempts);
		$this->assertSame('failed', Deliveries::find($other->id)->status);
	}

	public function test_unknown_ids_are_not_found()
	{
		$this->assertSame(404, $this->call('GET', 'entries/999999/deliveries')->get_status());
		$this->assertSame(404, $this->call('POST', 'deliveries/999999/retry')->get_status());
		$this->assertSame(404, $this->call('POST', 'entries/999999/deliveries/retry-failed')->get_status());
	}

	public function test_list_filter_spans_mailboxes_and_leaves_out_the_trash()
	{
		$failed  = $this->failed_delivery();
		$trashed = $this->failed_delivery();
		$fine    = $this->delivery($this->entry(), DeliveryResult::ok());

		$entry             = Entries::find($failed->entry_id);
		$entry->mailbox_id = 2;
		$entry->status     = 'archive';
		$entry->save();
		$entry         = Entries::find($trashed->entry_id);
		$entry->status = 'trash';
		$entry->save();

		$request = new \WP_REST_Request('GET', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/entries/get');
		$request->set_query_params(array('delivery_failed' => '1', 'mailbox_id' => '1', 'status' => 'inbox'));
		$data = rest_do_request($request)->get_data();

		$ids = array();
		foreach ($data['data'] as $row) {
			$ids[] = (int) $row->id;
		}
		$this->assertSame(array((int) $failed->entry_id), $ids);
		$this->assertNotContains((int) $fine->entry_id, $ids);
		$this->assertSame(1, (int) $data['data'][0]->failed_deliveries);
		$this->assertSame(1, $data['delivery_failed_count']);
	}

	public function test_feed_stats_report_the_last_attempt_and_recent_failures()
	{
		$this->failed_delivery();
		$old = $this->failed_delivery();
		global $wpdb;
		$wpdb->update($wpdb->prefix . 'streamery_forms_deliveries', array('date_completed' => Worker::format_time(time() - 8 * DAY_IN_SECONDS)), array('id' => $old->id));
		$this->delivery($this->entry(), DeliveryResult::ok('http_200'));

		$stats = Overview::feed_stats(array($this->feed_id, 999999));

		$this->assertSame(1, $stats[$this->feed_id]['failed_last_7_days']);
		$this->assertSame('http_200', $stats[$this->feed_id]['last_delivery']['code']);
		$this->assertTrue($stats[$this->feed_id]['last_delivery']['success']);
		$this->assertNull($stats[999999]['last_delivery']);
	}

	private function log_in(string $role): void
	{
		wp_set_current_user('' === $role ? 0 : self::factory()->user->create(array('role' => $role)));
		if ('administrator' === $role || 'editor' === $role) {
			\StreameryForms\Core\Capabilities::grant_role_capabilities();
			wp_set_current_user(get_current_user_id());
		}
	}

	private function call(string $method, string $path, bool $nonce = true): \WP_REST_Response
	{
		$request = new \WP_REST_Request($method, '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/' . $path);
		if ($nonce) {
			$request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
		}

		return rest_do_request($request);
	}

	private function entry(): int
	{
		$entry                  = new Entries();
		$entry->mailbox_id      = 1;
		$entry->form_identifier = 'rest-test-form';
		$entry->data            = array('name' => 'Ada');
		$entry->date_created    = current_time('mysql');
		$entry->save();

		return (int) $entry->id;
	}

	private function delivery(int $entry_id, DeliveryResult $result): Deliveries
	{
		$delivery = Deliveries::create(array(
			'entry_id'        => $entry_id,
			'feed_id'         => $this->feed_id,
			'provider_type'   => TestProvider::SLUG,
			'feed_name'       => 'Test feed',
			'status'          => Deliveries::STATUS_PENDING,
			'attempts'        => 0,
			'next_attempt_at' => Worker::format_time(time() - 1),
			'context'         => array(),
			'date_created'    => Worker::format_time(time()),
		));

		TestProvider::$next = $result;
		Worker::get_instance()->process((int) $delivery->id);

		return Deliveries::find((int) $delivery->id);
	}

	private function failed_delivery(?int $entry_id = null): Deliveries
	{
		return $this->delivery(
			$entry_id ?? $this->entry(),
			DeliveryResult::fail('http_400', 'bad', array('url' => 'https://example.com'))
		);
	}
}
