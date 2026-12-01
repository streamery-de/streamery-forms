<?php

/**
 * Database migration removing last_delivery from webhook feed settings.
 *
 * @package StreameryForms
 * @subpackage Database\Migrations
 * @since 1.1.0
 */

namespace StreameryForms\Database\Migrations;

use StreameryForms\Interfaces\Migration;
use Prappo\WpEloquent\Database\Capsule\Manager as Capsule;

defined( 'ABSPATH' ) || exit;

/**
 * Class RemoveWebhookLastDelivery
 *
 * Up to 1.0.x the webhook wrote the outcome of the last delivery into the
 * feed settings. The delivery tables replace it; the leftover value (with a
 * possible error message) is removed.
 *
 * @package StreameryForms\Database\Migrations
 */
class RemoveWebhookLastDelivery implements Migration {


	/**
	 * Table name for the migration.
	 *
	 * @var string
	 */
	public static $table = 'streamery_forms_providers';

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public static function up() {
		if ( ! Capsule::schema()->hasTable( self::$table ) ) {
			return;
		}

		global $wpdb;
		$table = $wpdb->prefix . self::$table;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-time data migration, internal table name.
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, settings FROM `{$table}` WHERE settings LIKE %s", '%' . $wpdb->esc_like( '"last_delivery"' ) . '%' )
		);

		foreach ( $rows as $row ) {
			$settings = json_decode( (string) $row->settings, true );
			if ( ! is_array( $settings ) || ! array_key_exists( 'last_delivery', $settings ) ) {
				continue;
			}

			unset( $settings['last_delivery'] );
			$wpdb->update( $table, array( 'settings' => wp_json_encode( $settings ) ), array( 'id' => (int) $row->id ) );
		}
		// phpcs:enable
	}

	/**
	 * Reverse the migrations. The removed values cannot be restored.
	 *
	 * @return void
	 */
	public static function down() {}
}
