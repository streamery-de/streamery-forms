<?php

/**
 * Provider fixture for the worker tests.
 *
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration\Fixtures;

use StreameryForms\Delivery\DeliveryContext;
use StreameryForms\Delivery\DeliveryResult;
use StreameryForms\Providers\AbstractProvider;

/**
 * Returns whatever the test put into self::$next and records every call.
 */
class TestProvider extends AbstractProvider
{
	public const SLUG = 'test-delivery';

	/**
	 * DeliveryResult to return, or a Throwable to throw.
	 *
	 * @var DeliveryResult|\Throwable|null
	 */
	public static $next;

	/**
	 * Contexts of all deliver() calls.
	 *
	 * @var DeliveryContext[]
	 */
	public static $calls = array();

	/**
	 * Optional callback run inside deliver(), e.g. to simulate a concurrent worker.
	 *
	 * @var callable|null
	 */
	public static $during;

	/**
	 * Make get_settings_fields() throw, to simulate a broken provider while
	 * the worker builds the settings (before deliver()).
	 *
	 * @var bool
	 */
	public static $throw_in_settings = false;

	/**
	 * Number of process_submission() calls (the in-request path).
	 *
	 * @var int
	 */
	public static $process_calls = 0;

	public static function reset(): void
	{
		self::$next              = DeliveryResult::ok();
		self::$calls             = array();
		self::$during            = null;
		self::$throw_in_settings = false;
		self::$process_calls     = 0;
	}

	public function get_slug(): string
	{
		return self::SLUG;
	}

	public function get_title(): string
	{
		return 'Test delivery';
	}

	public function get_execution_mode(?string $action_type = null): string
	{
		return self::EXECUTION_ASYNC;
	}

	public function deliver(DeliveryContext $ctx): DeliveryResult
	{
		self::$calls[] = $ctx;

		if (null !== self::$during) {
			call_user_func(self::$during, $ctx);
		}

		if (self::$next instanceof \Throwable) {
			throw self::$next;
		}

		return self::$next instanceof DeliveryResult ? self::$next : DeliveryResult::ok();
	}

	public function process_submission(array $submission_data, array $provider_settings, string $form_identifier): bool
	{
		++self::$process_calls;
		return true;
	}

	public function get_settings_fields(): array
	{
		if (self::$throw_in_settings) {
			throw new \TypeError('broken settings definition');
		}

		return array(
			array(
				'name'                => 'note',
				'type'                => 'text',
				'allow_form_override' => true,
			),
		);
	}
}
