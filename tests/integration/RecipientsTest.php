<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Controllers\Submissions\Handler;
use StreameryForms\Core\FormRegistry;
use StreameryForms\Core\Recipients;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\Providers;
use StreameryForms\Providers\Registry;

/**
 * Recipient picked by the page, Reply-To and CC of e-mail notifications.
 */
class RecipientsTest extends \WP_UnitTestCase
{
	private const FORM = 'recipients-test-form';

	/**
	 * Mails caught by pre_wp_mail.
	 *
	 * @var array
	 */
	private $mails = array();

	/**
	 * @var int
	 */
	private $email_feed_id = 0;

	public function set_up()
	{
		parent::set_up();
		global $wpdb;

		Dispatcher::get_instance()->reset();
		update_option(Dispatcher::MODE_OPTION, Dispatcher::MODE_BACKGROUND);

		// One database feed, so each submission stores one entry.
		$wpdb->update($wpdb->prefix . 'streamery_forms_providers', array('is_active' => 0), array('provider_type' => 'database'));
		$this->create_feed('database', array());

		update_option(Recipients::OPTION, array(
			array('ref' => 'sales', 'label' => 'Sales', 'email' => 'sales@example.com'),
			array('ref' => 'contact:12', 'label' => 'Erika Muster', 'email' => 'erika@example.com'),
		));

		$this->mails = array();
		add_filter('pre_wp_mail', function ($return, $atts) {
			$this->mails[] = $atts;
			return true;
		}, 10, 2);
	}

	public function tear_down()
	{
		Dispatcher::get_instance()->reset();
		delete_option(Dispatcher::MODE_OPTION);
		delete_option(Recipients::OPTION);
		remove_all_filters('pre_wp_mail');
		remove_all_filters('streamery-forms/email/recipients');
		remove_all_filters('streamery-forms/email/recipient_choices');
		remove_all_filters('streamery-forms/form/recipient_ref');
		if (function_exists('as_unschedule_all_actions')) {
			as_unschedule_all_actions(Worker::HOOK, null, Worker::GROUP);
		}
		parent::tear_down();
	}

	public function test_rendered_form_carries_a_signed_reference()
	{
		$html = $this->render_form(array('recipientRef' => 'sales'));

		$this->assertStringContainsString('data-recipient="' . esc_attr(Recipients::sign('sales', self::FORM)) . '"', $html);
		$this->assertStringNotContainsString('sales@example.com', $html, 'The address never reaches the page.');
	}

	public function test_unknown_reference_is_not_rendered()
	{
		$this->assertStringNotContainsString('data-recipient', $this->render_form(array('recipientRef' => 'nobody')));
		$this->assertStringNotContainsString('data-recipient', $this->render_form(array()));
	}

	public function test_theme_can_pick_the_reference_per_page()
	{
		add_filter('streamery-forms/form/recipient_ref', function ($ref, $form_identifier) {
			return self::FORM === $form_identifier ? 'contact:12' : $ref;
		}, 10, 2);

		$this->assertStringContainsString(
			'data-recipient="' . esc_attr(Recipients::sign('contact:12', self::FORM)) . '"',
			$this->render_form(array())
		);
	}

	public function test_only_a_token_signed_for_this_form_resolves()
	{
		$this->assertSame('sales@example.com', Recipients::from_request(Recipients::sign('sales', self::FORM), self::FORM)['email']);

		$this->assertNull(Recipients::from_request(Recipients::sign('sales', 'other-form'), self::FORM), 'Token of another form.');
		$this->assertNull(Recipients::from_request('sales.' . str_repeat('0', 32), self::FORM), 'Forged signature.');
		$this->assertNull(Recipients::from_request('attacker@evil.example', self::FORM), 'An address is never accepted.');
		$this->assertNull(Recipients::from_request(Recipients::sign('nobody', self::FORM), self::FORM), 'Signed, but not in the list.');
	}

	public function test_theme_recipients_are_validated()
	{
		add_filter('streamery-forms/email/recipient_choices', function ($choices) {
			$choices['contact:99'] = array('label' => 'Max', 'email' => 'max@example.com');
			$choices['bad ref']    = array('email' => 'x@example.com');
			$choices['no-mail']    = array('email' => 'not-an-address');
			return $choices;
		});

		$choices = Recipients::choices(self::FORM);

		$this->assertSame('max@example.com', $choices['contact:99']['email']);
		$this->assertArrayNotHasKey('bad ref', $choices);
		$this->assertArrayNotHasKey('no-mail', $choices);
	}

	public function test_replace_sends_to_the_recipient_of_the_submission_on_every_attempt()
	{
		$this->email_feed(array('recipient_mode' => 'replace'));

		$this->submit('sales');
		$delivery = $this->only_delivery();

		$this->assertSame('sales@example.com', $delivery->context['recipient']['email']);
		$this->assertSame(array('sales@example.com'), $delivery->context['email_recipients']);

		// The list changes before the delivery runs: the submission keeps its recipient.
		update_option(Recipients::OPTION, array(array('ref' => 'sales', 'label' => 'Sales', 'email' => 'new-sales@example.com')));

		$this->assertTrue(Worker::get_instance()->process((int) $delivery->id, 'queue')->is_success());
		$this->assertSame('sales@example.com', $this->mails[0]['to']);
	}

	public function test_site_name_is_plain_text_in_sender_and_subject()
	{
		// WordPress stores this as "Cars &amp; Diggers".
		update_option('blogname', 'Cars & Diggers');
		$this->assertSame('Cars &amp; Diggers', get_bloginfo('name'));

		$fields = array_column((new \StreameryForms\Providers\Email())->get_settings_fields(), 'default', 'name');
		$this->assertSame('Cars & Diggers', $fields['from_name']);

		// A feed saved with the former, escaped default.
		$this->email_feed(array('from_name' => 'Cars &amp; Diggers', 'subject' => 'News from {site_name}', 'body' => '<p>{site_name}</p>'));
		$this->submit('');
		$this->assertTrue(Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue')->is_success());

		$this->assertContains('From: Cars & Diggers <forms@example.com>', $this->mails[0]['headers']);
		$this->assertSame('News from Cars & Diggers', $this->mails[0]['subject']);
		$this->assertStringContainsString('<p>Cars &amp; Diggers</p>', $this->mails[0]['message'], 'escaped once in HTML');
	}

	public function test_ignore_is_the_default()
	{
		$this->email_feed(array());

		$this->submit('sales');
		Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertSame('ops@example.com', $this->mails[0]['to']);
	}

	public function test_add_keeps_the_feed_address()
	{
		$this->email_feed(array('recipient_mode' => 'add'));

		$this->submit('contact:12');
		Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertSame('ops@example.com, erika@example.com', $this->mails[0]['to']);
	}

	public function test_recipient_placeholders()
	{
		$this->email_feed(array('recipient_mode' => 'replace', 'subject' => 'Inquiry for {recipient_name}'));

		$this->submit('contact:12');
		Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertSame('Inquiry for Erika Muster', $this->mails[0]['subject']);
	}

	public function test_recipients_filter_runs_once_at_submit_with_the_page()
	{
		$calls = array();
		add_filter('streamery-forms/email/recipients', function ($to, $form_identifier, $data, $page) use (&$calls) {
			$calls[] = $page;
			return array_merge($to, array('page-' . $page['post_id'] . '@example.com'));
		}, 10, 4);

		$this->email_feed(array('recipient_mode' => 'replace'));
		$this->submit('sales', 42);

		$this->assertCount(1, $calls);
		$this->assertSame(42, $calls[0]['post_id']);
		$this->assertSame('sales', $calls[0]['recipient']['ref']);

		Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertCount(1, $calls, 'Not worked out again when the delivery runs.');
		$this->assertSame('sales@example.com, page-42@example.com', $this->mails[0]['to']);
	}

	public function test_invalid_filter_results_are_dropped()
	{
		add_filter('streamery-forms/email/recipients', function () {
			return array('not-an-address', "evil@example.com\r\nBcc: x@example.com", 'ok@example.com');
		});

		$this->email_feed(array());
		$this->submit('');
		Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertSame('ok@example.com', $this->mails[0]['to']);
	}

	public function test_reply_to_and_cc_from_fields_are_validated()
	{
		$this->email_feed(array(
			'reply_to' => '{email}',
			'cc'       => 'boss@example.com, {email}; {name}, ops@example.com',
		));

		$this->submit('');
		Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$headers = $this->mails[0]['headers'];
		$this->assertContains('Reply-To: ada@example.com', $headers);
		// {name} is no address and ops@ is already in To.
		$this->assertContains('Cc: boss@example.com, ada@example.com', $headers);
	}

	public function test_reply_to_is_left_out_when_the_field_is_no_address()
	{
		$this->email_feed(array('reply_to' => '{name}'));

		$this->submit('');
		$result = Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertTrue($result->is_success(), 'The mail still goes out.');
		foreach ($this->mails[0]['headers'] as $header) {
			$this->assertStringStartsNotWith('Reply-To:', $header);
		}
	}

	public function test_a_field_with_several_addresses_is_not_split()
	{
		$this->email_feed(array('to_email' => '{email}', 'cc' => '{email}'));

		$this->submit('', 0, array('name' => 'Ada', 'email' => 'a@example.com, b@example.com'));
		$result = Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertSame('invalid_recipient', $result->get_code());
		// Only the failure notice to the site admin (FailureMailer) may go out.
		foreach ($this->mails as $mail) {
			$this->assertStringNotContainsString('a@example.com', wp_json_encode($mail));
		}
	}

	public function test_form_may_only_set_reply_to_to_a_field()
	{
		$email   = Registry::get_instance()->get_provider('email');
		$allowed = $email->filter_form_settings_overrides(array(
			'reply_to'       => '{email}',
			'cc'             => 'author@example.com',
			'recipient_mode' => 'replace',
			'to_email'       => 'attacker@example.com',
		));

		$this->assertSame(array('reply_to' => '{email}'), $allowed, 'CC, mode and address stay with the feed.');
		$this->assertSame(array(), $email->filter_form_settings_overrides(array('reply_to' => 'author@example.com')), 'No fixed address.');
		$this->assertSame(array(), $email->filter_form_settings_overrides(array('reply_to' => '{email}, author@example.com')));
		$this->assertSame(array('reply_to' => ''), $email->filter_form_settings_overrides(array('reply_to' => '')));
	}

	public function test_cc_in_block_attributes_is_ignored_when_sending()
	{
		$this->email_feed(array('cc' => ''));

		$form_config = array(
			'config'  => array(
				'provider_ids'       => array($this->email_feed_id),
				'form_title'         => 'Contact',
				'settings'           => array(),
				'provider_overrides' => array(
					$this->email_feed_id => array('settings' => array('cc' => 'author@example.com', 'recipient_mode' => 'replace')),
				),
			),
			'post_id' => 0,
			'recipient' => Recipients::resolve('sales', self::FORM),
		);
		(new Handler())->process(array('name' => 'Ada', 'email' => 'ada@example.com'), self::FORM, $form_config);
		Worker::get_instance()->process((int) $this->only_delivery()->id, 'queue');

		$this->assertSame('ops@example.com', $this->mails[0]['to']);
		$this->assertStringNotContainsString('author@example.com', wp_json_encode($this->mails[0]));
	}

	public function test_author_cannot_take_over_the_form_id_of_another_post()
	{
		$admin = self::factory()->user->create(array('role' => 'administrator'));
		$author = self::factory()->user->create(array('role' => 'author'));

		wp_set_current_user($admin);
		$original = self::factory()->post->create(array('post_author' => $admin, 'post_content' => $this->form_markup('taken-form', 1)));
		$this->assertSame($original, FormRegistry::get_instance()->get_form_config('taken-form')['post_id']);

		wp_set_current_user($author);
		self::factory()->post->create(array('post_author' => $author, 'post_content' => $this->form_markup('taken-form', 999)));

		$config = FormRegistry::get_instance()->get_form_config('taken-form');
		$this->assertSame($original, $config['post_id'], 'The original post keeps the form.');
		$this->assertSame(array(1), $config['config']['provider_ids']);

		// Once the original no longer has the form, another post may index it.
		wp_set_current_user($admin);
		wp_update_post(array('ID' => $original, 'post_content' => 'No form any more.'));
		wp_set_current_user($author);
		$copy = self::factory()->post->create(array('post_author' => $author, 'post_content' => $this->form_markup('taken-form', 7)));
		$this->assertSame($copy, FormRegistry::get_instance()->get_form_config('taken-form')['post_id']);
	}

	public function test_admin_may_move_a_form_to_another_post()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		self::factory()->post->create(array('post_content' => $this->form_markup('moved-form', 1)));
		$copy = self::factory()->post->create(array('post_content' => $this->form_markup('moved-form', 2)));

		$this->assertSame($copy, FormRegistry::get_instance()->get_form_config('moved-form')['post_id']);
	}

	public function test_rejected_token_is_recorded_and_shown()
	{
		$this->email_feed(array('recipient_mode' => 'replace'));
		$post_id = self::factory()->post->create(array('post_content' => $this->form_markup(self::FORM, $this->email_feed_id)));
		$this->assertGreaterThan(0, $post_id);

		$request = new \WP_REST_Request('POST', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/submit');
		$request->set_header('Content-Type', 'application/json');
		$request->set_body(wp_json_encode(array(
			'form_identifier' => self::FORM,
			'submission_data' => array('email' => 'ada@example.com'),
			'rendered_at'     => time() - 60,
			'recipient'       => Recipients::sign('sales', 'other-form'),
		)));
		$response = rest_do_request($request);
		$this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));

		$delivery = $this->only_delivery();
		$this->assertTrue($delivery->context['recipient_rejected']);
		$this->assertArrayNotHasKey('recipient', $delivery->context);
		$this->assertSame(array('ops@example.com'), $delivery->context['email_recipients']);

		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$list = rest_do_request(new \WP_REST_Request('GET', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/entries/' . (int) $delivery->entry_id . '/deliveries'));
		$this->assertStringContainsString('"recipient_rejected":true', wp_json_encode($list->get_data()));
	}

	public function test_sync_mode_uses_the_recipient_of_the_request()
	{
		update_option(Dispatcher::MODE_OPTION, Dispatcher::MODE_SYNC);
		$this->email_feed(array('recipient_mode' => 'replace'));

		$this->submit('sales');

		$this->assertSame('sales@example.com', $this->mails[0]['to']);
	}

	public function test_list_validation()
	{
		$saved = Recipients::save_list(array(
			array('label' => 'Vertrieb Süd', 'email' => 'sued@example.com'),
			array('label' => 'Vertrieb Süd', 'email' => 'sued2@example.com'),
			array('label' => '', 'email' => '', 'ref' => ''),
		));

		$this->assertSame(array('vertrieb-sud', 'vertrieb-sud-2'), array_column($saved, 'ref'));

		$error = Recipients::save_list(array(array('label' => 'X', 'email' => 'nope')));
		$this->assertWPError($error);

		$error = Recipients::save_list(array(
			array('ref' => 'a', 'email' => 'a@example.com'),
			array('ref' => 'a', 'email' => 'b@example.com'),
		));
		$this->assertWPError($error);
	}

	public function test_recipient_list_over_rest()
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));

		$request = new \WP_REST_Request('POST', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/settings/recipients');
		$request->set_header('X-WP-Nonce', wp_create_nonce('wp_rest'));
		$request->set_header('Content-Type', 'application/json');
		$request->set_body(wp_json_encode(array('recipients' => array(array('label' => 'Team', 'email' => 'team@example.com')))));

		$response = rest_do_request($request);
		$this->assertSame(200, $response->get_status());
		$this->assertSame('team', Recipients::get_list()[0]['ref']);

		$choices = rest_do_request(new \WP_REST_Request('GET', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/recipients/choices'));
		$this->assertSame(200, $choices->get_status());
		$this->assertSame('team@example.com', $choices->get_data()['choices'][0]['email']);

		wp_set_current_user(self::factory()->user->create(array('role' => 'author')));
		$for_author = rest_do_request(new \WP_REST_Request('GET', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/recipients/choices'));
		$this->assertSame(200, $for_author->get_status());
		$this->assertSame(array('ref' => 'team', 'label' => 'Team'), $for_author->get_data()['choices'][0], 'Authors do not see addresses.');

		wp_set_current_user(self::factory()->user->create(array('role' => 'subscriber')));
		$denied = rest_do_request(new \WP_REST_Request('GET', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/recipients/choices'));
		$this->assertSame(403, $denied->get_status());
	}

	/**
	 * Post content with one form block.
	 *
	 * @param string $form_id Form ID.
	 * @param int    $feed_id Provider feed of the form.
	 * @return string
	 */
	private function form_markup(string $form_id, int $feed_id): string
	{
		return '<!-- wp:streamery-forms/form {"formId":"' . $form_id . '","providerIds":[' . $feed_id . ']} --><form class="wp-block-streamery-forms-form"></form><!-- /wp:streamery-forms/form -->';
	}

	/**
	 * Renders a form block through the render_block filters.
	 *
	 * @param array $attrs Extra attributes.
	 * @return string
	 */
	private function render_form(array $attrs): string
	{
		return render_block(array(
			'blockName'    => 'streamery-forms/form',
			'attrs'        => array_merge(array('formId' => self::FORM), $attrs),
			'innerBlocks'  => array(),
			'innerHTML'    => '<form class="wp-block-streamery-forms-form"></form>',
			'innerContent' => array('<form class="wp-block-streamery-forms-form"></form>'),
		));
	}

	/**
	 * Submits through the handler as the REST controller does.
	 *
	 * @param string $ref     Recipient reference picked by the page ('' for none).
	 * @param int    $post_id Post the form is on.
	 * @param array  $data    Form data.
	 * @return array
	 */
	private function submit(string $ref, int $post_id = 0, array $data = array('name' => 'Ada', 'email' => 'ada@example.com')): array
	{
		$form_config = array(
			'config'  => array(
				'provider_ids' => array($this->email_feed_id),
				'form_title'   => 'Contact',
				'settings'     => array(),
			),
			'post_id' => $post_id,
		);

		if ('' !== $ref) {
			$form_config['recipient'] = Recipients::from_request(Recipients::sign($ref, self::FORM), self::FORM);
		}

		return (new Handler())->process($data, self::FORM, $form_config);
	}

	/**
	 * @param array $settings Settings on top of the defaults.
	 * @return void
	 */
	private function email_feed(array $settings): void
	{
		$this->email_feed_id = $this->create_feed('email', array_merge(array(
			'to_email'   => 'ops@example.com',
			'from_email' => 'forms@example.com',
			'from_name'  => 'Forms',
			'subject'    => 'New lead from {name}',
			'body'       => '{all_fields}',
		), $settings));
	}

	/**
	 * @param string $type     Provider slug.
	 * @param array  $settings Settings.
	 * @return int
	 */
	private function create_feed(string $type, array $settings): int
	{
		$feed                = new Providers();
		$feed->name          = ucfirst($type) . ' feed';
		$feed->provider_type = $type;
		$feed->settings      = $settings;
		$feed->is_active     = 1;
		$feed->date_created  = current_time('mysql');
		$feed->save();

		return (int) $feed->id;
	}

	/**
	 * @return Deliveries
	 */
	private function only_delivery()
	{
		$rows = Deliveries::where('feed_id', $this->email_feed_id)->get();
		$this->assertCount(1, $rows, 'Expected exactly one delivery for the e-mail feed.');

		return Deliveries::find((int) $rows[0]->id);
	}
}
