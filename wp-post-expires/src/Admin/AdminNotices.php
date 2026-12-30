<?php
/**
 * Admin notices.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Scheduler\SchedulerInterface;
use WPPostExpires\Settings;

/**
 * Queued one-shot notices plus the permanent environment warnings.
 *
 * Queued messages are stored per user so that they survive the redirect
 * performed by WordPress after a bulk edit or a settings save.
 */
final class AdminNotices {

	/** Transient prefix used for the per user queue. */
	const TRANSIENT_PREFIX = 'wppe_notices_';

	/** User meta key holding the dismissed permanent notices. */
	const DISMISSED_META = '_wppe_dismissed_notices';

	/** `admin_post` action used to dismiss a permanent notice. */
	const DISMISS_ACTION = 'wppe_dismiss_notice';

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $expirations;

	/**
	 * Scheduler.
	 *
	 * @var SchedulerInterface
	 */
	private $scheduler;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings    Settings service.
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param SchedulerInterface   $scheduler   Scheduler.
	 */
	public function __construct( Settings $settings, ExpirationRepository $expirations, SchedulerInterface $scheduler ) {
		$this->settings    = $settings;
		$this->expirations = $expirations;
		$this->scheduler   = $scheduler;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'handleDismiss' ) );
	}

	/**
	 * Alias of {@see AdminNotices::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Queue a notice for the current user.
	 *
	 * @param string $message Message, plain text or minimal HTML.
	 * @param string $type    One of success|error|warning|info.
	 * @return void
	 */
	public static function queue( string $message, string $type = 'success' ): void {
		$message = trim( $message );

		if ( '' === $message ) {
			return;
		}

		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			return;
		}

		$key   = self::TRANSIENT_PREFIX . $user_id;
		$queue = get_transient( $key );
		$queue = is_array( $queue ) ? $queue : array();

		$queue[] = array(
			'message' => $message,
			'type'    => in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info',
		);

		set_transient( $key, $queue, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Print the queued notices and the environment warnings.
	 *
	 * @return void
	 */
	public function render(): void {
		$this->renderQueue();

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$dismissed = $this->dismissed();

		if ( ! $this->scheduler->isAvailable() && ! in_array( 'scheduler', $dismissed, true ) ) {
			$this->renderPermanent(
				'scheduler',
				'warning',
				__( 'WP Post Expires cannot reach a background queue. Expirations will fall back to WP-Cron, which only runs when the site receives traffic.', 'wp-post-expires' )
			);
		}

		if ( empty( $this->expirations->supportedPostTypes() ) && ! in_array( 'post-types', $dismissed, true ) ) {
			$this->renderPermanent(
				'post-types',
				'info',
				sprintf(
					/* translators: %s: settings page URL. */
					__( 'No post type is enabled for expiration yet. <a href="%s">Choose the content types</a> to get started.', 'wp-post-expires' ),
					esc_url( admin_url( 'admin.php?page=' . SettingsPage::SLUG ) )
				)
			);
		}
	}

	/**
	 * Print and flush the queued notices.
	 *
	 * @return void
	 */
	private function renderQueue(): void {
		$user_id = get_current_user_id();

		if ( 0 === $user_id ) {
			return;
		}

		$key   = self::TRANSIENT_PREFIX . $user_id;
		$queue = get_transient( $key );

		if ( ! is_array( $queue ) || empty( $queue ) ) {
			return;
		}

		delete_transient( $key );

		foreach ( $queue as $notice ) {
			if ( ! is_array( $notice ) || empty( $notice['message'] ) ) {
				continue;
			}

			printf(
				'<div class="notice notice-%1$s is-dismissible wppe-notice"><p role="status">%2$s</p></div>',
				esc_attr( (string) $notice['type'] ),
				wp_kses_post( (string) $notice['message'] )
			);
		}
	}

	/**
	 * Print a permanent, dismissible notice.
	 *
	 * @param string $id      Notice id.
	 * @param string $type    Notice type.
	 * @param string $message Message, may contain a link.
	 * @return void
	 */
	private function renderPermanent( string $id, string $type, string $message ): void {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::DISMISS_ACTION,
					'notice' => $id,
				),
				admin_url( 'admin-post.php' )
			),
			self::DISMISS_ACTION . '_' . $id
		);

		printf(
			'<div class="notice notice-%1$s wppe-notice wppe-notice--permanent"><p role="status">%2$s</p><p><a class="wppe-link-muted" href="%3$s">%4$s</a></p></div>',
			esc_attr( $type ),
			wp_kses_post( $message ),
			esc_url( $url ),
			esc_html__( 'Dismiss this notice', 'wp-post-expires' )
		);
	}

	/**
	 * Handle the dismissal of a permanent notice.
	 *
	 * @return void
	 */
	public function handleDismiss(): void {
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['notice'] ) ) : '';

		if ( '' === $notice ) {
			wp_safe_redirect( admin_url() );
			exit;
		}

		check_admin_referer( self::DISMISS_ACTION . '_' . $notice );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		$user_id   = get_current_user_id();
		$dismissed = $this->dismissed();

		if ( ! in_array( $notice, $dismissed, true ) ) {
			$dismissed[] = $notice;
			update_user_meta( $user_id, self::DISMISSED_META, $dismissed );
		}

		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : admin_url() );
		exit;
	}

	/**
	 * List of permanent notices dismissed by the current user.
	 *
	 * @return array<int, string>
	 */
	private function dismissed(): array {
		$value = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );

		return is_array( $value ) ? array_map( 'strval', $value ) : array();
	}
}
