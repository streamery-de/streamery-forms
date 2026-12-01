<?php

/**
 * Provider fixture that behaves like a third-party provider which has not
 * opted in to background delivery.
 *
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration\Fixtures;

use StreameryForms\Providers\AbstractProvider;

/**
 * Runs in the request (default execution mode) and records every call.
 */
class SyncTestProvider extends AbstractProvider
{
	public const SLUG = 'test-sync';

	/**
	 * Throwable to throw from process_submission(), if any.
	 *
	 * @var \Throwable|null
	 */
	public static $throw;

	/**
	 * Number of process_submission() calls.
	 *
	 * @var int
	 */
	public static $calls = 0;

	public static function reset(): void
	{
		self::$throw = null;
		self::$calls = 0;
	}

	public function get_slug(): string
	{
		return self::SLUG;
	}

	public function get_title(): string
	{
		return 'Sync test';
	}

	public function process_submission(array $submission_data, array $provider_settings, string $form_identifier): bool
	{
		++self::$calls;

		if (null !== self::$throw) {
			throw self::$throw;
		}

		return true;
	}

	public function get_settings_fields(): array
	{
		return array();
	}
}
