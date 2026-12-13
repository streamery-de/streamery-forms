<?php

/**
 * Minimal WordPress stand-ins for the unit tests.
 *
 * Only used when WordPress is not loaded. In wp-env the same tests run against
 * the real functions (see tests/bootstrap.php).
 *
 * @package StreameryForms\Tests
 */

// phpcs:disable

if (! defined('ABSPATH')) {
	define('ABSPATH', sys_get_temp_dir() . '/');
}

if (! defined('MINUTE_IN_SECONDS')) {
	define('MINUTE_IN_SECONDS', 60);
	define('HOUR_IN_SECONDS', 3600);
	define('DAY_IN_SECONDS', 86400);
}

/**
 * Filters registered by tests: $GLOBALS['streamery_forms_test_filters'][$hook] = callable.
 */
$GLOBALS['streamery_forms_test_filters'] = array();

if (! function_exists('apply_filters')) {
	function apply_filters($hook, $value, ...$args)
	{
		if (isset($GLOBALS['streamery_forms_test_filters'][$hook])) {
			return call_user_func($GLOBALS['streamery_forms_test_filters'][$hook], $value, ...$args);
		}
		return $value;
	}
}

if (! function_exists('add_filter')) {
	function add_filter($hook, $callback)
	{
		$GLOBALS['streamery_forms_test_filters'][$hook] = $callback;
		return true;
	}
}

if (! function_exists('remove_all_filters')) {
	function remove_all_filters($hook)
	{
		unset($GLOBALS['streamery_forms_test_filters'][$hook]);
		return true;
	}
}

if (! function_exists('wp_rand')) {
	function wp_rand($min = 0, $max = 0)
	{
		return random_int((int) $min, (int) $max);
	}
}

if (! function_exists('wp_check_invalid_utf8')) {
	function wp_check_invalid_utf8($text, $strip = false)
	{
		return mb_check_encoding($text, 'UTF-8') ? $text : ($strip ? mb_scrub($text, 'UTF-8') : '');
	}
}

if (! function_exists('__')) {
	function __($text, $domain = 'default')
	{
		return $text;
	}
}

if (! class_exists('WP_Error')) {
	class WP_Error
	{
		private $code;
		private $message;

		public function __construct($code = '', $message = '')
		{
			$this->code    = $code;
			$this->message = $message;
		}

		public function get_error_code()
		{
			return $this->code;
		}

		public function get_error_message()
		{
			return $this->message;
		}
	}
}

if (! function_exists('is_wp_error')) {
	function is_wp_error($thing)
	{
		return $thing instanceof WP_Error;
	}
}

// The three helpers below mirror wp-includes/http.php, including the
// case-sensitive header lookup on plain arrays (real responses carry a
// case-insensitive dictionary).

if (! function_exists('wp_remote_retrieve_response_code')) {
	function wp_remote_retrieve_response_code($response)
	{
		if (is_wp_error($response) || ! isset($response['response']) || ! is_array($response['response'])) {
			return '';
		}
		return $response['response']['code'];
	}
}

if (! function_exists('wp_remote_retrieve_header')) {
	function wp_remote_retrieve_header($response, $header)
	{
		if (is_wp_error($response) || ! isset($response['headers'])) {
			return '';
		}
		if (isset($response['headers'][$header])) {
			return $response['headers'][$header];
		}
		return '';
	}
}

if (! function_exists('wp_remote_retrieve_body')) {
	function wp_remote_retrieve_body($response)
	{
		if (is_wp_error($response) || ! isset($response['body'])) {
			return '';
		}
		return $response['body'];
	}
}

if (! function_exists('wp_salt')) {
	function wp_salt($scheme = 'auth')
	{
		return 'unit-test-salt-' . $scheme;
	}
}

if (! function_exists('sanitize_text_field')) {
	function sanitize_text_field($str)
	{
		return trim(preg_replace('/[\r\n\t ]+/', ' ', strip_tags((string) $str)));
	}
}

if (! function_exists('is_email')) {
	function is_email($email)
	{
		return false !== filter_var((string) $email, FILTER_VALIDATE_EMAIL) ? $email : false;
	}
}

if (! function_exists('sanitize_email')) {
	function sanitize_email($email)
	{
		$email = trim((string) $email);
		return false !== filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : '';
	}
}

if (! function_exists('sanitize_title')) {
	function sanitize_title($title)
	{
		return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $title)), '-');
	}
}
