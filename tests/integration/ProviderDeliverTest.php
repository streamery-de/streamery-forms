<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Core\Crypto;
use StreameryForms\Delivery\Redactor;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\DeliveryAttempts;
use StreameryForms\Models\EmailLogs;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Providers;

/**
 * Webhook and Email providers delivered through the worker: classification,
 * what is stored with an attempt, and masking of secrets.
 */
class ProviderDeliverTest extends \WP_UnitTestCase
{
	/**
	 * Public IP literal: no DNS lookup, passes the SSRF check.
	 */
	private const HOOK_URL = 'https://93.184.216.34/hook';

	private const TOKEN = 'tok-1234567890';

	/**
	 * Requests caught by pre_http_request: list of [url, args].
	 *
	 * @var array
	 */
	private $http = array();

	public function set_up()
	{
		parent::set_up();
		$this->http = array();
	}

	public function tear_down()
	{
		remove_all_filters('pre_http_request');
		remove_all_filters('pre_wp_mail');
		delete_option('streamery_forms_smtp_settings');
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(Worker::HOOK, null, Worker::GROUP);
		}
		parent::tear_down();
	}

	public function test_webhook_and_email_run_in_the_background()
	{
		$registry = \StreameryForms\Providers\Registry::get_instance();

		$this->assertSame('async', $registry->get_provider('webhook')->get_execution_mode());
		$this->assertSame('async', $registry->get_provider('email')->get_execution_mode());
		$this->assertSame('sync', $registry->get_provider('database')->get_execution_mode());
	}

	public function test_webhook_success_stores_masked_request_and_response()
	{
		$this->respond(200, '{"received":true}');
		$id = $this->webhook_delivery();

		$result = Worker::get_instance()->process($id, 'queue');

		$this->assertTrue($result->is_success());
		$this->assertCount(1, $this->http, 'Exactly one request, no immediate retry.');

		list($url, $args) = $this->http[0];
		$this->assertSame(self::HOOK_URL, $url);
		$this->assertSame('Bearer ' . self::TOKEN, $args['headers']['Authorization'], 'The real token is sent.');
		$this->assertSame((string) $id, $args['headers']['X-Streamery-Delivery-Id']);
		$this->assertSame('1', $args['headers']['X-Streamery-Attempt']);

		$attempt = DeliveryAttempts::where('delivery_id', $id)->first();
		$this->assertSame(Redactor::MASK, $attempt->request['headers']['Authorization'], 'The stored copy is masked.');
		$this->assertSame('POST', $attempt->request['method']);
		$this->assertStringContainsString('Ada', $attempt->request['body']);
		$this->assertSame(200, $attempt->response['status']);
		$this->assertSame('{"received":true}', $attempt->response['body']);

		$this->assertSame(Deliveries::STATUS_SUCCESS, Deliveries::find($id)->status);
	}

	public function test_webhook_5xx_is_retried_by_the_queue_not_immediately()
	{
		$this->respond(503, 'maintenance');
		$id = $this->webhook_delivery();

		$result = Worker::get_instance()->process($id, 'queue');

		$this->assertFalse($result->is_success());
		$this->assertTrue($result->is_retryable());
		$this->assertSame('http_503', $result->get_code());
		$this->assertCount(1, $this->http, 'The old in-request retry is gone; the queue retries with backoff.');

		$delivery = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_PENDING, $delivery->status);
		$this->assertGreaterThan(time(), strtotime($delivery->next_attempt_at . ' UTC'));
	}

	public function test_webhook_4xx_is_final()
	{
		$this->respond(404, 'not found');
		$id = $this->webhook_delivery();

		Worker::get_instance()->process($id, 'queue');

		$delivery = Deliveries::find($id);
		$this->assertSame(Deliveries::STATUS_FAILED, $delivery->status);
		$this->assertSame('http_404', $delivery->last_code);
	}

	public function test_webhook_timeout_is_retryable()
	{
		add_filter('pre_http_request', function ($preempt, $args, $url) {
			$this->http[] = array($url, $args);
			return new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds');
		}, 10, 3);
		$id = $this->webhook_delivery();

		$result = Worker::get_instance()->process($id, 'queue');

		$this->assertSame('timeout', $result->get_code());
		$this->assertTrue($result->is_retryable());
	}

	public function test_webhook_secret_echoed_by_the_endpoint_is_masked()
	{
		$this->respond(200, '{"you_sent":"Bearer ' . self::TOKEN . '"}');
		$id = $this->webhook_delivery();

		Worker::get_instance()->process($id, 'queue');

		$attempt = DeliveryAttempts::where('delivery_id', $id)->first();
		$this->assertStringNotContainsString(self::TOKEN, wp_json_encode($attempt->request));
		$this->assertStringNotContainsString(self::TOKEN, wp_json_encode($attempt->response));
	}

	public function test_webhook_basic_auth_is_masked_in_all_forms()
	{
		$password = 'pa55-wörd-secret';
		$encoded  = base64_encode('forms:' . $password);
		$this->respond(200, wp_json_encode(array('you_sent' => 'Basic ' . $encoded, 'password' => $password)));
		$id = $this->webhook_delivery(array(
			'auth_type'     => 'basic',
			'auth_user'     => 'forms',
			'auth_password' => Crypto::encrypt($password),
		));

		Worker::get_instance()->process($id, 'queue');

		$this->assertSame('Basic ' . $encoded, $this->http[0][1]['headers']['Authorization']);

		$attempt = DeliveryAttempts::where('delivery_id', $id)->first();
		$stored  = wp_json_encode(array($attempt->request, $attempt->response));

		$this->assertSame(Redactor::MASK, $attempt->request['headers']['Authorization']);
		$this->assertStringNotContainsString($encoded, $stored);
		$this->assertStringNotContainsString('pa55-w', $stored);
		// The echoed values are not covered by any header name.
		$this->assertSame(
			array('you_sent' => 'Basic ' . Redactor::MASK, 'password' => Redactor::MASK),
			json_decode($attempt->response['body'], true)
		);
	}

	public function test_webhook_custom_header_values_are_masked_whatever_their_name()
	{
		$this->respond(200, '');
		$id = $this->webhook_delivery(array('custom_headers' => array(array('key' => 'X-Access-Key', 'value' => 'custom-credential-1'))));

		Worker::get_instance()->process($id, 'queue');

		$this->assertSame('custom-credential-1', $this->http[0][1]['headers']['X-Access-Key']);
		$this->assertSame(Redactor::MASK, DeliveryAttempts::where('delivery_id', $id)->first()->request['headers']['X-Access-Key']);
	}

	public function test_webhook_payload_carries_the_submit_time_on_a_later_attempt()
	{
		$this->respond(200, '');
		$id = $this->delivery(
			'webhook',
			array('url' => self::HOOK_URL),
			array('submitted_at' => '2026-01-15T10:00:00+00:00')
		);

		Worker::get_instance()->process($id, 'queue');

		$body = json_decode($this->http[0][1]['body'], true);
		$this->assertSame('2026-01-15T10:00:00+00:00', $body['submitted_at']);
	}

	public function test_webhook_last_delivery_does_not_overwrite_a_feed_saved_meanwhile()
	{
		$id      = $this->webhook_delivery();
		$feed_id = (int) Deliveries::find($id)->feed_id;

		// The admin saves the feed while the request is on its way.
		add_filter('pre_http_request', function () use ($feed_id) {
			$feed             = Providers::find($feed_id);
			$settings         = $feed->settings;
			$settings['url']  = 'https://93.184.216.35/new';
			$feed->settings   = $settings;
			$feed->save();

			return array('response' => array('code' => 200, 'message' => ''), 'headers' => array(), 'body' => '', 'cookies' => array());
		});

		Worker::get_instance()->process($id, 'queue');

		$settings = Providers::find($feed_id)->settings;
		$this->assertSame('https://93.184.216.35/new', $settings['url']);
		$this->assertSame(200, $settings['last_delivery']['status']);
	}

	public function test_webhook_private_url_fails_without_a_request()
	{
		$this->respond(200, '');
		$id = $this->webhook_delivery(array('url' => 'http://127.0.0.1/hook'));

		$result = Worker::get_instance()->process($id, 'queue');

		$this->assertSame('invalid_url', $result->get_code());
		$this->assertFalse($result->is_retryable());
		$this->assertCount(0, $this->http);
	}

	public function test_webhook_uses_the_current_feed_url_on_each_attempt()
	{
		$this->respond(503, '');
		$id = $this->webhook_delivery();
		Worker::get_instance()->process($id, 'queue');

		$feed             = Providers::find(Deliveries::find($id)->feed_id);
		$settings         = $feed->settings;
		$settings['url']  = 'https://93.184.216.35/fixed';
		$feed->settings   = $settings;
		$feed->save();

		$this->make_due($id);
		Worker::get_instance()->process($id, 'manual');

		$this->assertSame('https://93.184.216.35/fixed', $this->http[1][0]);
	}

	public function test_email_success_is_recorded_and_linked_to_the_mail_log()
	{
		update_option('streamery_forms_smtp_settings', array('email_logging' => true));
		$id = $this->email_delivery();

		$result = Worker::get_instance()->process($id, 'queue');

		$this->assertTrue($result->is_success(), 'The test mailer accepts the mail.');

		$attempt = DeliveryAttempts::where('delivery_id', $id)->first();
		$this->assertSame('ops@example.com', $attempt->request['to']);
		$this->assertSame('New lead from Ada', $attempt->request['subject']);

		$log = EmailLogs::where('delivery_id', $id)->first();
		$this->assertNotNull($log, 'The mail log entry is linked to the delivery.');
	}

	public function test_email_failure_is_retryable_with_the_mailer_message()
	{
		add_filter('pre_wp_mail', function () {
			do_action('wp_mail_failed', new \WP_Error('wp_mail_failed', 'SMTP connect() failed.'));
			return false;
		});
		$id = $this->email_delivery();

		$result = Worker::get_instance()->process($id, 'queue');

		$this->assertFalse($result->is_success());
		$this->assertTrue($result->is_retryable());
		$this->assertSame('wp_mail_failed', $result->get_code());
		$this->assertSame('SMTP connect() failed.', $result->get_message());
	}

	public function test_email_with_invalid_recipient_is_final()
	{
		$id = $this->email_delivery(array('to_email' => 'not-an-address'));

		$result = Worker::get_instance()->process($id, 'queue');

		$this->assertSame('invalid_recipient', $result->get_code());
		$this->assertSame(Deliveries::STATUS_FAILED, Deliveries::find($id)->status);
	}

	public function test_placeholders_use_the_submit_time_not_the_attempt_time()
	{
		$id = $this->email_delivery(
			array('subject' => 'Lead from {date} {ip_address}'),
			array('submitted_at' => '2026-01-15T10:00:00+00:00', 'ip' => '203.0.113.9')
		);

		Worker::get_instance()->process($id, 'queue');

		$attempt = DeliveryAttempts::where('delivery_id', $id)->first();
		$this->assertSame('Lead from ' . wp_date('Y-m-d', strtotime('2026-01-15T10:00:00+00:00')) . ' 203.0.113.9', $attempt->request['subject']);
	}

	/**
	 * @param int    $status HTTP status.
	 * @param string $body   Body.
	 * @return void
	 */
	private function respond(int $status, string $body): void
	{
		add_filter('pre_http_request', function ($preempt, $args, $url) use ($status, $body) {
			$this->http[] = array($url, $args);
			return array(
				'response' => array('code' => $status, 'message' => ''),
				'headers'  => array('content-type' => 'application/json'),
				'body'     => $body,
				'cookies'  => array(),
			);
		}, 10, 3);
	}

	/**
	 * @param array $settings Settings overrides.
	 * @return int Delivery ID.
	 */
	private function webhook_delivery(array $settings = array()): int
	{
		return $this->delivery('webhook', array_merge(array(
			'url'          => self::HOOK_URL,
			'method'       => 'POST',
			'content_type' => 'application/json',
			'auth_type'    => 'bearer',
			'auth_token'   => Crypto::encrypt(self::TOKEN),
		), $settings));
	}

	/**
	 * @param array $settings Settings overrides.
	 * @param array $context  Submit-time context.
	 * @return int Delivery ID.
	 */
	private function email_delivery(array $settings = array(), array $context = array()): int
	{
		return $this->delivery('email', array_merge(array(
			'to_email'   => 'ops@example.com',
			'from_email' => 'forms@example.com',
			'from_name'  => 'Forms',
			'subject'    => 'New lead from {name}',
			'body'       => '{all_fields}',
		), $settings), $context);
	}

	/**
	 * @param string $type     Provider slug.
	 * @param array  $settings Feed settings.
	 * @param array  $context  Submit-time context.
	 * @return int Delivery ID.
	 */
	private function delivery(string $type, array $settings, array $context = array()): int
	{
		$entry                  = new Entries();
		$entry->mailbox_id      = 1;
		$entry->form_identifier = 'provider-test-form';
		$entry->data            = array('name' => 'Ada', 'email' => 'ada@example.com');
		$entry->date_created    = current_time('mysql');
		$entry->save();

		$feed                = new Providers();
		$feed->name          = ucfirst($type) . ' feed';
		$feed->provider_type = $type;
		$feed->settings      = $settings;
		$feed->is_active     = 1;
		$feed->date_created  = current_time('mysql');
		$feed->save();

		$delivery = Deliveries::create(array(
			'entry_id'        => (int) $entry->id,
			'feed_id'         => (int) $feed->id,
			'provider_type'   => $type,
			'feed_name'       => $feed->name,
			'status'          => Deliveries::STATUS_PENDING,
			'attempts'        => 0,
			'next_attempt_at' => Worker::format_time(time() - 1),
			'context'         => $context,
			'date_created'    => Worker::format_time(time()),
		));

		return (int) $delivery->id;
	}

	/**
	 * @param int $id Delivery ID.
	 * @return void
	 */
	private function make_due(int $id): void
	{
		global $wpdb;

		$wpdb->update(
			$wpdb->prefix . 'streamery_forms_deliveries',
			array('next_attempt_at' => Worker::format_time(time() - 1)),
			array('id' => $id)
		);
	}
}
