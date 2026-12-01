<?php

/**
 * Check Runner
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Class CheckRunner
 */
final class CheckRunner {

	/**
	 * Check classes in display order.
	 *
	 * @return array<int, class-string<Check>>
	 */
	public static function classes(): array {
		return array(
			Checks\Platform::class,
			Checks\Database::class,
			Checks\Queue::class,
			Checks\InstantDelivery::class,
			Checks\Rest::class,
			Checks\Outbound::class,
			Checks\Mail::class,
			Checks\Uploads::class,
			Checks\SpamKeys::class,
			Checks\Feeds::class,
			Checks\Misc::class,
		);
	}

	/**
	 * Runs checks. A check that throws becomes a row of its own instead of
	 * breaking the whole page -- the status must work on a broken site.
	 *
	 * @param array|null $classes Check classes; null = all.
	 * @return array<int, array>
	 */
	public static function run( ?array $classes = null ): array {
		$results = array();

		foreach ( null !== $classes ? $classes : self::classes() as $class ) {
			try {
				foreach ( ( new $class() )->run() as $result ) {
					$results[] = $result;
				}
			} catch ( \Throwable $e ) {
				$name      = substr( (string) strrchr( $class, '\\' ), 1 );
				$results[] = array(
					'id'      => 'error_' . strtolower( $name ),
					'area'    => $name,
					'label'   => $name,
					'status'  => Check::RECOMMENDED,
					'message' => sprintf(
						/* translators: %s: error message. */
						__( 'This check could not run: %s', 'streamery-forms' ),
						$e->getMessage()
					),
					'fix'     => '',
					'action'  => '',
				);
			}
		}

		return $results;
	}
}
