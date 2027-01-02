<?php

namespace StreameryForms\Admin;

defined('ABSPATH') || exit;

/**
 * Class Addons
 *
 * Add-ons for Streamery Forms, listed under Settings > Add-ons. The list ships
 * with the plugin: nothing is requested from another server, and the page only
 * links to the product pages.
 *
 * @package StreameryForms\Admin
 */
class Addons
{

	/**
	 * Known add-ons with their state on this site.
	 *
	 * @return array<int, array{slug: string, name: string, description: string, url: string, state: string, version: string, open: string}>
	 */
	public static function get_all(): array
	{
		$addons = array(
			array(
				'slug'        => 'streamery-bookings',
				'name'        => 'Streamery Bookings',
				'description' => __('Bookings for rentals, rooms and courses. Visitors see what is available and what it costs, you handle the requests in WordPress.', 'streamery-forms'),
				'url'         => 'https://streamery.de/bookings/',
				'page'        => 'streamery-bookings',
			),
		);

		/**
		 * Filters the add-ons under Settings > Add-ons. Return an empty array to
		 * hide the page, e.g. on client sites.
		 *
		 * @param array $addons List of add-ons: slug (plugin folder and main file),
		 *                      name, description, url (product page) and page
		 *                      (admin page to open while the add-on is active).
		 */
		$addons = apply_filters('streamery-forms/addons', $addons);

		if (!function_exists('get_plugins')) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$list    = array();

		foreach ((array) $addons as $addon) {
			$slug = is_array($addon) ? sanitize_key($addon['slug'] ?? '') : '';
			if ('' === $slug || empty($addon['name'])) {
				continue;
			}

			$file   = $slug . '/' . $slug . '.php';
			$state  = !isset($plugins[$file]) ? 'available' : (is_plugin_active($file) ? 'active' : 'inactive');
			$page   = sanitize_key($addon['page'] ?? '');
			$list[] = array(
				'slug'        => $slug,
				'name'        => (string) $addon['name'],
				'description' => (string) ($addon['description'] ?? ''),
				'url'         => esc_url_raw($addon['url'] ?? '', array('https')),
				'state'       => $state,
				'version'     => (string) ($plugins[$file]['Version'] ?? ''),
				'open'        => 'active' === $state && '' !== $page ? admin_url('admin.php?page=' . $page) : '',
			);
		}

		return $list;
	}

	/**
	 * Data for the admin app. Only for people who may install plugins or change
	 * the settings; editors do not get the list.
	 *
	 * @return array
	 */
	public static function get_script_data(): array
	{
		return \StreameryForms\Core\Capabilities::can_manage_settings() ? self::get_all() : array();
	}
}
