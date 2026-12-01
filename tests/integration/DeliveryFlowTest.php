<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Controllers\Submissions\Handler;
use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Delivery\Loopback;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\DeliveryAttempts;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Providers;
use StreameryForms\Tests\Integration\Fixtures\SyncTestProvider;
use StreameryForms\Tests\Integration\Fixtures\TestProvider;

/**
 * Submission → deliveries → dispatch paths (sync, inline, loopback, queue).
 *
 * Runs in wp-env against MySQL; each test is rolled back by WP_UnitTestCase.
 */
class DeliveryFlowTest extends \WP_UnitTestCase
{
	/**
	 * @var int
	 */
	private $database_feed_id;

	/**
	 * @var int
	 */
	private $test_feed_id;

	/**
	 * Requests caught by pre_http_request: list of [url, args].
	 *
	 * @var array
	 */
	private $http = array();

	public function set_up()
	{
		parent::set_up();
		global $wpdb;

		TestProvider::reset();
		SyncTestProvider::reset();
		Dispatcher::get_instance()->reset();
		delete_option(Dispatcher::MODE_OPTION);
		delete_option(Dispatcher::STATUS_OPTION);

		// Exactly one active database feed, so one entry per submission.
		$wpdb->update($wpdb->prefix . 'streamery_forms_providers', array('is_active' => 0), array('provider_type' => 'database'));

		$this->database_feed_id = $this->create_feed('database', 'Database', array());
		$this->test_feed_id     = $this->create_feed(TestProvider::SLUG, 'Test feed', array());

		$this->http = array();
	}

	public function tear_down()
	{
		Dispatcher::get_instance()->reset();
		delete_option(Dispatcher::MODE_OPTION);
		delete_option(Dispatcher::STATUS_OPTION);
		remove_all_filters('streamery-forms/delivery/can_finish_request');
		remove_all_filters('pre_http_request');
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(Worker::HOOK, null, Worker::GROUP);
		}
		parent::tear_down();
	}

	public function test_background_mode_stores_entry_and_pending_delivery_without_sending()
	{
		$response = $this->submit();

		$this->assertTrue($response['success']);
		$this->assertTrue($response['results'][TestProvider::SLUG . '_' . $this->test_feed_id]['queued']);
		$this->assertCount(0, TestProvider::$calls, 'Nothing is sent before the response.');

		$delivery = $this->only_delivery();
		$this->assertSame(Deliveries::STATUS_PENDING, $delivery->status);
		$this->assertSame($this->test_feed_id, $delivery->feed_id);
		$this->assertSame('Test feed', $delivery->feed_name);
		$this->assertNotNull(Entries::find($delivery->entry_id), 'The delivery hangs off the stored entry.');

		$this->assertSame(array((int) $delivery->id), Dispatcher::get_instance()->pending_after_response());

		if (function_exists('as_get_scheduled_actions')) {
			$actions = as_get_scheduled_actions(array('hook' => Worker::HOOK, 'args' => array((int) $delivery->id), 'status' => 'pending'), 'ids');
			$this->assertCount(1, $actions, 'Every delivery gets an Action Scheduler action as a safety net.');
		}
	}

	public function test_context_is_captured_at_submit_time()
	{
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

		$this->submit(array('settings' => array('privacy' => array('store_ip' => true))));
		$context = $this->only_delivery()->context;

		$this->assertSame('203.0.113.7', $context['ip']);
		$this->assertNotEmpty($context['submitted_at']);
		$this->assertArrayHasKey('locale', $context);
		$this->assertArrayHasKey('overrides', $context);
	}

	public function test_ip_is_not_captured_when_the_form_does_not_store_it()
	{
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';

		$this->submit(array('settings' => array('privacy' => array('store_ip' => false))));

		$this->assertArrayNotHasKey('ip', $this->only_delivery()->context);
	}

	public function test_feed_skipped_by_condition_is_recorded_as_skipped()
	{
		$this->submit(array(
			'provider_overrides' => array(
				$this->test_feed_id => array(
					'conditional_show' => array('sourceFieldName' => 'name', 'operator' => 'equals', 'value' => 'Grace'),
				),
			),
		));

		$delivery = $this->only_delivery();
		$this->assertSame(Deliveries::STATUS_SKIPPED, $delivery->status);
		$this->assertSame('conditional_not_met', $delivery->skip_reason);
		$this->assertSame(array(), Dispatcher::get_instance()->pending_after_response());
	}

	public function test_sync_mode_delivers_in_the_request_and_records_the_attempt()
	{
		Dispatcher::set_mode(Dispatcher::MODE_SYNC);

		$response = $this->submit();

		$this->assertTrue($response['success']);
		$this->assertCount(1, TestProvider::$calls);
		$this->assertSame('sync', TestProvider::$calls[0]->get_dispatch());

		$delivery = $this->only_delivery();
		$this->assertSame(Deliveries::STATUS_SUCCESS, $delivery->status);
		$this->assertSame(1, DeliveryAttempts::where('delivery_id', $delivery->id)->count());
	}

	public function test_sync_mode_failure_is_reported_but_the_submission_succeeds()
	{
		Dispatcher::set_mode(Dispatcher::MODE_SYNC);
		TestProvider::$next = DeliveryResult::retry('http_503', 'down');

		$response = $this->submit();
		$key      = TestProvider::SLUG . '_' . $this->test_feed_id;

		$this->assertTrue($response['success'], 'The entry is stored, so the visitor sees success.');
		$this->assertFalse($response['results'][$key]['success']);
		$this->assertSame('http_503', $response['results'][$key]['code']);
		$this->assertNotEmpty($response['errors']);

		$delivery = $this->only_delivery();
		$this->assertSame(Deliveries::STATUS_PENDING, $delivery->status, 'A retryable failure stays pending for the queue.');
		$this->assertSame(1, $delivery->attempts);
	}

	public function test_auto_mode_follows_the_stored_safe_mode_flag()
	{
		$this->assertSame(Dispatcher::MODE_BACKGROUND, Dispatcher::effective_mode());

		update_option(Dispatcher::STATUS_OPTION, array('safe_mode' => true));
		$this->assertSame(Dispatcher::MODE_SYNC, Dispatcher::effective_mode());

		Dispatcher::set_mode(Dispatcher::MODE_BACKGROUND);
		$this->assertSame(Dispatcher::MODE_BACKGROUND, Dispatcher::effective_mode(), 'An explicit setting wins over the status.');
	}

	public function test_invalid_mode_is_rejected()
	{
		$this->assertFalse(Dispatcher::set_mode('later'));
		$this->assertSame(Dispatcher::MODE_AUTO, Dispatcher::get_mode());
	}

	public function test_inline_run_after_the_response()
	{
		add_filter('streamery-forms/delivery/can_finish_request', '__return_true');

		$this->submit();
		Dispatcher::get_instance()->on_shutdown();

		$this->assertCount(1, TestProvider::$calls);
		$this->assertSame('inline', TestProvider::$calls[0]->get_dispatch());
		$this->assertSame(Deliveries::STATUS_SUCCESS, $this->only_delivery()->status);
		$this->assertSame(array(), Dispatcher::get_instance()->pending_after_response());
	}

	public function test_loopback_request_is_signed_runs_once_and_cannot_be_replayed()
	{
		add_filter('streamery-forms/delivery/can_finish_request', '__return_false');
		$this->catch_http(array('response' => array('code' => 200, 'message' => 'OK'), 'headers' => array(), 'body' => '', 'cookies' => array()));

		$this->submit();
		Dispatcher::get_instance()->on_shutdown();

		$this->assertCount(0, TestProvider::$calls, 'The loopback request runs the delivery, not the submit request.');
		$this->assertCount(1, $this->http);

		list($url, $args) = $this->http[0];
		$this->assertSame(Loopback::url(), $url);
		$this->assertFalse($args['blocking']);

		$payload = json_decode($args['body'], true);
		$this->assertSame(array((int) $this->only_delivery()->id), $payload['ids']);

		$first = rest_do_request($this->loopback_request($args['body']));
		$this->assertSame(200, $first->get_status());
		$this->assertSame(1, $first->get_data()['processed']);
		$this->assertCount(1, TestProvider::$calls);
		$this->assertSame('loopback', TestProvider::$calls[0]->get_dispatch());

		$replay = rest_do_request($this->loopback_request($args['body']));
		$this->assertSame(403, $replay->get_status(), 'A used token must not be accepted again.');
		$this->assertCount(1, TestProvider::$calls);
	}

	public function test_loopback_refuses_a_tampered_request()
	{
		$id      = $this->create_pending_delivery();
		$payload = Loopback::create_payload(array($id));

		$payload['ids'] = array($id, $id + 1);

		$response = rest_do_request($this->loopback_request(wp_json_encode($payload)));

		$this->assertSame(403, $response->get_status());
		$this->assertCount(0, TestProvider::$calls);
		$this->assertSame(Deliveries::STATUS_PENDING, Deliveries::find($id)->status);
	}

	public function test_loopback_refuses_an_expired_request()
	{
		$id      = $this->create_pending_delivery();
		$payload = Loopback::create_payload(array($id), time() - Loopback::TTL - 5);

		$response = rest_do_request($this->loopback_request(wp_json_encode($payload)));

		$this->assertSame(403, $response->get_status());
		$this->assertCount(0, TestProvider::$calls);
	}

	public function test_loopback_refuses_a_request_with_an_unknown_token()
	{
		$id    = $this->create_pending_delivery();
		$token = str_repeat('b', 32);
		$ts    = time();

		$payload = array(
			'ids'   => array($id),
			'ts'    => $ts,
			'token' => $token,
			'sig'   => Loopback::sign(array($id), $ts, $token, Loopback::key()),
		);

		$response = rest_do_request($this->loopback_request(wp_json_encode($payload)));

		$this->assertSame(403, $response->get_status(), 'A valid signature alone is not enough without a stored token.');
		$this->assertCount(0, TestProvider::$calls);
	}

	public function test_loopback_route_is_public()
	{
		wp_set_current_user(0);

		$response = rest_do_request($this->loopback_request('{}'));

		// Refused by the signature check (403), not by a permission callback (401).
		$this->assertSame(403, $response->get_status());
		$this->assertSame('streamery_forms_loopback_refused', $response->as_error()->get_error_code());
	}

	public function test_third_party_sync_provider_runs_in_the_request_without_a_delivery()
	{
		$sync_feed = $this->create_feed(SyncTestProvider::SLUG, 'Sync feed', array());

		$response = $this->submit(array('provider_ids' => array($this->test_feed_id, $sync_feed)));

		$this->assertTrue($response['success']);
		$this->assertSame(1, SyncTestProvider::$calls);
		$this->assertSame(0, Deliveries::where('feed_id', $sync_feed)->count(), 'Sync providers get no delivery row.');
		$this->assertSame(Deliveries::STATUS_PENDING, $this->only_delivery()->status);
	}

	public function test_error_in_a_sync_provider_does_not_cost_the_deliveries()
	{
		$sync_feed            = $this->create_feed(SyncTestProvider::SLUG, 'Sync feed', array());
		SyncTestProvider::$throw = new \Error('fatal in third-party code');

		// The sync feed comes first in the form, the async one second.
		$response = $this->submit(array('provider_ids' => array($sync_feed, $this->test_feed_id)));

		$this->assertTrue($response['success'], 'The entry is stored; an optional provider failing does not change that.');
		$this->assertNotEmpty($response['errors']);
		$this->assertSame(1, SyncTestProvider::$calls);

		$delivery = $this->only_delivery();
		$this->assertSame(Deliveries::STATUS_PENDING, $delivery->status, 'The delivery was recorded before the sync provider ran.');
		if (function_exists('as_get_scheduled_actions')) {
			$this->assertCount(1, as_get_scheduled_actions(array('hook' => Worker::HOOK, 'args' => array((int) $delivery->id), 'status' => 'pending'), 'ids'));
		}
	}

	public function test_without_a_stored_entry_the_feeds_run_in_the_request()
	{
		global $wpdb;
		$wpdb->update($wpdb->prefix . 'streamery_forms_providers', array('is_active' => 0), array('id' => $this->database_feed_id));

		$response = $this->submit();

		$this->assertFalse($response['success'], 'Without the required database feed the submission fails, as before.');
		$this->assertSame(1, TestProvider::$process_calls, 'The feed still runs, in the request.');
		$this->assertSame(0, Deliveries::where('feed_id', $this->test_feed_id)->count());
	}

	public function test_inline_run_leaves_nothing_for_the_queue_action()
	{
		add_filter('streamery-forms/delivery/can_finish_request', '__return_true');

		$this->submit();
		Dispatcher::get_instance()->on_shutdown();
		$id = (int) $this->only_delivery()->id;

		$this->assertNull(Worker::get_instance()->process($id, 'queue'), 'The queued action finds the delivery done.');
		$this->assertCount(1, TestProvider::$calls, 'Sent exactly once.');
	}

	public function test_time_budget_stops_before_starting_another_delivery()
	{
		$first  = $this->create_pending_delivery();
		$second = $this->create_pending_delivery();

		$ran = Dispatcher::get_instance()->run(array($first, $second), 'inline', 0.0);

		$this->assertSame(0, $ran);
		$this->assertCount(0, TestProvider::$calls);
		$this->assertSame(Deliveries::STATUS_PENDING, Deliveries::find($first)->status, 'Left for its queued action.');
	}

	/**
	 * @param array $config_overrides Merged into the form config.
	 * @return array Handler response.
	 */
	private function submit(array $config_overrides = array()): array
	{
		$config = array_merge(
			array(
				'provider_ids' => array($this->test_feed_id),
				'form_title'   => 'Contact',
				'settings'     => array(),
			),
			$config_overrides
		);

		return (new Handler())->process(
			array('name' => 'Ada', 'email' => 'ada@example.com'),
			'flow-test-form',
			array('config' => $config, 'post_id' => 0)
		);
	}

	/**
	 * @return Deliveries
	 */
	private function only_delivery()
	{
		$rows = Deliveries::where('feed_id', $this->test_feed_id)->get();
		$this->assertCount(1, $rows, 'Expected exactly one delivery for the test feed.');

		return Deliveries::find((int) $rows[0]->id);
	}

	/**
	 * @return int Delivery ID of a pending, due delivery of the test feed.
	 */
	private function create_pending_delivery(): int
	{
		$entry                  = new Entries();
		$entry->mailbox_id      = 1;
		$entry->form_identifier = 'flow-test-form';
		$entry->data            = array('name' => 'Ada');
		$entry->date_created    = current_time('mysql');
		$entry->save();

		$delivery = Deliveries::create(array(
			'entry_id'        => (int) $entry->id,
			'feed_id'         => $this->test_feed_id,
			'provider_type'   => TestProvider::SLUG,
			'feed_name'       => 'Test feed',
			'status'          => Deliveries::STATUS_PENDING,
			'attempts'        => 0,
			'next_attempt_at' => Worker::format_time(time() - 1),
			'context'         => array(),
			'date_created'    => Worker::format_time(time()),
		));

		return (int) $delivery->id;
	}

	/**
	 * @param string $type     Provider slug.
	 * @param string $name     Feed name.
	 * @param array  $settings Settings.
	 * @return int Feed ID.
	 */
	private function create_feed(string $type, string $name, array $settings): int
	{
		$feed                = new Providers();
		$feed->name          = $name;
		$feed->provider_type = $type;
		$feed->settings      = $settings;
		$feed->is_active     = 1;
		$feed->date_created  = current_time('mysql');
		$feed->save();

		return (int) $feed->id;
	}

	/**
	 * Answers every outgoing HTTP request with $response and records it.
	 *
	 * @param array $response Fake response.
	 * @return void
	 */
	private function catch_http(array $response): void
	{
		add_filter('pre_http_request', function ($preempt, $args, $url) use ($response) {
			$this->http[] = array($url, $args);
			return $response;
		}, 10, 3);
	}

	/**
	 * @param string $body JSON body.
	 * @return \WP_REST_Request
	 */
	private function loopback_request(string $body): \WP_REST_Request
	{
		$request = new \WP_REST_Request('POST', '/' . STREAMERY_FORMS_ROUTE_PREFIX . Loopback::ROUTE);
		$request->set_header('Content-Type', 'application/json');
		$request->set_body($body);

		return $request;
	}
}
