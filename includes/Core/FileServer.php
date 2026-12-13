<?php

/**
 * File Server
 *
 * Hands uploaded form files to people who may read entries. Uploads carry
 * personal data (ID copies, CVs), so the upload folder is closed to direct
 * reading and every read goes through this handler, which checks the
 * capability first.
 *
 * @package StreameryForms\Core
 * @since 1.2.0
 */

namespace StreameryForms\Core;

use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class FileServer
 */
class FileServer {

	use Base;

	/**
	 * admin-post.php action.
	 */
	public const ACTION = 'streamery_forms_file';

	/**
	 * Registers the handler. Only logged-in users reach it: there is
	 * deliberately no nopriv variant.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Streams one file if the current user may view entries.
	 *
	 * @return void
	 */
	public function handle() {
		$relative = isset( $_GET['file'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['file'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only download, guarded by the capability.

		$path = self::authorize( $relative );
		if ( is_wp_error( $path ) ) {
			wp_die(
				esc_html( $path->get_error_message() ),
				'',
				array( 'response' => (int) ( $path->get_error_data()['status'] ?? 403 ) )
			);
		}

		self::send( $path );
	}

	/**
	 * Capability check and path resolution.
	 *
	 * @param string $relative Path relative to the upload folder.
	 * @return string|\WP_Error Absolute path.
	 */
	public static function authorize( string $relative ) {
		if ( ! is_user_logged_in() || ! Capabilities::can_view_entries() ) {
			return new \WP_Error( 'forbidden', __( 'You are not allowed to view this file.', 'streamery-forms' ), array( 'status' => 403 ) );
		}

		$path = UploadStore::resolve( $relative );
		if ( null === $path ) {
			return new \WP_Error( 'not_found', __( 'File not found.', 'streamery-forms' ), array( 'status' => 404 ) );
		}

		return $path;
	}

	/**
	 * Sends the file. Images and PDFs open inline, everything else downloads;
	 * the response is locked down so it cannot run anything on this origin.
	 *
	 * @param string $path Absolute path.
	 * @return void
	 */
	private static function send( string $path ): void {
		$type = wp_check_filetype( $path, UploadStore::allowed_mimes() );
		$mime = ! empty( $type['type'] ) ? $type['type'] : 'application/octet-stream';

		$inline = 0 === strpos( $mime, 'image/' ) || 'application/pdf' === $mime;

		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . self::download_name( $path ) . '"' );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a private file.
		exit;
	}

	/**
	 * Name offered to the browser: the original name from the entry if one
	 * references the file, else the stored name.
	 *
	 * @param string $path Absolute path.
	 * @return string
	 */
	private static function download_name( string $path ): string {
		$name = basename( $path );

		/**
		 * Filters the file name offered for a download of an uploaded file.
		 *
		 * @param string $name Stored name.
		 * @param string $path Absolute path.
		 */
		$name = (string) apply_filters( 'streamery-forms/upload/download_name', $name, $path ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide \"streamery-forms/\" hook prefix.

		return str_replace( array( '"', "\r", "\n", '\\' ), '', $name );
	}
}
