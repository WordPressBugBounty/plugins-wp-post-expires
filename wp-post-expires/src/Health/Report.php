<?php
/**
 * Site Health tests and overdue notice.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Health;

/**
 * Tells the administrator when expirations are not happening, and lets them run
 * the late ones.
 */
final class Report {

	/**
	 * Admin-post action and nonce name.
	 */
	const ACTION = 'wppe_run_overdue';

	/**
	 * Capability required to run other people's expirations.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * A cron event this late means WP-Cron is not firing (seconds).
	 */
	const CRON_LATE = 900;

	/**
	 * Items handled by the button.
	 */
	const MANUAL_BATCH = 100;

	/**
	 * Catch-up service.
	 *
	 * @var CatchUp
	 */
	private $catchUp;

	/**
	 * Constructor.
	 *
	 * @param CatchUp $catchUp Catch-up service.
	 */
	public function __construct( CatchUp $catchUp ) {
		$this->catchUp = $catchUp;
	}

	/**
	 * Hook the screens.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'addTests' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handleRun' ) );
	}

	/**
	 * Register the Site Health tests.
	 *
	 * @param array<string,array<string,mixed>> $tests Tests.
	 * @return array<string,array<string,mixed>>
	 */
	public function addTests( $tests ): array {
		$tests = (array) $tests;

		$tests['direct']['wppe_cron']    = array(
			'label' => __( 'Scheduled tasks for post expiration', 'wp-post-expires' ),
			'test'  => array( $this, 'testCron' ),
		);
		$tests['direct']['wppe_overdue'] = array(
			'label' => __( 'Overdue post expirations', 'wp-post-expires' ),
			'test'  => array( $this, 'testOverdue' ),
		);

		return $tests;
	}

	/**
	 * Whether WP-Cron is disabled or late.
	 *
	 * @return array<string,mixed>
	 */
	public function testCron(): array {
		$crons  = _get_cron_array();
		$oldest = is_array( $crons ) && $crons ? (int) min( array_keys( $crons ) ) : time();

		if ( $oldest < time() - self::CRON_LATE ) {
			return $this->result(
				'wppe_cron',
				'recommended',
				__( 'WordPress scheduled tasks are running late', 'wp-post-expires' ),
				sprintf(
					/* translators: %s: human readable duration. */
					__( 'A scheduled task has been waiting for %s. Posts may expire late. Ask your host to call wp-cron.php every few minutes.', 'wp-post-expires' ),
					human_time_diff( $oldest )
				)
			);
		}

		if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
			return $this->result(
				'wppe_cron',
				'good',
				__( 'WP-Cron is disabled and no task is late', 'wp-post-expires' ),
				__( 'DISABLE_WP_CRON is set, so your server must call wp-cron.php itself. It appears to be doing so.', 'wp-post-expires' )
			);
		}

		return $this->result(
			'wppe_cron',
			'good',
			__( 'Scheduled tasks are running on time', 'wp-post-expires' ),
			__( 'WordPress can run post expirations as planned.', 'wp-post-expires' )
		);
	}

	/**
	 * Whether items are past their date.
	 *
	 * @return array<string,mixed>
	 */
	public function testOverdue(): array {
		$count = $this->catchUp->count();

		if ( 0 === $count ) {
			return $this->result(
				'wppe_overdue',
				'good',
				__( 'No post expiration is overdue', 'wp-post-expires' ),
				__( 'Every post that reached its expiration date has been handled.', 'wp-post-expires' )
			);
		}

		return $this->result(
			'wppe_overdue',
			'recommended',
			__( 'Some post expirations are overdue', 'wp-post-expires' ),
			$this->overdueMessage( $count ) . ' ' . __( 'They are retried automatically. You can also run them from the Post Expires screens, and check the log there for errors.', 'wp-post-expires' )
		);
	}

	/**
	 * Notice on the plugin screens.
	 *
	 * @return void
	 */
	public function notice(): void {
		$screen = get_current_screen();

		if ( null === $screen || false === strpos( $screen->id, 'wppe-' ) || ! current_user_can( self::CAPABILITY ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['wppe_ran'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$ran = absint( wp_unslash( $_GET['wppe_ran'] ) );

			printf(
				'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of items. */
						_n( '%d overdue item was processed.', '%d overdue items were processed.', $ran, 'wp-post-expires' ),
						$ran
					)
				)
			);
		}

		$count = $this->catchUp->count();

		if ( 0 === $count ) {
			return;
		}

		?>
		<div class="notice notice-warning">
			<p><?php echo esc_html( $this->overdueMessage( $count ) ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
				<?php wp_nonce_field( self::ACTION ); ?>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Run overdue now', 'wp-post-expires' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Handle the button.
	 *
	 * @return void
	 */
	public function handleRun(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );

		$done = $this->catchUp->run( self::MANUAL_BATCH, true );
		$back = wp_get_referer();

		wp_safe_redirect( add_query_arg( 'wppe_ran', $done, $back ? $back : admin_url() ) );
		exit;
	}

	/**
	 * Sentence giving the number of overdue items.
	 *
	 * @param int $count Number of items.
	 * @return string
	 */
	private function overdueMessage( int $count ): string {
		return sprintf(
			/* translators: %d: number of items. */
			_n( '%d item is past its expiration date and has not expired yet.', '%d items are past their expiration date and have not expired yet.', $count, 'wp-post-expires' ),
			$count
		);
	}

	/**
	 * Build a Site Health result.
	 *
	 * @param string $test        Test slug.
	 * @param string $status      good|recommended|critical.
	 * @param string $label       Heading.
	 * @param string $description Plain text explanation.
	 * @return array<string,mixed>
	 */
	private function result( string $test, string $status, string $label, string $description ): array {
		return array(
			'test'        => $test,
			'status'      => $status,
			'label'       => $label,
			'badge'       => array(
				'label' => __( 'Post expiration', 'wp-post-expires' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '',
		);
	}
}
