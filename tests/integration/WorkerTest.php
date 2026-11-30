<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Delivery\RetryPolicy;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\DeliveryAttempts;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Providers;
use StreameryForms\Tests\Integration\Fixtures\TestProvider;

/**
 * Worker: atomic claim, reset of hung runs, backoff, final failure, cancel.
 *
 * Runs in wp-env against MySQL; each test is rolled back by WP_UnitTestCase.
 */
class WorkerTest extends \WP_UnitTestCase
{
	/**
	 * @var Worker
	 */
	private $worker;

	public function set_up()
	{
		parent::set_up();
		TestProvider::reset();
		$this->worker = Worker::get_instance();
	}

	public function tear_down()
	{
		remove_all_filters('streamery-forms/delivery/max_attempts');
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(Worker::HOOK, null, Worker::GROUP);
		}
		parent::tear_down();
	}

	public function test_tables_exist()
	{
		global $wpdb;

		foreach (array('streamery_forms_deliveries', 'streamery_forms_delivery_attempts') as $table) {
			$this->assertSame($wpdb->prefix . $table, $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . $table)));
		}

		$column = $wpdb->get_var("SHOW COLUMNS FROM {$wpdb->prefix}streamery_forms_email_logs LIKE 'delivery_id'");
		$this->assertSame('delivery_id', $column);
	}

	public function test_claim_succeeds_only_once()
	{
		$id  = $this->create_delivery();
		$now = Worker::format_time(time());

		$this->assertTrue($this->worker->claim($id, 'inline', $now));
		$this->assertFalse($this->worker->claim($id, 'loopback', $now), 'A second path must not get the same delivery.');
		$this->assertFalse($this->worker->claim($id, 'queue', $now));

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_RUNNING, $row->status);
		$this->assertSame(1, $row->attempts);
		$this->assertSame('inline', $row->dispatch);
		$this->assertSame($now, (string) $row->locked_at);
	}

	public function test_claim_skips_deliveries_that_are_not_due()
	{
		$id = $this->create_delivery(array('next_attempt_at' => Worker::format_time(time() + 300)));

		$this->assertFalse($this->worker->claim($id, 'queue', Worker::format_time(time())));
		$this->assertSame(Deliveries::STATUS_PENDING, Deliveries::find($id)->status);
	}

	public function test_claim_accepts_null_next_attempt_as_due()
	{
		$id = $this->create_delivery(array('next_attempt_at' => null));

		$this->assertTrue($this->worker->claim($id, 'queue', Worker::format_time(time())));
	}

	/**
	 * @dataProvider not_pending_provider
	 */
	public function test_claim_ignores_rows_that_are_not_pending(string $status)
	{
		$id = $this->create_delivery(array('status' => $status));

		$this->assertFalse($this->worker->claim($id, 'queue', Worker::format_time(time())));
	}

	public function not_pending_provider()
	{
		return array(
			array(Deliveries::STATUS_RUNNING),
			array(Deliveries::STATUS_SUCCESS),
			array(Deliveries::STATUS_FAILED),
			array(Deliveries::STATUS_SKIPPED),
			array(Deliveries::STATUS_CANCELLED),
		);
	}

	/**
	 * Also covers the affected-row check of the state change: with
	 * Eloquent's update() (always 0 rows in wp-eloquent) the hook never fired.
	 */
	public function test_success_is_recorded()
	{
		$fired = array();
		add_action('streamery-forms/delivery_succeeded', function ($id) use (&$fired) {
			$fired[] = $id;
		});

		TestProvider::$next = DeliveryResult::ok('200', '', array('url' => 'https://example.com'), array('status' => 200));
		$id = $this->create_delivery();

		$result = $this->worker->process($id, 'inline');

		$this->assertTrue($result->is_success());
		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_SUCCESS, $row->status);
		$this->assertSame('200', $row->last_code);
		$this->assertNull($row->locked_at);
		$this->assertNotNull($row->date_completed);
		$this->assertSame(array($id), $fired);

		$attempts = DeliveryAttempts::where('delivery_id', $id)->get();
		$this->assertCount(1, $attempts);
		$this->assertTrue($attempts[0]->success);
		$this->assertSame(1, $attempts[0]->attempt);
		$this->assertSame('inline', $attempts[0]->dispatch);
		$this->assertSame(array('url' => 'https://example.com'), $attempts[0]->request);
		$this->assertSame(array('status' => 200), $attempts[0]->response);
	}

	public function test_context_carries_entry_feed_and_meta()
	{
		$id = $this->create_delivery(array('context' => array('locale' => 'de_DE', 'form_title' => 'Kontakt')));

		$this->worker->process($id, 'queue');

		$this->assertCount(1, TestProvider::$calls);
		$ctx = TestProvider::$calls[0];
		$this->assertSame($id, $ctx->get_delivery_id());
		$this->assertSame(1, $ctx->get_attempt());
		$this->assertSame(array('name' => 'Ada', 'email' => 'ada@example.com'), $ctx->get_submission_data());
		$this->assertSame('de_DE', $ctx->get_meta('locale'));
		$this->assertSame('https://example.com/hook', $ctx->get_settings()['url']);
		$this->assertSame('Kontakt', $ctx->get_settings()['_form_title']);
		$this->assertSame($ctx->get_feed_id(), $ctx->get_settings()['_feed_id']);
	}

	public function test_retryable_error_schedules_next_attempt_with_backoff()
	{
		TestProvider::$next = DeliveryResult::retry('http_503', 'Endpoint returned HTTP 503.');
		$id     = $this->create_delivery();
		$before = time();

		$this->worker->process($id, 'queue');

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_PENDING, $row->status);
		$this->assertSame(1, $row->attempts);
		$this->assertSame('http_503', $row->last_code);
		$this->assertNull($row->locked_at);
		$this->assertNull($row->date_completed);

		$next = strtotime($row->next_attempt_at . ' UTC');
		// 1 min +/- 20 %.
		$this->assertGreaterThanOrEqual($before + 48, $next);
		$this->assertLessThanOrEqual(time() + 72, $next);

		// Not due yet: a second trigger does nothing.
		$this->assertNull($this->worker->process($id, 'queue'));
		$this->assertCount(1, TestProvider::$calls);
	}

	public function test_retry_queues_an_action_scheduler_action_at_next_attempt()
	{
		TestProvider::$next = DeliveryResult::retry('http_503', 'Endpoint returned HTTP 503.');
		$id = $this->create_delivery();

		$this->worker->process($id, 'queue');

		$this->assertTrue(as_has_scheduled_action(Worker::HOOK, array($id), Worker::GROUP), 'A retry must be queued.');

		$expected = strtotime(Deliveries::find($id)->next_attempt_at . ' UTC');
		$this->assertSame($expected, (int) as_next_scheduled_action(Worker::HOOK, array($id), Worker::GROUP));
	}

	public function test_max_attempts_default_and_filter_apply_on_create()
	{
		$this->assertSame(RetryPolicy::DEFAULT_MAX_ATTEMPTS, Deliveries::find($this->create_delivery())->max_attempts);

		add_filter('streamery-forms/delivery/max_attempts', function ($max, $type) {
			return TestProvider::SLUG === $type ? 3 : $max;
		}, 10, 2);

		$this->assertSame(3, Deliveries::find($this->create_delivery())->max_attempts);
		// An explicit value is kept.
		$this->assertSame(9, Deliveries::find($this->create_delivery(array('max_attempts' => 9)))->max_attempts);
	}

	public function test_error_before_deliver_is_recorded_and_releases_the_row()
	{
		TestProvider::$throw_in_settings = true;
		$id       = $this->create_delivery();
		$delivery = Deliveries::find($id);
		// Form-level override settings make build_settings() ask the provider for its fields.
		$delivery->context = array('overrides' => array($delivery->feed_id => array('settings' => array('note' => 'x'))));
		$delivery->save();

		$result = $this->worker->process($id, 'inline');

		$this->assertSame('exception', $result->get_code());
		$this->assertStringContainsString('broken settings definition', $result->get_message());
		$this->assertCount(0, TestProvider::$calls);

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_PENDING, $row->status, 'The row must not stay running.');
		$this->assertNull($row->locked_at);
		$this->assertSame(1, DeliveryAttempts::where('delivery_id', $id)->count());
	}

	public function test_invalid_utf8_error_text_is_stored_cleaned()
	{
		TestProvider::$next = DeliveryResult::retry('smtp', "Empf\xE4nger unbekannt\x00" . str_repeat('x', 20000));
		$id = $this->create_delivery();

		$this->worker->process($id, 'queue');

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_PENDING, $row->status);
		$this->assertTrue(mb_check_encoding($row->last_error, 'UTF-8'));
		$this->assertLessThanOrEqual(2000, mb_strlen($row->last_error));

		$attempt = DeliveryAttempts::where('delivery_id', $id)->first();
		$this->assertNotNull($attempt, 'The attempt must be recorded despite the broken text.');
		$this->assertStringStartsWith('Empf', $attempt->error);
		$this->assertLessThanOrEqual(10000, mb_strlen($attempt->error));
	}

	public function test_retry_after_is_respected()
	{
		TestProvider::$next = DeliveryResult::retry('http_429', 'Too many', array(), array(), 3600);
		$id     = $this->create_delivery();
		$before = time();

		$this->worker->process($id, 'queue');

		$next = strtotime(Deliveries::find($id)->next_attempt_at . ' UTC');
		$this->assertGreaterThanOrEqual($before + 3600, $next);
	}

	public function test_last_attempt_fails_for_good()
	{
		$failed = array();
		add_action('streamery-forms/delivery_failed', function ($id, $result) use (&$failed) {
			$failed[] = array($id, $result->get_code());
		}, 10, 2);

		TestProvider::$next = DeliveryResult::retry('timeout', 'Timed out');
		$id = $this->create_delivery(array('attempts' => 4, 'max_attempts' => 5));

		$this->worker->process($id, 'queue');

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_FAILED, $row->status);
		$this->assertSame(5, $row->attempts);
		$this->assertNull($row->next_attempt_at);
		$this->assertNotNull($row->date_completed);
		$this->assertSame(array(array($id, 'timeout')), $failed);
	}

	public function test_final_error_fails_immediately()
	{
		TestProvider::$next = DeliveryResult::fail('http_404', 'Not found');
		$id = $this->create_delivery();

		$this->worker->process($id, 'queue');

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_FAILED, $row->status);
		$this->assertSame(1, $row->attempts);
		$this->assertSame('http_404', $row->last_code);
	}

	public function test_exception_counts_as_retryable_error()
	{
		TestProvider::$next = new \RuntimeException('boom');
		$id = $this->create_delivery();

		$result = $this->worker->process($id, 'queue');

		$this->assertTrue($result->is_retryable());
		$this->assertSame('exception', $result->get_code());
		$this->assertSame(Deliveries::STATUS_PENDING, Deliveries::find($id)->status);
		$this->assertSame('RuntimeException: boom', DeliveryAttempts::where('delivery_id', $id)->first()->error);
	}

	public function test_deleted_feed_cancels()
	{
		$id = $this->create_delivery();
		Providers::where('id', Deliveries::find($id)->feed_id)->delete();

		$this->assertNull($this->worker->process($id, 'queue'));

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_CANCELLED, $row->status);
		$this->assertSame('feed_deleted', $row->last_code);
		$this->assertSame(0, $row->attempts, 'A cancel is not an attempt.');
		$this->assertCount(0, TestProvider::$calls);
	}

	public function test_inactive_feed_cancels()
	{
		$id = $this->create_delivery();
		Providers::where('id', Deliveries::find($id)->feed_id)->update(array('is_active' => 0));

		$this->worker->process($id, 'queue');

		$this->assertSame('feed_inactive', Deliveries::find($id)->last_code);
	}

	public function test_unknown_provider_is_retried()
	{
		$id = $this->create_delivery(array('provider_type' => 'not-installed'));

		$result = $this->worker->process($id, 'queue');

		$this->assertSame('provider_missing', $result->get_code());
		$this->assertSame(Deliveries::STATUS_PENDING, Deliveries::find($id)->status);
	}

	public function test_hung_run_is_reset_and_counted()
	{
		$now = time();
		$id  = $this->create_delivery(array(
			'status'    => Deliveries::STATUS_RUNNING,
			'attempts'  => 1,
			'locked_at' => Worker::format_time($now - Worker::STALE_AFTER - 60),
			'dispatch'  => 'inline',
		));
		$recent = $this->create_delivery(array(
			'status'    => Deliveries::STATUS_RUNNING,
			'attempts'  => 1,
			'locked_at' => Worker::format_time($now - 120),
		));

		$this->assertSame(1, $this->worker->reset_stale_runs($now));

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_PENDING, $row->status);
		$this->assertNull($row->locked_at);
		$this->assertSame('stale_run', $row->last_code);
		$this->assertSame(1, $row->attempts);

		$attempt = DeliveryAttempts::where('delivery_id', $id)->first();
		$this->assertSame('stale_run', $attempt->code);
		$this->assertTrue($attempt->retryable);

		$this->assertSame(Deliveries::STATUS_RUNNING, Deliveries::find($recent)->status, 'A run younger than 10 minutes stays.');
		$this->assertTrue(as_has_scheduled_action(Worker::HOOK, array($id), Worker::GROUP), 'The reset run must be queued again.');

		// And it is processed again on the next trigger.
		$this->worker->process($id, 'queue');
		$this->assertSame(Deliveries::STATUS_SUCCESS, Deliveries::find($id)->status);
		$this->assertSame(2, Deliveries::find($id)->attempts);
	}

	public function test_hung_run_on_last_attempt_fails()
	{
		$now = time();
		$id  = $this->create_delivery(array(
			'status'       => Deliveries::STATUS_RUNNING,
			'attempts'     => 5,
			'max_attempts' => 5,
			'locked_at'    => Worker::format_time($now - Worker::STALE_AFTER - 1),
		));

		$failed = array();
		add_action('streamery-forms/delivery_failed', function ($delivery_id) use (&$failed) {
			$failed[] = $delivery_id;
		});

		$this->assertSame(1, $this->worker->reset_stale_runs($now));

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_FAILED, $row->status);
		$this->assertSame(array($id), $failed);
		$this->assertNotNull($row->date_completed);
	}

	public function test_late_finish_of_a_taken_over_run_writes_nothing()
	{
		$id = $this->create_delivery();

		// While "our" run is busy, it is declared hung and taken over.
		TestProvider::$during = function () use ($id) {
			Deliveries::where('id', $id)->update(array('locked_at' => '2000-01-01 00:00:00'));
		};
		TestProvider::$next = DeliveryResult::ok();

		$this->worker->process($id, 'inline');

		$row = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_RUNNING, $row->status, 'The late result must not overwrite the new owner.');
		$this->assertSame('2000-01-01 00:00:00', (string) $row->locked_at);
	}

	public function test_invalid_dispatch_falls_back_to_queue()
	{
		$id = $this->create_delivery();

		$this->worker->process($id, 'bogus');

		$this->assertSame('queue', Deliveries::find($id)->dispatch);
	}

	public function test_default_max_attempts_matches_policy()
	{
		$this->assertSame(RetryPolicy::DEFAULT_MAX_ATTEMPTS, RetryPolicy::max_attempts());
	}

	/**
	 * Creates entry, feed and a delivery.
	 *
	 * @param array $overrides Delivery columns.
	 * @return int Delivery ID.
	 */
	private function create_delivery(array $overrides = array()): int
	{
		$entry                  = new Entries();
		$entry->mailbox_id      = 1;
		$entry->form_identifier = 'test-form';
		$entry->data            = array('name' => 'Ada', 'email' => 'ada@example.com');
		$entry->date_created    = current_time('mysql');
		$entry->save();

		$feed                = new Providers();
		$feed->name          = 'Test feed';
		$feed->provider_type = TestProvider::SLUG;
		$feed->settings      = array('url' => 'https://example.com/hook');
		$feed->is_active     = 1;
		$feed->date_created  = current_time('mysql');
		$feed->save();

		$delivery = Deliveries::create(array_merge(array(
			'entry_id'        => (int) $entry->id,
			'feed_id'         => (int) $feed->id,
			'provider_type'   => TestProvider::SLUG,
			'feed_name'       => 'Test feed',
			'status'          => Deliveries::STATUS_PENDING,
			'attempts'        => 0,
			'next_attempt_at' => Worker::format_time(time() - 1),
			'context'         => array(),
			'date_created'    => Worker::format_time(time()),
		), $overrides));

		return (int) $delivery->id;
	}
}
