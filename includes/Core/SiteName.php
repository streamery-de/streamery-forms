<?php

/**
 * @package StreameryForms\Core
 */

namespace StreameryForms\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site name as plain text.
 *
 * WordPress stores the site name HTML-escaped ("A & B" is "A &amp; B" in the
 * database). Mail headers and form fields need the plain text.
 */
class SiteName {

	/**
	 * @return string The site name without HTML entities.
	 */
	public static function plain(): string {
		return self::decode( (string) get_bloginfo( 'name' ) );
	}

	/**
	 * Decodes a sender name. Settings saved with the former default still
	 * contain the escaped site name.
	 *
	 * @param string $name Name, possibly HTML-escaped.
	 * @return string
	 */
	public static function decode( string $name ): string {
		return wp_specialchars_decode( $name, ENT_QUOTES );
	}
}
