<?php

/**
 * Orphaned uploads
 *
 * A visitor can upload a file and never submit the form, or submit it with a
 * validation error and walk away. Such files hold personal data without
 * belonging to any entry. A daily job deletes files in uploads/streamery-forms/
 * that are older than 24 hours and that no entry refers to. Files of entries
 * go with the entry (EntryFiles), also when the retention period ends.
 *
 * @package StreameryForms\Core
 * @since 1.2.0
 */

namespace StreameryForms\Core;

use StreameryForms\Models\Entries;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class OrphanFiles
 */
class OrphanFiles {

	use Base;

	/**
	 * Files younger than this are never touched (seconds): the visitor may
	 * still be filling in the form, or the entry is on its way.
	 */
	public const MIN_AGE = DAY_IN_SECONDS;

	/**
	 * Entries read per query.
	 */
	private const CHUNK = 200;

	/**
	 * Runs with the daily retention cron job.
	 *
	 * @return void
	 */
	public function init() {
		add_action( Retention::CRON_HOOK, array( $this, 'run_daily' ), 20 );
	}

	/**
	 * Never throws, so the cron run completes.
	 *
	 * @return void
	 */
	public function run_daily() {
		try {
			$this->delete_orphans();
		} catch ( \Throwable $e ) {
			Debug::log( 'Streamery Forms OrphanFiles: ' . $e->getMessage() );
		}
	}

	/**
	 * Deletes files older than MIN_AGE that no entry refers to.
	 *
	 * @param int|null $now Unix time; for tests.
	 * @return int Number of deleted files.
	 * @throws \RuntimeException If the entries cannot be read (nothing is deleted then).
	 */
	public function delete_orphans( ?int $now = null ): int {
		$now        = null !== $now ? $now : time();
		$candidates = $this->old_files( $now - self::MIN_AGE );

		if ( empty( $candidates ) ) {
			return 0;
		}

		$referenced = $this->referenced_paths();
		$deleted    = 0;

		foreach ( $candidates as $path ) {
			if ( isset( $referenced[ $path ] ) ) {
				continue;
			}

			if ( UploadStore::delete( $path ) ) {
				++$deleted;
			}
		}

		$this->remove_empty_folders();

		return $deleted;
	}

	/**
	 * Real paths of the files older than a time. The protection files stay.
	 *
	 * @param int $older_than Unix time.
	 * @return array<int, string>
	 */
	private function old_files( int $older_than ): array {
		$base = realpath( UploadStore::base_dir() );
		if ( false === $base ) {
			return array();
		}

		$files    = array();
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() || $file->isLink() ) {
				continue;
			}

			$name = $file->getFilename();
			if ( 0 === strpos( $name, '.' ) || 'index.php' === $name ) {
				continue;
			}

			if ( $file->getMTime() < $older_than ) {
				$files[] = $file->getRealPath();
			}
		}

		return $files;
	}

	/**
	 * Paths of all files that entries refer to.
	 *
	 * @return array<string, true>
	 * @throws \RuntimeException If the entries cannot be read.
	 */
	private function referenced_paths(): array {
		$referenced = array();
		$last_id    = 0;

		do {
			try {
				$entries = Entries::where( 'id', '>', $last_id )->orderBy( 'id' )->limit( self::CHUNK )->get();
			} catch ( \Throwable $e ) {
				throw new \RuntimeException( esc_html( 'Could not read entries: ' . $e->getMessage() ) );
			}

			foreach ( $entries as $entry ) {
				$last_id = max( $last_id, (int) $entry->id );

				foreach ( EntryFiles::paths( is_array( $entry->data ) ? $entry->data : array() ) as $path ) {
					$referenced[ $path ] = true;
				}
			}
			$full = count( $entries ) === self::CHUNK;
		} while ( $full );

		return $referenced;
	}

	/**
	 * Removes month and year folders left empty (only the protection files
	 * remain in them).
	 *
	 * @return void
	 */
	private function remove_empty_folders(): void {
		$base = realpath( UploadStore::base_dir() );
		if ( false === $base ) {
			return;
		}

		foreach ( glob( $base . '/*/*', GLOB_ONLYDIR ) ?: array() as $month ) {
			$left = array_diff( scandir( $month ) ?: array(), array( '.', '..', '.htaccess', 'index.php' ) );
			if ( empty( $left ) ) {
				wp_delete_file( $month . '/.htaccess' );
				wp_delete_file( $month . '/index.php' );
				@rmdir( $month ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- empty folder of our own.
			}
		}

		foreach ( glob( $base . '/*', GLOB_ONLYDIR ) ?: array() as $year ) {
			@rmdir( $year ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- only succeeds when empty.
		}
	}
}
