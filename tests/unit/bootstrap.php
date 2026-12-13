<?php

/**
 * Bootstrap for the unit tests without WordPress.
 *
 * Loads the Composer autoloader and the few WordPress functions the tested
 * classes touch. Anything that needs a database belongs in tests/integration.
 *
 * @package StreameryForms\Tests
 */

define('STREAMERY_FORMS_TESTS_UNIT', true);

require_once __DIR__ . '/wp-stubs.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
