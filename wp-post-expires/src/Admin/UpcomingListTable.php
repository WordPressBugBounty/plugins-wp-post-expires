<?php
/**
 * List table of the scheduled expirations.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

defined( 'ABSPATH' ) || exit;

use WPPostExpires\Domain\Expiration;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Scheduler\SchedulerInterface;

if ( ! class_exists( '\WP_List_Table' ) && defined( 'ABSPATH' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists every post that currently has a future expiration date.
 */
final class UpcomingListTable extends \WP_List_Table {

	/** Rows fetched from the repository before sorting and paging. */
	const WINDOW = 500;

	/** Rows per page. */
	const PER_PAGE = 20;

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
	 * Constructor.
	 *
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param SchedulerInterface   $scheduler   Scheduler.
	 */
	public function __construct( ExpirationRepository $expirations, SchedulerInterface $scheduler ) {
		$this->expirations = $expirations;
		$this->scheduler   = $scheduler;

		parent::__construct(
			array(
				'singular' => 'wppe_upcoming',
				'plural'   => 'wppe_upcoming',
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
			'title'     => __( 'Content', 'wp-post-expires' ),
			'post_type' => __( 'Type', 'wp-post-expires' ),
			'expire_at' => __( 'Expires', 'wp-post-expires' ),
			'relative'  => __( 'Countdown', 'wp-post-expires' ),
			'action'    => __( 'Action', 'wp-post-expires' ),
			'queued'    => __( 'Queued', 'wp-post-expires' ),
		);
	}

	/**
	 * Declare the sortable columns.
	 *
	 * @return array<string, array>
	 */
	public function get_sortable_columns(): array {
		return array(
			'title'     => array( 'title', false ),
			'post_type' => array( 'post_type', false ),
			'expire_at' => array( 'expire_at', true ),
			'relative'  => array( 'expire_at', true ),
			'action'    => array( 'action', false ),
		);
	}

	/**
	 * Message shown when nothing is scheduled.
	 *
	 * @return void
	 */
	public function no_items(): void {
		esc_html_e( 'No expiration is scheduled right now.', 'wp-post-expires' );
	}

	/**
	 * Build the rows.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns() );

		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( (string) $_GET['orderby'] ) ) : 'expire_at';
		$order   = isset( $_GET['order'] ) && 'desc' === strtolower( sanitize_key( wp_unslash( (string) $_GET['order'] ) ) ) ? 'desc' : 'asc';

		$rows = array();

		foreach ( $this->expirations->upcoming( self::WINDOW, 0 ) as $expiration ) {
			if ( ! $expiration instanceof Expiration || ! $expiration->hasDate() ) {
				continue;
			}

			$post = get_post( $expiration->postId() );

			if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}

			$labels = MetaBox::actionLabels();
			$slug   = $expiration->action();

			$rows[] = array(
				'post_id'   => $expiration->postId(),
				'title'     => '' !== $post->post_title ? $post->post_title : __( '(no title)', 'wp-post-expires' ),
				'post_type' => $post->post_type,
				'expire_at' => (int) $expiration->timestamp(),
				'action'    => isset( $labels[ $slug ] ) ? (string) $labels[ $slug ] : $slug,
				'queued'    => $this->scheduler->next( $expiration->postId() ),
			);
		}

		usort(
			$rows,
			static function ( array $left, array $right ) use ( $orderby, $order ) {
				if ( 'expire_at' === $orderby ) {
					$result = $left['expire_at'] <=> $right['expire_at'];
				} else {
					$key    = isset( $left[ $orderby ] ) ? $orderby : 'title';
					$result = strcasecmp( (string) $left[ $key ], (string) $right[ $key ] );
				}

				if ( 0 === $result ) {
					$result = $left['post_id'] <=> $right['post_id'];
				}

				return 'desc' === $order ? -$result : $result;
			}
		);

		$total    = count( $rows );
		$per_page = self::PER_PAGE;
		$current  = max( 1, (int) $this->get_pagenum() );

		$this->items = array_slice( $rows, ( $current - 1 ) * $per_page, $per_page );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * Default column renderer.
	 *
	 * @param array  $item   Row.
	 * @param string $column Column key.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		$item = (array) $item;

		return isset( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
	}

	/**
	 * Content column, with the row actions.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_title( $item ): string {
		$item    = (array) $item;
		$post_id = (int) $item['post_id'];
		$edit    = get_edit_post_link( $post_id );

		$title = '<strong>';

		if ( is_string( $edit ) && '' !== $edit ) {
			$title .= '<a href="' . esc_url( $edit ) . '">' . esc_html( (string) $item['title'] ) . '</a>';
		} else {
			$title .= esc_html( (string) $item['title'] );
		}

		$title .= '</strong>';

		$actions = array();

		if ( is_string( $edit ) && '' !== $edit ) {
			$actions['edit'] = '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Edit', 'wp-post-expires' ) . '</a>';
		}

		$permalink = get_permalink( $post_id );

		if ( is_string( $permalink ) && '' !== $permalink ) {
			$actions['view'] = '<a href="' . esc_url( $permalink ) . '">' . esc_html__( 'View', 'wp-post-expires' ) . '</a>';
		}

		if ( current_user_can( 'edit_post', $post_id ) ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'  => UpcomingPage::CANCEL_ACTION,
						'post_id' => $post_id,
					),
					admin_url( 'admin-post.php' )
				),
				UpcomingPage::CANCEL_ACTION . '_' . $post_id
			);

			$run_url = wp_nonce_url(
				add_query_arg(
					array(
						'action'  => UpcomingPage::RUN_ACTION,
						'post_id' => $post_id,
					),
					admin_url( 'admin-post.php' )
				),
				UpcomingPage::RUN_ACTION . '_' . $post_id
			);

			$actions['run'] = sprintf(
				'<a href="%1$s" class="wppe-run" data-wppe-confirm="%2$s">%3$s</a>',
				esc_url( $run_url ),
				esc_attr__( 'Apply the expiration action to this content right now?', 'wp-post-expires' ),
				esc_html__( 'Expire now', 'wp-post-expires' )
			);

			$actions['cancel'] = sprintf(
				'<a href="%1$s" class="wppe-cancel submitdelete" data-wppe-confirm="%2$s">%3$s</a>',
				esc_url( $url ),
				esc_attr__( 'Remove the expiration date from this content?', 'wp-post-expires' ),
				esc_html__( 'Cancel expiration', 'wp-post-expires' )
			);
		}

		return $title . $this->row_actions( $actions );
	}

	/**
	 * Absolute expiration date.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_expire_at( $item ): string {
		$item = (array) $item;

		return esc_html(
			(string) wp_date(
				(string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ),
				(int) $item['expire_at']
			)
		);
	}

	/**
	 * Countdown column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_relative( $item ): string {
		$item      = (array) $item;
		$timestamp = (int) $item['expire_at'];
		$now       = time();

		if ( $timestamp <= $now ) {
			return '<span class="wppe-badge wppe-badge--due">' . esc_html__( 'Due now', 'wp-post-expires' ) . '</span>';
		}

		return esc_html(
			sprintf(
				/* translators: %s: human readable time difference. */
				__( 'in %s', 'wp-post-expires' ),
				human_time_diff( $now, $timestamp )
			)
		);
	}

	/**
	 * Background job column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_queued( $item ): string {
		$item = (array) $item;
		$next = $item['queued'];

		if ( null === $next ) {
			return '<span class="wppe-badge wppe-badge--warning">' . esc_html__( 'Not queued', 'wp-post-expires' ) . '</span>';
		}

		return esc_html(
			(string) wp_date(
				(string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ),
				(int) $next
			)
		);
	}

	/**
	 * Post type column.
	 *
	 * @param array $item Row.
	 * @return string
	 */
	public function column_post_type( $item ): string {
		$item   = (array) $item;
		$object = get_post_type_object( (string) $item['post_type'] );

		if ( null === $object ) {
			return esc_html( (string) $item['post_type'] );
		}

		return esc_html( (string) $object->labels->singular_name );
	}
}
