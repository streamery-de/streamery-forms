<?php

/**
 * Third-party provider fixture: no background opt-in.
 *
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration\Fixtures;

use StreameryForms\Providers\AbstractProvider;

/**
 * Keeps the default execution mode (sync) and records its calls.
 */
class SyncTestProvider extends AbstractProvider
{
	public const SLUG = 'test-sync';

	/**
	 * @var int
	 */
	public static $calls = 0;

	/**
	 * Optional callback run inside process_submission().
	 *
	 * @var callable|null
	 */
	public static $during;

	public static function reset(): void
	{
		self::$calls  = 0;
		self::$during = null;
	}

	public function get_slug(): string
	{
		return self::SLUG;
	}

	public function get_title(): string
	{
		return 'Test sync';
	}

	public function process_submission(array $submission_data, array $provider_settings, string $form_identifier): bool
	{
		++self::$calls;

		if (null !== self::$during) {
			call_user_func(self::$during);
		}

		return true;
	}

	public function get_settings_fields(): array
	{
		return array();
	}
}
