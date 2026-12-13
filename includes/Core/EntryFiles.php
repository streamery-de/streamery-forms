<?php

/**
 * Entry Files
 *
 * Files uploaded with a submission live in wp-content/uploads/streamery-forms/
 * (see UploadStore). They are personal data of the entry and have to
 * go when the entry is deleted for good (retention period, privacy erasure,
 * emptying the trash).
 *
 * @package StreameryForms\Core
 * @since 1.2.0
 */

namespace StreameryForms\Core;

use StreameryForms\Models\Entries;

defined( 'ABSPATH' ) || exit;

/**
 * Class EntryFiles
 */
class EntryFiles {

	/**
	 * Entries loaded per query.
	 */
	private const CHUNK = 200;

	/**
	 * Deletes the uploaded files of entries. Call it before deleting the
	 * entries, while their data still exists. Never throws: a file that
	 * cannot be removed must not keep the entry alive.
	 *
	 * @param array $entry_ids Entry IDs.
	 * @return int Number of deleted files.
	 */
	public static function delete_for_entries( array $entry_ids ): int {
		$deleted   = 0;
		$entry_ids = array_values( array_filter( array_map( 'absint', $entry_ids ) ) );

		foreach ( array_chunk( $entry_ids, self::CHUNK ) as $chunk ) {
			try {
				$entries = Entries::whereIn( 'id', $chunk )->get();
			} catch ( \Throwable $e ) {
				Debug::log( 'Streamery Forms EntryFiles: could not load entries: ' . $e->getMessage() );
				continue;
			}

			foreach ( $entries as $entry ) {
				$deleted += self::delete_for_data( is_array( $entry->data ) ? $entry->data : array() );
			}
		}

		return $deleted;
	}

	/**
	 * Deletes the files referenced in one entry's data.
	 *
	 * @param array $data Entry data.
	 * @return int Number of deleted files.
	 */
	public static function delete_for_data( array $data ): int {
		$deleted = 0;

		foreach ( self::paths( $data ) as $path ) {
			wp_delete_file( $path );
			if ( ! file_exists( $path ) ) {
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Local paths of the files in an entry's data. Only files inside
	 * uploads/streamery-forms/ count; anything else (another upload, a
	 * remote URL, a path that leaves the folder) is never touched.
	 *
	 * @param array $data Entry data.
	 * @return array<int, string>
	 */
	public static function paths( array $data ): array {
		$paths = array();

		foreach ( $data as $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}

			foreach ( $value as $file ) {
				$path = is_array( $file ) ? self::path_of( $file ) : null;
				if ( null !== $path ) {
					$paths[] = $path;
				}
			}
		}

		return array_values( array_unique( $paths ) );
	}

	/**
	 * Local path of one file value of an entry: from its stored relative
	 * path, or -- for entries written before 1.2.0 -- from its public URL.
	 *
	 * @param array $file File value ({file, url, name, ...}).
	 * @return string|null
	 */
	public static function path_of( array $file ): ?string {
		if ( isset( $file['file'] ) && is_string( $file['file'] ) && '' !== $file['file'] ) {
			return UploadStore::resolve( $file['file'] );
		}

		if ( ! isset( $file['url'] ) || ! is_string( $file['url'] ) ) {
			return null;
		}

		$uploads = wp_upload_dir( null, false );
		$baseurl = trailingslashit( (string) $uploads['baseurl'] ) . UploadStore::FOLDER . '/';

		if ( 0 !== strpos( $file['url'], $baseurl ) ) {
			return null;
		}

		return UploadStore::resolve( rawurldecode( strtok( substr( $file['url'], strlen( $baseurl ) ), '?#' ) ) );
	}
}
