<?php

/**
 * Bootstrap for the unit tests without WordPress.
 *
 * Loads the Composer autoloader and the few WordPress functions the tested
 * classes touch. Anything that needs a database belongs in tests/integration.
 *
 * @package StreameryForms\Tests
 */

if (! defined('ABSPATH')) {
	fwrite(STDERR, "Run the unit tests with the WordPress stubs prepended: composer test:unit\n");
	exit(1);
}

define('STREAMERY_FORMS_TESTS_UNIT', true);

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
