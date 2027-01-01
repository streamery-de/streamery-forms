<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Core\FormRegistry;
use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Models\Entries;
use StreameryForms\Models\Forms;

/**
 * Date/time fields with a range submit a second value, "{name}_end".
 */
class DateRangeTest extends \WP_UnitTestCase
{
	private const FORM = 'date-range-form';

	public function set_up()
	{
		parent::set_up();
		Dispatcher::get_instance()->reset();
	}

	public function test_start_and_end_are_stored()
	{
		$this->create_form('{"name":"stay","range":true}');

		$response = $this->submit(array('stay' => '2027-01-10', 'stay_end' => '2027-01-14', 'junk' => 'x'));

		$this->assertSame(200, $response->get_status(), wp_json_encode($response->get_data()));
		$data = $this->stored_data();
		$this->assertSame('2027-01-10', $data['stay']);
		$this->assertSame('2027-01-14', $data['stay_end'] ?? null);
		$this->assertArrayNotHasKey('junk', $data);
	}

	public function test_required_range_needs_both_values()
	{
		$this->create_form('{"name":"stay","range":true,"required":true}');

		$response = $this->submit(array('stay' => '2027-01-10', 'stay_end' => ''));

		$this->assertSame(422, $response->get_status());
		$this->assertSame(array('stay_end'), array_keys($response->get_data()['data']['field_errors']));
	}

	public function test_hidden_required_range_may_be_missing()
	{
		$this->create_form('{"name":"stay","range":true,"required":true,"conditionalShow":{"logic":"and","conditions":[{"field":"note","operator":"equals","value":"yes"}]}}');

		$this->assertSame(200, $this->submit(array('note' => 'no'))->get_status());
	}

	public function test_without_range_the_end_value_is_dropped()
	{
		$this->create_form('{"name":"stay"}');

		$this->assertSame(200, $this->submit(array('stay' => '2027-01-10', 'stay_end' => '2027-01-14'))->get_status());
		$this->assertArrayNotHasKey('stay_end', $this->stored_data());
	}

	public function test_forms_indexed_by_an_older_version_are_refreshed()
	{
		$this->create_form('{"name":"stay","range":true}');

		// As indexed before the end value was part of the schema.
		$row    = Forms::where('form_identifier', self::FORM)->first();
		$fields = $row->fields;
		unset($fields['stay_end']);
		$config                  = $row->config;
		$config['index_version'] = 2;
		$row->fields             = $fields;
		$row->config             = $config;
		$row->save();

		$this->assertSame(200, $this->submit(array('stay' => '2027-01-10', 'stay_end' => '2027-01-14'))->get_status());
		$this->assertSame('2027-01-14', $this->stored_data()['stay_end'] ?? null);
		$this->assertSame(FormRegistry::INDEX_VERSION, Forms::where('form_identifier', self::FORM)->first()->config['index_version']);
	}

	/**
	 * Page with a form holding a date field and a text field "note".
	 *
	 * @param string $date_attrs Attributes of the date block as JSON.
	 * @return void
	 */
	private function create_form(string $date_attrs): void
	{
		self::factory()->post->create(array(
			'post_content' => wp_slash(
				'<!-- wp:streamery-forms/form {"formId":"' . self::FORM . '"} --><form class="wp-block-streamery-forms-form">'
				. '<!-- wp:streamery-forms/date-time ' . $date_attrs . ' --><div></div><!-- /wp:streamery-forms/date-time -->'
				. '<!-- wp:streamery-forms/input {"name":"note"} --><div></div><!-- /wp:streamery-forms/input -->'
				. '</form><!-- /wp:streamery-forms/form -->'
			),
		));
	}

	/**
	 * @param array $data Submission data.
	 * @return \WP_REST_Response
	 */
	private function submit(array $data)
	{
		$request = new \WP_REST_Request('POST', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/submit');
		$request->set_header('Content-Type', 'application/json');
		$request->set_body(wp_json_encode(array(
			'form_identifier' => self::FORM,
			'submission_data' => $data,
			'rendered_at'     => time() - 60,
		)));

		return rest_do_request($request);
	}

	/**
	 * @return array Data of the stored entry.
	 */
	private function stored_data(): array
	{
		$entry = Entries::where('form_identifier', self::FORM)->orderBy('id', 'DESC')->first();
		$this->assertNotNull($entry);

		return (array) $entry->data;
	}
}
