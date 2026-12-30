<?php
/**
 * List table of the expiration log.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

defined( 'ABSPATH' ) || exit;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;
use WPPostExpires\Repository\LogRepository;

if ( ! class_exists( '\WP_List_Table' ) && defined( 'ABSPATH' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Renders the `wppe_log` table with status, action and period filters.
 */
final class LogListTable extends \WP_List_Table {

	/** Rows per page. */
	const PER_PAGE = 30;

	/**
	 * Log repository.
	 *
	 * @var LogRepository
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param LogRepository $log Log repository.
	 */
	public function __construct( LogRepository $log ) {
		$this->log = $log;

		parent::__construct(
			array(
				'singular' => 'wppe_log_entry',
				'plural'   => 'wppe_log_entries',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Declare the columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'executed_at'  => __( 'Executed', 'wp-post-expires' ),
			'post'         => __( 'Content', 'wp-post-expires' ),
			'action'       => __( 'Action', 'wp-post-expires' ),
			'status'       => __( 'Status', 'wp-post-expires' ),
			'scheduled_at' => __( 'Scheduled for', 'wp-post-expires' ),
			'message'      => __( 'Details', 'wp-post-expires' ),
		);
	}

	/**
	 * Declare the sortable columns.
	 *
	 * @return array<string, array>
	 */
	public function get_sortable_columns(): array {
		// The repository only orders by execution date; nothing else is
		// advertised as sortable so that the UI never lies to the user.
		return array(
			'executed_at' => array( 'executed_at', true ),
		);
	}

	/**
	 * Message shown when the log is empty.
	 *
	 * @return void
	 */
	public function no_items(): void {
		esc_html_e( 'Nothing has been logged yet.', 'wp-post-expires' );
	}

	/**
	 * Build the query arguments out of the current request.
	 *
	 * @return array<string, mixed>
	 */
	public static function requestArgs(): array {
		$status = isset( $_GET['wppe_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['wppe_status'] ) ) : '';
		$action = isset( $_GET['wppe_action_filter'] ) ? sanitize_key( wp_unslash( (string) $_GET['wppe_action_filter'] ) ) : '';

		$args = array();

		if ( in_array( $status, array( Result::SUCCESS, Result::SKIPPED, Result::FAILED ), true ) ) {
			$args['status'] = $status;
		}

		// The registry also holds the Pro and `wppe_actions` slugs listed in the dropdown.
		if ( '' !== $action && ( ActionType::isValid( $action ) || array_key_exists( $action, MetaBox::actionLabels() ) ) ) {
			$args['action'] = $action;
		}

		$args['order'] = isset( $_GET['order'] ) && 'asc' === strtolower( sanitize_key( wp_unslash( (string) $_GET['order'] ) ) ) ? 'ASC' : 'DESC';

		return $args;
	}

	/**
	 * Selected period, in days. Zero means "all time".
	 *
	 * The repository filters on post, status and action only, so the period is
	 * applied here, on a bounded window of rows.
	 *
	 * @return int
	 */
	public static function requestPeriod(): int {
		$period = isset( $_GET['wppe_period'] ) ? absint( wp_unslash( $_GET['wppe_period'] ) ) : 0;

		return in_array( $period, array( 7, 30, 90, 365 ), true ) ? $period : 0;
	}

	/**
	 * Keep only the rows executed after a given timestamp.
	 *
	 * @param array $rows   Rows.
	 * @param int   $cutoff UTC timestamp.
	 * @return array
	 */
	public static function filterByPeriod( array $rows, int $cutoff ): array {
		return array_values(
			array_filter(
				$rows,
				static function ( $row ) use ( $cutoff ) {
					$value = self::field( $row, 'executed_at', '' );

					if ( ! is_scalar( $value ) || '' === (string) $value ) {
						return false;
					}

					$timestamp = is_numeric( $value ) ? (int) $value : (int) strtotime( (string) $value . ' UTC' );

					return $timestamp >= $cutoff;
				}
			)
		);
	}

	/** Maximum number of rows read in one go when a period filter is active. */
	const WINDOW = 1000;

	/**
	 * Build the rows.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$args     = self::requestArgs();
		$period   = self::requestPeriod();
		$per_page = self::PER_PAGE;
		$current  = max( 1, (int) $this->get_pagenum() );

		if ( $period > 0 ) {
			$args['number'] = self::WINDOW;
			$args['offset'] = 0;

			$rows  = self::filterByPeriod( (array) $this->log->query( $args ), time() - ( $period * DAY_IN_SECONDS ) );
			$total = count( $rows );

			$this->items = array_slice( $rows, ( $current - 1 ) * $per_page, $per_page );
		} else {
			$total = (int) $this->log->count( $args );

			$args['number'] = $per_page;
			$args['offset'] = ( $current - 1 ) * $per_page;

			$items       = $this->log->query( $args );
			$this->items = is_array( $items ) ? $items : array();
		}

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * Render the filter controls above the table.
	 *
	 * @param string $which Top or bottom.
	 * @return void
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}

		$status = isset( $_GET['wppe_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['wppe_status'] ) ) : '';
		$action = isset( $_GET['wppe_action_filter'] ) ? sanitize_key( wp_unslash( (string) $_GET['wppe_action_filter'] ) ) : '';
		$period = self::requestPeriod();

		$statuses = array(
			Result::SUCCESS => __( 'Success', 'wp-post-expires' ),
			Result::SKIPPED => __( 'Skipped', 'wp-post-expires' ),
			Result::FAILED  => __( 'Failed', 'wp-post-expires' ),
		);

		$periods = array(
			7   => __( 'Last 7 days', 'wp-post-expires' ),
			30  => __( 'Last 30 days', 'wp-post-expires' ),
			90  => __( 'Last 90 days', 'wp-post-expires' ),
			365 => __( 'Last 12 months', 'wp-post-expires' ),
		);
		?>
		<div class="alignleft actions wppe-log-filters">
			<label class="screen-reader-text" for="wppe-filter-status"><?php esc_html_e( 'Filter by status', 'wp-post-expires' ); ?></label>
			<select name="wppe_status" id="wppe-filter-status">
				<option value=""><?php esc_html_e( 'All statuses', 'wp-post-expires' ); ?></option>
				<?php foreach ( $statuses as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( (string) $slug ); ?>" <?php selected( $status, (string) $slug ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="wppe-filter-action"><?php esc_html_e( 'Filter by action', 'wp-post-expires' ); ?></label>
			<select name="wppe_action_filter" id="wppe-filter-action">
				<option value=""><?php esc_html_e( 'All actions', 'wp-post-expires' ); ?></option>
				<?php foreach ( MetaBox::actionLabels() as $slug => $label ) : ?>
					<option value="<?php echo esc_attr( (string) $slug ); ?>" <?php selected( $action, (string) $slug ); ?>><?php echo esc_html( (string) $label ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="wppe-filter-period"><?php esc_html_e( 'Filter by period', 'wp-post-expires' ); ?></label>
			<select name="wppe_period" id="wppe-filter-period">
				<option value="0"><?php esc_html_e( 'All time', 'wp-post-expires' ); ?></option>
				<?php foreach ( $periods as $days => $label ) : ?>
					<option value="<?php echo esc_attr( (string) $days ); ?>" <?php selected( $period, (int) $days ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>

			<?php submit_button( __( 'Filter', 'wp-post-expires' ), 'secondary', 'wppe_filter', false ); ?>
		</div>
		<?php
	}

	/**
	 * Default column renderer.
	 *
	 * @param mixed  $item        Row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		return esc_html( (string) self::field( $item, $column_name, '' ) );
	}

	/**
	 * Execution date column.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_executed_at( $item ): string {
		return $this->formatDate( self::field( $item, 'executed_at', '' ) );
	}

	/**
	 * Scheduled date column.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_scheduled_at( $item ): string {
		return $this->formatDate( self::field( $item, 'scheduled_at', '' ) );
	}

	/**
	 * Content column.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_post( $item ): string {
		$post_id = (int) self::field( $item, 'post_id', 0 );

		if ( 0 === $post_id ) {
			return '&mdash;';
		}

		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return sprintf(
				'<span class="wppe-muted">%s</span>',
				esc_html(
					sprintf(
						/* translators: %d: post id. */
						__( 'Deleted content (#%d)', 'wp-post-expires' ),
						$post_id
					)
				)
			);
		}

		$title = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'wp-post-expires' );
		$edit  = get_edit_post_link( $post_id );

		if ( is_string( $edit ) && '' !== $edit ) {
			return '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>';
		}

		return esc_html( $title );
	}

	/**
	 * Action column.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_action( $item ): string {
		$slug   = (string) self::field( $item, 'action', '' );
		$labels = MetaBox::actionLabels();

		return esc_html( isset( $labels[ $slug ] ) ? (string) $labels[ $slug ] : $slug );
	}

	/**
	 * Status column.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_status( $item ): string {
		$status = (string) self::field( $item, 'status', '' );

		$labels = array(
			Result::SUCCESS => __( 'Success', 'wp-post-expires' ),
			Result::SKIPPED => __( 'Skipped', 'wp-post-expires' ),
			Result::FAILED  => __( 'Failed', 'wp-post-expires' ),
		);

		$modifier = isset( $labels[ $status ] ) ? $status : 'unknown';
		$label    = isset( $labels[ $status ] ) ? $labels[ $status ] : $status;

		return sprintf(
			'<span class="wppe-badge wppe-badge--%1$s">%2$s</span>',
			esc_attr( $modifier ),
			esc_html( (string) $label )
		);
	}

	/**
	 * Message column.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_message( $item ): string {
		$message = (string) self::field( $item, 'message', '' );

		if ( '' === $message ) {
			return '&mdash;';
		}

		return '<span class="wppe-log-message">' . esc_html( $message ) . '</span>';
	}

	/**
	 * Read a field from a row, whether it is an array or an object.
	 *
	 * @param mixed  $item    Row.
	 * @param string $key     Field name.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public static function field( $item, string $key, $default = null ) {
		if ( is_array( $item ) ) {
			return array_key_exists( $key, $item ) ? $item[ $key ] : $default;
		}

		if ( is_object( $item ) && isset( $item->{$key} ) ) {
			return $item->{$key};
		}

		return $default;
	}

	/**
	 * Format a stored MySQL datetime for display.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private function formatDate( $value ): string {
		if ( ! is_scalar( $value ) || '' === (string) $value || '0000-00-00 00:00:00' === (string) $value ) {
			return '&mdash;';
		}

		$timestamp = is_numeric( $value ) ? (int) $value : (int) strtotime( (string) $value . ' UTC' );

		if ( $timestamp <= 0 ) {
			return esc_html( (string) $value );
		}

		return esc_html(
			(string) wp_date(
				(string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ),
				$timestamp
			)
		);
	}
}
