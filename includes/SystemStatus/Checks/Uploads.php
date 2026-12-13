<?php

/**
 * System status checks: uploads
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Models\Forms;
use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Uploads
 */
final class Uploads extends Check {

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Uploads', 'streamery-forms' );
	}

	/**
	 * Upload folder writable, and the server limit large enough for the file
	 * fields.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$dir      = wp_upload_dir();
		$writable = empty( $dir['error'] ) && wp_is_writable( $dir['basedir'] );

		$server_mb  = wp_max_upload_size() / MB_IN_BYTES;
		$largest_mb = 0;

		foreach ( Forms::all() as $form ) {
			foreach ( (array) $form->fields as $field ) {
				$largest_mb = max( $largest_mb, (int) ( $field['max_size'] ?? 0 ) );
			}
		}

		return array(
			$this->result(
				'upload_dir',
				__( 'Upload folder', 'streamery-forms' ),
				$writable ? self::OK : self::CRITICAL,
				$writable ? __( 'The upload folder is writable.', 'streamery-forms' ) : __( 'The upload folder is not writable.', 'streamery-forms' ),
				__( 'Fix the permissions of wp-content/uploads.', 'streamery-forms' )
			),
			$this->result(
				'upload_limit',
				__( 'Upload limit', 'streamery-forms' ),
				$largest_mb > $server_mb ? self::RECOMMENDED : self::OK,
				sprintf(
					/* translators: 1: server limit in MB, 2: largest limit of a file field in MB. */
					__( 'Server: %1$d MB, largest file field: %2$d MB', 'streamery-forms' ),
					(int) $server_mb,
					$largest_mb
				),
				__( 'Raise upload_max_filesize and post_max_size, or lower the limit of the file field.', 'streamery-forms' )
			),
		);
	}
}
