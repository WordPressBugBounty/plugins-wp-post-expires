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
			__( 'Expiration log', 'wp-post-expires' ),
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
		?>
		<div class="wrap wppe-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Expiration log', 'wp-post-expires' ); ?></h1>
			<a href="<?php echo esc_url( $export_url ); ?>" class="page-title-action"><?php esc_html_e( 'Export as CSV', 'wp-post-expires' ); ?></a>
			<hr class="wp-header-end" />
			<form method="get" class="wppe-table-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<?php $this->table->display(); ?>
			</form>
		</div>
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
