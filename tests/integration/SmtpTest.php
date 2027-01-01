<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

/**
 * SMTP settings applied to every wp_mail() of the site: sender, Reply-To and
 * custom headers. The mails go through wp_mail() and phpmailer_init up to the
 * mock mailer of the WordPress test library, which does not send.
 */
class SmtpTest extends \WP_UnitTestCase
{
	private const OPTION = 'streamery_forms_smtp_settings';

	public function set_up()
	{
		parent::set_up();
		reset_phpmailer_instance();
		$this->configure(array());

		// The default sender, wordpress@localhost in wp-env, is not a valid
		// address: wp_mail() would fail before phpmailer_init.
		add_filter('wp_mail_from', function () {
			return 'wordpress@example.org';
		});
	}

	public function tear_down()
	{
		delete_option(self::OPTION);
		reset_phpmailer_instance();
		parent::tear_down();
	}

	private function configure(array $settings): void
	{
		update_option(self::OPTION, array_merge(array(
			'enabled'    => true,
			'host'       => 'smtp.example.com',
			'port'       => 587,
			'encryption' => 'tls',
			'auth'       => false,
			'from_email' => 'site@example.com',
			'from_name'  => 'Example Site',
		), $settings));
	}

	/**
	 * Sends a mail and returns the mailer.
	 *
	 * @param string[] $headers
	 * @return \MockPHPMailer
	 */
	private function send(array $headers = array())
	{
		$error = '';
		$catch = function ($wp_error) use (&$error) {
			$error = $wp_error->get_error_message();
		};
		add_action('wp_mail_failed', $catch);
		$sent = wp_mail('to@example.com', 'Subject', 'Body', $headers);
		remove_action('wp_mail_failed', $catch);
		$this->assertTrue($sent, $error);
		$mailer = tests_retrieve_phpmailer_instance();
		$this->assertSame('smtp', $mailer->Mailer, 'the SMTP settings are applied');
		return $mailer;
	}

	public function test_escaped_sender_name_is_decoded()
	{
		$this->configure(array('from_name' => 'Cars &amp; Diggers'));
		$this->assertSame('Cars & Diggers', $this->send()->FromName);
	}

	private function reply_to_addresses($mailer): array
	{
		return array_column(array_values($mailer->getReplyToAddresses()), 0);
	}

	public function test_reply_to_of_the_mail_is_kept()
	{
		$mailer = $this->send(array('Reply-To: Ada <ada@example.com>'));

		$this->assertSame(array('ada@example.com'), $this->reply_to_addresses($mailer));
		$this->assertStringContainsString('Reply-To: Ada <ada@example.com>', $mailer->get_sent()->header);
		$this->assertSame('site@example.com', $mailer->From);
		$this->assertSame('Example Site', $mailer->FromName);
	}

	public function test_several_reply_to_addresses_are_kept()
	{
		$mailer = $this->send(array('Reply-To: ada@example.com', 'Reply-To: grace@example.com'));

		$this->assertSame(array('ada@example.com', 'grace@example.com'), $this->reply_to_addresses($mailer));
	}

	public function test_sender_is_the_reply_to_if_the_mail_has_none()
	{
		$mailer = $this->send();

		$this->assertSame(array('site@example.com'), $this->reply_to_addresses($mailer));
	}

	public function test_reply_to_does_not_leak_into_the_next_mail()
	{
		$this->send(array('Reply-To: ada@example.com', 'X-Custom: one'));
		$mailer = $this->send();

		$this->assertSame(array('site@example.com'), $this->reply_to_addresses($mailer));
		$this->assertSame(array(), $mailer->getCustomHeaders());
	}

	public function test_custom_headers_are_kept()
	{
		$mailer = $this->send(array('List-Unsubscribe: <https://example.com/unsubscribe>', 'X-Custom: one'));

		$this->assertStringContainsString('List-Unsubscribe: <https://example.com/unsubscribe>', $mailer->get_sent()->header);
		$this->assertStringContainsString('X-Custom: one', $mailer->get_sent()->header);
	}

	public function test_without_a_sender_the_mail_is_left_alone()
	{
		$this->configure(array('from_email' => ''));

		$this->assertSame(array(), $this->reply_to_addresses($this->send()));
		$this->assertSame(array('ada@example.com'), $this->reply_to_addresses($this->send(array('Reply-To: ada@example.com'))));
	}
}
