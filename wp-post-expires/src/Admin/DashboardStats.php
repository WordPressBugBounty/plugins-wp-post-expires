<?php
/**
 * Figures of the Expirations dashboard.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

defined( 'ABSPATH' ) || exit;

use WPPostExpires\Domain\Result;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Repository\LogRepository;

/**
 * Counts shown on the summary cards, the list views and the onboarding.
 * Every count is one indexed query returning a single ID.
 */
final class DashboardStats {

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $expirations;

	/**
	 * Log repository, absent in some test contexts.
	 *
	 * @var LogRepository|null
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param LogRepository|null   $log         Log repository.
	 */
	public function __construct( ExpirationRepository $expirations, ?LogRepository $log = null ) {
		$this->expirations = $expirations;
		$this->log         = $log;
	}

	/**
	 * Pending expirations up to a date (all pending ones when null).
	 *
	 * @param int|null $until UTC timestamp, inclusive.
	 * @param int|null $from  UTC timestamp, exclusive lower bound.
	 * @return int
	 */
	public function pending( ?int $until = null, ?int $from = null ): int {
		$clauses = array(
			array(
				'key'     => ExpirationRepository::META_EXPIRE_AT,
				'value'   => null === $from ? 0 : $from,
				'compare' => '>',
				'type'    => 'NUMERIC',
			),
			array(
				'key'     => ExpirationRepository::META_EXPIRED_AT,
				'compare' => 'NOT EXISTS',
			),
		);

		if ( null !== $until ) {
			$clauses[] = array(
				'key'     => ExpirationRepository::META_EXPIRE_AT,
				'value'   => $until,
				'compare' => '<=',
				'type'    => 'NUMERIC',
			);
		}

		return $this->count( $clauses, 'any' );
	}

	/**
	 * Pending expirations whose date has already passed.
	 *
	 * @return int
	 */
	public function overdue(): int {
		return $this->pending( time() );
	}

	/**
	 * Published content without any expiration date.
	 *
	 * @return int
	 */
	public function undated(): int {
		return $this->count(
			array(
				array(
					'key'     => ExpirationRepository::META_EXPIRE_AT,
					'compare' => 'NOT EXISTS',
				),
			),
			'publish'
		);
	}

	/**
	 * Whether at least one item ever received a date (onboarding step).
	 *
	 * @return bool
	 */
	public function hasAnyDate(): bool {
		return $this->count(
			array(
				array(
					'key'     => ExpirationRepository::META_EXPIRE_AT,
					'compare' => 'EXISTS',
				),
			),
			'any',
			true
		) > 0;
	}

	/**
	 * Log entries of a given status since a date.
	 *
	 * @param string $status Result status.
	 * @param int    $days   Look-back window in days.
	 * @return int
	 */
	public function logged( string $status = Result::FAILED, int $days = 30 ): int {
		if ( null === $this->log ) {
			return 0;
		}

		return (int) $this->log->count(
			array(
				'status' => $status,
				'since'  => time() - ( $days * DAY_IN_SECONDS ),
			)
		);
	}

	/**
	 * Run a counting query.
	 *
	 * @param array<int,array<string,mixed>> $clauses Meta query clauses (AND).
	 * @param string                         $status  Post status.
	 * @param bool                           $anyRow  Stop at the first row instead of counting.
	 * @return int
	 */
	private function count( array $clauses, string $status, bool $anyRow = false ): int {
		$types = $this->expirations->supportedPostTypes();

		if ( array() === $types ) {
			return 0;
		}

		$query = new \WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => $status,
				'fields'                 => 'ids',
				'posts_per_page'         => 1,
				'no_found_rows'          => $anyRow,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin dashboard, one row per query.
				'meta_query'             => $clauses,
			)
		);

		return $anyRow ? count( $query->posts ) : (int) $query->found_posts;
	}
}
