<?php

/**
 * Check
 *
 * Base class of the system status checks.
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Class Check
 *
 * One class per area of the check table (concept section 7). A check returns
 * plain arrays, so the settings page, the Site Health screen, the admin
 * notices and the cache all use the same data.
 */
abstract class Check {

	public const OK = 'ok';

	public const RECOMMENDED = 'recommended';

	public const CRITICAL = 'critical';

	/**
	 * Translated name of the area.
	 *
	 * @return string
	 */
	abstract public function area(): string;

	/**
	 * Runs the checks of this area.
	 *
	 * @return array<int, array> See result().
	 */
	abstract public function run(): array;

	/**
	 * One row.
	 *
	 * @param string $id      Stable ID.
	 * @param string $label   What is checked.
	 * @param string $status  ok, recommended or critical.
	 * @param string $message Outcome.
	 * @param string $fix     How to fix it; only kept when something is wrong.
	 * @param string $action  Button offered: migrate, test_mail or empty.
	 * @return array
	 */
	protected function result( string $id, string $label, string $status, string $message, string $fix = '', string $action = '' ): array {
		return array(
			'id'      => $id,
			'area'    => $this->area(),
			'label'   => $label,
			'status'  => $status,
			'message' => $message,
			'fix'     => self::OK === $status ? '' : $fix,
			'action'  => $action,
		);
	}
}
