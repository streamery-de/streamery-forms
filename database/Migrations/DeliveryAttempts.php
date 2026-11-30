<?php

/**
 * Database migration for the delivery attempts table.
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
 * Class DeliveryAttempts
 *
 * One row per attempt of a delivery, with the request that was sent and the
 * response that came back (both JSON). started_at is UTC.
 *
 * @package StreameryForms\Database\Migrations
 */
class DeliveryAttempts implements Migration {


	/**
	 * Table name for the migration.
	 *
	 * @var string
	 */
	public static $table = 'streamery_forms_delivery_attempts';

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public static function up() {
		if ( Capsule::schema()->hasTable( self::$table ) ) {
			return;
		}

		Capsule::schema()->create(
            self::$table,
            function ( Blueprint $table ) {
				$table->id();
				$table->unsignedBigInteger( 'delivery_id' );
				$table->unsignedSmallInteger( 'attempt' );
				$table->string( 'dispatch', 20 )->nullable();
				$table->dateTime( 'started_at' );
				$table->unsignedInteger( 'duration_ms' )->default( 0 );
				$table->tinyInteger( 'success' )->default( 0 );
				$table->tinyInteger( 'retryable' )->default( 0 );
				$table->string( 'code', 100 )->nullable();
				$table->text( 'error' )->nullable();
				$table->longText( 'request' )->nullable();
				$table->longText( 'response' )->nullable();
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
		Capsule::schema()->dropIfExists( self::$table );
	}
}
