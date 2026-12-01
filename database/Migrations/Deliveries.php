<?php

/**
 * Database migration for the deliveries table.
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
 * Class Deliveries
 *
 * One row per entry x provider feed: the delivery of a stored submission to
 * a provider (e-mail, webhook, ...). Attempts are kept in
 * streamery_forms_delivery_attempts.
 *
 * All date columns hold UTC (GMT) values.
 *
 * @package StreameryForms\Database\Migrations
 */
class Deliveries implements Migration {


	/**
	 * Table name for the migration.
	 *
	 * @var string
	 */
	public static $table = 'streamery_forms_deliveries';

	/**
	 * Run the migrations.
	 *
	 * @return void
	 */
	public static function up() {
		// Capsule adds the WordPress table prefix automatically; pass name without prefix.
		if ( Capsule::schema()->hasTable( self::$table ) ) {
			return;
		}

		Capsule::schema()->create(
            self::$table,
            function ( Blueprint $table ) {
				$table->id();
				$table->unsignedBigInteger( 'entry_id' );
				$table->unsignedBigInteger( 'feed_id' );
				$table->string( 'provider_type', 50 );
				$table->string( 'action_type', 50 )->nullable();
				$table->string( 'feed_name', 255 )->nullable();
				// pending, running, success, failed, skipped, cancelled.
				$table->string( 'status', 20 )->default( 'pending' );
				$table->string( 'skip_reason', 50 )->nullable();
				// Path of the last attempt: inline, loopback, queue, sync, manual.
				$table->string( 'dispatch', 20 )->nullable();
				$table->unsignedSmallInteger( 'attempts' )->default( 0 );
				$table->unsignedSmallInteger( 'max_attempts' )->default( 6 );
				$table->dateTime( 'next_attempt_at' )->nullable();
				// Set when a worker claims the row; used to reset hung runs.
				$table->dateTime( 'locked_at' )->nullable();
				$table->string( 'last_code', 100 )->nullable();
				$table->text( 'last_error' )->nullable();
				$table->longText( 'context' )->nullable();
				$table->dateTime( 'date_created' );
				$table->dateTime( 'date_completed' )->nullable();
				$table->index( 'entry_id' );
				$table->index( 'status' );
				$table->index( array( 'status', 'next_attempt_at' ) );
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
