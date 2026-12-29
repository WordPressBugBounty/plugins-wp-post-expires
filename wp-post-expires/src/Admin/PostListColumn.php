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
		}

		add_action( 'pre_get_posts', array( $this, 'applySorting' ) );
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

		if ( null === $timestamp ) {
			echo '<span class="wppe-cell__none" aria-label="' . esc_attr__( 'No expiration date', 'wp-post-expires' ) . '">&mdash;</span>';
		} else {
			$now    = time();
			$delta  = $timestamp - $now;
			$past   = $delta < 0;
			$labels = MetaBox::actionLabels();
			$label  = isset( $labels[ $action ] ) ? (string) $labels[ $action ] : $action;

			if ( abs( $delta ) < self::RELATIVE_WINDOW ) {
				$text = $past
					/* translators: %s: human readable time difference. */
					? sprintf( __( '%s ago', 'wp-post-expires' ), human_time_diff( $timestamp, $now ) )
					/* translators: %s: human readable time difference. */
					: sprintf( __( 'in %s', 'wp-post-expires' ), human_time_diff( $now, $timestamp ) );
			} else {
				$text = (string) wp_date( (string) get_option( 'date_format' ), $timestamp );
			}

			$title = (string) wp_date(
				(string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ),
				$timestamp
			);

			printf(
				'<span class="wppe-cell__date%1$s" title="%2$s">%3$s</span>',
				$past ? ' wppe-cell__date--past' : '',
				esc_attr( $title ),
				esc_html( $text )
			);

			if ( '' !== $label ) {
				printf( '<span class="wppe-cell__action">%s</span>', esc_html( $label ) );
			}
		}

		echo '</span>';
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
