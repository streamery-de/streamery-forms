<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Admin\Addons;

/**
 * Settings > Add-ons: state of each add-on, filter, and who gets the list.
 */
class AddonsTest extends \WP_UnitTestCase
{
	public function tear_down(): void
	{
		wp_cache_delete('plugins', 'plugins');
		parent::tear_down();
	}

	private function pretend_installed(): void
	{
		wp_cache_set('plugins', array('' => array('streamery-bookings/streamery-bookings.php' => array('Name' => 'Streamery Bookings', 'Version' => '9.9.9'))), 'plugins');
	}

	public function test_state_follows_the_installed_plugins(): void
	{
		wp_cache_set('plugins', array('' => array()), 'plugins');
		$addon = Addons::get_all()[0];
		$this->assertSame('available', $addon['state']);
		$this->assertSame('', $addon['open']);

		$this->pretend_installed();
		$addon = Addons::get_all()[0];
		$this->assertSame('inactive', $addon['state']);
		$this->assertSame('9.9.9', $addon['version']);
		$this->assertSame('', $addon['open']);

		update_option('active_plugins', array('streamery-bookings/streamery-bookings.php'));
		$addon = Addons::get_all()[0];
		$this->assertSame('active', $addon['state']);
		$this->assertSame(admin_url('admin.php?page=streamery-bookings'), $addon['open']);
	}

	public function test_filter_can_add_and_hide_addons(): void
	{
		add_filter('streamery-forms/addons', static function () {
			return array('broken', array('slug' => 'x'), array('slug' => 'my-addon', 'name' => 'Mine', 'url' => 'javascript:alert(1)'));
		});
		$addons = Addons::get_all();
		$this->assertCount(1, $addons);
		$this->assertSame('', $addons[0]['url']);

		add_filter('streamery-forms/addons', '__return_empty_array', 20);
		$this->assertSame(array(), Addons::get_all());
	}

	public function test_nothing_is_requested_from_another_server(): void
	{
		add_filter('pre_http_request', function ($pre, $args, $url) {
			$this->fail('Unexpected request to ' . $url);
		}, 10, 3);
		$this->assertNotEmpty(Addons::get_all());
	}

	public function test_only_settings_managers_get_the_list(): void
	{
		wp_set_current_user(self::factory()->user->create(array('role' => 'editor')));
		$this->assertSame(array(), Addons::get_script_data());
		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$this->assertNotEmpty(Addons::get_script_data());
	}
}
