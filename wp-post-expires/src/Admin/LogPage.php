<?php
/**
 * "Log" sub page.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Repository\LogRepository;

/**
 * Renders the expiration log and exports it as CSV.
 */
final class LogPage {

	/** Page slug. */
	const SLUG = 'wppe-log';

	/** Capability required. */
	const CAPABILITY = 'edit_others_posts';

	/** `admin_post` action used for the CSV export. */
	const EXPORT_ACTION = 'wppe_export_log';

	/** Hard limit of the CSV export. */
	const EXPORT_LIMIT = 10000;

	/** Rows read per repository call (the repository caps a page at 1000). */
	const EXPORT_CHUNK = 500;

	/**
	 * Screen hook suffix, filled in once the menu is registered.
	 *
	 * @var string
	 */
	public static $hook = '';

	/**
	 * Log repository.
	 *
	 * @var LogRepository
	 */
	private $log;

	/**
	 * List table instance.
	 *
	 * @var LogListTable|null
	 */
	private $table = null;

	/**
	 * Constructor.
	 *
	 * @param LogRepository $log Log repository.
	 */
	public function __construct( LogRepository $log ) {
		$this->log = $log;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'registerMenu' ), 10 );
		add_action( 'admin_post_' . self::EXPORT_ACTION, array( $this, 'handleExport' ) );
	}

	/**
	 * Alias of {@see LogPage::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Add the sub menu entry.
	 *
	 * @return void
	 */
	public function registerMenu(): void {
		$hook = add_submenu_page(
			UpcomingPage::SLUG,
			__( 'Activity log', 'wp-post-expires' ),
			__( 'Log', 'wp-post-expires' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);

		self::$hook = is_string( $hook ) ? $hook : '';

		if ( '' !== self::$hook ) {
			add_action( 'load-' . self::$hook, array( $this, 'onLoad' ) );
		}
	}

	/**
	 * Build the list table early.
	 *
	 * @return void
	 */
	public function onLoad(): void {
		$this->table = new LogListTable( $this->log );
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
			$this->table = new LogListTable( $this->log );
		}

		$this->table->prepare_items();

		$export_url = wp_nonce_url(
			add_query_arg(
				array_merge(
					array( 'action' => self::EXPORT_ACTION ),
					self::currentFilterQuery()
				),
				admin_url( 'admin-post.php' )
			),
			self::EXPORT_ACTION
		);

		$actions = sprintf(
			'<a href="%1$s" class="button"><span class="dashicons dashicons-download" aria-hidden="true"></span> %2$s</a>',
			esc_url( $export_url ),
			esc_html__( 'Export as CSV', 'wp-post-expires' )
		);

		Layout::open( self::SLUG, __( 'Activity log', 'wp-post-expires' ), __( 'Everything the plugin did, newest first: what changed, when, and whether it worked.', 'wp-post-expires' ), $actions );
		$this->renderStatusTabs();
		?>
		<form method="get" class="wppe-table-form wppe-log-table">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
			<?php
			$status = LogListTable::requestStatus();

			if ( '' !== $status ) {
				echo '<input type="hidden" name="wppe_status" value="' . esc_attr( $status ) . '" />';
			}

			$this->table->display();
			?>
		</form>
		<?php
		Layout::close();
	}

	/**
	 * Status chips with their counts, for the current action and period.
	 *
	 * @return void
	 */
	private function renderStatusTabs(): void {
		$args    = LogListTable::requestArgs();
		$period  = LogListTable::requestPeriod();
		$current = LogListTable::requestStatus();
		$base    = array();

		unset( $args['status'], $args['order'] );

		if ( $period > 0 ) {
			$args['since']       = time() - ( $period * DAY_IN_SECONDS );
			$base['wppe_period'] = $period;
		}

		if ( ! empty( $args['action'] ) ) {
			$base['wppe_action_filter'] = (string) $args['action'];
		}

		$tabs = array(
			''                                  => array( __( 'All', 'wp-post-expires' ), '' ),
			\WPPostExpires\Domain\Result::SUCCESS => array( __( 'Done', 'wp-post-expires' ), 'yes-alt' ),
			\WPPostExpires\Domain\Result::SKIPPED => array( __( 'Skipped', 'wp-post-expires' ), 'minus' ),
			\WPPostExpires\Domain\Result::FAILED  => array( __( 'Failed', 'wp-post-expires' ), 'warning' ),
		);
		?>
		<nav class="wppe-chips wppe-chips--log" aria-label="<?php esc_attr_e( 'Filter by result', 'wp-post-expires' ); ?>">
			<?php
			foreach ( $tabs as $status => $tab ) :
				$count = (int) $this->log->count( '' === $status ? $args : array_merge( $args, array( 'status' => $status ) ) );
				$url   = add_query_arg( array_merge( array( 'page' => self::SLUG ), $base, '' === $status ? array() : array( 'wppe_status' => $status ) ), admin_url( 'admin.php' ) );
				$class = 'wppe-chip' . ( $current === $status ? ' is-active' : '' ) . ( \WPPostExpires\Domain\Result::FAILED === $status && $count > 0 ? ' wppe-chip--critical' : '' );
				?>
				<a class="<?php echo esc_attr( $class ); ?>" href="<?php echo esc_url( $url ); ?>"<?php echo $current === $status ? ' aria-current="true"' : ''; ?>>
					<?php if ( '' !== $tab[1] ) : ?>
						<span class="dashicons dashicons-<?php echo esc_attr( $tab[1] ); ?>" aria-hidden="true"></span>
					<?php endif; ?>
					<?php echo esc_html( $tab[0] ); ?>
					<span class="wppe-chip__count"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
				</a>
			<?php endforeach; ?>
		</nav>
		<?php
	}

	/**
	 * Current filters, as query arguments to carry over to the export link.
	 *
	 * @return array<string, string>
	 */
	private static function currentFilterQuery(): array {
		$query = array();

		foreach ( array( 'wppe_status', 'wppe_action_filter', 'wppe_period', 'orderby', 'order' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$query[ $key ] = sanitize_key( wp_unslash( (string) $_GET[ $key ] ) );
			}
		}

		return $query;
	}

	/**
	 * Stream the log as a CSV file.
	 *
	 * @return void
	 */
	/**
	 * Stop spreadsheet software from reading a cell as a formula.
	 */
	public static function csvSafe( string $value ): string {
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Stored UTC datetime as site time, as shown on the log screen.
	 *
	 * @param mixed $value Raw MySQL datetime (UTC).
	 * @return string
	 */
	public static function localDate( $value ): string {
		if ( ! is_scalar( $value ) || '' === (string) $value || '0000-00-00 00:00:00' === (string) $value ) {
			return '';
		}

		$timestamp = strtotime( (string) $value . ' UTC' );

		return false === $timestamp ? (string) $value : (string) wp_date( 'Y-m-d H:i:s', $timestamp );
	}

	public function handleExport(): void {
		check_admin_referer( self::EXPORT_ACTION );

		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to export the log.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		$args   = LogListTable::requestArgs();
		$period = LogListTable::requestPeriod();
		$cutoff = $period > 0 ? time() - ( $period * DAY_IN_SECONDS ) : 0;

		$rows   = array();
		$offset = 0;

		while ( count( $rows ) < self::EXPORT_LIMIT ) {
			$args['number'] = self::EXPORT_CHUNK;
			$args['offset'] = $offset;

			$chunk = (array) $this->log->query( $args );

			if ( empty( $chunk ) ) {
				break;
			}

			$offset += self::EXPORT_CHUNK;

			if ( $cutoff > 0 ) {
				$chunk = LogListTable::filterByPeriod( $chunk, $cutoff );
			}

			$rows = array_merge( $rows, $chunk );

			if ( $offset >= 100000 ) {
				break;
			}

			if ( count( $chunk ) < self::EXPORT_CHUNK && $cutoff <= 0 ) {
				break;
			}
		}

		$rows = array_slice( $rows, 0, self::EXPORT_LIMIT );

		$filename = 'wp-post-expires-log-' . gmdate( 'Y-m-d-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$handle = fopen( 'php://output', 'w' );

		if ( false === $handle ) {
			wp_die( esc_html__( 'The export could not be generated.', 'wp-post-expires' ) );
		}

		// UTF-8 BOM so that spreadsheet software detects the encoding.
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- streaming the CSV to php://output.

		fputcsv(
			$handle,
			array(
				__( 'ID', 'wp-post-expires' ),
				__( 'Post ID', 'wp-post-expires' ),
				__( 'Title', 'wp-post-expires' ),
				__( 'Scheduled for', 'wp-post-expires' ),
				__( 'Executed', 'wp-post-expires' ),
				__( 'Action', 'wp-post-expires' ),
				__( 'Status', 'wp-post-expires' ),
				__( 'Details', 'wp-post-expires' ),
			)
		);

		foreach ( $rows as $row ) {
			$post_id = (int) LogListTable::field( $row, 'post_id', 0 );
			$post    = $post_id > 0 ? get_post( $post_id ) : null;

			fputcsv(
				$handle,
				array(
					(string) LogListTable::field( $row, 'id', '' ),
					(string) $post_id,
					$post instanceof \WP_Post ? self::csvSafe( $post->post_title ) : '',
					(string) self::localDate( LogListTable::field( $row, 'scheduled_at', '' ) ),
					(string) self::localDate( LogListTable::field( $row, 'executed_at', '' ) ),
					(string) LogListTable::field( $row, 'action', '' ),
					(string) LogListTable::field( $row, 'status', '' ),
					self::csvSafe( (string) LogListTable::field( $row, 'message', '' ) ),
				)
			);
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream.
		exit;
	}
}
