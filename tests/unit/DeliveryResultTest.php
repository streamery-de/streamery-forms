<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Delivery\DeliveryContext;
use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Providers\AbstractProvider;

/**
 * DeliveryResult factories, DeliveryContext and the process_submission() adapter.
 */
class DeliveryResultTest extends TestCase
{
	public function test_ok(): void
	{
		$result = DeliveryResult::ok('200', '', array('a' => 1), array('b' => 2));

		$this->assertTrue($result->is_success());
		$this->assertFalse($result->is_retryable());
		$this->assertSame('200', $result->get_code());
		$this->assertSame(array('a' => 1), $result->get_request());
		$this->assertSame(array('b' => 2), $result->get_response());
		$this->assertNull($result->get_retry_after());
	}

	public function test_fail_is_final(): void
	{
		$result = DeliveryResult::fail('invalid_url', 'Bad URL');

		$this->assertFalse($result->is_success());
		$this->assertFalse($result->is_retryable());
		$this->assertSame('invalid_url', $result->get_code());
		$this->assertSame('Bad URL', $result->get_message());
	}

	public function test_retry_is_retryable_and_keeps_retry_after(): void
	{
		$result = DeliveryResult::retry('http_429', 'Slow down', array(), array(), 90);

		$this->assertFalse($result->is_success());
		$this->assertTrue($result->is_retryable());
		$this->assertSame(90, $result->get_retry_after());
	}

	public function test_non_positive_retry_after_is_dropped(): void
	{
		$this->assertNull(DeliveryResult::retry('x', '', array(), array(), 0)->get_retry_after());
		$this->assertNull(DeliveryResult::retry('x', '', array(), array(), -4)->get_retry_after());
	}

	public function test_to_array(): void
	{
		$this->assertSame(
			array(
				'success'     => false,
				'retryable'   => true,
				'code'        => 'timeout',
				'message'     => 'm',
				'request'     => array(),
				'response'    => array(),
				'retry_after' => null,
			),
			DeliveryResult::retry('timeout', 'm')->to_array()
		);
	}

	public function test_context_getters_and_defaults(): void
	{
		$ctx = new DeliveryContext(array(
			'delivery_id'     => '7',
			'attempt'         => 0,
			'entry_id'        => 3,
			'feed_id'         => 4,
			'provider_type'   => 'webhook',
			'action_type'     => '',
			'form_identifier' => 'contact',
			'submission_data' => array('name' => 'Ada'),
			'settings'        => array('url' => 'https://example.com'),
			'meta'            => array('locale' => 'de_DE'),
		));

		$this->assertSame(7, $ctx->get_delivery_id());
		$this->assertSame(1, $ctx->get_attempt(), 'Attempts are 1-based.');
		$this->assertNull($ctx->get_action_type());
		$this->assertSame('queue', $ctx->get_dispatch());
		$this->assertSame('de_DE', $ctx->get_meta('locale'));
		$this->assertSame('fallback', $ctx->get_meta('ip', 'fallback'));
		$this->assertSame(array('locale' => 'de_DE'), $ctx->get_meta());
		$this->assertSame(array('name' => 'Ada'), $ctx->get_submission_data());
	}

	public function test_default_execution_mode_is_sync(): void
	{
		$this->assertSame(AbstractProvider::EXECUTION_SYNC, $this->provider(true)->get_execution_mode());
		$this->assertSame(AbstractProvider::EXECUTION_SYNC, $this->provider(true)->get_execution_mode('login'));
	}

	public function test_adapter_maps_true_to_ok(): void
	{
		$provider = $this->provider(true);
		$result   = $provider->deliver($this->context());

		$this->assertTrue($result->is_success());
		$this->assertSame(array('name' => 'Ada'), $provider->calls[0][0], 'Submission data passes through unchanged.');
		$this->assertSame('contact', $provider->calls[0][2], 'The form identifier passes through unchanged.');

		// Settings pass through, plus the submit-time data for providers that read it themselves.
		$settings = $provider->calls[0][1];
		$this->assertSame('x@example.com', $settings['to']);
		$this->assertArrayHasKey('_submission_meta', $settings);
		$this->assertSame(1, $settings['_delivery_id']);
		$this->assertSame(1, $settings['_attempt']);
	}

	public function test_adapter_maps_false_to_retry(): void
	{
		$result = $this->provider(false)->deliver($this->context());

		$this->assertFalse($result->is_success());
		$this->assertTrue($result->is_retryable());
		$this->assertSame('provider_failed', $result->get_code());
	}

	public function test_adapter_lets_exceptions_through(): void
	{
		$this->expectException(\RuntimeException::class);
		$this->provider(new \RuntimeException('boom'))->deliver($this->context());
	}

	/**
	 * @return DeliveryContext
	 */
	private function context(): DeliveryContext
	{
		return new DeliveryContext(array(
			'delivery_id'     => 1,
			'form_identifier' => 'contact',
			'submission_data' => array('name' => 'Ada'),
			'settings'        => array('to' => 'x@example.com'),
		));
	}

	/**
	 * A provider that only implements process_submission(), like a third-party one.
	 *
	 * @param bool|\Throwable $outcome Return value or exception.
	 * @return AbstractProvider
	 */
	private function provider($outcome): AbstractProvider
	{
		return new class($outcome) extends AbstractProvider {
			/** @var array */
			public $calls = array();

			/** @var bool|\Throwable */
			private $outcome;

			public function __construct($outcome)
			{
				$this->outcome = $outcome;
			}

			public function get_slug(): string
			{
				return 'legacy';
			}

			public function get_title(): string
			{
				return 'Legacy';
			}

			public function process_submission(array $submission_data, array $provider_settings, string $form_identifier): bool
			{
				$this->calls[] = array($submission_data, $provider_settings, $form_identifier);
				if ($this->outcome instanceof \Throwable) {
					throw $this->outcome;
				}
				return $this->outcome;
			}

			public function get_settings_fields(): array
			{
				return array();
			}
		};
	}
}
