<?php

/**
 * File Upload Actions Controller
 *
 * REST API controller for file upload handling.
 *
 * @package StreameryForms\Controllers\FileUpload
 * @since 1.0.0
 */

namespace StreameryForms\Controllers\FileUpload;

use StreameryForms\Core\FormRegistry;
use StreameryForms\Core\SpamProtection;
use StreameryForms\Core\UploadStore;
use StreameryForms\Core\UploadTokens;

defined('ABSPATH') || exit;

/**
 * File Upload Actions Class
 *
 * Handles REST API requests for file uploads.
 *
 * This endpoint is reachable by anonymous visitors (form submitters), so an
 * upload is bound to one form and one of its file fields. Size and accepted
 * types come from the stored form (Core\FormRegistry), never from the
 * request. Every file runs through WordPress' own upload pipeline
 * (wp_handle_upload()) with the server-side allowlist of Core\UploadStore,
 * is stored under a random name in a folder closed to direct reading and is
 * handed back only as an opaque, single-use token -- no path or URL that a
 * submission could use to reference another file. Requests are rate limited.
 */
class Actions
{
	/**
	 * Handles file upload request.
	 *
	 * @param \WP_REST_Request $request The REST request object.
	 * @return array|\WP_Error The uploaded file data or error.
	 */
	public function upload(\WP_REST_Request $request)
	{
		$rate_limit_error = (new SpamProtection())->check_upload_rate_limit();
		if (null !== $rate_limit_error) {
			return $rate_limit_error;
		}

		$form_identifier = sanitize_text_field((string) ($request->get_param('form_identifier') ?? ''));
		$field_name      = sanitize_text_field((string) ($request->get_param('field_name') ?? ''));

		if ('' === $form_identifier || '' === $field_name) {
			return new \WP_Error(
				'missing_parameters',
				__('The upload does not say which form and field it belongs to.', 'streamery-forms'),
				array('status' => 400)
			);
		}

		// Limits come from the stored form, never from the request.
		$form_config = FormRegistry::get_instance()->get_form_config($form_identifier);
		if (null === $form_config) {
			return new \WP_Error(
				'unknown_form',
				__('This form could not be found.', 'streamery-forms'),
				array('status' => 404)
			);
		}

		$field = $this->find_file_field($form_config['fields'] ?? array(), $field_name);
		if (null === $field) {
			return new \WP_Error(
				'unknown_field',
				__('This form has no file field with that name.', 'streamery-forms'),
				array('status' => 404)
			);
		}

		$uploaded = $request->get_file_params();
		if (empty($uploaded['file']) || ! is_array($uploaded['file'])) {
			return new \WP_Error(
				'no_file',
				__('No file was uploaded.', 'streamery-forms'),
				array('status' => 400)
			);
		}

		$file_field = $uploaded['file'];
		$files      = array();
		if (isset($file_field['name']) && is_array($file_field['name'])) {
			$max_files = ! empty($field['multiple']) ? max(1, (int) ($field['max_files'] ?? 1)) : 1;
			if (count($file_field['name']) > $max_files) {
				return new \WP_Error(
					'too_many_files',
					sprintf(
						/* translators: %d: maximum number of files. */
						__('At most %d file(s) are allowed.', 'streamery-forms'),
						$max_files
					),
					array('status' => 400)
				);
			}

			foreach (array_keys($file_field['name']) as $i) {
				if (! isset($file_field['name'][$i], $file_field['tmp_name'][$i])) {
					continue;
				}
				$file = array(
					'name'     => sanitize_file_name(wp_unslash((string) $file_field['name'][$i])),
					'type'     => isset($file_field['type'][$i]) ? sanitize_mime_type((string) $file_field['type'][$i]) : '',
					'tmp_name' => (string) $file_field['tmp_name'][$i],
					'error'    => isset($file_field['error'][$i]) ? absint($file_field['error'][$i]) : UPLOAD_ERR_NO_FILE,
					'size'     => isset($file_field['size'][$i]) ? absint($file_field['size'][$i]) : 0,
				);
				$result = $this->process_single_file($file, $form_identifier, $field);
				if (is_wp_error($result)) {
					return $result;
				}
				$files[] = $result;
			}
		} else {
			if (empty($file_field['tmp_name'])) {
				return new \WP_Error(
					'no_file',
					__('No file was uploaded.', 'streamery-forms'),
					array('status' => 400)
				);
			}
			$file = array(
				'name'     => isset($file_field['name']) ? sanitize_file_name(wp_unslash((string) $file_field['name'])) : '',
				'type'     => isset($file_field['type']) ? sanitize_mime_type((string) $file_field['type']) : '',
				'tmp_name' => (string) $file_field['tmp_name'],
				'error'    => isset($file_field['error']) ? absint($file_field['error']) : UPLOAD_ERR_NO_FILE,
				'size'     => isset($file_field['size']) ? absint($file_field['size']) : 0,
			);
			$result = $this->process_single_file($file, $form_identifier, $field);
			if (is_wp_error($result)) {
				return $result;
			}
			$files[] = $result;
		}

		return array(
			'success' => true,
			'files'   => $files,
		);
	}

	/**
	 * Finds a file field of a form by its name.
	 *
	 * @param array  $fields     Field schema of the form.
	 * @param string $field_name Field name.
	 * @return array|null
	 */
	private function find_file_field(array $fields, string $field_name): ?array
	{
		foreach ($fields as $field) {
			if (is_array($field) && 'file' === ($field['type'] ?? '') && ($field['name'] ?? '') === $field_name) {
				return $field;
			}
		}

		return null;
	}

	/**
	 * Processes a single file upload.
	 *
	 * @param array  $file            The file array (single-file $_FILES shape).
	 * @param string $form_identifier The form the file is uploaded for.
	 * @param array  $field           The file field's schema entry (size and types).
	 * @return array|\WP_Error File data (with an upload token) or error.
	 */
	private function process_single_file($file, string $form_identifier, array $field)
	{
		if ($file['error'] !== UPLOAD_ERR_OK) {
			return new \WP_Error(
				'upload_error',
				$this->get_upload_error_message($file['error']),
				array('status' => 400)
			);
		}

		$max_bytes = UploadStore::max_bytes($field);

		if ($file['size'] > $max_bytes) {
			return new \WP_Error(
				'file_too_large',
				sprintf(
					/* translators: %s: maximum file size in megabytes. */
					__('File is too large. Maximum size is %s MB.', 'streamery-forms'),
					round($max_bytes / MB_IN_BYTES, 1)
				),
				array('status' => 400)
			);
		}

		$allowed_mimes = UploadStore::narrow_mimes(UploadStore::allowed_mimes(), (string) ($field['accept'] ?? ''));

		if (empty($allowed_mimes)) {
			return new \WP_Error(
				'invalid_file_type',
				__('This file type is not allowed.', 'streamery-forms'),
				array('status' => 400)
			);
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		add_filter('upload_dir', array(UploadStore::class, 'filter_upload_dir'));
		$overrides = array(
			'test_form'                => false,
			'mimes'                    => $allowed_mimes,
			'unique_filename_callback' => array(UploadStore::class, 'random_name'),
		);
		$handled = $this->store($file, $overrides);
		remove_filter('upload_dir', array(UploadStore::class, 'filter_upload_dir'));

		if (isset($handled['error'])) {
			return new \WP_Error(
				'upload_failed',
				__('This file type is not allowed.', 'streamery-forms'),
				array('status' => 400, 'reason' => $handled['error'])
			);
		}

		UploadStore::protect(dirname($handled['file']));

		$relative = UploadStore::relative($handled['file']);
		if (null === $relative) {
			wp_delete_file($handled['file']);

			return new \WP_Error(
				'upload_failed',
				__('The file could not be stored.', 'streamery-forms'),
				array('status' => 500)
			);
		}

		$file_data = array(
			'name'          => wp_basename($handled['file']),
			'original_name' => sanitize_file_name($file['name']),
			'type'          => $handled['type'],
			'size'          => (int) filesize($handled['file']),
			'file'          => $relative,
			'url'           => UploadStore::admin_url($relative),
			'form'          => $form_identifier,
			'field'         => (string) $field['name'],
		);

		$token = UploadTokens::issue($file_data);

		// Nothing here points at the file: the visitor only gets the token.
		return array(
			'token'         => $token,
			'name'          => $file_data['name'],
			'original_name' => $file_data['original_name'],
			'type'          => $file_data['type'],
			'size'          => $file_data['size'],
		);
	}

	/**
	 * Moves the uploaded file into place through WordPress' upload pipeline
	 * (type check against the real content, name sanitising, move).
	 * Separate so tests can feed files that are not real HTTP uploads.
	 *
	 * @param array $file      File array.
	 * @param array $overrides wp_handle_upload() overrides.
	 * @return array
	 */
	protected function store(array $file, array $overrides)
	{
		return wp_handle_upload($file, $overrides);
	}

	/**
	 * Gets upload error message.
	 *
	 * @param int $error_code The upload error code.
	 * @return string Error message.
	 */
	private function get_upload_error_message($error_code)
	{
		switch ($error_code) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return __('File exceeds the maximum upload size.', 'streamery-forms');
			case UPLOAD_ERR_PARTIAL:
				return __('File was only partially uploaded.', 'streamery-forms');
			case UPLOAD_ERR_NO_FILE:
				return __('No file was uploaded.', 'streamery-forms');
			case UPLOAD_ERR_NO_TMP_DIR:
				return __('Missing temporary folder.', 'streamery-forms');
			case UPLOAD_ERR_CANT_WRITE:
				return __('Failed to write file to disk.', 'streamery-forms');
			case UPLOAD_ERR_EXTENSION:
				return __('File upload stopped by extension.', 'streamery-forms');
			default:
				return __('Unknown upload error.', 'streamery-forms');
		}
	}
}
