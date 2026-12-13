<?php

/**
 * Upload migration
 *
 * Before 1.2.0 uploads lay in uploads/streamery-forms/Y/m/ under their
 * original names and entries pointed at them with a public URL. This closes
 * the folders and moves every such file to a random name, in small steps on
 * admin and cron requests, until none is left. Entries are updated to the
 * new reference; nothing is lost if a step is interrupted.
 *
 * @package StreameryForms\Core
 * @since 1.2.0
 */

namespace StreameryForms\Core;

use StreameryForms\Models\Entries;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class UploadMigration
 */
class UploadMigration {

	use Base;

	/**
	 * Option holding the migration state: "done" or the last handled entry ID.
	 */
	public const OPTION = 'streamery_forms_upload_migration';

	/**
	 * Entries handled per step.
	 */
	private const CHUNK = 100;

	/**
	 * Seconds one request may spend on it.
	 */
	private const BUDGET = 5;

	/**
	 * Hooks the migration into admin and cron requests.
	 *
	 * @return void
	 */
	public function init() {
		if ( 'done' === get_option( self::OPTION ) ) {
			return;
		}

		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			add_action( 'init', array( $this, 'run' ), 20 );
		}
	}

	/**
	 * Runs steps until done or the time budget is used up.
	 *
	 * @return void
	 */
	public function run() {
		if ( 'done' === get_option( self::OPTION ) ) {
			return;
		}

		try {
			self::close_folders();

			$started = time();
			do {
				$finished = $this->step();
			} while ( ! $finished && ( time() - $started ) < self::BUDGET );

			if ( $finished ) {
				update_option( self::OPTION, 'done', false );
			}
		} catch ( \Throwable $e ) {
			Debug::log( 'Streamery Forms UploadMigration: ' . $e->getMessage() );
		}
	}

	/**
	 * Writes the protection files into the base folder and every month folder
	 * (replacing the old script-only .htaccess of earlier versions).
	 *
	 * @return void
	 */
	public static function close_folders(): void {
		$base = realpath( UploadStore::base_dir() );
		if ( false === $base ) {
			return;
		}

		UploadStore::protect_directory( $base );

		foreach ( glob( $base . '/*/*', GLOB_ONLYDIR ) ?: array() as $month ) {
			$htaccess = $month . '/.htaccess';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file.
			$current = is_file( $htaccess ) ? (string) file_get_contents( $htaccess ) : '';
			if ( '' !== $current && false === strpos( $current, UploadStore::HTACCESS_MARKER ) ) {
				wp_delete_file( $htaccess );
			}
			UploadStore::protect_directory( $month );
		}
	}

	/**
	 * Handles one chunk of entries.
	 *
	 * @return bool True when no entries are left.
	 */
	private function step(): bool {
		$last = get_option( self::OPTION, 0 );
		$last = is_numeric( $last ) ? (int) $last : 0;

		$entries = Entries::where( 'id', '>', $last )->orderBy( 'id' )->limit( self::CHUNK )->get();

		foreach ( $entries as $entry ) {
			$last = max( $last, (int) $entry->id );
			$data = is_array( $entry->data ) ? $entry->data : array();

			if ( $this->migrate_data( $data ) ) {
				$entry->data = $data;
				$entry->save();
			}
		}

		update_option( self::OPTION, (string) $last, false );

		return count( $entries ) < self::CHUNK;
	}

	/**
	 * Moves the legacy files of an entry's data to random names and points
	 * the data at them.
	 *
	 * @param array $data Entry data, changed in place.
	 * @return bool True if anything changed.
	 */
	public function migrate_data( array &$data ): bool {
		$changed = false;

		foreach ( $data as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			foreach ( $value as $i => $file ) {
				if ( ! is_array( $file ) || ! empty( $file['file'] ) || empty( $file['url'] ) ) {
					continue;
				}

				$path = EntryFiles::path_of( $file );
				if ( null === $path ) {
					continue;
				}

				$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
				$random    = dirname( $path ) . '/' . bin2hex( random_bytes( 16 ) ) . ( '' !== $extension ? '.' . $extension : '' );

				if ( ! @rename( $path, $random ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename, WordPress.PHP.NoSilencedErrors.Discouraged -- within our own folder.
					continue;
				}

				$relative = UploadStore::relative( $random );
				if ( null === $relative ) {
					continue;
				}

				$data[ $key ][ $i ]['file'] = $relative;
				$data[ $key ][ $i ]['url']  = UploadStore::admin_url( $relative );
				if ( empty( $file['original_name'] ) ) {
					$data[ $key ][ $i ]['original_name'] = (string) ( $file['name'] ?? basename( $path ) );
				}
				$changed = true;
			}
		}

		return $changed;
	}
}
