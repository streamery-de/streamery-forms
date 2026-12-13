<?php

/**
 * Recipients
 *
 * A server-side list of addresses a form may be sent to in addition to (or
 * instead of) the address of an e-mail feed, e.g. the contact person of the
 * page a footer form is shown on.
 *
 * The browser never sends an address. A form only carries a reference to an
 * entry of this list, signed for that form when the page is rendered. On
 * submit the signature is checked and the reference is looked up here again,
 * so a request can only pick an address the site itself offers -- the form
 * cannot be used to relay mail to arbitrary addresses.
 *
 * @package StreameryForms\Core
 * @since 1.2.0
 */

namespace StreameryForms\Core;

use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class Recipients
 */
class Recipients {

	use Base;

	/**
	 * Option holding the list maintained in the admin.
	 */
	public const OPTION = 'streamery_forms_recipients';

	/**
	 * Most entries the admin list may hold.
	 */
	public const MAX_ENTRIES = 200;

	/**
	 * Allowed characters and length of a reference.
	 */
	private const REF_PATTERN = '/^[A-Za-z0-9_.:\-]{1,64}$/';

	/**
	 * Adds the signed reference to rendered form blocks.
	 *
	 * @return void
	 */
	public function init() {
		add_filter( 'render_block_streamery-forms/form', array( $this, 'add_reference_to_form' ), 10, 2 );
	}

	/**
	 * Writes data-recipient="<ref>.<signature>" onto the <form> element when
	 * the block (attribute recipientRef) or a theme (filter
	 * streamery-forms/form/recipient_ref) chooses a recipient.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public function add_reference_to_form( $content, $block ) {
		$content = (string) $content;
		$attrs   = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();

		$form_identifier = isset( $attrs['formId'] ) ? (string) $attrs['formId'] : '';
		if ( '' === $form_identifier ) {
			return $content;
		}

		$ref = isset( $attrs['recipientRef'] ) ? (string) $attrs['recipientRef'] : '';

		/**
		 * Filters which entry of the recipient list a rendered form sends to,
		 * e.g. the contact person of the current page. Return an empty string
		 * for none. Only references that exist in the list are used.
		 *
		 * @param string $ref             Reference from the block attribute recipientRef.
		 * @param string $form_identifier Form identifier.
		 * @param int    $post_id         ID of the queried post (0 outside the loop).
		 * @param array  $attrs           Block attributes.
		 */
		$ref = (string) apply_filters( 'streamery-forms/form/recipient_ref', $ref, $form_identifier, (int) get_queried_object_id(), $attrs ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.

		if ( '' === $ref || null === self::resolve( $ref, $form_identifier ) ) {
			return $content;
		}

		if ( ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
			return $content;
		}

		$processor = new \WP_HTML_Tag_Processor( $content );
		if ( ! $processor->next_tag( 'form' ) ) {
			return $content;
		}

		$processor->set_attribute( 'data-recipient', self::sign( $ref, $form_identifier ) );

		return $processor->get_updated_html();
	}

	/**
	 * Whether a string is a valid reference.
	 *
	 * @param string $ref Reference.
	 * @return bool
	 */
	public static function is_valid_ref( string $ref ): bool {
		return 1 === preg_match( self::REF_PATTERN, $ref );
	}

	/**
	 * Token for a reference, bound to one form: "<ref>.<signature>".
	 *
	 * @param string $ref             Reference.
	 * @param string $form_identifier Form identifier.
	 * @return string
	 */
	public static function sign( string $ref, string $form_identifier ): string {
		return $ref . '.' . self::signature( $ref, $form_identifier );
	}

	/**
	 * Checks a token and returns its reference.
	 *
	 * @param string $token           Token from the request.
	 * @param string $form_identifier Form identifier.
	 * @return string|null Reference, or null if the token is not valid for this form.
	 */
	public static function verify( string $token, string $form_identifier ): ?string {
		$pos = strrpos( $token, '.' );
		if ( false === $pos || '' === $form_identifier ) {
			return null;
		}

		$ref       = substr( $token, 0, $pos );
		$signature = substr( $token, $pos + 1 );

		if ( ! self::is_valid_ref( $ref ) || ! hash_equals( self::signature( $ref, $form_identifier ), $signature ) ) {
			return null;
		}

		return $ref;
	}

	/**
	 * Recipient of a submit request: the checked token, looked up in the list.
	 *
	 * @param string $token           Token from the request (may be empty).
	 * @param string $form_identifier Form identifier.
	 * @return array|null { ref, label, email } or null.
	 */
	public static function from_request( string $token, string $form_identifier ): ?array {
		if ( '' === $token ) {
			return null;
		}

		$ref = self::verify( $token, $form_identifier );
		if ( null === $ref ) {
			Debug::log( 'Streamery Forms Recipients: ignored a recipient token with an invalid signature for form "' . $form_identifier . '".' );
			return null;
		}

		return self::resolve( $ref, $form_identifier );
	}

	/**
	 * Looks a reference up in the list.
	 *
	 * @param string $ref             Reference.
	 * @param string $form_identifier Form identifier.
	 * @return array|null { ref, label, email } or null.
	 */
	public static function resolve( string $ref, string $form_identifier = '' ): ?array {
		if ( ! self::is_valid_ref( $ref ) ) {
			return null;
		}

		$choices = self::choices( $form_identifier );

		return $choices[ $ref ] ?? null;
	}

	/**
	 * All recipients a form may use: the admin list plus whatever themes and
	 * plugins add, keyed by reference.
	 *
	 * @param string $form_identifier Form identifier ('' for all forms).
	 * @return array<string, array{ref: string, label: string, email: string, source: string}>
	 */
	public static function choices( string $form_identifier = '' ): array {
		$choices = array();

		foreach ( self::get_list() as $row ) {
			$choices[ $row['ref'] ] = array(
				'ref'    => $row['ref'],
				'label'  => $row['label'],
				'email'  => $row['email'],
				'source' => 'settings',
			);
		}

		/**
		 * Filters the recipients forms may send to. Add entries keyed by a
		 * reference of letters, digits and _ . : - (e.g. "contact:123" for
		 * the post of a contact person); each needs "email" and may have
		 * "label". Entries with an invalid reference or address are dropped.
		 *
		 * @param array  $choices         ref => array{label: string, email: string}.
		 * @param string $form_identifier Form identifier ('' when listing for all forms).
		 */
		$filtered = apply_filters( 'streamery-forms/email/recipient_choices', $choices, $form_identifier ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- plugin-wide "streamery-forms/" hook prefix.

		$clean = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $ref => $choice ) {
			$ref = (string) $ref;
			if ( ! self::is_valid_ref( $ref ) || ! is_array( $choice ) ) {
				continue;
			}

			$email = sanitize_email( (string) ( $choice['email'] ?? '' ) );
			if ( '' === $email || ! is_email( $email ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $choice['label'] ?? '' ) );

			$clean[ $ref ] = array(
				'ref'    => $ref,
				'label'  => '' !== $label ? $label : $email,
				'email'  => $email,
				'source' => isset( $choice['source'] ) ? sanitize_key( (string) $choice['source'] ) : 'filter',
			);
		}

		return $clean;
	}

	/**
	 * The list maintained in the admin.
	 *
	 * @return array<int, array{ref: string, label: string, email: string}>
	 */
	public static function get_list(): array {
		$stored = get_option( self::OPTION, array() );

		return self::sanitize_list( is_array( $stored ) ? $stored : array() )['list'];
	}

	/**
	 * Validates and saves the admin list.
	 *
	 * @param array $rows Rows with ref (optional), label and email.
	 * @return array|\WP_Error Saved list, or an error naming the invalid rows.
	 */
	public static function save_list( array $rows ) {
		$result = self::sanitize_list( $rows );

		if ( ! empty( $result['errors'] ) ) {
			return new \WP_Error(
				'invalid_recipients',
				implode( ' ', $result['errors'] ),
				array( 'status' => 400 )
			);
		}

		update_option( self::OPTION, $result['list'], false );

		return $result['list'];
	}

	/**
	 * Cleans rows of the admin list. A row without reference gets one from
	 * its label; empty rows are dropped.
	 *
	 * @param array $rows Raw rows.
	 * @return array{list: array, errors: array<string>}
	 */
	public static function sanitize_list( array $rows ): array {
		$list   = array();
		$errors = array();
		$seen   = array();

		foreach ( array_values( $rows ) as $index => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			$email = sanitize_email( (string) ( $row['email'] ?? '' ) );
			$ref   = trim( (string) ( $row['ref'] ?? '' ) );

			if ( '' === $label && '' === $email && '' === $ref ) {
				continue;
			}

			$line = $index + 1;

			if ( '' === $email || ! is_email( $email ) ) {
				/* translators: %d: row number. */
				$errors[] = sprintf( __( 'Row %d: the e-mail address is missing or invalid.', 'streamery-forms' ), $line );
				continue;
			}

			if ( '' === $ref ) {
				$ref = self::unique_ref( sanitize_title( '' !== $label ? $label : strtok( $email, '@' ) ), $seen );
			}

			if ( ! self::is_valid_ref( $ref ) ) {
				/* translators: %d: row number. */
				$errors[] = sprintf( __( 'Row %d: the key may only contain letters, digits and _ . : - (up to 64 characters).', 'streamery-forms' ), $line );
				continue;
			}

			if ( isset( $seen[ $ref ] ) ) {
				/* translators: 1: row number, 2: key. */
				$errors[] = sprintf( __( 'Row %1$d: the key "%2$s" is used twice.', 'streamery-forms' ), $line, $ref );
				continue;
			}

			$seen[ $ref ] = true;
			$list[]       = array(
				'ref'   => $ref,
				'label' => '' !== $label ? $label : $email,
				'email' => $email,
			);

			if ( count( $list ) >= self::MAX_ENTRIES ) {
				break;
			}
		}

		return array(
			'list'   => $list,
			'errors' => $errors,
		);
	}

	/**
	 * A reference derived from a label that is not taken yet.
	 *
	 * @param string $base Slug of the label.
	 * @param array  $seen References taken.
	 * @return string
	 */
	private static function unique_ref( string $base, array $seen ): string {
		$base = substr( preg_replace( '/[^A-Za-z0-9_.:\-]/', '', $base ), 0, 56 );
		if ( '' === $base ) {
			$base = 'recipient';
		}

		$ref    = $base;
		$suffix = 2;
		while ( isset( $seen[ $ref ] ) ) {
			$ref = $base . '-' . $suffix;
			++$suffix;
		}

		return $ref;
	}

	/**
	 * HMAC of reference and form, keyed with the site's salt.
	 *
	 * @param string $ref             Reference.
	 * @param string $form_identifier Form identifier.
	 * @return string 32 hex characters.
	 */
	private static function signature( string $ref, string $form_identifier ): string {
		return substr( hash_hmac( 'sha256', $form_identifier . '|' . $ref, wp_salt( 'auth' ) . 'streamery-forms-recipient' ), 0, 32 );
	}
}
