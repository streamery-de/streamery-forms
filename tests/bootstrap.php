<?php

/**
 * Bootstrap for the WordPress integration tests (wp-env "tests-cli").
 *
 * Loads the WordPress test library and the plugin as a must-use plugin. The
 * plugin's own schema upgrade (Install::maybe_upgrade_database()) creates the
 * tables on plugins_loaded.
 *
 * @package StreameryForms\Tests
 */

$streamery_forms_tests_dir = getenv('WP_TESTS_DIR');
if (! $streamery_forms_tests_dir) {
	$streamery_forms_tests_dir = '/wordpress-phpunit';
}

if (! file_exists($streamery_forms_tests_dir . '/includes/functions.php')) {
	fwrite(STDERR, "WordPress test library not found in {$streamery_forms_tests_dir}. Run the suite in wp-env (npm run test:php) or set WP_TESTS_DIR.\n");
	exit(1);
}

$streamery_forms_root = dirname(__DIR__);

if (! defined('WP_TESTS_PHPUNIT_POLYFILLS_PATH')) {
	define('WP_TESTS_PHPUNIT_POLYFILLS_PATH', $streamery_forms_root . '/vendor/yoast/phpunit-polyfills');
}

require_once $streamery_forms_tests_dir . '/includes/functions.php';

tests_add_filter('muplugins_loaded', function () use ($streamery_forms_root) {
	require $streamery_forms_root . '/streamery-forms.php';
});

// A provider whose outcome each test controls (see Fixtures\TestProvider).
tests_add_filter('streamery-forms/available_providers', function ($providers) use ($streamery_forms_root) {
	require_once $streamery_forms_root . '/tests/integration/Fixtures/TestProvider.php';
	require_once $streamery_forms_root . '/tests/integration/Fixtures/SyncTestProvider.php';
	$providers[] = \StreameryForms\Tests\Integration\Fixtures\TestProvider::class;
	$providers[] = \StreameryForms\Tests\Integration\Fixtures\SyncTestProvider::class;
	return $providers;
});

require $streamery_forms_tests_dir . '/includes/bootstrap.php';

// The tests use the fixture directly (e.g. TestProvider::reset() in set_up),
// possibly before the registry -- and with it the filter above -- has run.
require_once $streamery_forms_root . '/tests/integration/Fixtures/TestProvider.php';
require_once $streamery_forms_root . '/tests/integration/Fixtures/SyncTestProvider.php';
