<?php

/**
 * System status checks: failing feeds
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus\Checks;

use StreameryForms\Delivery\FeedHealth;
use StreameryForms\SystemStatus\Check;

defined( 'ABSPATH' ) || exit;

/**
 * Class Feeds
 */
final class Feeds extends Check {

	/**
	 * Area name.
	 *
	 * @return string
	 */
	public function area(): string {
		return __( 'Feeds', 'streamery-forms' );
	}

	/**
	 * Feeds whose latest deliveries all failed.
	 *
	 * @return array<int, array>
	 */
	public function run(): array {
		$broken = FeedHealth::broken_feeds();

		return array(
			$this->result(
				'broken_feeds',
				__( 'Failing feeds', 'streamery-forms' ),
				$broken ? self::RECOMMENDED : self::OK,
				$broken
					? sprintf(
						/* translators: %s: list of feed names. */
						__( 'These feeds seem to be broken: %s', 'streamery-forms' ),
						implode( ', ', $broken )
					)
					: __( 'No feed seems to be broken.', 'streamery-forms' ),
				__( 'Check the settings of the feed under Settings → Providers. It stays active, so no submission is held back.', 'streamery-forms' )
			),
		);
	}
}
