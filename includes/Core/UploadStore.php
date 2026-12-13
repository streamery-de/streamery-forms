<?php

/**
 * Upload Store
 *
 * Where uploaded files live and which of them are acceptable. Files sit in
 * wp-content/uploads/streamery-forms/Y/m/ under a random name; the original
 * name is only kept as metadata in the entry. The folder is closed to direct
 * reading (.htaccess, index.php); the admin reads files through
 * Core\FileServer, which checks capabilities.
 *
 * @package StreameryForms\Core
 * @since 1.2.0
 */

namespace StreameryForms\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Class UploadStore
 */
class UploadStore {

	/**
	 * Folder below wp-content/uploads.
	 */
	public const FOLDER = 'streamery-forms';

	/**
	 * First line of the .htaccess this plugin writes; tells it from the
	 * script-only one of earlier versions.
	 */
	public const HTACCESS_MARKER = '# Uploaded form files are personal data';

	/**
	 * MIME types a form upload may ever have, regardless of what a form
	 * block asks for. Narrowed by the field's accepted types, never widened.
	 * No svg (script), zip (container for anything) or html.
	 *
	 * @return array<string, string> extension(s) => mime type, as expected by wp_handle_upload()'s 'mimes' override.
	 */
	public static function allowed_mimes(): array {
		$allowed = array(
			'jpg|jpeg|jpe' => 'image/jpeg',
			'gif'          => 'image/gif',
			'png'          => 'image/png',
			'webp'         => 'image/webp',
			'pdf'          => 'application/pdf',
			'doc'          => 'application/msword',
			'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'xls'          => 'application/vnd.ms-excel',
			'xlsx'         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
			'ppt'          => 'application/vnd.ms-powerpoint',
			'pptx'         => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
			'txt'          => 'text/plain',
			'csv'          => 'text/csv',
		);

		/**
		 * Filters the MIME allowlist for Streamery Forms file uploads. The
		 * result is always intersected with WordPress' own
		 * get_allowed_mime_types(), so it can only narrow, never grant a
		 * type WordPress itself disallows.
		 *
		 * @param array<string, string> $allowed extension(s) => mime type.
		 */
		$allowed = apply_filters( 'streamery-forms/upload/allowed_mimes', $allowed ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide \"streamery-forms/\" hook prefix.

		return array_intersect( (array) $allowed, get_allowed_mime_types() );
	}

	/**
	 * Narrows a mime allowlist to the types a file field accepts
	 * (extensions like ".pdf" and MIME types or wildcards like "image/*").
	 * An empty accept list leaves the allowlist as it is.
	 *
	 * @param array<string, string> $allowed_mimes extension(s) => mime type.
	 * @param string                $accept_types  Comma-separated list from the form field.
	 * @return array<string, string>
	 */
	public static function narrow_mimes( array $allowed_mimes, string $accept_types ): array {
		$accepted = array_filter( array_map( 'trim', explode( ',', $accept_types ) ), 'strlen' );
		if ( empty( $accepted ) ) {
			return $allowed_mimes;
		}

		$matched = array();

		foreach ( $allowed_mimes as $ext_pattern => $mime ) {
			$extensions = explode( '|', $ext_pattern );

			foreach ( $accepted as $accept ) {
				if ( false !== strpos( $accept, '*' ) ) {
					$pattern = str_replace( '\*', '.*', preg_quote( $accept, '/' ) );
					if ( preg_match( '/^' . $pattern . '$/i', $mime ) ) {
						$matched[ $ext_pattern ] = $mime;
						continue 2;
					}
				} elseif ( strtolower( $accept ) === $mime ) {
					$matched[ $ext_pattern ] = $mime;
					continue 2;
				} elseif ( 0 === strpos( $accept, '.' ) && in_array( strtolower( substr( $accept, 1 ) ), $extensions, true ) ) {
					$matched[ $ext_pattern ] = $mime;
					continue 2;
				}
			}
		}

		return $matched;
	}

	/**
	 * Largest size in bytes a file field takes: its own limit (MB), but never
	 * more than the server allows.
	 *
	 * @param array $field Field schema entry.
	 * @return int
	 */
	public static function max_bytes( array $field ): int {
		$server = (int) wp_max_upload_size();
		$own    = (int) round( (float) ( $field['max_size'] ?? 0 ) * MB_IN_BYTES );

		return $own > 0 ? min( $own, $server ) : $server;
	}

	/**
	 * Absolute base folder, without trailing slash.
	 *
	 * @return string
	 */
	public static function base_dir(): string {
		$uploads = wp_upload_dir( null, false );

		return untrailingslashit( (string) $uploads['basedir'] ) . '/' . self::FOLDER;
	}

	/**
	 * Redirects wp_handle_upload() into uploads/streamery-forms/Y/m/.
	 *
	 * @param array $dirs WordPress upload dir info.
	 * @return array
	 */
	public static function filter_upload_dir( $dirs ) {
		$dirs['subdir'] = '/' . self::FOLDER . $dirs['subdir'];
		$dirs['path']   = $dirs['basedir'] . $dirs['subdir'];
		$dirs['url']    = $dirs['baseurl'] . $dirs['subdir'];

		return $dirs;
	}

	/**
	 * Name callback for wp_handle_upload(): a random, unguessable name that
	 * keeps only the (already validated) extension.
	 *
	 * @param string $dir  Target directory.
	 * @param string $name Sanitized original name.
	 * @param string $ext  Extension including the dot.
	 * @return string
	 */
	public static function random_name( $dir, $name, $ext ) {
		unset( $dir, $name );

		return bin2hex( random_bytes( 16 ) ) . strtolower( (string) $ext );
	}

	/**
	 * Closes a folder against direct reading and execution. The .htaccess
	 * covers Apache; nginx ignores it, so the folder additionally needs the
	 * rule from the documentation (the files are unguessable either way).
	 *
	 * @param string $dir Absolute directory path.
	 * @return void
	 */
	public static function protect_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny static file next to the uploads.
			file_put_contents(
				$htaccess,
				self::HTACCESS_MARKER . ": no direct access, no execution.\n" .
					"<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n" .
					"<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n"
			);
		}

		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny static file next to the uploads.
			file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Protects the base folder and the folder a file went to.
	 *
	 * @param string $file_dir Directory of a stored file.
	 * @return void
	 */
	public static function protect( string $file_dir ): void {
		self::protect_directory( self::base_dir() );
		self::protect_directory( $file_dir );
	}

	/**
	 * Path of a stored file relative to the base folder (Y/m/name.ext), or
	 * null if the file is not inside it.
	 *
	 * @param string $absolute Absolute path.
	 * @return string|null
	 */
	public static function relative( string $absolute ): ?string {
		$base = realpath( self::base_dir() );
		$real = realpath( $absolute );

		if ( false === $base || false === $real || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}

		return str_replace( DIRECTORY_SEPARATOR, '/', substr( $real, strlen( $base ) + 1 ) );
	}

	/**
	 * Resolves a relative path to an existing file inside the base folder.
	 * Legacy files (original names, before 1.2.0) are accepted too; dot
	 * files and PHP files never are.
	 *
	 * @param string $relative Path relative to the base folder.
	 * @return string|null Absolute path.
	 */
	public static function resolve( string $relative ): ?string {
		$base = realpath( self::base_dir() );
		if ( false === $base || '' === $relative || false !== strpos( $relative, "\0" ) ) {
			return null;
		}

		$real = realpath( $base . '/' . ltrim( $relative, '/' ) );
		if ( false === $real || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) || ! is_file( $real ) ) {
			return null;
		}

		$name = basename( $real );
		if ( 0 === strpos( $name, '.' ) || 'index.php' === $name ) {
			return null;
		}

		return $real;
	}

	/**
	 * URL an admin opens a file with (capability checked, see FileServer).
	 * Not a public file URL.
	 *
	 * @param string $relative Path relative to the base folder.
	 * @return string
	 */
	public static function admin_url( string $relative ): string {
		return add_query_arg(
			array(
				'action' => FileServer::ACTION,
				'file'   => $relative,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Checks a stored file against a file field: real content type and size.
	 *
	 * @param string $path          Absolute path.
	 * @param string $original_name Name the visitor's file had.
	 * @param array  $field         Field schema entry.
	 * @return string|null Reason code (type, size, missing), or null when fine.
	 */
	public static function check_file( string $path, string $original_name, array $field ): ?string {
		if ( ! is_file( $path ) ) {
			return 'missing';
		}

		if ( (int) filesize( $path ) > self::max_bytes( $field ) ) {
			return 'size';
		}

		$mimes = self::narrow_mimes( self::allowed_mimes(), (string) ( $field['accept'] ?? '' ) );
		if ( empty( $mimes ) ) {
			return 'type';
		}

		// The stored name is random but keeps the extension, which is what
		// wp_check_filetype_and_ext() matches against the real content.
		$check = wp_check_filetype_and_ext( $path, basename( $path ), $mimes );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return 'type';
		}

		if ( '' !== $original_name ) {
			$original = wp_check_filetype( $original_name, $mimes );
			if ( empty( $original['type'] ) ) {
				return 'type';
			}
		}

		return null;
	}

	/**
	 * Deletes a stored file.
	 *
	 * @param string $path Absolute path inside the base folder.
	 * @return bool True if the file is gone.
	 */
	public static function delete( string $path ): bool {
		wp_delete_file( $path );

		return ! file_exists( $path );
	}
}
