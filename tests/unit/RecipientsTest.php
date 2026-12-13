<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StreameryForms\Core\Recipients;

/**
 * Signed recipient references and the list validation.
 */
class RecipientsTest extends TestCase
{
	public function test_token_round_trip()
	{
		$token = Recipients::sign('contact:12', 'footer-form');

		$this->assertStringStartsWith('contact:12.', $token);
		$this->assertSame('contact:12', Recipients::verify($token, 'footer-form'));
	}

	public function test_token_is_bound_to_the_form()
	{
		$this->assertNull(Recipients::verify(Recipients::sign('sales', 'form-a'), 'form-b'));
	}

	public function test_tampered_tokens_are_rejected()
	{
		$token = Recipients::sign('sales', 'form-a');

		$this->assertNull(Recipients::verify('support' . substr($token, 5), 'form-a'), 'Other reference, same signature.');
		$this->assertNull(Recipients::verify(substr($token, 0, -1) . 'x', 'form-a'), 'Changed signature.');
		$this->assertNull(Recipients::verify('sales', 'form-a'), 'No signature.');
		$this->assertNull(Recipients::verify('', 'form-a'));
		$this->assertNull(Recipients::verify($token, ''));
	}

	public function test_addresses_are_no_valid_references()
	{
		$this->assertTrue(Recipients::is_valid_ref('contact:12'));
		$this->assertTrue(Recipients::is_valid_ref('sales_north-2.de'));
		$this->assertFalse(Recipients::is_valid_ref('someone@example.com'));
		$this->assertFalse(Recipients::is_valid_ref('a b'));
		$this->assertFalse(Recipients::is_valid_ref(''));
		$this->assertFalse(Recipients::is_valid_ref(str_repeat('a', 65)));
	}

	public function test_list_gets_unique_keys_and_reports_invalid_rows()
	{
		$result = Recipients::sanitize_list(array(
			array('label' => 'Sales North', 'email' => 'north@example.com'),
			array('label' => 'Sales North', 'email' => 'north2@example.com'),
			array('label' => '', 'email' => ''),
			array('label' => 'Broken', 'email' => 'not-an-address'),
			array('ref' => 'bad key', 'label' => 'Bad', 'email' => 'bad@example.com'),
			array('ref' => 'sales-north', 'label' => 'Twice', 'email' => 'twice@example.com'),
		));

		$this->assertSame(array('sales-north', 'sales-north-2'), array_column($result['list'], 'ref'));
		$this->assertCount(3, $result['errors']);
	}
}
