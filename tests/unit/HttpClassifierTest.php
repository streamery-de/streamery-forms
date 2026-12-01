<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Delivery\HttpClassifier;

/**
 * Classification of HTTP results into success, retryable and final.
 */
class HttpClassifierTest extends TestCase
{
	/**
	 * @param int    $status  Status.
	 * @param array  $headers Headers.
	 * @param string $body    Body.
	 * @return array
	 */
	private function response(int $status, array $headers = array(), string $body = ''): array
	{
		// Real responses carry a case-insensitive header dictionary.
		$dictionary = class_exists('\\WpOrg\\Requests\\Utility\\CaseInsensitiveDictionary')
			? new \WpOrg\Requests\Utility\CaseInsensitiveDictionary($headers)
			: array_change_key_case($headers, CASE_LOWER);

		return array(
			'response' => array('code' => $status, 'message' => ''),
			'headers'  => $dictionary,
			'body'     => $body,
		);
	}

	public function test_2xx_is_success(): void
	{
		$result = HttpClassifier::classify($this->response(201, array('Content-Type' => 'application/json'), '{"ok":true}'), array('url' => 'https://example.com'));

		$this->assertTrue($result->is_success());
		$this->assertFalse($result->is_retryable());
		$this->assertSame('201', $result->get_code());
		$this->assertSame(array('url' => 'https://example.com'), $result->get_request());
		$this->assertSame(201, $result->get_response()['status']);
		$this->assertSame('application/json', $result->get_response()['headers']['content-type']);
		$this->assertSame('{"ok":true}', $result->get_response()['body']);
	}

	public function test_network_error_is_retryable(): void
	{
		$result = HttpClassifier::classify(new \WP_Error('http_request_failed', 'cURL error 6: Could not resolve host'));

		$this->assertFalse($result->is_success());
		$this->assertTrue($result->is_retryable());
		$this->assertSame('network_error', $result->get_code());
	}

	public function test_timeout_is_retryable(): void
	{
		$result = HttpClassifier::classify(new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 10001 milliseconds'));

		$this->assertTrue($result->is_retryable());
		$this->assertSame('timeout', $result->get_code());
	}

	/**
	 * @return array<string, array{int}>
	 */
	public function retryable_status_provider(): array
	{
		return array(
			'408 Request Timeout'     => array(408),
			'429 Too Many Requests'   => array(429),
			'500 Internal Error'      => array(500),
			'502 Bad Gateway'         => array(502),
			'503 Service Unavailable' => array(503),
		);
	}

	/**
	 * @dataProvider retryable_status_provider
	 */
	public function test_retryable_status(int $status): void
	{
		$result = HttpClassifier::classify($this->response($status));

		$this->assertFalse($result->is_success());
		$this->assertTrue($result->is_retryable());
		$this->assertSame('http_' . $status, $result->get_code());
	}

	/**
	 * @return array<string, array{int}>
	 */
	public function final_status_provider(): array
	{
		return array(
			'400 Bad Request'  => array(400),
			'401 Unauthorized' => array(401),
			'403 Forbidden'    => array(403),
			'404 Not Found'    => array(404),
			'410 Gone'         => array(410),
			'422 Unprocessable' => array(422),
			'301 not followed' => array(301),
		);
	}

	/**
	 * @dataProvider final_status_provider
	 */
	public function test_final_status(int $status): void
	{
		$result = HttpClassifier::classify($this->response($status));

		$this->assertFalse($result->is_success());
		$this->assertFalse($result->is_retryable());
		$this->assertSame('http_' . $status, $result->get_code());
	}

	public function test_missing_status_is_retryable(): void
	{
		$result = HttpClassifier::classify(array('response' => array('code' => 0, 'message' => ''), 'headers' => array(), 'body' => ''));

		$this->assertTrue($result->is_retryable());
		$this->assertSame('network_error', $result->get_code());
	}

	public function test_429_passes_retry_after_on(): void
	{
		$result = HttpClassifier::classify($this->response(429, array('Retry-After' => '120')));

		$this->assertTrue($result->is_retryable());
		$this->assertSame(120, $result->get_retry_after());
		$this->assertSame('120', $result->get_response()['headers']['retry-after']);
	}

	public function test_retry_after_on_final_status_is_ignored(): void
	{
		$result = HttpClassifier::classify($this->response(400, array('Retry-After' => '120')));

		$this->assertFalse($result->is_retryable());
		$this->assertNull($result->get_retry_after());
	}

	public function test_secret_across_the_size_limit_leaves_no_prefix(): void
	{
		$secret = 'supersecret-token';
		$body   = str_repeat('x', HttpClassifier::MAX_BODY_BYTES - 6) . $secret;
		$result = HttpClassifier::classify($this->response(500, array(), $body), array(), array($secret));

		$this->assertStringNotContainsString('supers', $result->get_response()['body']);
	}

	public function test_long_body_is_truncated_on_a_character_boundary(): void
	{
		// 3-byte characters, so the 64 KB cut falls inside one.
		$body   = str_repeat('€', 30000);
		$result = HttpClassifier::classify($this->response(500, array(), $body));
		$stored = $result->get_response();

		$this->assertTrue($stored['body_truncated']);
		$this->assertLessThanOrEqual(HttpClassifier::MAX_BODY_BYTES, strlen($stored['body']));
		$this->assertSame(1, preg_match('//u', $stored['body']), 'Truncated body must stay valid UTF-8.');
	}
}
