<?php
/**
 * Invitation to the paid edition. Nothing here is locked: the free features
 * stay complete (WordPress.org rule), and every hint can be hidden for good.
 *
 * Nothing at all is shown until a purchase address exists, so the plugin
 * never advertises something that cannot be bought.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Upsell;

use WPPostExpires\Admin\Layout;
use WPPostExpires\Admin\SettingsPage;
use WPPostExpires\Admin\UpcomingPage;
use WPPostExpires\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Menu entry, plugin list link and two contextual hints.
 */
final class Module {

	/**
	 * Purchase page. Empty until the sale is open.
	 */
	const URL = 'https://checkout.freemius.com/plugin/50709/plan/89694/';

	const SLUG       = 'wppe-pro';
	const CAPABILITY = 'manage_options';
	const DISMISS    = 'wppe_dismiss_pro';
	const DISMISSED  = '_wppe_dismissed_notices';

	/**
	 * Plugin container.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * @param Plugin $plugin Plugin container.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register the admin hooks.
	 *
	 * @param Plugin $plugin Plugin container.
	 * @return void
	 */
	public static function register( Plugin $plugin ): void {
		$module = new self( $plugin );

		add_action( 'admin_menu', array( $module, 'menu' ), 99 );
		add_action( 'wppe_screen_footer', array( $module, 'hint' ) );
		add_filter( 'wppe_header_cta', array( $module, 'headerCta' ) );
		add_action( 'admin_post_' . self::DISMISS, array( $module, 'dismiss' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WPPE_FILE ), array( $module, 'actionLinks' ) );
	}

	/**
	 * Purchase address, empty when there is nothing to offer.
	 *
	 * @return string
	 */
	public function url(): string {
		if ( $this->plugin->license()->isPro() ) {
			return '';
		}

		$url = $this->plugin->license()->upgradeUrl();

		/**
		 * Address of the purchase page.
		 *
		 * @param string $url Purchase page, empty to show nothing.
		 */
		return (string) apply_filters( 'wppe_upgrade_url', '' !== $url ? $url : self::URL );
	}

	/**
	 * Whether the purchase page is the in-dashboard Freemius pricing screen.
	 *
	 * @return bool
	 */
	public function inDashboard(): bool {
		$url = $this->url();
		return '' !== $url && 0 === strpos( $url, admin_url() );
	}

	/**
	 * Discreet link in the header of the plugin screens.
	 *
	 * @param mixed $cta Current value.
	 * @return array<string,string>
	 */
	public function headerCta( $cta ): array {
		if ( '' === $this->url() || ! current_user_can( self::CAPABILITY ) ) {
			return is_array( $cta ) ? $cta : array();
		}

		return array(
			'url'   => $this->inDashboard() ? $this->url() : admin_url( 'admin.php?page=' . self::SLUG ),
			'label' => __( 'See what Pro adds', 'wp-post-expires' ),
		);
	}

	/**
	 * Add the "Go Pro" link on the plugins screen.
	 *
	 * @param array<int|string,string> $links Existing links.
	 * @return array<int|string,string>
	 */
	public function actionLinks( $links ): array {
		$links = (array) $links;

		// Freemius already adds its own "Upgrade" link next to the plugin.
		if ( '' !== $this->url() && ! $this->inDashboard() && current_user_can( self::CAPABILITY ) ) {
			$links['wppe-pro'] = sprintf(
				'<a href="%s"><strong>%s</strong></a>',
				esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
				esc_html__( 'Go Pro', 'wp-post-expires' )
			);
		}

		return $links;
	}

	/**
	 * Add the last submenu entry.
	 *
	 * @return void
	 */
	public function menu(): void {
		// With the Freemius SDK, its own pricing page (menu "Upgrade") is the
		// entry point: plans, trial and checkout inside the dashboard, then
		// the Pro version installs itself. This screen is only the fallback.
		if ( '' === $this->url() || $this->inDashboard() ) {
			return;
		}

		add_submenu_page(
			UpcomingPage::SLUG,
			__( 'Go Pro', 'wp-post-expires' ),
			__( 'Go Pro', 'wp-post-expires' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'page' )
		);
	}

	/**
	 * Print the comparison screen.
	 *
	 * @return void
	 */
	public function page(): void {
		$features = array(
			__( 'Automatic rules', 'wp-post-expires' )          => __( 'New content gets its expiration date on publication. Nothing to remember.', 'wp-post-expires' ),
			__( 'One-click renewal by e-mail', 'wp-post-expires' ) => __( 'Authors extend a date from the reminder, without logging in.', 'wp-post-expires' ),
			__( 'WooCommerce actions', 'wp-post-expires' )      => __( 'End a sale, hide a product or mark it out of stock on a date.', 'wp-post-expires' ),
			__( 'Expired traffic report', 'wp-post-expires' )   => __( 'See which expired pages visitors still open, and redirect them.', 'wp-post-expires' ),
		);
		Layout::open( self::SLUG, __( 'Stop managing dates by hand', 'wp-post-expires' ), __( 'Everything you use today stays free. Pro adds:', 'wp-post-expires' ) );
		?>
		<ul class="wppe-features">
			<?php foreach ( $features as $name => $text ) : ?>
				<li class="wppe-card wppe-feature">
					<h2 class="wppe-card__title"><?php echo esc_html( $name ); ?></h2>
					<p><?php echo esc_html( $text ); ?></p>
				</li>
			<?php endforeach; ?>
		</ul>
		<p><a class="button button-primary button-hero" href="<?php echo esc_url( $this->url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get Pro', 'wp-post-expires' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'wp-post-expires' ); ?></span></a></p>
		<p class="description"><?php esc_html_e( 'After payment, upload the Pro file under Plugins, Add New. Your dates and settings are kept.', 'wp-post-expires' ); ?></p>
		<?php
		Layout::close();
	}

	/**
	 * Number of published items that will never expire.
	 *
	 * @return int
	 */
	public function undatedCount(): int {
		$repo = $this->plugin->get( 'expirations' );

		if ( null === $repo || array() === $repo->supportedPostTypes() ) {
			return 0;
		}

		$query = new \WP_Query(
			array(
				'post_type'      => array_values( $repo->supportedPostTypes() ),
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => 1,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one admin screen, one row.
				'meta_query'     => array(
					array(
						'key'     => '_wppe_expire_at',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Print the hint matching the current plugin screen.
	 *
	 * @param string $screen Screen slug.
	 * @return void
	 */
	public function hint( $screen ): void {
		if ( '' === $this->url() || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		if ( UpcomingPage::SLUG === $screen ) {
			$count = $this->undatedCount();

			if ( 0 === $count ) {
				return;
			}

			$key  = 'pro-rules';
			$text = sprintf(
				/* translators: %d: number of published items. */
				_n( '%d published item will stay online forever: it has no expiration date. With Pro rules, new content gets one automatically.', '%d published items will stay online forever: they have no expiration date. With Pro rules, new content gets one automatically.', $count, 'wp-post-expires' ),
				$count
			);
		} elseif ( SettingsPage::SLUG === $screen ) {
			$key  = 'pro-renewal';
			$text = __( 'Your reminders warn, but postponing a date still means logging in. With Pro, one click in the e-mail is enough.', 'wp-post-expires' );
		} else {
			return;
		}

		if ( in_array( $key, $this->dismissed(), true ) ) {
			return;
		}

		$hide = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS . '&hint=' . $key ), self::DISMISS );
		?>
		<aside class="wppe-pro-hint" aria-label="<?php esc_attr_e( 'WP Post Expires Pro', 'wp-post-expires' ); ?>">
			<span class="wppe-pill wppe-pill--pro" aria-hidden="true"><?php esc_html_e( 'Pro', 'wp-post-expires' ); ?></span>
			<p class="wppe-pro-hint__text"><?php echo esc_html( $text ); ?></p>
			<p class="wppe-pro-hint__actions">
				<a class="button" href="<?php echo esc_url( $this->inDashboard() ? $this->url() : admin_url( 'admin.php?page=' . self::SLUG ) ); ?>"><?php esc_html_e( 'See Pro', 'wp-post-expires' ); ?></a>
				<a class="wppe-link-muted" href="<?php echo esc_url( $hide ); ?>"><?php esc_html_e( 'Do not show again', 'wp-post-expires' ); ?></a>
			</p>
		</aside>
		<?php
	}

	/**
	 * Hints the current user has hidden.
	 *
	 * @return array<int,string>
	 */
	private function dismissed(): array {
		$stored = get_user_meta( get_current_user_id(), self::DISMISSED, true );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Hide a hint for the current user.
	 *
	 * @return void
	 */
	public function dismiss(): void {
		check_admin_referer( self::DISMISS );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to view this page.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		$key = isset( $_GET['hint'] ) ? sanitize_key( wp_unslash( $_GET['hint'] ) ) : '';

		if ( in_array( $key, array( 'pro-rules', 'pro-renewal' ), true ) ) {
			update_user_meta( get_current_user_id(), self::DISMISSED, array_values( array_unique( array_merge( $this->dismissed(), array( $key ) ) ) ) );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . ( 'pro-renewal' === $key ? SettingsPage::SLUG : UpcomingPage::SLUG ) ) );
		exit;
	}
}
