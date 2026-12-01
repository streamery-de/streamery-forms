<?php

/**
 * Admin notices and menu dot of the system status.
 *
 * @package StreameryForms\SystemStatus
 * @since 1.1.0
 */

namespace StreameryForms\SystemStatus;

use StreameryForms\Delivery\Dispatcher;
use StreameryForms\Delivery\FailureMailer;
use StreameryForms\Delivery\Worker;
use StreameryForms\Models\Deliveries;
use StreameryForms\Traits\Base;

defined( 'ABSPATH' ) || exit;

/**
 * Class Notices
 *
 * - Safe mode: always shown while it applies (only in delivery mode "auto").
 * - Problems (critical checks): dismissable for 7 days.
 * - Deliveries that failed for good: dismissable; new failures show it again.
 *
 * Uses the cached report only, so no check runs while a notice is rendered.
 */
final class Notices {

	use Base;

	private const DISMISS_ACTION = 'streamery_forms_dismiss_notice';

	/**
	 * User meta: per notice, problems = hidden until; failures = dismissed at.
	 */
	public const DISMISS_META = 'streamery_forms_dismissed_notices';

	public const DISMISS_FOR = 7 * DAY_IN_SECONDS;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'dismiss' ) );
		// After the plugin (and others) have added their menu entries.
		add_action( 'admin_menu', array( $this, 'menu_dot' ), 999 );
	}

	/**
	 * Whether safe mode currently changes how submissions are sent.
	 *
	 * @return bool
	 */
	public static function safe_mode_active(): bool {
		return Dispatcher::MODE_AUTO === Dispatcher::get_mode() && ! empty( Monitor::status()['safe_mode'] );
	}

	/**
	 * Text "safe mode active because ...".
	 *
	 * @return string Empty if safe mode is not active.
	 */
	public static function safe_mode_text(): string {
		if ( ! self::safe_mode_active() ) {
			return '';
		}

		$reason = FallbackRule::REASON_NO_SCHEDULER === ( Monitor::status()['safe_mode_reason'] ?? '' )
			? __( 'the Action Scheduler is not available', 'streamery-forms' )
			: __( 'the queue is not running (no run for more than 30 minutes, or none yet) and neither sending after the response nor the loopback request works', 'streamery-forms' );

		return sprintf(
			/* translators: %s: reason. */
			__( 'Safe mode is active because %s. New submissions are sent immediately. Background sending resumes automatically once the problem is fixed.', 'streamery-forms' ),
			$reason
		);
	}

	/**
	 * Critical results of the cached report.
	 *
	 * @return array<int, array>
	 */
	public static function problems(): array {
		$report = Monitor::cached_report();

		return null === $report ? array() : array_values(
			array_filter(
				$report['results'],
				static function ( $result ) {
					return Check::CRITICAL === $result['status'];
				}
			)
		);
	}

	/**
	 * Link to the status page.
	 *
	 * @return string
	 */
	public static function status_url(): string {
		return admin_url( 'admin.php?page=streamery-forms-settings#/settings/system-status' );
	}

	/**
	 * Dismissals of the current user.
	 *
	 * @return array<string, int>
	 */
	private static function dismissed(): array {
		$meta = get_user_meta( get_current_user_id(), self::DISMISS_META, true );

		return is_array( $meta ) ? $meta : array();
	}

	/**
	 * Prints the notices.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$dismissed = self::dismissed();
		$safe_mode = self::safe_mode_text();

		if ( '' !== $safe_mode ) {
			self::notice( 'error', $safe_mode, self::status_url(), __( 'Open system status', 'streamery-forms' ) );
		}

		$problems = self::problems();
		if ( $problems && ( $dismissed['problems'] ?? 0 ) <= time() ) {
			self::notice(
				'error',
				sprintf(
					/* translators: %s: list of failed checks. */
					__( 'Streamery Forms found problems: %s', 'streamery-forms' ),
					implode( ', ', array_column( $problems, 'label' ) )
				),
				self::status_url(),
				__( 'Open system status', 'streamery-forms' ),
				'problems'
			);
		}

		$failed = self::failed_since( max( (int) ( $dismissed['failures'] ?? 0 ), time() - self::DISMISS_FOR ) );
		if ( $failed > 0 ) {
			self::notice(
				'warning',
				sprintf(
					/* translators: %d: number of deliveries. */
					_n( 'Streamery Forms: %d delivery failed for good in the last 7 days.', 'Streamery Forms: %d deliveries failed for good in the last 7 days.', $failed, 'streamery-forms' ),
					$failed
				),
				FailureMailer::inbox_url(),
				__( 'Open inbox', 'streamery-forms' ),
				'failures'
			);
		}
	}

	/**
	 * Deliveries that failed for good after a point in time.
	 *
	 * @param int $since Unix time.
	 * @return int
	 */
	private static function failed_since( int $since ): int {
		try {
			return (int) Deliveries::where( 'status', Deliveries::STATUS_FAILED )
				->where( 'date_completed', '>', Worker::format_time( $since ) )
				->count();
		} catch ( \Throwable $e ) {
			// Missing table: the database check reports that.
			return 0;
		}
	}

	/**
	 * One notice.
	 *
	 * @param string $type    error or warning.
	 * @param string $text    Text.
	 * @param string $url     Link target.
	 * @param string $link    Link text.
	 * @param string $dismiss Notice key if it can be dismissed.
	 * @return void
	 */
	private static function notice( string $type, string $text, string $url, string $link, string $dismiss = '' ): void {
		printf(
			'<div class="notice notice-%1$s"><p>%2$s <a href="%3$s">%4$s</a>',
			esc_attr( $type ),
			esc_html( $text ),
			esc_url( $url ),
			esc_html( $link )
		);

		if ( '' !== $dismiss ) {
			printf(
				' | <a href="%1$s">%2$s</a>',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS_ACTION . '&notice=' . $dismiss ), self::DISMISS_ACTION ) ),
				esc_html__( 'Hide for 7 days', 'streamery-forms' )
			);
		}

		echo '</p></div>';
	}

	/**
	 * Stores a dismissal and returns to the previous screen.
	 *
	 * @return void
	 */
	public function dismiss() {
		check_admin_referer( self::DISMISS_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'streamery-forms' ), '', array( 'response' => 403 ) );
		}

		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		self::store_dismissal( $notice );

		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}

	/**
	 * Stores a dismissal.
	 *
	 * @param string $notice problems or failures.
	 * @return void
	 */
	public static function store_dismissal( string $notice ): void {
		$values = array(
			'problems' => time() + self::DISMISS_FOR,
			// Failures after this moment show the notice again.
			'failures' => time(),
		);

		if ( ! isset( $values[ $notice ] ) ) {
			return;
		}

		$dismissed            = self::dismissed();
		$dismissed[ $notice ] = $values[ $notice ];
		update_user_meta( get_current_user_id(), self::DISMISS_META, $dismissed );
	}

	/**
	 * Dot at the plugin's Settings menu entry while there are problems.
	 *
	 * @return void
	 */
	public function menu_dot() {
		global $submenu;

		if ( ! self::safe_mode_active() && ! self::problems() ) {
			return;
		}

		foreach ( $submenu['streamery-forms'] ?? array() as $i => $item ) {
			if ( 'streamery-forms-settings' === ( $item[2] ?? '' ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the documented way to add a bubble to a menu entry.
				$submenu['streamery-forms'][ $i ][0] .= ' <span class="awaiting-mod" title="' . esc_attr__( 'System status: problems found', 'streamery-forms' ) . '">!</span>';
			}
		}
	}
}
