<?php
/**
 * Three-step getting started checklist.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

defined( 'ABSPATH' ) || exit;

use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Settings;

/**
 * Shown at the top of the dashboard until every step is done or the user
 * hides it. Steps are computed from real data, never ticked by hand.
 */
final class Onboarding {

	/** User meta: the checklist was hidden. */
	const HIDDEN_META = '_wppe_onboarding_hidden';

	/** User meta: the settings screen was opened at least once. */
	const SEEN_SETTINGS_META = '_wppe_seen_settings';

	/** `admin_post` action that hides the checklist. */
	const HIDE_ACTION = 'wppe_hide_onboarding';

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
	 * Dashboard figures.
	 *
	 * @var DashboardStats
	 */
	private $stats;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings    Settings service.
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param DashboardStats       $stats       Dashboard figures.
	 */
	public function __construct( Settings $settings, ExpirationRepository $expirations, DashboardStats $stats ) {
		$this->settings    = $settings;
		$this->expirations = $expirations;
		$this->stats       = $stats;
	}

	/**
	 * Register the hide handler.
	 *
	 * @return void
	 */
	public static function hooks(): void {
		add_action( 'admin_post_' . self::HIDE_ACTION, array( __CLASS__, 'handleHide' ) );
	}

	/**
	 * Remember that the user opened the settings screen.
	 *
	 * @return void
	 */
	public static function markSettingsSeen(): void {
		$user = get_current_user_id();

		if ( $user > 0 && ! get_user_meta( $user, self::SEEN_SETTINGS_META, true ) ) {
			update_user_meta( $user, self::SEEN_SETTINGS_META, 1 );
		}
	}

	/**
	 * The steps and their state.
	 *
	 * @return array<int, array{id:string,title:string,text:string,done:bool,url:string,cta:string}>
	 */
	public function steps(): array {
		$types = $this->expirations->supportedPostTypes();
		$first = array() !== $types ? (string) reset( $types ) : 'post';
		$list  = 'post' === $first ? admin_url( 'edit.php' ) : admin_url( 'edit.php?post_type=' . $first );

		return array(
			array(
				'id'    => 'types',
				'title' => __( 'Choose what can expire', 'wp-post-expires' ),
				'text'  => __( 'Posts and pages are enabled. Add products, events or any other content type.', 'wp-post-expires' ),
				'done'  => (bool) get_user_meta( get_current_user_id(), self::SEEN_SETTINGS_META, true ),
				'url'   => admin_url( 'admin.php?page=' . SettingsPage::SLUG ),
				'cta'   => __( 'Review content types', 'wp-post-expires' ),
			),
			array(
				'id'    => 'first',
				'title' => __( 'Set your first expiration date', 'wp-post-expires' ),
				'text'  => __( 'Open any post: the Expiration panel is in the sidebar of the editor. You can also use Quick Edit in the list.', 'wp-post-expires' ),
				'done'  => $this->stats->hasAnyDate(),
				'url'   => $list,
				'cta'   => __( 'Open my content', 'wp-post-expires' ),
			),
			array(
				'id'    => 'notify',
				'title' => __( 'Get an e-mail before content expires', 'wp-post-expires' ),
				'text'  => __( 'Optional: the author or you receive a reminder, so nothing disappears by surprise.', 'wp-post-expires' ),
				'done'  => (bool) $this->settings->get( 'notify_enabled', false ),
				'url'   => admin_url( 'admin.php?page=' . SettingsPage::SLUG . '#wppe-section-wppe_notifications' ),
				'cta'   => __( 'Turn on reminders', 'wp-post-expires' ),
			),
		);
	}

	/**
	 * Whether the checklist should be displayed.
	 *
	 * @param array<int, array<string,mixed>> $steps Steps.
	 * @return bool
	 */
	public static function shouldShow( array $steps, bool $hidden ): bool {
		if ( $hidden ) {
			return false;
		}

		foreach ( $steps as $step ) {
			if ( empty( $step['done'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Print the checklist when relevant.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$steps  = $this->steps();
		$hidden = (bool) get_user_meta( get_current_user_id(), self::HIDDEN_META, true );

		if ( ! self::shouldShow( $steps, $hidden ) ) {
			return;
		}

		$done = count( array_filter( wp_list_pluck( $steps, 'done' ) ) );
		$hide = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::HIDE_ACTION ), self::HIDE_ACTION );
		?>
		<section class="wppe-card wppe-onboarding" aria-labelledby="wppe-onboarding-title">
			<div class="wppe-onboarding__head">
				<div>
					<h2 id="wppe-onboarding-title" class="wppe-card__title"><?php esc_html_e( 'Get started in 3 steps', 'wp-post-expires' ); ?></h2>
					<p class="wppe-onboarding__progress-text">
						<?php
						printf(
							/* translators: 1: steps done, 2: total steps. */
							esc_html__( '%1$d of %2$d done', 'wp-post-expires' ),
							(int) $done,
							count( $steps )
						);
						?>
					</p>
				</div>
				<a class="wppe-link-muted" href="<?php echo esc_url( $hide ); ?>"><?php esc_html_e( 'Hide this checklist', 'wp-post-expires' ); ?></a>
			</div>
			<div class="wppe-progress" role="progressbar" aria-valuemin="0" aria-valuemax="<?php echo esc_attr( (string) count( $steps ) ); ?>" aria-valuenow="<?php echo esc_attr( (string) $done ); ?>" aria-labelledby="wppe-onboarding-title">
				<span class="wppe-progress__bar" style="width:<?php echo esc_attr( (string) round( 100 * $done / max( 1, count( $steps ) ) ) ); ?>%"></span>
			</div>
			<ol class="wppe-steps">
				<?php foreach ( $steps as $index => $step ) : ?>
					<li class="wppe-step<?php echo $step['done'] ? ' is-done' : ''; ?>">
						<span class="wppe-step__check" aria-hidden="true"><?php echo $step['done'] ? '<span class="dashicons dashicons-yes"></span>' : esc_html( (string) ( $index + 1 ) ); ?></span>
						<div class="wppe-step__body">
							<h3 class="wppe-step__title">
								<?php echo esc_html( $step['title'] ); ?>
								<?php if ( $step['done'] ) : ?>
									<span class="screen-reader-text"><?php esc_html_e( '(done)', 'wp-post-expires' ); ?></span>
								<?php endif; ?>
							</h3>
							<p class="wppe-step__text"><?php echo esc_html( $step['text'] ); ?></p>
						</div>
						<?php if ( ! $step['done'] ) : ?>
							<a class="button" href="<?php echo esc_url( $step['url'] ); ?>"><?php echo esc_html( $step['cta'] ); ?></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ol>
		</section>
		<?php
	}

	/**
	 * Hide the checklist for the current user.
	 *
	 * @return void
	 */
	public static function handleHide(): void {
		check_admin_referer( self::HIDE_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		update_user_meta( get_current_user_id(), self::HIDDEN_META, 1 );

		wp_safe_redirect( admin_url( 'admin.php?page=' . UpcomingPage::SLUG ) );
		exit;
	}
}
