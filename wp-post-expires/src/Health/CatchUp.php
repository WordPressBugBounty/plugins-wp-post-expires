<?php
/**
 * Finds and applies overdue expirations.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Health;

use WPPostExpires\Domain\ExpirationRunner;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Repository\Migrator;
use WPPostExpires\Scheduler\SchedulerInterface;

/**
 * An expiration is overdue when its date passed, it is not marked expired and
 * it is a 2.0 date.
 *
 * The migration from 1.2.5 deliberately leaves some past dates unapplied: they
 * must never be applied here. They are recognised as content still carrying the
 * legacy meta with a date earlier than the first run of this module (recorded
 * before the migration). A legacy date that was still in the future back then
 * had a job, and is caught up like any other.
 */
final class CatchUp {

	/**
	 * Option holding the time this module first ran.
	 */
	const BASELINE_OPTION = '_wppe_health_baseline';

	/**
	 * Meta: do not retry a failed or vetoed expiration before this time.
	 */
	const RETRY_META = '_wppe_catchup_retry';

	/**
	 * Option used as a lock between concurrent passes.
	 */
	const LOCK_OPTION = '_wppe_catchup_lock';

	/**
	 * Delay left to the scheduler before an item counts as overdue (seconds).
	 */
	const GRACE = 300;

	/**
	 * Delay before retrying an item that did not expire (seconds).
	 */
	const RETRY_DELAY = 21600;

	/**
	 * Items handled by one automatic pass.
	 */
	const BATCH = 20;

	/**
	 * Expiration storage.
	 *
	 * @var ExpirationRepository
	 */
	private $repo;

	/**
	 * Runner.
	 *
	 * @var ExpirationRunner
	 */
	private $runner;

	/**
	 * Scheduler.
	 *
	 * @var SchedulerInterface
	 */
	private $scheduler;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $repo      Expiration storage.
	 * @param ExpirationRunner     $runner    Runner.
	 * @param SchedulerInterface   $scheduler Scheduler.
	 */
	public function __construct( ExpirationRepository $repo, ExpirationRunner $runner, SchedulerInterface $scheduler ) {
		$this->repo      = $repo;
		$this->runner    = $runner;
		$this->scheduler = $scheduler;
	}

	/**
	 * Apply a batch of overdue expirations.
	 *
	 * @param int  $limit Maximum number of items.
	 * @param bool $force Also retry items that recently failed (manual run).
	 * @return int Number of items that are now expired (or deleted).
	 */
	public function run( int $limit = self::BATCH, bool $force = false ): int {
		if ( ! $this->lock() ) {
			return 0;
		}

		$done     = 0;
		$deadline = time() + 15;

		try {
			foreach ( $this->overdueIds( $limit, $force ) as $postId ) {
				try {
					$this->runner->run( $postId );
				} catch ( \Throwable $e ) {
					// One broken third party hook must not block the others.
					unset( $e );
				}

				if ( null === get_post( $postId ) || $this->repo->isExpired( $postId ) ) {
					$this->scheduler->cancel( $postId );
					delete_post_meta( $postId, self::RETRY_META );
					++$done;
				} else {
					update_post_meta( $postId, self::RETRY_META, time() + self::RETRY_DELAY );
				}

				if ( time() >= $deadline ) {
					break;
				}
			}
		} finally {
			delete_option( self::LOCK_OPTION );
		}

		return $done;
	}

	/**
	 * Overdue post IDs, oldest date first.
	 *
	 * @param int  $limit Maximum number of items.
	 * @param bool $force Include items waiting for a retry.
	 * @return int[]
	 */
	public function overdueIds( int $limit = self::BATCH, bool $force = false ): array {
		global $wpdb;

		$parts = $this->conditions( $force );

		if ( null === $parts ) {
			return array();
		}

		$values   = $parts[1];
		$values[] = max( 1, $limit );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID {$parts[0]} ORDER BY CAST(e.meta_value AS SIGNED) ASC LIMIT %d", $values ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Number of overdue items, including those waiting for a retry.
	 *
	 * @return int
	 */
	public function count(): int {
		global $wpdb;

		$parts = $this->conditions( true );

		if ( null === $parts ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) {$parts[0]}", $parts[1] ) );
	}

	/**
	 * FROM and WHERE clauses shared by the queries, with their values.
	 *
	 * A direct query: WP_Query cannot express the legacy exclusion without a
	 * much heavier set of joins.
	 *
	 * @param bool $force Include items waiting for a retry.
	 * @return array{0:string,1:array<int,int|string>}|null Null when no post type is enabled.
	 */
	private function conditions( bool $force ): ?array {
		global $wpdb;

		$types = $this->repo->supportedPostTypes();

		if ( empty( $types ) ) {
			return null;
		}

		$now      = time();
		$baseline = (int) get_option( self::BASELINE_OPTION, $now );
		$in       = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		$sql = "FROM {$wpdb->posts} p
			INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s
			WHERE p.post_type IN ($in)
			AND p.post_status NOT IN ('trash','auto-draft')
			AND CAST(e.meta_value AS SIGNED) BETWEEN 1 AND %d
			AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} x WHERE x.post_id = p.ID AND x.meta_key = %s )
			AND NOT ( CAST(e.meta_value AS SIGNED) <= %d
				AND EXISTS ( SELECT 1 FROM {$wpdb->postmeta} l WHERE l.post_id = p.ID AND l.meta_key = %s ) )";

		$values = array_merge(
			array( ExpirationRepository::META_EXPIRE_AT ),
			$types,
			array( $now - self::GRACE, ExpirationRepository::META_EXPIRED_AT, $baseline, Migrator::LEGACY_DATE )
		);

		if ( ! $force ) {
			$sql     .= " AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} r WHERE r.post_id = p.ID AND r.meta_key = %s AND CAST(r.meta_value AS SIGNED) > %d )";
			$values[] = self::RETRY_META;
			$values[] = $now;
		}

		return array( $sql, $values );
	}

	/**
	 * Take the lock. add_option() fails when the row exists, which makes it a
	 * cheap mutex; a lock left by a crashed request expires.
	 *
	 * @return bool
	 */
	private function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}

		if ( (int) get_option( self::LOCK_OPTION, 0 ) > time() - 5 * MINUTE_IN_SECONDS ) {
			return false;
		}

		update_option( self::LOCK_OPTION, time(), false );

		return true;
	}
}
