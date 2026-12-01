<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Delivery\FailureMailer;
use StreameryForms\Delivery\FeedHealth;
use StreameryForms\Delivery\Loopback;
use StreameryForms\Delivery\Sweeper;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Providers;
use StreameryForms\SystemStatus\Check;
use StreameryForms\SystemStatus\CheckRunner;
use StreameryForms\SystemStatus\FallbackRule;
use StreameryForms\SystemStatus\Heartbeat;
use StreameryForms\SystemStatus\Monitor;
use StreameryForms\SystemStatus\Notices;
use StreameryForms\SystemStatus\SiteHealth;
use StreameryForms\Tests\Integration\Fixtures\TestProvider;

/**
 * Safe mode and its way back, heartbeat, sweep, failure mail, notices.
 *
 * Runs in wp-env against MySQL; each test is rolled back by WP_UnitTestCase.
 */
class SystemStatusTest extends \WP_UnitTestCase
{
	/**
	 * @var Monitor
	 */
	private $monitor;

	/**
	 * Mails caught by pre_wp_mail.
	 *
	 * @var array
	 */
	private $mails = array();

	public function set_up()
	{
		parent::set_up();
		TestProvider::reset();
		$this->monitor = Monitor::get_instance();
		$this->mails   = array();

		foreach (array(Dispatcher::STATUS_OPTION, Dispatcher::MODE_OPTION, Heartbeat::OPTION, Monitor::REPORT_OPTION, Sweeper::CURSOR_OPTION, FailureMailer::ENABLED_OPTION) as $option) {
			delete_option($option);
		}
		delete_transient('streamery_forms_status_lock');

		add_filter('pre_wp_mail', function ($short, $atts) {
			$this->mails[] = $atts;
			return true;
		}, 10, 2);
	}

	public function tear_down()
	{
		remove_all_filters('streamery-forms/system_status/scheduler_available');
		remove_all_filters('streamery-forms/system_status/is_cli');
		remove_all_filters('streamery-forms/delivery/can_finish_request');
		remove_all_filters('pre_http_request');
		remove_all_filters('pre_wp_mail');
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(Worker::HOOK, null, Worker::GROUP);
			as_unschedule_all_actions(Heartbeat::HOOK, null, Worker::GROUP);
			as_unschedule_all_actions(FailureMailer::HOOK, null, Worker::GROUP);
		}
		parent::tear_down();
	}

	// ---------------------------------------------------------------------
	// Fallback to synchronous sending and the way back
	// ---------------------------------------------------------------------

	public function test_healthy_site_stays_in_background_mode()
	{
		$this->heartbeat_age(60);

		$this->assertSame('', $this->monitor->evaluate());
		$this->assertSame(Dispatcher::MODE_BACKGROUND, Dispatcher::effective_mode());
	}

	public function test_stopped_heartbeat_without_any_instant_path_switches_to_sync_and_back()
	{
		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);

		$this->assertSame(FallbackRule::REASON_NO_PATH, $this->monitor->evaluate());
		$this->assertSame(Dispatcher::MODE_SYNC, Dispatcher::effective_mode());
		$this->assertTrue(Notices::safe_mode_active());
		$this->assertNotSame('', Notices::safe_mode_text());
		$since = Monitor::status()['safe_mode_since'];
		$this->assertGreaterThan(0, $since);

		// Still stopped: the "since" time does not move.
		$this->monitor->evaluate(time() + 60);
		$this->assertSame($since, Monitor::status()['safe_mode_since']);

		// The heartbeat runs again: back to background, notice gone.
		Heartbeat::get_instance()->run();

		$this->assertFalse(Monitor::status()['safe_mode']);
		$this->assertSame(Dispatcher::MODE_BACKGROUND, Dispatcher::effective_mode());
		$this->assertFalse(Notices::safe_mode_active());
		$this->assertSame(0, Monitor::status()['safe_mode_since']);
	}

	public function test_stopped_heartbeat_with_instant_path_keeps_background_mode()
	{
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);

		$this->set_stored_inline(true);
		$this->store_loopback(false);
		$this->assertSame('', $this->monitor->evaluate(), 'Inline works: only the retries are missing.');

		$this->set_stored_inline(false);
		$this->store_loopback(true);
		$this->assertSame('', $this->monitor->evaluate(), 'Loopback works.');

		$this->assertSame(Dispatcher::MODE_BACKGROUND, Dispatcher::effective_mode());
	}

	public function test_missing_action_scheduler_switches_to_sync_even_with_a_fresh_heartbeat()
	{
		$this->heartbeat_age(10);
		add_filter('streamery-forms/system_status/scheduler_available', '__return_false');

		$this->assertSame(FallbackRule::REASON_NO_SCHEDULER, $this->monitor->evaluate());
		$this->assertSame(Dispatcher::MODE_SYNC, Dispatcher::effective_mode());
	}

	public function test_queue_that_never_ran_without_any_instant_path_is_safe_mode_at_once()
	{
		$this->no_instant_path();
		update_option(Heartbeat::OPTION, array('last_run' => 0, 'since' => time() - 600));

		$this->assertSame(FallbackRule::REASON_NO_PATH, $this->monitor->evaluate());
	}

	public function test_queue_that_never_ran_is_fine_while_an_instant_path_works()
	{
		update_option(Heartbeat::OPTION, array('last_run' => 0, 'since' => time() - 600));

		$this->set_stored_inline(true);
		$this->store_loopback(false);
		$this->assertSame('', $this->monitor->evaluate());

		$this->set_stored_inline(false);
		$this->store_loopback(true);
		$this->assertSame('', $this->monitor->evaluate());

		// Not tested yet: unknown does not trigger safe mode.
		$this->set_stored_inline(false);
		update_option(Dispatcher::STATUS_OPTION, array('inline' => false));
		$this->assertSame('', $this->monitor->evaluate());
	}

	public function test_running_queue_gets_the_grace_period_of_30_minutes()
	{
		$this->no_instant_path();
		$this->heartbeat_age(10 * MINUTE_IN_SECONDS);

		$this->assertSame('', $this->monitor->evaluate());
	}

	public function test_explicit_delivery_mode_is_not_overridden_by_safe_mode()
	{
		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		$this->monitor->evaluate();

		Dispatcher::set_mode(Dispatcher::MODE_BACKGROUND);

		$this->assertTrue(Monitor::status()['safe_mode']);
		$this->assertSame(Dispatcher::MODE_BACKGROUND, Dispatcher::effective_mode());
		$this->assertFalse(Notices::safe_mode_active(), 'The notice only applies to the automatic mode.');
	}

	public function test_a_command_line_run_does_not_overwrite_what_the_web_server_can_do()
	{
		// Web request: inline available.
		add_filter('streamery-forms/system_status/is_cli', '__return_false');
		add_filter('streamery-forms/delivery/can_finish_request', '__return_true');
		$this->monitor->evaluate();
		$this->assertTrue(Monitor::status()['inline']);

		// Real cron through WP-CLI: the function is missing there, the stored value is kept.
		remove_all_filters('streamery-forms/system_status/is_cli');
		add_filter('streamery-forms/system_status/is_cli', '__return_true');
		add_filter('streamery-forms/delivery/can_finish_request', '__return_false');
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		$this->store_loopback(false);

		$this->assertSame('', $this->monitor->evaluate());
		$this->assertTrue(Monitor::status()['inline']);
	}

	public function test_watchdog_is_throttled()
	{
		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		update_option(Dispatcher::STATUS_OPTION, array('evaluated_at' => time() - 10, 'safe_mode' => false));

		$this->monitor->watchdog();

		$this->assertFalse(Monitor::status()['safe_mode'], 'Evaluated a moment ago: nothing to do.');
	}

	public function test_watchdog_switches_to_sync_when_the_cron_died_and_the_loopback_is_blocked()
	{
		$requests = 0;
		add_filter('streamery-forms/system_status/is_cli', '__return_false');
		add_filter('streamery-forms/delivery/can_finish_request', '__return_false');
		add_filter('pre_http_request', function () use (&$requests) {
			++$requests;
			return new \WP_Error('http_request_failed', 'Connection refused');
		});
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);

		$this->monitor->watchdog();

		$this->assertSame(1, $requests, 'The loopback is tested because the decision depends on it.');
		$this->assertTrue(Monitor::status()['safe_mode']);
		$this->assertFalse(Monitor::loopback_result()['ok']);

		// Evaluated just now: the next requests neither test nor evaluate again.
		$this->monitor->watchdog();
		$this->assertSame(1, $requests);

		// The host unblocks the loopback; the next evaluation after an hour sees it.
		remove_all_filters('pre_http_request');
		$this->fake_loopback_answer(200, '{"success":true,"processed":0}');
		update_option(Dispatcher::STATUS_OPTION, array_merge(Monitor::status(), array('evaluated_at' => time() - 400)));
		$status           = Monitor::status();
		$status['loopback']['at'] = time() - 2 * HOUR_IN_SECONDS;
		update_option(Dispatcher::STATUS_OPTION, $status);

		$this->monitor->watchdog();

		$this->assertFalse(Monitor::status()['safe_mode']);
	}

	public function test_watchdog_does_not_test_the_loopback_while_the_heartbeat_is_fine()
	{
		$requests = 0;
		add_filter('streamery-forms/system_status/is_cli', '__return_false');
		add_filter('streamery-forms/delivery/can_finish_request', '__return_false');
		add_filter('pre_http_request', function () use (&$requests) {
			++$requests;
			return new \WP_Error('x', 'x');
		});
		$this->heartbeat_age(30);

		$this->monitor->watchdog();

		$this->assertSame(0, $requests);
		$this->assertFalse(Monitor::status()['safe_mode']);
	}

	public function test_watchdog_schedules_the_heartbeat_once()
	{
		$this->monitor->watchdog();
		$this->assertTrue(as_has_scheduled_action(Heartbeat::HOOK, array(), Worker::GROUP));
		$this->assertGreaterThan(0, Heartbeat::data()['since']);

		update_option(Dispatcher::STATUS_OPTION, array());
		$this->monitor->watchdog();
		$this->assertCount(1, as_get_scheduled_actions(array('hook' => Heartbeat::HOOK, 'status' => \ActionScheduler_Store::STATUS_PENDING), 'ids'));
	}

	public function test_a_failing_status_check_cannot_lock_the_watchdog()
	{
		add_filter('streamery-forms/system_status/is_cli', function () {
			throw new \RuntimeException('boom');
		});

		$this->monitor->watchdog();

		$this->assertFalse(get_transient('streamery_forms_status_lock'));
	}

	public function test_loopback_probe_needs_the_plugin_to_answer()
	{
		$this->fake_loopback_answer(200, '<html>Please log in</html>');
		$this->assertFalse($this->monitor->test_loopback()['ok'], 'A page that answers 200 but is not our endpoint.');

		remove_all_filters('pre_http_request');
		$this->fake_loopback_answer(403, '{}');
		$this->assertFalse($this->monitor->test_loopback()['ok']);

		remove_all_filters('pre_http_request');
		$this->fake_loopback_answer(200, '{"success":true,"processed":0}');
		$result = $this->monitor->test_loopback();
		$this->assertTrue($result['ok']);
		$this->assertSame(200, $result['code']);
	}

	public function test_loopback_probe_request_is_accepted_by_the_endpoint_and_sends_nothing()
	{
		$captured = null;
		add_filter('pre_http_request', function ($preempt, $args, $url) use (&$captured) {
			$captured = array($url, $args);
			return array('response' => array('code' => 200, 'message' => 'OK'), 'body' => '{}', 'headers' => array());
		}, 10, 3);
		$this->monitor->test_loopback();

		$this->assertSame(Loopback::url(), $captured[0]);
		$this->assertTrue($captured[1]['blocking'] ?? true, 'The test waits for the answer.');

		$request = new \WP_REST_Request('POST', '/' . STREAMERY_FORMS_ROUTE_PREFIX . Loopback::ROUTE);
		$request->set_header('Content-Type', 'application/json');
		$request->set_body($captured[1]['body']);
		$response = (new Loopback())->handle($request);

		$this->assertSame(200, $response->get_status());
		$this->assertSame(0, $response->get_data()['processed']);
	}

	// ---------------------------------------------------------------------
	// Heartbeat and sweep
	// ---------------------------------------------------------------------

	public function test_heartbeat_run_records_the_time()
	{
		Heartbeat::get_instance()->run();

		$this->assertEqualsWithDelta(time(), Heartbeat::data()['last_run'], 5);
	}

	/**
	 * @dataProvider context_provider
	 */
	public function test_only_unattended_queue_runs_prove_the_queue_works(string $context, bool $counts)
	{
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);

		do_action('action_scheduler_before_execute', 1, $context);
		Heartbeat::get_instance()->run();

		$this->assertSame($counts, time() - Heartbeat::data()['last_run'] < 60);
	}

	public function context_provider(): array
	{
		return array(
			'WP-Cron'                            => array('WP Cron', true),
			'WP-CLI (real cron)'                 => array('WP CLI', true),
			'async runner started from wp-admin' => array('Async Request', false),
			'run button in Scheduled Actions'    => array('Admin List Table', false),
		);
	}

	public function test_an_admin_visit_does_not_end_safe_mode()
	{
		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		$this->monitor->evaluate();

		do_action('action_scheduler_before_execute', 1, 'Async Request');
		Heartbeat::get_instance()->run();

		$this->assertTrue(Monitor::status()['safe_mode']);
	}

	public function test_a_wp_cron_queue_run_counts_even_without_the_heartbeat_job()
	{
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);

		Heartbeat::get_instance()->on_queue_run('Async Request');
		$this->assertGreaterThan(HOUR_IN_SECONDS, time() - Heartbeat::data()['last_run']);

		Heartbeat::get_instance()->on_queue_run('WP Cron');
		$this->assertLessThan(60, time() - Heartbeat::data()['last_run']);
	}

	public function test_the_cached_report_is_dropped_when_safe_mode_changes()
	{
		$report = array('checked_at' => time(), 'results' => array());
		$this->heartbeat_age(60);
		update_option(Monitor::REPORT_OPTION, $report);
		$this->monitor->evaluate();
		$this->assertNotNull(Monitor::cached_report(), 'No change: the report stays.');

		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		$this->monitor->evaluate();
		$this->assertNull(Monitor::cached_report());
	}

	public function test_a_wp_cron_run_ends_safe_mode_right_away()
	{
		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		$this->monitor->evaluate();

		Heartbeat::get_instance()->on_queue_run('WP Cron');

		$this->assertFalse(Monitor::status()['safe_mode']);
	}

	public function test_heartbeat_survives_a_failing_step()
	{
		add_filter('streamery-forms/system_status/scheduler_available', function () {
			throw new \RuntimeException('boom');
		});

		Heartbeat::get_instance()->run();

		$this->assertEqualsWithDelta(time(), Heartbeat::data()['last_run'], 5);
	}

	public function test_sweep_queues_a_due_pending_delivery_without_action()
	{
		$id = $this->create_delivery(array('next_attempt_at' => Worker::format_time(time() - 300)));
		$this->assertFalse($this->has_action($id));

		$result = Sweeper::get_instance()->sweep();

		$this->assertSame(1, $result['requeued']);
		$this->assertTrue($this->has_action($id));

		// A second sweep finds the action and queues nothing more.
		$this->assertSame(0, Sweeper::get_instance()->sweep()['requeued']);
		$this->assertCount(1, as_get_scheduled_actions(array('hook' => Worker::HOOK, 'args' => array($id), 'status' => \ActionScheduler_Store::STATUS_PENDING), 'ids'));
	}

	public function test_sweep_leaves_alone_what_is_not_due_or_not_pending_or_brand_new()
	{
		$future  = $this->create_delivery(array('next_attempt_at' => Worker::format_time(time() + 3600)));
		$running = $this->create_delivery(array('status' => Deliveries::STATUS_RUNNING, 'locked_at' => Worker::format_time(time()), 'next_attempt_at' => Worker::format_time(time() - 300)));
		$failed  = $this->create_delivery(array('status' => Deliveries::STATUS_FAILED, 'next_attempt_at' => null));
		$fresh   = $this->create_delivery(array('next_attempt_at' => Worker::format_time(time() - 5)));
		$never   = $this->create_delivery(array('next_attempt_at' => null, 'date_created' => Worker::format_time(time() - 300)));

		Sweeper::get_instance()->sweep();

		foreach (array($future, $running, $failed, $fresh) as $id) {
			$this->assertFalse($this->has_action($id), 'Delivery ' . $id . ' must not be queued.');
		}
		$this->assertTrue($this->has_action($never), 'A pending row that was never scheduled is queued.');
	}

	public function test_sweep_resets_hung_runs_and_queues_them_again()
	{
		$id = $this->create_delivery(array(
			'status'          => Deliveries::STATUS_RUNNING,
			'attempts'        => 1,
			'locked_at'       => Worker::format_time(time() - 2 * HOUR_IN_SECONDS),
			'next_attempt_at' => Worker::format_time(time() - 2 * HOUR_IN_SECONDS),
		));

		$result = Sweeper::get_instance()->sweep();

		$this->assertSame(1, $result['stale']);
		$this->assertSame(Deliveries::STATUS_PENDING, Deliveries::find($id)->status);
		$this->assertTrue($this->has_action($id));
	}

	public function test_sweep_works_through_a_backlog_that_already_has_actions()
	{
		$ids = array();
		for ($i = 0; $i < Sweeper::BATCH + 5; ++$i) {
			$ids[] = $this->create_delivery(array('next_attempt_at' => Worker::format_time(time() - 300)));
		}
		// The first batch has its actions; the rows behind it do not.
		foreach (array_slice($ids, 0, Sweeper::BATCH) as $id) {
			Worker::enqueue($id);
		}

		$sweeper = Sweeper::get_instance();
		$first   = $sweeper->sweep();
		$second  = $sweeper->sweep();

		$this->assertSame(0, $first['requeued']);
		$this->assertSame(5, $second['requeued'], 'The cursor moves on instead of looking at the same rows again.');
		foreach ($ids as $id) {
			$this->assertTrue($this->has_action($id));
		}
	}

	public function test_open_deliveries_are_caught_up_after_safe_mode_ends()
	{
		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		$this->monitor->evaluate();
		$this->assertTrue(Monitor::status()['safe_mode']);

		// In safe mode a failed sync delivery stays pending and its action was never created.
		$id = $this->create_delivery(array('next_attempt_at' => Worker::format_time(time() - 600)));

		Heartbeat::get_instance()->run();

		$this->assertFalse(Monitor::status()['safe_mode']);
		$this->assertTrue($this->has_action($id));
	}

	// ---------------------------------------------------------------------
	// Broken feeds and failure mail
	// ---------------------------------------------------------------------

	public function test_feed_is_broken_after_ten_failures_in_a_row_and_recovers_with_one_success()
	{
		$feed = $this->create_feed();

		for ($i = 0; $i < FeedHealth::BROKEN_AFTER - 1; ++$i) {
			$this->add_finished($feed, Deliveries::STATUS_FAILED, $i);
		}
		$this->assertFalse(FeedHealth::is_broken($feed), 'Nine failures are not enough.');

		$this->add_finished($feed, Deliveries::STATUS_FAILED, 20);
		$this->assertTrue(FeedHealth::is_broken($feed));
		$this->assertArrayHasKey($feed, FeedHealth::broken_feeds());
		$this->assertTrue((bool) Providers::find($feed)->is_active, 'A broken feed is never deactivated.');

		$this->add_finished($feed, Deliveries::STATUS_SUCCESS, 30);
		$this->assertFalse(FeedHealth::is_broken($feed));
	}

	public function test_pending_and_skipped_deliveries_do_not_break_the_streak()
	{
		$feed = $this->create_feed();
		for ($i = 0; $i < FeedHealth::BROKEN_AFTER; ++$i) {
			$this->add_finished($feed, Deliveries::STATUS_FAILED, $i);
		}
		$this->add_finished($feed, Deliveries::STATUS_SKIPPED, 40);
		$this->add_finished($feed, Deliveries::STATUS_PENDING, 41);

		$this->assertTrue(FeedHealth::is_broken($feed));
	}

	public function test_failure_mail_goes_out_once_per_hour_and_feed()
	{
		$feed = $this->create_feed();
		$a    = $this->add_finished($feed, Deliveries::STATUS_FAILED, 1);

		FailureMailer::get_instance()->on_failed($a);
		$this->assertCount(1, $this->mails);
		$this->assertSame(get_option('admin_email'), $this->mails[0]['to']);
		$this->assertStringContainsString('Test feed', $this->mails[0]['subject']);
		$this->assertStringContainsString('delivery=failed', $this->mails[0]['message']);

		$b = $this->add_finished($feed, Deliveries::STATUS_FAILED, 2);
		FailureMailer::get_instance()->on_failed($b);
		$this->assertCount(1, $this->mails, 'The second failure within the hour is collected, not mailed.');

		// A different feed has its own hour.
		$other = $this->create_feed();
		FailureMailer::get_instance()->on_failed($this->add_finished($other, Deliveries::STATUS_FAILED, 3));
		$this->assertCount(2, $this->mails);
	}

	public function test_collected_failures_are_mailed_together_when_the_hour_is_over()
	{
		$feed = $this->create_feed();
		// Failed three hours ago, reported by the mail of two hours ago.
		$this->add_finished($feed, Deliveries::STATUS_FAILED, -10000);
		$this->add_finished($feed, Deliveries::STATUS_FAILED, 1);
		$this->assertTrue(FailureMailer::get_instance()->send($feed));

		$this->add_finished($feed, Deliveries::STATUS_FAILED, 2);
		$this->add_finished($feed, Deliveries::STATUS_FAILED, 3);
		$this->assertFalse(FailureMailer::get_instance()->send($feed), 'Slot taken.');

		update_option(FailureMailer::SENT_PREFIX . $feed, time() - 2 * HOUR_IN_SECONDS);
		$this->mails = array();
		// The three younger failures count, the one before that mail does not.
		$this->assertTrue(FailureMailer::get_instance()->send($feed));
		$this->assertStringContainsString('3 deliveries', $this->mails[0]['message']);
	}

	public function test_slot_can_only_be_taken_once_even_when_called_twice_in_a_row()
	{
		$feed = $this->create_feed();
		$this->add_finished($feed, Deliveries::STATUS_FAILED, 1);

		$results = array(FailureMailer::get_instance()->send($feed), FailureMailer::get_instance()->send($feed));

		$this->assertSame(array(true, false), $results);
		$this->assertCount(1, $this->mails);
	}

	public function test_failure_mail_can_be_switched_off()
	{
		$feed = $this->create_feed();
		FailureMailer::set_enabled(false);

		FailureMailer::get_instance()->on_failed($this->add_finished($feed, Deliveries::STATUS_FAILED, 1));

		$this->assertCount(0, $this->mails);
		$this->assertFalse(FailureMailer::is_enabled());
	}

	public function test_failure_mail_is_queued_when_the_queue_runs_and_the_hour_is_not_over()
	{
		$feed = $this->create_feed();
		Heartbeat::get_instance()->run();
		update_option(FailureMailer::SENT_PREFIX . $feed, time() - 600);

		FailureMailer::get_instance()->on_failed($this->add_finished($feed, Deliveries::STATUS_FAILED, 1));

		$this->assertCount(0, $this->mails);
		$this->assertTrue(as_has_scheduled_action(FailureMailer::HOOK, array($feed), Worker::GROUP));
	}

	public function test_the_final_failure_hook_triggers_the_mail()
	{
		$feed = $this->create_feed();
		$id   = $this->add_finished($feed, Deliveries::STATUS_FAILED, 1);

		do_action('streamery-forms/delivery_failed', $id, null, null);

		$this->assertCount(1, $this->mails);
	}

	// ---------------------------------------------------------------------
	// Checks, notices, Site Health
	// ---------------------------------------------------------------------

	public function test_every_check_returns_complete_rows()
	{
		$results = CheckRunner::run();

		$this->assertNotEmpty($results);
		foreach ($results as $result) {
			$this->assertSame(array('action', 'area', 'fix', 'id', 'label', 'message', 'status'), $this->sorted_keys($result));
			$this->assertContains($result['status'], array(Check::OK, Check::RECOMMENDED, Check::CRITICAL));
			$this->assertStringStartsNotWith('error_', $result['id'], $result['message']);
		}
		$this->assertSame(count($results), count(array_unique(array_column($results, 'id'))), 'IDs are unique.');
	}

	public function test_queue_checks_are_a_warning_when_instant_sending_works_and_a_problem_when_it_does_not()
	{
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);

		$this->set_stored_inline(true);
		$this->assertSame(Check::RECOMMENDED, $this->result('heartbeat')['status']);

		$this->no_instant_path();
		$this->assertSame(Check::CRITICAL, $this->result('heartbeat')['status']);
		$this->assertNotSame('', $this->result('heartbeat')['fix']);

		$this->heartbeat_age(60);
		$this->assertSame(Check::OK, $this->result('heartbeat')['status']);
		$this->assertSame('', $this->result('heartbeat')['fix'], 'No fix text for a passing check.');
	}

	public function test_overdue_deliveries_are_reported()
	{
		$this->heartbeat_age(60);
		$this->assertSame(Check::OK, $this->result('overdue')['status']);

		$this->create_delivery(array('next_attempt_at' => Worker::format_time(time() - HOUR_IN_SECONDS)));
		$this->assertSame(Check::RECOMMENDED, $this->result('overdue')['status']);
	}

	public function test_missing_scheduler_is_a_problem()
	{
		add_filter('streamery-forms/system_status/scheduler_available', '__return_false');

		$this->assertSame(Check::CRITICAL, $this->result('action_scheduler')['status']);
	}

	public function test_report_is_cached_and_notices_use_it()
	{
		$this->assertSame(array(), Notices::problems(), 'No report yet: no notice, no check run while rendering.');

		$report = $this->monitor->run_checks();

		$this->assertSame($report['checked_at'], Monitor::cached_report()['checked_at']);
		$this->assertSame($report['checked_at'], $this->monitor->report()['checked_at'], 'Within the hour the cached report is used.');

		update_option(Monitor::REPORT_OPTION, array('checked_at' => time() - 2 * HOUR_IN_SECONDS, 'results' => array()));
		$this->assertGreaterThan(time() - 60, $this->monitor->report()['checked_at']);
	}

	public function test_problems_are_the_critical_results_of_the_report()
	{
		update_option(Monitor::REPORT_OPTION, array('checked_at' => time(), 'results' => array(
			array('id' => 'a', 'label' => 'A', 'status' => Check::OK),
			array('id' => 'b', 'label' => 'B', 'status' => Check::RECOMMENDED),
			array('id' => 'c', 'label' => 'C', 'status' => Check::CRITICAL),
		)));

		$this->assertSame(array('c'), array_column(Notices::problems(), 'id'));
	}

	public function test_notice_dismissal_hides_problems_for_a_week_and_failures_until_the_next_one()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		update_option(Monitor::REPORT_OPTION, array('checked_at' => time(), 'results' => array(
			array('id' => 'c', 'label' => 'Check C', 'status' => Check::CRITICAL),
		)));

		ob_start();
		Notices::get_instance()->render();
		$this->assertStringContainsString('Check C', ob_get_clean());

		Notices::store_dismissal('problems');
		ob_start();
		Notices::get_instance()->render();
		$this->assertStringNotContainsString('Check C', ob_get_clean());

		// Failures: a delivery that failed after the dismissal shows the notice again.
		$feed = $this->create_feed();
		$this->add_finished($feed, Deliveries::STATUS_FAILED, 5);
		ob_start();
		Notices::get_instance()->render();
		$this->assertStringContainsString('failed for good', ob_get_clean());

		Notices::store_dismissal('failures');
		ob_start();
		Notices::get_instance()->render();
		$this->assertStringNotContainsString('failed for good', ob_get_clean());
	}

	public function test_notices_are_only_for_administrators()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'subscriber')));
		$this->no_instant_path();
		$this->heartbeat_age(3 * HOUR_IN_SECONDS);
		$this->monitor->evaluate();

		ob_start();
		Notices::get_instance()->render();
		$this->assertSame('', ob_get_clean());
	}

	public function test_site_health_gets_one_test_per_result()
	{
		update_option(Monitor::REPORT_OPTION, array('checked_at' => time(), 'results' => array(
			array('id' => 'x', 'area' => 'A', 'label' => 'X', 'status' => Check::CRITICAL, 'message' => 'Broken', 'fix' => 'Fix it', 'action' => ''),
		)));

		$tests = SiteHealth::get_instance()->register(array('direct' => array()));
		$out   = call_user_func($tests['direct']['streamery_forms_x']['test']);

		$this->assertSame('critical', $out['status']);
		$this->assertStringContainsString('Fix it', $out['description']);
		$this->assertSame('good', SiteHealth::format(array('id' => 'y', 'label' => 'Y', 'status' => Check::OK, 'message' => 'm', 'fix' => ''))['status']);
	}

	public function test_rest_routes_require_the_settings_capability()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'subscriber')));
		$server = rest_get_server();

		foreach (array('GET' => '/system-status', 'POST' => '/system-status/refresh', 'POST ' => '/system-status/migrate', 'POST  ' => '/system-status/test-mail') as $method => $path) {
			$request  = new \WP_REST_Request(trim($method), '/' . STREAMERY_FORMS_ROUTE_PREFIX . $path);
			$response = $server->dispatch($request);
			$this->assertContains($response->get_status(), array(401, 403), $path);
		}
	}

	public function test_status_route_returns_the_report_for_an_administrator()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$this->fake_loopback_answer(200, '{"success":true,"processed":0}');

		$response = rest_get_server()->dispatch(new \WP_REST_Request('GET', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/system-status'));
		$data     = $response->get_data();

		$this->assertSame(200, $response->get_status());
		$this->assertTrue($data['success']);
		$this->assertNotEmpty($data['results']);
		$this->assertArrayHasKey('failure_emails', $data);
	}

	// ---------------------------------------------------------------------
	// Helpers
	// ---------------------------------------------------------------------

	private function sorted_keys(array $row): array
	{
		$keys = array_keys($row);
		sort($keys);
		return $keys;
	}

	private function result(string $id): array
	{
		foreach (CheckRunner::run() as $result) {
			if ($result['id'] === $id) {
				return $result;
			}
		}
		$this->fail('No result ' . $id);
	}

	private function heartbeat_age(int $seconds): void
	{
		update_option(Heartbeat::OPTION, array('last_run' => time() - $seconds, 'since' => time() - $seconds - 86400));
	}

	private function set_stored_inline(bool $inline): void
	{
		add_filter('streamery-forms/system_status/is_cli', '__return_true');
		update_option(Dispatcher::STATUS_OPTION, array_merge(Monitor::status(), array('inline' => $inline)));
	}

	private function store_loopback(bool $ok): void
	{
		update_option(Dispatcher::STATUS_OPTION, array_merge(Monitor::status(), array('loopback' => array('ok' => $ok, 'code' => $ok ? 200 : 0, 'duration_ms' => 5, 'error' => $ok ? '' : 'blocked', 'at' => time()))));
	}

	/**
	 * Neither the early response nor the loopback works.
	 */
	private function no_instant_path(): void
	{
		$this->set_stored_inline(false);
		$this->store_loopback(false);
	}

	private function fake_loopback_answer(int $code, string $body): void
	{
		add_filter('pre_http_request', function () use ($code, $body) {
			return array('response' => array('code' => $code, 'message' => ''), 'body' => $body, 'headers' => array());
		});
	}

	private function has_action(int $delivery_id): bool
	{
		return as_has_scheduled_action(Worker::HOOK, array($delivery_id), Worker::GROUP);
	}

	private function create_feed(): int
	{
		$feed                = new Providers();
		$feed->name          = 'Test feed';
		$feed->provider_type = TestProvider::SLUG;
		$feed->settings      = array();
		$feed->is_active     = 1;
		$feed->date_created  = current_time('mysql');
		$feed->save();

		return (int) $feed->id;
	}

	private function entry_id(): int
	{
		$entry                  = new Entries();
		$entry->mailbox_id      = 1;
		$entry->form_identifier = 'test-form';
		$entry->data            = array('name' => 'Ada');
		$entry->date_created    = current_time('mysql');
		$entry->save();

		return (int) $entry->id;
	}

	private function create_delivery(array $overrides = array()): int
	{
		$delivery = Deliveries::create(array_merge(array(
			'entry_id'        => $this->entry_id(),
			'feed_id'         => $this->create_feed(),
			'provider_type'   => TestProvider::SLUG,
			'feed_name'       => 'Test feed',
			'status'          => Deliveries::STATUS_PENDING,
			'attempts'        => 0,
			'next_attempt_at' => Worker::format_time(time() - 1),
			'context'         => array(),
			'date_created'    => Worker::format_time(time() - 300),
		), $overrides));

		return (int) $delivery->id;
	}

	/**
	 * A finished (or other) delivery of a feed; $age_offset orders them (higher = more recent).
	 */
	private function add_finished(int $feed_id, string $status, int $age_offset): int
	{
		return $this->create_delivery(array(
			'feed_id'        => $feed_id,
			'status'         => $status,
			'last_code'      => 'http_500',
			'last_error'     => 'Server error',
			'date_completed' => Worker::format_time(time() - 1000 + $age_offset),
		));
	}
}
