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
			'post'        => __( 'Content', 'wp-post-expires' ),
			'action'      => __( 'What happened', 'wp-post-expires' ),
			'status'      => __( 'Result', 'wp-post-expires' ),
			'executed_at' => __( 'When', 'wp-post-expires' ),
			'message'     => __( 'Details', 'wp-post-expires' ),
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
		$filtered = '' !== self::requestStatus() || self::requestPeriod() > 0 || ! empty( $_GET['wppe_action_filter'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.

		echo '<span class="wppe-table-empty">';
		echo $filtered
			? esc_html__( 'Nothing matches these filters.', 'wp-post-expires' )
			: esc_html__( 'Nothing has happened yet. Each time content expires, a line appears here.', 'wp-post-expires' );
		echo '</span>';
	}

	/**
	 * Primary column (shown first on small screens).
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name(): string {
		return 'post';
	}

	/**
	 * Current status filter, empty for all.
	 *
	 * @return string
	 */
	public static function requestStatus(): string {
		$status = isset( $_GET['wppe_status'] ) ? sanitize_key( wp_unslash( (string) $_GET['wppe_status'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.

		return in_array( $status, array( Result::SUCCESS, Result::SKIPPED, Result::FAILED ), true ) ? $status : '';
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

		$action = isset( $_GET['wppe_action_filter'] ) ? sanitize_key( wp_unslash( (string) $_GET['wppe_action_filter'] ) ) : '';
		$period = self::requestPeriod();

		$periods = array(
			7   => __( 'Last 7 days', 'wp-post-expires' ),
			30  => __( 'Last 30 days', 'wp-post-expires' ),
			90  => __( 'Last 90 days', 'wp-post-expires' ),
			365 => __( 'Last 12 months', 'wp-post-expires' ),
		);
		?>
		<div class="alignleft actions wppe-log-filters">
			<label class="screen-reader-text" for="wppe-filter-action"><?php esc_html_e( 'Filter by action', 'wp-post-expires' ); ?></label>
			<select name="wppe_action_filter" id="wppe-filter-action">
				<option value=""><?php esc_html_e( 'All actions', 'wp-post-expires' ); ?></option>
				<?php Layout::actionOptions( $action ); ?>
			</select>

			<label class="screen-reader-text" for="wppe-filter-period"><?php esc_html_e( 'Filter by period', 'wp-post-expires' ); ?></label>
			<select name="wppe_period" id="wppe-filter-period">
				<option value="0"><?php esc_html_e( 'Any date', 'wp-post-expires' ); ?></option>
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
	 * Execution date column: relative date, exact date underneath.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_executed_at( $item ): string {
		$timestamp = self::toTimestamp( self::field( $item, 'executed_at', '' ) );

		if ( $timestamp <= 0 ) {
			return '&mdash;';
		}

		$scheduled = self::toTimestamp( self::field( $item, 'scheduled_at', '' ) );
		$late      = $scheduled > 0 && $timestamp - $scheduled > HOUR_IN_SECONDS;

		$out  = '<time class="wppe-log-when" datetime="' . esc_attr( gmdate( 'c', $timestamp ) ) . '">' . esc_html( Layout::relative( $timestamp, time() ) ) . '</time>';
		$out .= '<span class="wppe-log-date">' . esc_html( Layout::dateTime( $timestamp ) ) . '</span>';

		if ( $late ) {
			$out .= '<span class="wppe-log-date">' . esc_html(
				sprintf(
					/* translators: %s: date and time. */
					__( 'Planned for %s', 'wp-post-expires' ),
					Layout::dateTime( $scheduled )
				)
			) . '</span>';
		}

		return $out;
	}

	/**
	 * Scheduled date column (kept for compatibility, no longer displayed).
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_scheduled_at( $item ): string {
		$timestamp = self::toTimestamp( self::field( $item, 'scheduled_at', '' ) );

		return $timestamp > 0 ? esc_html( Layout::dateTime( $timestamp ) ) : '&mdash;';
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

		$title  = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'wp-post-expires' );
		$edit   = get_edit_post_link( $post_id );
		$object = get_post_type_object( $post->post_type );
		$type   = null !== $object ? (string) $object->labels->singular_name : $post->post_type;
		$link   = is_string( $edit ) && '' !== $edit ? '<a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>' : '<strong>' . esc_html( $title ) . '</strong>';

		return $link . ' <span class="wppe-pill">' . esc_html( $type ) . '</span>';
	}

	/**
	 * Action column: icon and readable label, even for slugs of modules that
	 * are not loaded any more.
	 *
	 * @param mixed $item Row.
	 * @return string
	 */
	public function column_action( $item ): string {
		$slug = (string) self::field( $item, 'action', '' );

		return sprintf(
			'<span class="wppe-log-action"><span class="dashicons dashicons-%1$s" aria-hidden="true"></span>%2$s</span>',
			esc_attr( Presenter::actionIcon( $slug ) ),
			esc_html( Presenter::actionLabel( $slug, MetaBox::actionLabels() ) )
		);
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
			Result::SUCCESS => array( __( 'Done', 'wp-post-expires' ), 'yes', '' ),
			Result::SKIPPED => array( __( 'Skipped', 'wp-post-expires' ), 'minus', __( 'Nothing to do: the content had already changed, or the action did not apply to it. This is not an error.', 'wp-post-expires' ) ),
			Result::FAILED  => array( __( 'Failed', 'wp-post-expires' ), 'warning', __( 'The action could not be applied. See the details, then try again from the editor.', 'wp-post-expires' ) ),
		);

		$modifier = isset( $labels[ $status ] ) ? $status : 'unknown';
		$label    = isset( $labels[ $status ] ) ? $labels[ $status ] : array( $status, 'marker', '' );

		return sprintf(
			'<span class="wppe-badge wppe-badge--%1$s"%4$s><span class="dashicons dashicons-%2$s" aria-hidden="true"></span>%3$s</span>%5$s',
			esc_attr( $modifier ),
			esc_attr( $label[1] ),
			esc_html( (string) $label[0] ),
			'' !== $label[2] ? ' title="' . esc_attr( $label[2] ) . '"' : '',
			'' !== $label[2] ? '<span class="screen-reader-text"> ' . esc_html( $label[2] ) . '</span>' : ''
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
			return '<span class="wppe-muted" aria-hidden="true">&mdash;</span>';
		}

		return '<span class="wppe-log-message">' . esc_html( $message ) . '</span>';
	}

	/**
	 * Stored MySQL datetime (UTC) or timestamp as a UTC timestamp.
	 *
	 * @param mixed $value Raw value.
	 * @return int 0 when empty or invalid.
	 */
	public static function toTimestamp( $value ): int {
		if ( ! is_scalar( $value ) || '' === (string) $value || '0000-00-00 00:00:00' === (string) $value ) {
			return 0;
		}

		$timestamp = is_numeric( $value ) ? (int) $value : (int) strtotime( (string) $value . ' UTC' );

		return max( 0, $timestamp );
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
}
