<?php

/**
 * Database migration for adding delivery_id to the email logs table.
 *
 * @package StreameryForms
 * @subpackage Database\Migrations
 * @since 1.1.0
 */

namespace StreameryForms\Database\Migrations;

use StreameryForms\Interfaces\Migration;
use Prappo\WpEloquent\Database\Capsule\Manager as Capsule;
use Prappo\WpEloquent\Database\Schema\Blueprint;

defined( 'ABSPATH' ) || exit;

/**
 * Class AddDeliveryIdToEmailLogs
 *
 * Links an e-mail log row to the delivery that sent it, so the inbox can show
 * which mails belong to an entry.
 *
 * @package StreameryForms\Database\Migrations
 */
class AddDeliveryIdToEmailLogs implements Migration {


	/**
	 * Table name for the migration.
	 *
	 * @var string
	 */
	public static $table = 'streamery_forms_email_logs';

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public static function up() {
		if ( ! Capsule::schema()->hasTable( self::$table ) ) {
			return;
		}

		if ( Capsule::schema()->hasColumn( self::$table, 'delivery_id' ) ) {
			return;
		}

		Capsule::schema()->table(
            self::$table,
            function ( Blueprint $table ) {
				$table->unsignedBigInteger( 'delivery_id' )->nullable();
				$table->index( 'delivery_id' );
			}
        );
	}

	/**
	 * Reverse the migrations.
	 *
	 * @return void
	 */
	public static function down() {
		if ( ! Capsule::schema()->hasTable( self::$table ) ) {
			return;
		}

		if ( ! Capsule::schema()->hasColumn( self::$table, 'delivery_id' ) ) {
			return;
		}

		Capsule::schema()->table(
            self::$table,
            function ( Blueprint $table ) {
				$table->dropIndex( array( 'delivery_id' ) );
				$table->dropColumn( 'delivery_id' );
			}
        );
	}
}
