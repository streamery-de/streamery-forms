<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Core\FormRegistry;
use StreameryForms\Core\UploadTokens;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Models\Entries;
use StreameryForms\Providers\Email;
use StreameryForms\Providers\Registry;

/**
 * Upload tokens along the public submit route: kept when the submission is
 * rejected, used up exactly once when it is accepted.
 */
class UploadTokenSubmitTest extends \WP_UnitTestCase
{
	private const FORM = 'upload-token-form';

	/**
	 * @var int Feed ID of the database provider.
	 */
	private $feed_id = 0;

	public function set_up()
	{
		parent::set_up();
		global $wpdb;

		Dispatcher::get_instance()->reset();

		// Exactly one active database feed, so one entry per submission.
		$wpdb->update($wpdb->prefix . 'streamery_forms_providers', array('is_active' => 0), array('provider_type' => 'database'));
		$wpdb->insert($wpdb->prefix . 'streamery_forms_providers', array(
			'provider_type' => 'database',
			'name'          => 'database',
			'settings'      => '{}',
			'is_active'     => 1,
			'date_created'  => current_time('mysql'),
		));
		$this->feed_id = (int) $wpdb->insert_id;
	}

	public function tear_down()
	{
		Dispatcher::get_instance()->reset();
		parent::tear_down();
	}

	public function test_required_file_survives_a_validation_error()
	{
		$this->index_form(true);
		$token = $this->upload('cv.pdf');

		$rejected = $this->submit(array('email' => 'not-an-address', 'cv' => array(array('token' => $token))));
		$this->assertSame(422, $rejected->get_status());
		$this->assertSame(array('email'), array_keys($rejected->get_data()['data']['field_errors']));

		$accepted = $this->submit(array('email' => 'ada@example.com', 'cv' => array(array('token' => $token))));
		$this->assertSame(200, $accepted->get_status());
		$this->assertSame(array('cv.pdf'), $this->stored_files());
	}

	public function test_optional_file_is_not_lost_silently_after_a_validation_error()
	{
		$this->index_form(false);
		$files = array(array('token' => $this->upload('a.pdf')), array('token' => $this->upload('b.pdf')));

		$this->assertSame(422, $this->submit(array('email' => 'nope', 'cv' => $files))->get_status());
		$this->assertSame(422, $this->submit(array('email' => 'still nope', 'cv' => $files))->get_status());
		$this->assertSame(200, $this->submit(array('email' => 'ada@example.com', 'cv' => $files))->get_status());
		$this->assertSame(array('a.pdf', 'b.pdf'), $this->stored_files());
	}

	public function test_token_is_used_up_by_an_accepted_submission()
	{
		$this->index_form(true);
		$data = array('email' => 'ada@example.com', 'cv' => array(array('token' => $this->upload('cv.pdf'))));

		$this->assertSame(200, $this->submit($data)->get_status());

		$second = $this->submit($data);
		$this->assertSame(422, $second->get_status());
		$this->assertSame(array('cv'), array_keys($second->get_data()['data']['field_errors']));
	}

	public function test_optional_file_survives_a_failed_storage()
	{
		$this->index_form(false);
		$data = array('email' => 'ada@example.com', 'cv' => array(array('token' => $this->upload('cv.pdf'))));

		$this->set_database_feed(0);
		$this->assertSame(500, $this->submit($data)->get_status());

		$this->set_database_feed(1);
		$this->assertSame(200, $this->submit($data)->get_status());
		$this->assertSame(array('cv.pdf'), $this->stored_files());

		// Used up now, like after any other accepted submission.
		$this->assertSame(200, $this->submit($data)->get_status());
		$this->assertSame(array(), $this->stored_files());
	}

	public function test_file_of_a_stored_entry_is_not_handed_out_again()
	{
		$this->index_form(false);
		$token = $this->upload('cv.pdf');
		$data  = array('email' => 'ada@example.com', 'cv' => array(array('token' => $token)));

		// A second required provider without a feed: the entry is stored, the
		// submission still fails.
		$registry  = Registry::get_instance();
		$property  = new \ReflectionProperty(Registry::class, 'providers');
		$property->setAccessible(true);
		$providers = $property->getValue($registry);
		$required  = $this->getMockBuilder(Email::class)->disableOriginalConstructor()->onlyMethods(array('is_required'))->getMock();
		$required->method('is_required')->willReturn(true);
		$property->setValue($registry, $providers + array('test-required' => $required));

		try {
			$status = $this->submit($data)->get_status();
		} finally {
			$property->setValue($registry, $providers);
		}

		$this->assertSame(500, $status);
		$this->assertSame(array('cv.pdf'), $this->stored_files());
		$this->assertNull(UploadTokens::peek($token), 'The file belongs to the stored entry.');
	}

	public function test_token_listed_twice_attaches_the_file_once()
	{
		$this->index_form(false);
		$token = $this->upload('cv.pdf');

		$response = $this->submit(array('email' => 'ada@example.com', 'cv' => array(array('token' => $token), array('token' => $token))));

		$this->assertSame(200, $response->get_status());
		$this->assertSame(array('cv.pdf'), $this->stored_files());
	}

	public function test_of_two_concurrent_submissions_only_one_gets_the_file()
	{
		$this->index_form(true);
		$token  = $this->upload('cv.pdf');
		$before = Entries::count();

		// Another request uses the token after this one passed validation and
		// right before it claims the token itself.
		add_action('delete_transient_streamery_forms_upload_' . $token, function () use ($token) {
			$this->delete_token_row($token);
		});

		$response = $this->submit(array('email' => 'ada@example.com', 'cv' => array(array('token' => $token))));

		$this->assertSame(409, $response->get_status());
		$this->assertSame($before, Entries::count(), 'Nothing is stored for the request that lost.');
	}

	public function test_consume_trusts_the_deletion_not_the_read()
	{
		$token = $this->upload('cv.pdf');
		$this->assertIsArray(UploadTokens::peek($token));

		// This request still has the token in its object cache.
		$this->delete_token_row($token);
		$this->assertIsArray(UploadTokens::peek($token));

		$this->assertNull(UploadTokens::consume($token));
	}

	private function set_database_feed(int $active): void
	{
		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'streamery_forms_providers',
			array('is_active' => $active),
			array('id' => $this->feed_id)
		);
	}

	private function delete_token_row(string $token): void
	{
		global $wpdb;
		$wpdb->delete($wpdb->options, array('option_name' => '_transient_streamery_forms_upload_' . $token));
	}

	private function upload(string $name): string
	{
		return UploadTokens::issue(array(
			'name'          => $name,
			'original_name' => $name,
			'type'          => 'application/pdf',
			'size'          => 1234,
			'path'          => '/tmp/' . $name,
			'url'           => 'http://example.org/wp-content/uploads/streamery-forms/' . $name,
		));
	}

	private function index_form(bool $file_required): void
	{
		$content = sprintf(
			'<!-- wp:streamery-forms/form {"formId":"%s"} --><form>'
			. '<!-- wp:streamery-forms/input {"name":"email","type":"email","required":true} /-->'
			. '<!-- wp:streamery-forms/file {"name":"cv","multiple":true,"maxFiles":3,"required":%s} /-->'
			. '</form><!-- /wp:streamery-forms/form -->',
			self::FORM,
			$file_required ? 'true' : 'false'
		);

		$post_id = self::factory()->post->create(array('post_content' => $content));
		FormRegistry::get_instance()->index_post(get_post($post_id));
	}

	private function submit(array $data): \WP_REST_Response
	{
		$request = new \WP_REST_Request('POST', '/streamery-forms/v1/submit');
		$request->set_param('form_identifier', self::FORM);
		$request->set_param('submission_data', $data);
		$request->set_param('rendered_at', (time() - 60) * 1000);

		return rest_do_request($request);
	}

	/**
	 * @return array<int, string> File names of the latest entry.
	 */
	private function stored_files(): array
	{
		return array_column(Entries::orderBy('id', 'DESC')->first()->data['cv'] ?? array(), 'original_name');
	}
}
