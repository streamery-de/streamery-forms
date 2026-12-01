<?php

/**
 * System status checks: database
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Core\Install;
use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Database
 */
final class Database extends Check {

	/**
	 * Tables of the plugin, without prefix.
	 */
	public const TABLES = array(
		'streamery_forms_mailboxes',
		'streamery_forms_entries',
		'streamery_forms_entry_labels',
		'streamery_forms_entry_label_rel',
		'streamery_forms_providers',
		'streamery_forms_inbox_folders',
		'streamery_forms_email_logs',
		'streamery_forms_forms',
		'streamery_forms_deliveries',
		'streamery_forms_delivery_attempts',
	);

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Database', 'streamery-forms' );
	}

	/**
	 * Tables present and migrations current.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		global $wpdb;

		$missing = array();
		foreach ( self::TABLES as $table ) {
			if ( ! self::table_exists( $wpdb->prefix . $table ) ) {
				$missing[] = $wpdb->prefix . $table;
			}
		}

		$current = get_option( 'streamery_forms_db_version' ) === Install::DB_VERSION;

		if ( $missing ) {
			$message = sprintf(
				/* translators: %s: list of table names. */
				__( 'Missing tables: %s', 'streamery-forms' ),
				implode( ', ', $missing )
			);
		} elseif ( ! $current ) {
			$message = __( 'The database migration is not up to date.', 'streamery-forms' );
		} else {
			$message = __( 'All tables exist and are up to date.', 'streamery-forms' );
		}

		$ok = ! $missing && $current;

		return array(
			$this->result(
				'db_tables',
				__( 'Database tables', 'streamery-forms' ),
				$ok ? self::OK : self::CRITICAL,
				$message,
				__( 'Run the migration. If it fails, the database user needs the right to create and alter tables.', 'streamery-forms' ),
				$ok ? '' : 'migrate'
			),
		);
	}

	/**
	 * Whether a table exists. Selecting from it also works for the temporary
	 * tables of the test suite, which SHOW TABLES does not list.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	public static function table_exists( string $table ): bool {
		global $wpdb;

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
		$result = $wpdb->query( "SELECT 1 FROM `{$table}` LIMIT 1" );
		$wpdb->suppress_errors( $suppress );

		return false !== $result;
	}
}
