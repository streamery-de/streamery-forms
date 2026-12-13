<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Delivery\Redactor;

/**
 * Masking of secrets and cutting of bodies before an attempt is stored.
 */
class RedactorTest extends TestCase
{
	public function test_credential_headers_are_masked_by_name(): void
	{
		$headers = Redactor::headers(array(
			'Authorization'               => 'Bearer abc123',
			'X-Api-Key'                   => 'k-123',
			'X-Streamery-Forms-Signature' => 'sha256=deadbeef',
			'Cookie'                      => 'a=b',
			'Content-Type'                => 'application/json',
		));

		$this->assertSame(Redactor::MASK, $headers['Authorization']);
		$this->assertSame(Redactor::MASK, $headers['X-Api-Key']);
		$this->assertSame(Redactor::MASK, $headers['X-Streamery-Forms-Signature']);
		$this->assertSame(Redactor::MASK, $headers['Cookie']);
		$this->assertSame('application/json', $headers['Content-Type']);
	}

	public function test_extra_header_names_are_masked_case_insensitively(): void
	{
		$headers = Redactor::headers(array('X-Custom' => 'value-1'), array(), array('x-custom'));

		$this->assertSame(Redactor::MASK, $headers['X-Custom']);
	}

	public function test_known_secret_is_masked_in_any_header_value(): void
	{
		$headers = Redactor::headers(array('X-Forwarded-Info' => 'via supersecret-token'), array('supersecret-token'));

		$this->assertSame('via ' . Redactor::MASK, $headers['X-Forwarded-Info']);
	}

	public function test_secret_is_masked_in_plain_url_and_json_encoded_form(): void
	{
		$secret = 'p@ss/w"rd';
		$text   = 'raw=' . $secret . ' url=' . rawurlencode($secret) . ' form=' . urlencode($secret) . ' json=' . substr(json_encode($secret), 1, -1);

		$masked = Redactor::text($text, array($secret));

		$this->assertStringNotContainsString('ss/w', $masked);
		$this->assertStringNotContainsString('w%22rd', $masked);
		$this->assertSame(4, substr_count($masked, Redactor::MASK));
	}

	public function test_short_secrets_are_not_searched_in_text(): void
	{
		$this->assertSame('a1b2', Redactor::text('a1b2', array('1')));
	}

	public function test_longer_secret_containing_a_shorter_one_is_masked_whole(): void
	{
		$masked = Redactor::text('token=abcdefgh', array('abcd', 'abcdefgh'));

		$this->assertSame('token=' . Redactor::MASK, $masked);
	}

	public function test_credential_query_parameters_are_masked(): void
	{
		$this->assertSame(
			'https://x.test/h?api_key=' . Redactor::MASK . '&page=2&access_token=' . Redactor::MASK,
			Redactor::url('https://x.test/h?api_key=abc123456&page=2&access_token=zz99')
		);
		$this->assertSame(
			'Failed to open https://x.test/h?sig=' . Redactor::MASK . ' (timeout)',
			Redactor::url('Failed to open https://x.test/h?sig=deadbeef (timeout)')
		);
	}

	public function test_url_password_is_masked(): void
	{
		$url = Redactor::url('https://user:hunter22@example.com/hook?key=topsecret1', array('topsecret1'));

		$this->assertSame('https://user:' . Redactor::MASK . '@example.com/hook?key=' . Redactor::MASK, $url);
	}

	public function test_url_userinfo_without_password_is_masked(): void
	{
		$this->assertSame(
			'https://' . Redactor::MASK . '@example.com/h',
			Redactor::url('https://TOKEN123456@example.com/h')
		);
	}

	public function test_url_password_containing_an_at_sign_is_masked_whole(): void
	{
		$this->assertSame(
			'https://u:' . Redactor::MASK . '@example.com/h',
			Redactor::url('https://u:p@ss1234@example.com/h')
		);
	}

	public function test_url_with_an_at_sign_outside_the_userinfo_is_kept(): void
	{
		foreach (array('https://example.com/h/@me', 'https://example.com?mail=a@b.com') as $url) {
			$this->assertSame($url, Redactor::url($url));
		}
	}

	public function test_non_ascii_secret_is_masked_in_both_json_escapings(): void
	{
		$secret = 'pässwörd/1';

		foreach (array(0, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) as $flags) {
			$this->assertSame(
				'{"a":"' . Redactor::MASK . '"}',
				Redactor::text(json_encode(array('a' => $secret), $flags), array($secret))
			);
		}
	}

	public function test_body_within_limit_is_kept(): void
	{
		$result = Redactor::body('{"a":1}', 64);

		$this->assertSame('{"a":1}', $result['body']);
		$this->assertFalse($result['truncated']);
		$this->assertSame(7, $result['bytes']);
	}

	public function test_body_is_cut_without_splitting_utf8(): void
	{
		$body   = str_repeat('ä', 10); // 20 bytes
		$result = Redactor::body($body, 5);

		$this->assertTrue($result['truncated']);
		$this->assertSame(20, $result['bytes']);
		$this->assertLessThanOrEqual(5, strlen($result['body']));
		$this->assertSame(1, preg_match('//u', $result['body']), 'The cut body must still be valid UTF-8.');
	}
}
