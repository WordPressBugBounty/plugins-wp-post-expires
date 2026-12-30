<?php
/**
 * Custom table storage for the expiration log.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Repository;

use WPPostExpires\Domain\Result;

/**
 * Append-only history of every expiration attempt.
 *
 * All datetimes are stored in UTC. Every statement goes through
 * $wpdb->prepare(); the table name is the only interpolated fragment and it is
 * built from $wpdb->prefix, never from user input.
 */
final class LogRepository {

	/**
	 * Fully qualified table name.
	 *
	 * @return string
	 */
	public static function tableName(): string {
		global $wpdb;

		return $wpdb->prefix . 'wppe_log';
	}

	/**
	 * Append a row.
	 *
	 * @param int      $postId      Post identifier.
	 * @param int|null $scheduledAt UTC timestamp the run was scheduled for.
	 * @param string   $action      Action slug.
	 * @param Result   $result      Outcome.
	 * @return void
	 */
	public function record( int $postId, ?int $scheduledAt, string $action, Result $result ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->insert(
			self::tableName(),
			array(
				'post_id'      => $postId,
				'scheduled_at' => null === $scheduledAt ? null : gmdate( 'Y-m-d H:i:s', $scheduledAt ),
				'executed_at'  => gmdate( 'Y-m-d H:i:s', time() ),
				'action'       => substr( $action, 0, 32 ),
				'status'       => substr( $result->status(), 0, 16 ),
				'message'      => $result->message(),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Fetch log rows.
	 *
	 * @param array<string,mixed> $args post_id, status, action, since (UTC timestamp), number, offset, order.
	 * @return array<int,array<string,mixed>>
	 */
	public function query( array $args = array() ): array {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'post_id' => 0,
				'status'  => '',
				'action'  => '',
				'since'   => 0,
				'number'  => 50,
				'offset'  => 0,
				'order'   => 'DESC',
			)
		);

		$where  = $this->buildWhere( $args );
		$order  = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$number = max( 1, min( 1000, (int) $args['number'] ) );
		$offset = max( 0, (int) $args['offset'] );

		// The table name and the ORDER direction are not user input; every
		// value in $where['clause'] is a %s/%d placeholder bound below.
		$sql = 'SELECT * FROM ' . self::tableName() . ' WHERE ' . $where['clause']
			. ' ORDER BY executed_at ' . $order . ', id ' . $order . ' LIMIT %d OFFSET %d';

		$params   = $where['params'];
		$params[] = $number;
		$params[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count log rows matching the same filters as query().
	 *
	 * @param array<string,mixed> $args post_id, status, action, since (UTC timestamp).
	 * @return int
	 */
	public function count( array $args = array() ): int {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'post_id' => 0,
				'status'  => '',
				'action'  => '',
				'since'   => 0,
			)
		);

		$where = $this->buildWhere( $args );

		$sql = 'SELECT COUNT(*) FROM ' . self::tableName() . ' WHERE ' . $where['clause'];

		if ( empty( $where['params'] ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $where['params'] ) );
	}

	/**
	 * Delete rows older than a retention window.
	 *
	 * @param int $days Number of days to keep. 0 or less keeps everything.
	 * @return int Number of deleted rows.
	 */
	public function purge( int $days ): int {
		global $wpdb;

		/**
		 * Filters the log retention window, in days.
		 *
		 * @param int $days Retention in days.
		 */
		$days = (int) apply_filters( 'wppe_log_retention_days', $days );

		if ( $days <= 0 ) {
			return 0;
		}

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$sql = 'DELETE FROM ' . self::tableName() . ' WHERE executed_at IS NOT NULL AND executed_at < %s';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->query( $wpdb->prepare( $sql, $cutoff ) );

		return is_numeric( $deleted ) ? (int) $deleted : 0;
	}

	/**
	 * Build the WHERE clause and its bound parameters.
	 *
	 * @param array<string,mixed> $args Filters.
	 * @return array{clause:string,params:array<int,mixed>}
	 */
	private function buildWhere( array $args ): array {
		$clauses = array( '1=1' );
		$params  = array();

		if ( ! empty( $args['post_id'] ) ) {
			$clauses[] = 'post_id = %d';
			$params[]  = (int) $args['post_id'];
		}

		if ( ! empty( $args['status'] ) ) {
			$clauses[] = 'status = %s';
			$params[]  = (string) $args['status'];
		}

		if ( ! empty( $args['action'] ) ) {
			$clauses[] = 'action = %s';
			$params[]  = (string) $args['action'];
		}

		if ( ! empty( $args['since'] ) && (int) $args['since'] > 0 ) {
			$clauses[] = 'executed_at >= %s';
			$params[]  = gmdate( 'Y-m-d H:i:s', (int) $args['since'] );
		}

		return array(
			'clause' => implode( ' AND ', $clauses ),
			'params' => $params,
		);
	}
}
