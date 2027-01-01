<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Core\FormRegistry;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Models\Deliveries;
use StreameryForms\Models\Entries;
use StreameryForms\Tests\Integration\Fixtures\TestProvider;

/**
 * Extension points for add-ons along the public submit route: field blocks,
 * validation and the action after storing.
 */
class AddonHooksTest extends \WP_UnitTestCase
{
	private const FORM = 'addon-hooks-form';

	private const HOOKS = array(
		'streamery-forms/field_blocks',
		'streamery-forms/submit/validation',
		'streamery-forms/submission_stored',
	);

	/**
	 * @var int
	 */
	private $feed_id;

	public function set_up()
	{
		parent::set_up();
		global $wpdb;

		TestProvider::reset();
		Dispatcher::get_instance()->reset();
		delete_option(Dispatcher::MODE_OPTION);
		delete_option(Dispatcher::STATUS_OPTION);

		// Exactly one active database feed, so one entry per submission.
		$wpdb->update($wpdb->prefix . 'streamery_forms_providers', array('is_active' => 0), array('provider_type' => 'database'));
		$this->create_feed('database');
		$this->feed_id = $this->create_feed(TestProvider::SLUG);

		add_filter('streamery-forms/field_blocks', function ($blocks) {
			$blocks['acme/rating'] = 'acme-rating';
			return $blocks;
		});
	}

	public function tear_down()
	{
		foreach (self::HOOKS as $hook) {
			remove_all_filters($hook);
		}
		Dispatcher::get_instance()->reset();
		parent::tear_down();
	}

	public function test_value_of_an_addon_block_is_stored()
	{
		$this->index_form();

		$response = $this->submit(array('email' => 'ada@example.com', 'rating' => '5', 'unknown' => 'x'));

		$this->assertSame(200, $response->get_status());
		$this->assertSame(array('email' => 'ada@example.com', 'rating' => '5'), $this->last_entry()->data);
	}

	public function test_without_registration_the_value_is_dropped()
	{
		remove_all_filters('streamery-forms/field_blocks');
		$this->index_form();

		$this->submit(array('email' => 'ada@example.com', 'rating' => '5'));

		$this->assertSame(array('email' => 'ada@example.com'), $this->last_entry()->data);
	}

	public function test_a_required_addon_block_is_enforced()
	{
		$this->index_form();

		$response = $this->submit(array('email' => 'ada@example.com'));

		$this->assertSame(422, $response->get_status());
		$this->assertArrayHasKey('rating', $response->get_data()['data']['field_errors']);
	}

	public function test_validation_filter_rejects_before_anything_is_stored()
	{
		$this->index_form();
		$stored = 0;
		$seen   = array();

		add_filter('streamery-forms/submit/validation', function ($validation, $form_identifier, $form_config) use (&$seen) {
			$seen = array($validation['data'], $form_identifier, array_keys($form_config['fields']));
			$validation['errors']['rating'] = 'Too low.';
			return $validation;
		}, 10, 3);
		add_action('streamery-forms/submission_stored', function () use (&$stored) {
			++$stored;
		});

		$before   = Entries::count();
		$response = $this->submit(array('email' => 'ada@example.com', 'rating' => '1'));

		$this->assertSame(422, $response->get_status());
		$this->assertSame(array('rating' => 'Too low.'), $response->get_data()['data']['field_errors']);
		$this->assertSame(array(array('email' => 'ada@example.com', 'rating' => '1'), self::FORM, array('email', 'rating')), $seen);
		$this->assertSame($before, Entries::count());
		$this->assertSame(0, $stored);
	}

	public function test_validation_filter_can_change_the_data()
	{
		$this->index_form();
		add_filter('streamery-forms/submit/validation', function ($validation) {
			$validation['data']['rating'] = '5 of 5';
			return $validation;
		});

		$this->submit(array('email' => 'ada@example.com', 'rating' => '5'));

		$this->assertSame('5 of 5', $this->last_entry()->data['rating']);
	}

	public function test_a_broken_validation_filter_keeps_the_result()
	{
		$this->index_form();
		add_filter('streamery-forms/submit/validation', '__return_null');

		$this->assertSame(422, $this->submit(array('email' => 'ada@example.com'))->get_status(), 'Errors of the schema stay.');
		$this->assertSame(200, $this->submit(array('email' => 'ada@example.com', 'rating' => '5'))->get_status());
		$this->assertSame('5', $this->last_entry()->data['rating']);
	}

	public function test_action_fires_once_after_the_entry_and_its_deliveries_exist()
	{
		$calls = array();

		add_action('streamery-forms/submission_stored', function ($entry_id, $data, $form_identifier, $form_config) use (&$calls) {
			$calls[] = array(
				'entry'      => null !== Entries::find($entry_id),
				'deliveries' => Deliveries::where('entry_id', $entry_id)->count(),
				'sent'       => count(TestProvider::$calls),
				'data'       => $data,
				'form'       => $form_identifier,
				'post_id'    => $form_config['post_id'],
			);
		}, 10, 4);

		update_option(Dispatcher::MODE_OPTION, Dispatcher::MODE_SYNC);
		$post_id = $this->index_form();
		$this->submit(array('email' => 'ada@example.com', 'rating' => '5'));

		$this->assertSame(
			array(
				array(
					'entry'      => true,
					'deliveries' => 1,
					'sent'       => 0,
					'data'       => array('email' => 'ada@example.com', 'rating' => '5'),
					'form'       => self::FORM,
					'post_id'    => $post_id,
				),
			),
			$calls
		);
		$this->assertCount(1, TestProvider::$calls, 'Sent after the action.');
	}

	public function test_a_failing_action_does_not_fail_the_submission()
	{
		$this->index_form();
		add_action('streamery-forms/submission_stored', function () {
			throw new \RuntimeException('add-on is broken');
		});

		$response = $this->submit(array('email' => 'ada@example.com', 'rating' => '5'));

		$this->assertSame(200, $response->get_status());
		$this->assertSame(1, Deliveries::where('entry_id', $this->last_entry()->id)->count());
	}

	private function index_form(): int
	{
		$content = sprintf(
			'<!-- wp:streamery-forms/form {"formId":"%s","providerIds":[%d]} --><form>'
			. '<!-- wp:streamery-forms/input {"name":"email","type":"email"} /-->'
			. '<!-- wp:group --><div class="wp-block-group"><!-- wp:acme/rating {"name":"rating","required":true} /--></div><!-- /wp:group -->'
			. '</form><!-- /wp:streamery-forms/form -->',
			self::FORM,
			$this->feed_id
		);

		$post_id = self::factory()->post->create(array('post_content' => $content));
		FormRegistry::get_instance()->index_post(get_post($post_id));

		return $post_id;
	}

	private function submit(array $data): \WP_REST_Response
	{
		$request = new \WP_REST_Request('POST', '/streamery-forms/v1/submit');
		$request->set_param('form_identifier', self::FORM);
		$request->set_param('submission_data', $data);
		$request->set_param('rendered_at', (time() - 60) * 1000);

		return rest_do_request($request);
	}

	private function last_entry()
	{
		return Entries::orderBy('id', 'DESC')->first();
	}

	private function create_feed(string $type): int
	{
		global $wpdb;

		$wpdb->insert($wpdb->prefix . 'streamery_forms_providers', array(
			'provider_type' => $type,
			'name'          => $type,
			'settings'      => '{}',
			'is_active'     => 1,
			'date_created'  => current_time('mysql'),
		));

		return (int) $wpdb->insert_id;
	}
}
