<?php

/**
 * @package StreameryForms\Tests
 */

namespace StreameryForms\Tests\Integration;

use StreameryForms\Controllers\FileUpload\Actions as UploadActions;
use StreameryForms\Controllers\Submissions\Actions as SubmitActions;
use StreameryForms\Controllers\Submissions\FieldValidator;
use StreameryForms\Core\EntryFiles;
use StreameryForms\Core\FileServer;
use StreameryForms\Core\OrphanFiles;
use StreameryForms\Core\Retention;
use StreameryForms\Core\UploadMigration;
use StreameryForms\Core\UploadStore;
use StreameryForms\Core\UploadTokens;
use StreameryForms\Models\Entries;
use StreameryForms\Providers\Email;

/**
 * Uploads are bound to a form and field, limited by the saved form, stored
 * under random names in a closed folder, read only with the capability and
 * swept when nothing refers to them.
 */
class UploadSecurityTest extends \WP_UnitTestCase
{
	private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

	/**
	 * @var array<int, string>
	 */
	private $tmp = array();

	public function set_up()
	{
		parent::set_up();

		// wp_upload_dir() remembers folders it created, so a removed one must come back.
		wp_mkdir_p(UploadStore::base_dir() . '/' . gmdate('Y/m'));

		$this->block_form('cv-form', '{"name":"cv","acceptTypes":".pdf,image/*","maxFileSize":1,"required":true}');
		$this->block_form('free-form', '{"name":"doc","acceptTypes":"","maxFiles":1}');
		$this->block_form('text-form', '{"name":"note"}', 'streamery-forms/input');
	}

	public function tear_down()
	{
		foreach ($this->tmp as $path) {
			if (is_file($path)) {
				unlink($path); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
			}
		}
		$this->remove_dir(UploadStore::base_dir());
		parent::tear_down();
	}

	// ---- 1. limits come from the form, not the request -----------------------

	public function test_upload_without_form_or_field_is_refused()
	{
		$this->assertSame('missing_parameters', $this->upload(array(), 'a.pdf', self::PDF)->get_error_code());
		$this->assertSame('missing_parameters', $this->upload(array('form_identifier' => 'cv-form'), 'a.pdf', self::PDF)->get_error_code());
	}

	public function test_upload_for_unknown_form_or_wrong_field_is_refused()
	{
		$unknown = $this->upload(array('form_identifier' => 'nope', 'field_name' => 'cv'), 'a.pdf', self::PDF);
		$this->assertSame('unknown_form', $unknown->get_error_code());

		$wrong = $this->upload(array('form_identifier' => 'cv-form', 'field_name' => 'other'), 'a.pdf', self::PDF);
		$this->assertSame('unknown_field', $wrong->get_error_code());

		$not_file = $this->upload(array('form_identifier' => 'text-form', 'field_name' => 'note'), 'a.pdf', self::PDF);
		$this->assertSame('unknown_field', $not_file->get_error_code());
	}

	public function test_valid_upload_is_stored_under_a_random_name_and_not_revealed()
	{
		$result = $this->upload($this->params('cv-form', 'cv'), 'Ausweis Max Muster.pdf', self::PDF);

		$this->assertIsArray($result);
		$file = $result['files'][0];
		$this->assertArrayNotHasKey('url', $file);
		$this->assertArrayNotHasKey('path', $file);
		$this->assertSame('Ausweis-Max-Muster.pdf', $file['original_name']);
		$this->assertMatchesRegularExpression('/^[a-f0-9]{32}\.pdf$/', $file['name']);

		$data = UploadTokens::peek($file['token']);
		$this->assertSame('cv-form', $data['form']);
		$this->assertSame('cv', $data['field']);
		$this->assertStringNotContainsString('Ausweis', $data['file']);
		$this->assertFileExists(UploadStore::resolve($data['file']));
		$this->assertStringContainsString('action=' . FileServer::ACTION, $data['url']);
		$this->assertStringNotContainsString('wp-content/uploads', $data['url']);
	}

	public function test_request_parameters_cannot_widen_the_limits()
	{
		// 1 MB limit in the form; the client claims 100 MB and "everything".
		$big    = self::PDF . str_repeat('A', (int) (1.2 * MB_IN_BYTES));
		$params = $this->params('cv-form', 'cv') + array('max_file_size' => 100, 'accept_types' => '*/*');

		$this->assertSame('file_too_large', $this->upload($params, 'big.pdf', $big)->get_error_code());

		// Type: only .pdf and images in the form, whatever the request says.
		$docx = $this->upload($params, 'cv.docx', 'PK');
		$this->assertSame('upload_failed', $docx->get_error_code());
	}

	public function test_content_type_must_match_the_extension()
	{
		$params = $this->params('free-form', 'doc');

		$html = $this->upload($params, 'evil.pdf', '<html><script>alert(1)</script></html>');
		$this->assertWPError($html);

		$php = $this->upload($params, 'shell.jpg', '<?php echo 1;');
		$this->assertWPError($php);

		$script = $this->upload($params, 'shell.php', '<?php echo 1;');
		$this->assertWPError($script);
	}

	public function test_default_allowlist_has_no_svg_zip_or_html_and_can_be_narrowed()
	{
		$extensions = implode('|', array_keys(UploadStore::allowed_mimes()));
		foreach (array('svg', 'zip', 'html', 'htm', 'php', 'js') as $bad) {
			$this->assertDoesNotMatchRegularExpression('/(^|\|)' . $bad . '(\||$)/', $extensions);
		}

		$params = $this->params('free-form', 'doc');
		$this->assertIsArray($this->upload($params, 'a.pdf', self::PDF));
		$this->assertWPError($this->upload($params, 'a.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'));
		$this->assertWPError($this->upload($params, 'a.zip', "PK\x03\x04"));

		add_filter('streamery-forms/upload/allowed_mimes', static function () {
			return array('png' => 'image/png');
		});
		$this->assertWPError($this->upload($params, 'b.pdf', self::PDF));
		remove_all_filters('streamery-forms/upload/allowed_mimes');
	}

	public function test_upload_endpoint_is_rate_limited()
	{
		add_filter('streamery-forms/upload/rate_limits', static function () {
			return array(array('window' => MINUTE_IN_SECONDS, 'max' => 2, 'transient_suffix' => 'ut'));
		});
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		delete_transient('streamery_forms_rl_ut_' . md5('203.0.113.9'));

		$params = $this->params('free-form', 'doc');
		$this->assertIsArray($this->upload($params, 'a.pdf', self::PDF));
		$this->assertIsArray($this->upload($params, 'b.pdf', self::PDF));
		$limited = $this->upload($params, 'c.pdf', self::PDF);

		$this->assertSame('rate_limited', $limited->get_error_code());
		$this->assertSame(429, $limited->get_error_data()['status']);

		remove_all_filters('streamery-forms/upload/rate_limits');
		delete_transient('streamery_forms_rl_ut_' . md5('203.0.113.9'));
	}

	// ---- 1b. checked again on submit ----------------------------------------

	public function test_submit_checks_type_and_size_again()
	{
		$field = $this->field('cv-form', 'cv');
		$data  = UploadTokens::peek($this->upload($this->params('cv-form', 'cv'), 'cv.pdf', self::PDF)['files'][0]['token']);
		$item  = array('file' => $data['file'], 'original_name' => 'cv.pdf', 'name' => $data['name'], 'url' => $data['url']);

		$validator = new FieldValidator();
		$ok        = $validator->validate(array('cv' => array($item)), array('cv' => $field));
		$this->assertSame(array(), $ok['errors']);

		$path = UploadStore::resolve($data['file']);

		// Swapped for HTML after the upload.
		file_put_contents($path, '<html><body>x</body></html>'); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$bad_type = $validator->validate(array('cv' => array($item)), array('cv' => $field));
		$this->assertArrayHasKey('cv', $bad_type['errors']);

		// Too large for the saved form.
		file_put_contents($path, self::PDF . str_repeat('A', (int) (1.2 * MB_IN_BYTES))); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$too_big = $validator->validate(array('cv' => array($item)), array('cv' => $field));
		$this->assertStringContainsString('too large', $too_big['errors']['cv']);

		// An empty field also posts its file input: only resolved files count.
		$junk = $validator->validate(array('cv' => array('')), array('cv' => $field));
		$this->assertStringContainsString('required', $junk['errors']['cv']);

		$optional = $validator->validate(array('doc' => array('')), array('doc' => $this->field('free-form', 'doc')));
		$this->assertSame(array(), $optional['errors']);
		$this->assertArrayNotHasKey('doc', $optional['data']);

		// A reference to a file that is not there.
		$gone = $validator->validate(array('cv' => array(array('file' => '2026/01/' . str_repeat('a', 32) . '.pdf'))), array('cv' => $field));
		$this->assertArrayHasKey('cv', $gone['errors']);

		// An old-style reference without a stored path cannot be verified.
		$legacy = $validator->validate(array('cv' => array(array('url' => 'http://x/y.pdf', 'name' => 'y.pdf'))), array('cv' => $field));
		$this->assertArrayHasKey('cv', $legacy['errors']);
	}

	public function test_token_only_counts_for_its_own_form_and_field()
	{
		$token = $this->upload($this->params('cv-form', 'cv'), 'cv.pdf', self::PDF)['files'][0]['token'];

		$resolve = new \ReflectionMethod(SubmitActions::class, 'resolve_file_fields');
		$resolve->setAccessible(true);
		$actions = new SubmitActions();

		$other_form = $resolve->invoke($actions, array('cv' => array(array('token' => $token))), 'free-form');
		$this->assertSame(array(), $other_form['cv']);

		$other_field = $resolve->invoke($actions, array('doc' => array(array('token' => $token))), 'cv-form');
		$this->assertSame(array(), $other_field['doc']);
		$this->assertNotNull(UploadTokens::peek($token), 'A refused token stays unconsumed.');

		$right = $resolve->invoke($actions, array('cv' => array(array('token' => $token))), 'cv-form');
		$this->assertCount(1, $right['cv']);
		$this->assertNotEmpty($right['cv'][0]['file']);
	}

	// ---- 2. closed folder, capability checked reads --------------------------

	public function test_folders_are_closed_against_direct_reading()
	{
		$data = UploadTokens::peek($this->upload($this->params('cv-form', 'cv'), 'cv.pdf', self::PDF)['files'][0]['token']);
		$path = UploadStore::resolve($data['file']);

		foreach (array(UploadStore::base_dir(), dirname($path)) as $dir) {
			$this->assertFileExists($dir . '/.htaccess');
			$this->assertFileExists($dir . '/index.php');
			$this->assertStringContainsString('Require all denied', file_get_contents($dir . '/.htaccess'));
		}
	}

	public function test_files_are_served_only_with_the_capability()
	{
		$data = UploadTokens::peek($this->upload($this->params('cv-form', 'cv'), 'cv.pdf', self::PDF)['files'][0]['token']);

		wp_set_current_user(0);
		$visitor = FileServer::authorize($data['file']);
		$this->assertWPError($visitor);
		$this->assertSame(403, $visitor->get_error_data()['status']);

		wp_set_current_user(self::factory()->user->create(array('role' => 'subscriber')));
		$this->assertSame(403, FileServer::authorize($data['file'])->get_error_data()['status']);

		wp_set_current_user(self::factory()->user->create(array('role' => 'administrator')));
		$this->assertSame(UploadStore::resolve($data['file']), FileServer::authorize($data['file']));

		$this->assertSame(404, FileServer::authorize('../../wp-config.php')->get_error_data()['status']);
		$this->assertSame(404, FileServer::authorize('')->get_error_data()['status']);
		$this->assertSame(404, FileServer::authorize('.htaccess')->get_error_data()['status']);
		$this->assertSame(404, FileServer::authorize('index.php')->get_error_data()['status']);
	}

	public function test_mail_text_has_no_file_url_but_attachments_stay()
	{
		$data  = UploadTokens::peek($this->upload($this->params('cv-form', 'cv'), 'cv.pdf', self::PDF)['files'][0]['token']);
		$files = array(array(
			'file'          => $data['file'],
			'url'           => $data['url'],
			'name'          => $data['name'],
			'original_name' => 'cv.pdf',
			'type'          => 'application/pdf',
			'size'          => 100,
		));

		$provider = new Email();
		$format   = new \ReflectionMethod($provider, 'format_all_fields');
		$format->setAccessible(true);
		$html = $format->invoke($provider, array('cv' => $files));

		$this->assertStringContainsString('cv.pdf', $html);
		$this->assertStringNotContainsString('http', $html);
		$this->assertStringNotContainsString($data['name'], $html);

		$attachments = new \ReflectionMethod($provider, 'get_file_attachments');
		$attachments->setAccessible(true);
		$this->assertSame(array(UploadStore::resolve($data['file'])), $attachments->invoke($provider, array('cv' => $files)));
	}

	// ---- 3. orphans, retention, old entries ----------------------------------

	public function test_orphaned_files_are_deleted_after_a_day_but_referenced_ones_stay()
	{
		$orphan_old   = $this->stored('orphan-old');
		$orphan_young = $this->stored('orphan-young');
		$referenced   = $this->stored('kept');
		$legacy       = $this->legacy_file('Lebenslauf.pdf');

		$this->entry('cv-form', array(
			'cv'     => array(array('file' => $referenced['file'], 'url' => $referenced['url'], 'name' => 'x.pdf')),
			'legacy' => array(array('url' => $legacy['url'], 'name' => 'Lebenslauf.pdf')),
		));

		$old = time() - 2 * DAY_IN_SECONDS;
		touch($orphan_old['path'], $old);
		touch($referenced['path'], $old);
		touch($legacy['path'], $old);
		touch($orphan_young['path'], time() - HOUR_IN_SECONDS);

		$this->assertSame(1, (new OrphanFiles())->delete_orphans());

		$this->assertFileDoesNotExist($orphan_old['path']);
		$this->assertFileExists($orphan_young['path']);
		$this->assertFileExists($referenced['path']);
		$this->assertFileExists($legacy['path']);
		$this->assertFileExists(UploadStore::base_dir() . '/.htaccess');
	}

	public function test_daily_cron_runs_the_orphan_sweep()
	{
		$this->assertNotFalse(has_action(Retention::CRON_HOOK, array(OrphanFiles::get_instance(), 'run_daily')));
	}

	public function test_expired_entries_take_their_files_along()
	{
		Retention::set_default_days(30);
		$file  = $this->stored('expiring');
		$entry = $this->entry('cv-form', array('cv' => array(array('file' => $file['file'], 'url' => $file['url'], 'name' => 'x.pdf'))), 40);

		$this->assertSame(1, (new Retention())->purge_expired_entries());
		$this->assertNull(Entries::find($entry));
		$this->assertFileDoesNotExist($file['path']);

		Retention::set_default_days(0);
	}

	public function test_entries_from_before_get_random_names_and_a_protected_url()
	{
		$legacy = $this->legacy_file('Ausweis Muster.pdf');
		$entry  = $this->entry('cv-form', array('scan' => array(array('url' => $legacy['url'], 'name' => 'Ausweis-Muster.pdf', 'type' => 'application/pdf', 'size' => 4))));

		UploadMigration::get_instance()->run();

		$data = Entries::find($entry)->data;
		$file = $data['scan'][0];
		$this->assertMatchesRegularExpression('#^\d{4}/\d{2}/[a-f0-9]{32}\.pdf$#', $file['file']);
		$this->assertStringContainsString('action=' . FileServer::ACTION, $file['url']);
		$this->assertSame('Ausweis-Muster.pdf', $file['original_name']);
		$this->assertFileDoesNotExist($legacy['path']);
		$this->assertFileExists(UploadStore::resolve($file['file']));
		$this->assertSame('done', get_option(UploadMigration::OPTION));

		// Still reachable for deletion with the entry.
		$this->assertSame(1, EntryFiles::delete_for_data($data));
	}

	// ---- helpers --------------------------------------------------------------

	/**
	 * @param array  $params  Request parameters.
	 * @param string $name    Client file name.
	 * @param string $content File content.
	 * @return array|\WP_Error
	 */
	private function upload(array $params, string $name, string $content)
	{
		$tmp = tempnam(sys_get_temp_dir(), 'sfup');
		file_put_contents($tmp, $content); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		$this->tmp[] = $tmp;

		$request = new \WP_REST_Request('POST', '/' . STREAMERY_FORMS_ROUTE_PREFIX . '/upload');
		$request->set_body_params($params);
		$request->set_file_params(array('file' => array(
			'name'     => $name,
			'type'     => 'application/octet-stream',
			'tmp_name' => $tmp,
			'error'    => UPLOAD_ERR_OK,
			'size'     => strlen($content),
		)));

		// Files made by the test are not real HTTP uploads, which wp_handle_upload() insists on.
		$actions = new class() extends UploadActions {
			protected function store(array $file, array $overrides)
			{
				return wp_handle_sideload($file, $overrides);
			}
		};

		return $actions->upload($request);
	}

	private function params(string $form, string $field): array
	{
		return array('form_identifier' => $form, 'field_name' => $field);
	}

	private function field(string $form, string $name): array
	{
		return \StreameryForms\Core\FormRegistry::get_instance()->get_form_config($form)['fields'][$name];
	}

	private function block_form(string $id, string $attrs, string $block = 'streamery-forms/file')
	{
		self::factory()->post->create(array(
			'post_content' => '<!-- wp:streamery-forms/form {"formId":"' . $id . '"} --><form class="wp-block-streamery-forms-form">'
				. '<!-- wp:' . $block . ' ' . $attrs . ' /-->'
				. '</form><!-- /wp:streamery-forms/form -->',
		));
	}

	/**
	 * A file as the upload endpoint leaves it.
	 *
	 * @param string $label Content marker.
	 * @return array{path: string, file: string, url: string}
	 */
	private function stored(string $label): array
	{
		$result = $this->upload($this->params('free-form', 'doc'), $label . '.pdf', self::PDF . $label);
		$data   = UploadTokens::peek($result['files'][0]['token']);

		return array('path' => UploadStore::resolve($data['file']), 'file' => $data['file'], 'url' => $data['url']);
	}

	/**
	 * A file as 1.1.0 wrote it: original name, public URL.
	 *
	 * @param string $name File name.
	 * @return array{path: string, url: string}
	 */
	private function legacy_file(string $name): array
	{
		$uploads = wp_upload_dir();
		$dir     = UploadStore::base_dir() . '/' . gmdate('Y/m');
		wp_mkdir_p($dir);
		$path = $dir . '/' . sanitize_file_name($name);
		file_put_contents($path, self::PDF); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

		return array('path' => $path, 'url' => $uploads['baseurl'] . '/streamery-forms/' . gmdate('Y/m') . '/' . basename($path));
	}

	private function entry(string $form, array $data, int $days_old = 0): int
	{
		$entry                  = new Entries();
		$entry->mailbox_id      = 1;
		$entry->form_identifier = $form;
		$entry->data            = $data;
		$entry->date_created    = wp_date('Y-m-d H:i:s', time() - $days_old * DAY_IN_SECONDS);
		$entry->save();

		// The model stamps the creation time itself.
		global $wpdb;
		$wpdb->update($wpdb->prefix . 'streamery_forms_entries', array('date_created' => wp_date('Y-m-d H:i:s', time() - $days_old * DAY_IN_SECONDS)), array('id' => $entry->id)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return (int) $entry->id;
	}

	private function remove_dir(string $dir): void
	{
		if (! is_dir($dir)) {
			return;
		}
		foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
			$item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		rmdir($dir); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
}
