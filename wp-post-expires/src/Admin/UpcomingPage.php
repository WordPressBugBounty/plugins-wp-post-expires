<?php
/**
 * "Upcoming" sub page and top level menu.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Scheduler\SchedulerInterface;

/**
 * Registers the top level "Expirations" menu and renders the list of
 * scheduled expirations.
 */
final class UpcomingPage {

	/** Page slug, also used as the parent slug of the whole menu. */
	const SLUG = 'wppe-upcoming';

	/** Capability required. */
	const CAPABILITY = 'edit_posts';

	/** `admin_post` action used to cancel a single expiration. */
	const CANCEL_ACTION = 'wppe_cancel_expiration';

	/** `admin_post` action used to run a single expiration immediately. */
	const RUN_ACTION = 'wppe_run_expiration_now';

	/**
	 * Screen hook suffix, filled in once the menu is registered.
	 *
	 * @var string
	 */
	public static $hook = '';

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
	 * List table instance.
	 *
	 * @var UpcomingListTable|null
	 */
	private $table = null;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param SchedulerInterface   $scheduler   Scheduler.
	 */
	public function __construct( ExpirationRepository $expirations, SchedulerInterface $scheduler ) {
		$this->expirations = $expirations;
		$this->scheduler   = $scheduler;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'registerMenu' ), 9 );
		add_action( 'admin_post_' . self::CANCEL_ACTION, array( $this, 'handleCancel' ) );
		add_action( 'admin_post_' . self::RUN_ACTION, array( $this, 'handleRunNow' ) );
	}

	/**
	 * Alias of {@see UpcomingPage::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Register the top level menu and its first sub page.
	 *
	 * @return void
	 */
	public function registerMenu(): void {
		$hook = add_menu_page(
			__( 'Expirations', 'wp-post-expires' ),
			__( 'Expirations', 'wp-post-expires' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-clock',
			76
		);

		self::$hook = is_string( $hook ) ? $hook : '';

		add_submenu_page(
			self::SLUG,
			__( 'Upcoming expirations', 'wp-post-expires' ),
			__( 'Upcoming', 'wp-post-expires' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);

		if ( '' !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( $this, 'onLoad' ) );
		}
	}

	/**
	 * Build the list table early so that the screen options are available.
	 *
	 * @return void
	 */
	public function onLoad(): void {
		$this->table = new UpcomingListTable( $this->expirations, $this->scheduler );
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		if ( null === $this->table ) {
			$this->table = new UpcomingListTable( $this->expirations, $this->scheduler );
		}

		$this->table->prepare_items();
		?>
		<div class="wrap wppe-wrap">
			<h1><?php esc_html_e( 'Upcoming expirations', 'wp-post-expires' ); ?></h1>
			<p class="description">
				<?php
				printf(
					/* translators: %s: site time zone name. */
					esc_html__( 'All dates are shown in the site time zone (%s).', 'wp-post-expires' ),
					esc_html( MetaBox::timezoneLabel() )
				);
				?>
			</p>
			<form method="get" class="wppe-table-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<?php $this->table->display(); ?>
			</form>
			<?php do_action( 'wppe_screen_footer', self::SLUG ); ?>
		</div>
		<?php
	}

	/**
	 * Cancel a single expiration.
	 *
	 * @return void
	 */
	public function handleCancel(): void {
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;

		if ( 0 === $post_id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
			exit;
		}

		check_admin_referer( self::CANCEL_ACTION . '_' . $post_id );

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this content.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		$this->scheduler->cancel( $post_id );
		$this->expirations->clear( $post_id );

		AdminNotices::queue( __( 'The expiration has been cancelled.', 'wp-post-expires' ), 'success' );

		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Run a scheduled expiration immediately.
	 *
	 * The runner refuses to act on a date that is still in the future, so the
	 * stored date is first moved one minute into the past through the
	 * repository, exactly as the platform contract requires.
	 *
	 * @return void
	 */
	public function handleRunNow(): void {
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;

		if ( 0 === $post_id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
			exit;
		}

		check_admin_referer( self::RUN_ACTION . '_' . $post_id );

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this content.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		$expiration = $this->expirations->find( $post_id );

		if ( ! $expiration->hasDate() ) {
			AdminNotices::queue( __( 'This content has no expiration date.', 'wp-post-expires' ), 'warning' );
		} else {
			$this->scheduler->cancel( $post_id );
			$this->expirations->save( $expiration->withTimestamp( time() - MINUTE_IN_SECONDS ) );

			$runner = function_exists( 'wppe' ) ? wppe()->get( 'runner' ) : null;

			if ( is_object( $runner ) && method_exists( $runner, 'run' ) ) {
				$result = $runner->run( $post_id );

				$message = is_object( $result ) && method_exists( $result, 'message' ) ? (string) $result->message() : '';
				$success = is_object( $result ) && method_exists( $result, 'isSuccess' ) ? $result->isSuccess() : false;

				AdminNotices::queue(
					'' !== $message
						? $message
						: ( $success
							? __( 'The expiration has been applied.', 'wp-post-expires' )
							: __( 'The expiration could not be applied.', 'wp-post-expires' ) ),
					$success ? 'success' : 'error'
				);
			} else {
				AdminNotices::queue( __( 'The expiration runner is unavailable.', 'wp-post-expires' ), 'error' );
			}
		}

		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}
}
