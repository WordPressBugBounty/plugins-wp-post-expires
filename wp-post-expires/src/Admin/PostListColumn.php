<?php
/**
 * "Expires" column on the post list tables.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Repository\ExpirationRepository;

/**
 * Adds a sortable "Expires" column to every supported post type list table.
 *
 * The raw values are exposed through `data-wppe-*` attributes so that
 * `quick-edit.js` can repopulate the inline edit form, which WordPress never
 * does for custom fields.
 */
final class PostListColumn {

	/** Column key. */
	const COLUMN = 'wppe_expires';

	/** Meta key used for sorting. */
	const META_KEY = '_wppe_expire_at';

	/** Below this delta a relative date is displayed. */
	const RELATIVE_WINDOW = WEEK_IN_SECONDS;

	/** Query variable of the list views (soon, scheduled, expired, none). */
	const FILTER_VAR = 'wppe_expiry';

	/** Accepted values of FILTER_VAR. */
	const FILTERS = array( 'soon', 'scheduled', 'expired', 'none' );

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $expirations;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $expirations Expiration repository.
	 */
	public function __construct( ExpirationRepository $expirations ) {
		$this->expirations = $expirations;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		foreach ( $this->expirations->supportedPostTypes() as $post_type ) {
			add_filter( "manage_{$post_type}_posts_columns", array( $this, 'addColumn' ) );
			add_action( "manage_{$post_type}_posts_custom_column", array( $this, 'renderColumn' ), 10, 2 );
			add_filter( "manage_edit-{$post_type}_sortable_columns", array( $this, 'addSortableColumn' ) );
			add_filter( "views_edit-{$post_type}", array( $this, 'addViews' ) );
		}

		add_action( 'pre_get_posts', array( $this, 'applySorting' ) );
		add_action( 'pre_get_posts', array( $this, 'applyFilter' ) );
	}

	/**
	 * Alias of {@see PostListColumn::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Insert the column right before the date column when possible.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function addColumn( $columns ): array {
		$columns = (array) $columns;
		$label   = __( 'Expires', 'wp-post-expires' );

		if ( ! isset( $columns['date'] ) ) {
			$columns[ self::COLUMN ] = $label;
			return $columns;
		}

		$output = array();

		foreach ( $columns as $key => $value ) {
			if ( 'date' === $key ) {
				$output[ self::COLUMN ] = $label;
			}

			$output[ $key ] = $value;
		}

		return $output;
	}

	/**
	 * Declare the column as sortable.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function addSortableColumn( $columns ): array {
		$columns                 = (array) $columns;
		$columns[ self::COLUMN ] = self::COLUMN;

		return $columns;
	}

	/**
	 * Render a cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post id.
	 * @return void
	 */
	public function renderColumn( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$post_id    = (int) $post_id;
		$expiration = $this->expirations->find( $post_id );
		$timestamp  = $expiration->timestamp();
		$action     = $expiration->action();
		$args       = $expiration->args();

		$attributes = array(
			'data-wppe-post'   => (string) $post_id,
			'data-wppe-date'   => MetaBox::utcToWire( $timestamp ),
			'data-wppe-stamp'  => null === $timestamp ? '' : (string) $timestamp,
			'data-wppe-action' => $action,
			'data-wppe-args'   => (string) wp_json_encode( (object) $args ),
		);

		$rendered = '';

		foreach ( $attributes as $name => $value ) {
			$rendered .= ' ' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
		}

		echo '<span class="wppe-cell"' . $rendered . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attributes escaped above.

		if ( null === $timestamp || $timestamp <= 0 ) {
			echo '<span class="wppe-cell__none"><span aria-hidden="true">&mdash;</span><span class="screen-reader-text">' . esc_html__( 'No expiration date', 'wp-post-expires' ) . '</span></span>';
		} else {
			$now     = time();
			$delta   = $timestamp - $now;
			$label   = Presenter::actionLabel( $action, MetaBox::actionLabels() );
			$expired = $this->expirations->isExpired( $post_id );

			if ( $expired ) {
				$tone  = 'expired';
				$badge = __( 'Expired', 'wp-post-expires' );
			} elseif ( $delta <= 0 ) {
				$tone  = 'overdue';
				$badge = __( 'Overdue', 'wp-post-expires' );
			} elseif ( (string) wp_date( 'Y-m-d', $timestamp ) === (string) wp_date( 'Y-m-d', $now ) ) {
				$tone  = 'today';
				$badge = Layout::relative( $timestamp, $now );
			} elseif ( $delta < self::RELATIVE_WINDOW ) {
				$tone  = 'soon';
				$badge = Layout::relative( $timestamp, $now );
			} else {
				$tone  = 'later';
				$badge = '';
			}

			if ( '' !== $badge ) {
				printf( '<span class="wppe-badge wppe-badge--%1$s">%2$s</span>', esc_attr( $tone ), esc_html( $badge ) );
			}

			printf(
				'<span class="wppe-cell__date"><time datetime="%1$s"><span class="wppe-nowrap">%2$s</span> <span class="wppe-nowrap">%3$s</span></time></span>',
				esc_attr( gmdate( 'c', $timestamp ) ),
				esc_html( (string) wp_date( (string) get_option( 'date_format' ), $timestamp ) ),
				esc_html( (string) wp_date( (string) get_option( 'time_format' ), $timestamp ) )
			);

			printf(
				'<span class="wppe-cell__action"><span class="dashicons dashicons-%1$s" aria-hidden="true"></span>%2$s</span>',
				esc_attr( Presenter::actionIcon( $action ) ),
				esc_html( $label )
			);
		}

		echo '</span>';
	}

	/**
	 * Add the "Expiring soon" and "With an expiration date" views.
	 *
	 * @param array<string,string> $views Existing views.
	 * @return array<string,string>
	 */
	public function addViews( $views ): array {
		$views     = (array) $views;
		$post_type = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['post_type'] ) ) : 'post'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.
		$current   = self::requestFilter();
		$counts    = array(
			'soon'      => $this->countFor( $post_type, 'soon' ),
			'scheduled' => $this->countFor( $post_type, 'scheduled' ),
		);
		$labels    = array(
			/* translators: %s: number of items. */
			'soon'      => __( 'Expiring within 7 days %s', 'wp-post-expires' ),
			/* translators: %s: number of items. */
			'scheduled' => __( 'Scheduled to expire %s', 'wp-post-expires' ),
		);

		foreach ( $labels as $key => $label ) {
			if ( 0 === $counts[ $key ] && $current !== $key ) {
				continue;
			}

			$url = add_query_arg(
				array(
					'post_type'      => $post_type,
					self::FILTER_VAR => $key,
				),
				admin_url( 'edit.php' )
			);

			$views[ 'wppe-' . $key ] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( $url ),
				$current === $key ? ' class="current" aria-current="page"' : '',
				sprintf( esc_html( $label ), '<span class="count">(' . esc_html( number_format_i18n( $counts[ $key ] ) ) . ')</span>' )
			);
		}

		return $views;
	}

	/**
	 * Current list filter, empty when none.
	 *
	 * @return string
	 */
	public static function requestFilter(): string {
		$value = isset( $_GET[ self::FILTER_VAR ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::FILTER_VAR ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view.

		return in_array( $value, self::FILTERS, true ) ? $value : '';
	}

	/**
	 * Meta query of a filter.
	 *
	 * @param string $filter Filter.
	 * @return array<int|string,mixed>
	 */
	public static function filterClauses( string $filter ): array {
		$now = time();

		switch ( $filter ) {
			case 'soon':
				return array(
					array(
						'key'     => self::META_KEY,
						'value'   => array( $now, $now + 7 * DAY_IN_SECONDS ),
						'compare' => 'BETWEEN',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => ExpirationRepository::META_EXPIRED_AT,
						'compare' => 'NOT EXISTS',
					),
				);
			case 'scheduled':
				return array(
					array(
						'key'     => self::META_KEY,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => ExpirationRepository::META_EXPIRED_AT,
						'compare' => 'NOT EXISTS',
					),
				);
			case 'expired':
				return array(
					array(
						'key'     => ExpirationRepository::META_EXPIRED_AT,
						'compare' => 'EXISTS',
					),
				);
			case 'none':
				return array(
					array(
						'key'     => self::META_KEY,
						'compare' => 'NOT EXISTS',
					),
				);
		}

		return array();
	}

	/**
	 * Count the items of a view.
	 *
	 * @param string $post_type Post type.
	 * @param string $filter    Filter.
	 * @return int
	 */
	private function countFor( string $post_type, string $filter ): int {
		$query = new \WP_Query(
			array(
				'post_type'              => $post_type,
				'post_status'            => 'any',
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin list view counter.
				'meta_query'             => self::filterClauses( $filter ),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * Apply the list view to the main query of edit.php.
	 *
	 * @param \WP_Query $query Current query.
	 * @return void
	 */
	public function applyFilter( $query ): void {
		if ( ! is_admin() || ! $query instanceof \WP_Query || ! $query->is_main_query() ) {
			return;
		}

		global $pagenow;

		$filter = self::requestFilter();

		if ( '' === $filter || 'edit.php' !== $pagenow ) {
			return;
		}

		$post_type = (string) $query->get( 'post_type' );

		if ( '' !== $post_type && ! in_array( $post_type, $this->expirations->supportedPostTypes(), true ) ) {
			return;
		}

		$existing = $query->get( 'meta_query' );
		$clauses  = self::filterClauses( $filter );

		if ( 'none' === $filter ) {
			// "Online forever" only makes sense for published content.
			$query->set( 'post_status', 'publish' );
		}

		$query->set( 'meta_query', is_array( $existing ) && array() !== $existing ? array( $existing, $clauses ) : $clauses );

		if ( in_array( $filter, array( 'soon', 'scheduled' ), true ) && '' === (string) $query->get( 'orderby' ) ) {
			$query->set( 'meta_key', self::META_KEY ); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- sort of an admin view.
			$query->set( 'orderby', 'meta_value_num' );
			$query->set( 'order', 'ASC' );
		}
	}

	/**
	 * Translate the column sorting into a numeric meta query.
	 *
	 * Posts without a date are kept in the result set through a relation OR
	 * clause so that sorting never hides content.
	 *
	 * @param \WP_Query $query Current query.
	 * @return void
	 */
	public function applySorting( $query ): void {
		if ( ! is_admin() || ! $query instanceof \WP_Query || ! $query->is_main_query() ) {
			return;
		}

		if ( self::COLUMN !== $query->get( 'orderby' ) ) {
			return;
		}

		$post_type = (string) $query->get( 'post_type' );

		if ( '' !== $post_type && ! in_array( $post_type, $this->expirations->supportedPostTypes(), true ) ) {
			return;
		}

		$query->set(
			'meta_query',
			array(
				'relation' => 'OR',
				'wppe'     => array(
					'key'     => self::META_KEY,
					'type'    => 'NUMERIC',
					'compare' => 'EXISTS',
				),
				'wppe_na'  => array(
					'key'     => self::META_KEY,
					'compare' => 'NOT EXISTS',
				),
			)
		);

		$direction = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';
		$query->set(
			'orderby',
			array(
				'wppe' => $direction,
				'ID'   => $direction,
			)
		);
		$query->set( 'meta_type', 'NUMERIC' );
	}
}
