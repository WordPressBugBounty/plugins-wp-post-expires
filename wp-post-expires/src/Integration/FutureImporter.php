<?php
/**
 * One way importer for PublishPress Future.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Integration;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Expiration;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Scheduler\SchedulerInterface;

/**
 * Detects PublishPress Future (plugin slug `post-expirator`) and imports its
 * expiration data.
 *
 * The import is strictly one way and strictly additive: Future is never
 * deactivated, its options and its meta are never written to, and its own
 * scheduled tasks are left alone. Removing Future stays the site owner's
 * decision, taken after they have checked the imported dates.
 */
final class FutureImporter {

	/**
	 * Future meta key holding the expiration date, as a UTC timestamp.
	 */
	const META_DATE = '_expiration-date';

	/**
	 * Future meta key holding the action options.
	 */
	const META_OPTIONS = '_expiration-date-options';

	/**
	 * Future meta key holding the enabled flag, usually `saved`.
	 */
	const META_STATUS = '_expiration-date-status';

	/**
	 * Future legacy option, used as a detection fallback.
	 */
	const OPTION_PROBE = 'expirationdateDefaultDate';

	/**
	 * Future plugin basename.
	 */
	const PLUGIN_FILE = 'post-expirator/post-expirator.php';

	/**
	 * Batch size, in posts.
	 */
	const BATCH_SIZE = 200;

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $repository;

	/**
	 * Scheduler, when available.
	 *
	 * @var SchedulerInterface|null
	 */
	private $scheduler;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository    $repository Expiration repository.
	 * @param SchedulerInterface|null $scheduler  Scheduler, optional.
	 */
	public function __construct( ExpirationRepository $repository, ?SchedulerInterface $scheduler = null ) {
		$this->repository = $repository;
		$this->scheduler  = $scheduler;
	}

	/**
	 * Whether PublishPress Future looks installed and active on this site.
	 *
	 * @return bool
	 */
	public function isDetected(): bool {
		if ( class_exists( '\\PublishPress\\Future\\Core\\Plugin' ) || class_exists( '\\PublishPress\\Future\\Plugin' ) ) {
			return true;
		}

		if ( defined( 'PUBLISHPRESS_FUTURE_VERSION' ) || defined( 'POSTEXPIRATOR_VERSION' ) ) {
			return true;
		}

		if ( function_exists( 'is_plugin_active' ) && is_plugin_active( self::PLUGIN_FILE ) ) {
			return true;
		}

		$active = get_option( 'active_plugins', array() );

		if ( is_array( $active ) && in_array( self::PLUGIN_FILE, $active, true ) ) {
			return true;
		}

		return false !== get_option( self::OPTION_PROBE, false );
	}

	/**
	 * Count the importable content, broken down by post type.
	 *
	 * @return array{detected: bool, total: int, by_post_type: array<string, int>, conflicts: int}
	 */
	public function preview(): array {
		global $wpdb;

		$report = array(
			'detected'     => $this->isDetected(),
			'total'        => 0,
			'by_post_type' => array(),
			'conflicts'    => 0,
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.post_type AS post_type, COUNT(*) AS total,
					SUM( CASE WHEN own.meta_id IS NULL THEN 0 ELSE 1 END ) AS conflicts
				FROM {$wpdb->postmeta} AS m
				INNER JOIN {$wpdb->posts} AS p ON p.ID = m.post_id
				LEFT JOIN {$wpdb->postmeta} AS own
					ON own.post_id = m.post_id AND own.meta_key = %s
				WHERE m.meta_key = %s
					AND m.meta_value <> ''
					AND p.post_status NOT IN ( 'auto-draft', 'inherit' )
				GROUP BY p.post_type",
				'_wppe_expire_at',
				self::META_DATE
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return $report;
		}

		foreach ( $rows as $row ) {
			$type  = isset( $row['post_type'] ) ? (string) $row['post_type'] : '';
			$count = isset( $row['total'] ) ? (int) $row['total'] : 0;

			if ( '' === $type || $count <= 0 ) {
				continue;
			}

			$report['by_post_type'][ $type ] = $count;
			$report['total']                += $count;
			$report['conflicts']            += isset( $row['conflicts'] ) ? (int) $row['conflicts'] : 0;
		}

		arsort( $report['by_post_type'] );

		return $report;
	}

	/**
	 * Import the Future expirations into WP Post Expires.
	 *
	 * @param bool          $overwrite Whether to overwrite content that already
	 *                                 has a WP Post Expires date.
	 * @param callable|null $progress  Optional callback, called once per post
	 *                                 with the post ID and the outcome string.
	 * @return array{total: int, imported: int, skipped: int, failed: int, batches: int, errors: string[]}
	 */
	public function import( bool $overwrite = false, ?callable $progress = null ): array {
		global $wpdb;

		$report = array(
			'total'    => 0,
			'imported' => 0,
			'skipped'  => 0,
			'failed'   => 0,
			'batches'  => 0,
			'errors'   => array(),
		);

		$supported = $this->repository->supportedPostTypes();
		$last_id   = 0;

		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT m.post_id
					FROM {$wpdb->postmeta} AS m
					INNER JOIN {$wpdb->posts} AS p ON p.ID = m.post_id
					WHERE m.meta_key = %s
						AND m.meta_value <> ''
						AND p.post_status NOT IN ( 'auto-draft', 'inherit' )
						AND m.post_id > %d
					ORDER BY m.post_id ASC
					LIMIT %d",
					self::META_DATE,
					$last_id,
					self::BATCH_SIZE
				)
			);

			if ( ! is_array( $ids ) || empty( $ids ) ) {
				break;
			}

			++$report['batches'];

			foreach ( $ids as $raw_id ) {
				$post_id = (int) $raw_id;
				$last_id = max( $last_id, $post_id );
				++$report['total'];

				$outcome = $this->importOne( $post_id, $overwrite, $supported, $report );

				if ( null !== $progress ) {
					$progress( $post_id, $outcome );
				}
			}

			// Keep long CLI runs from exhausting memory on large sites.
			$this->flushCaches();
		} while ( count( $ids ) === self::BATCH_SIZE );

		return $report;
	}

	/**
	 * Import a single post.
	 *
	 * @param int                                                                           $post_id   Post ID.
	 * @param bool                                                                          $overwrite Overwrite flag.
	 * @param string[]                                                                      $supported Supported post types.
	 * @param array{total:int,imported:int,skipped:int,failed:int,batches:int,errors:array} $report    Report, by reference.
	 * @return string One of `imported`, `skipped`, `failed`.
	 */
	private function importOne( int $post_id, bool $overwrite, array $supported, array &$report ): string {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			++$report['skipped'];

			return 'skipped';
		}

		if ( ! empty( $supported ) && ! in_array( $post->post_type, $supported, true ) ) {
			++$report['skipped'];

			return 'skipped';
		}

		$status = get_post_meta( $post_id, self::META_STATUS, true );

		// Future writes `saved` when the expiration is active. An explicit
		// empty value means the editor disabled it.
		if ( is_string( $status ) && '' !== $status && 'saved' !== $status ) {
			++$report['skipped'];

			return 'skipped';
		}

		$timestamp = get_post_meta( $post_id, self::META_DATE, true );

		if ( ! is_numeric( $timestamp ) || (int) $timestamp <= 0 ) {
			++$report['skipped'];

			return 'skipped';
		}

		$timestamp = (int) $timestamp;

		if ( ! $overwrite && $this->repository->find( $post_id )->hasDate() ) {
			++$report['skipped'];

			return 'skipped';
		}

		$options = get_post_meta( $post_id, self::META_OPTIONS, true );
		$mapped  = $this->mapOptions( is_array( $options ) ? $options : array() );

		try {
			$expiration = new Expiration( $post_id, $timestamp, $mapped['action'], $mapped['args'] );
			$this->repository->save( $expiration );

			if ( null !== $this->scheduler && $this->scheduler->isAvailable() ) {
				$this->scheduler->schedule( $post_id, $timestamp );

				// Same warning e-mail as a date saved from the editor.
				$settings = \WPPostExpires\Plugin::instance()->get( 'settings' );
				$before   = ( $settings instanceof \WPPostExpires\Settings && $settings->get( 'notify_enabled', false ) ) ? (int) $settings->get( 'notify_before', 0 ) : 0;
				if ( $before > 0 && $timestamp - $before * DAY_IN_SECONDS > time() ) {
					$this->scheduler->scheduleNotice( $post_id, $timestamp - $before * DAY_IN_SECONDS );
				}
			}
		} catch ( \Throwable $e ) {
			++$report['failed'];
			$report['errors'][] = sprintf( '#%d: %s', $post_id, $e->getMessage() );

			return 'failed';
		}

		++$report['imported'];

		return 'imported';
	}

	/**
	 * Translate a Future options array into an action slug and arguments.
	 *
	 * @param array<string, mixed> $options Future options.
	 * @return array{action: string, args: array<string, mixed>}
	 */
	public function mapOptions( array $options ): array {
		$type = isset( $options['expireType'] ) && is_scalar( $options['expireType'] )
			? strtolower( (string) $options['expireType'] )
			: '';

		$args = array();

		switch ( $type ) {
			case 'draft':
				$action = ActionType::DRAFT;
				break;

			case 'delete':
				$action = ActionType::DELETE;
				break;

			case 'trash':
				$action = ActionType::TRASH;
				break;

			case 'private':
				$action = ActionType::PRIVATE_STATUS;
				break;

			case 'stick':
				$action = ActionType::STICK;
				break;

			case 'unstick':
				$action = ActionType::UNSTICK;
				break;

			case 'category':
			case 'categoryreplace':
			case 'category-replace':
				$action = ActionType::CATEGORY_REPLACE;
				break;

			case 'category-add':
			case 'categoryadd':
				$action = ActionType::CATEGORY_ADD;
				break;

			case 'category-remove':
			case 'categoryremove':
				$action = ActionType::CATEGORY_REMOVE;
				break;

			case 'changestatus':
			case 'change-status':
				$action = ActionType::STATUS;
				$status = isset( $options['newStatus'] ) && is_scalar( $options['newStatus'] )
					? (string) $options['newStatus']
					: 'draft';

				$args['status'] = sanitize_key( $status );
				break;

			default:
				$action = ActionType::DRAFT;
				break;
		}

		if ( in_array( $action, array( ActionType::CATEGORY_ADD, ActionType::CATEGORY_REMOVE, ActionType::CATEGORY_REPLACE ), true ) ) {
			$terms = isset( $options['category'] ) ? $options['category'] : array();
			$terms = is_array( $terms ) ? $terms : array( $terms );

			$args['terms'] = array_values(
				array_filter(
					array_map( 'intval', $terms ),
					static function ( $term_id ) {
						return $term_id > 0;
					}
				)
			);

			$taxonomy = isset( $options['categoryTaxonomy'] ) && is_scalar( $options['categoryTaxonomy'] )
				? (string) $options['categoryTaxonomy']
				: 'category';

			$args['taxonomy'] = sanitize_key( $taxonomy );
		}

		/**
		 * Filters the mapping of a PublishPress Future action to a WP Post
		 * Expires one.
		 *
		 * @param array{action: string, args: array} $mapped  Mapped action.
		 * @param array<string, mixed>               $options Raw Future options.
		 */
		$mapped = apply_filters(
			'wppe_future_map_options',
			array(
				'action' => $action,
				'args'   => $args,
			),
			$options
		);

		if ( ! is_array( $mapped ) || ! isset( $mapped['action'] ) || ! ActionType::isValid( (string) $mapped['action'] ) ) {
			return array(
				'action' => $action,
				'args'   => $args,
			);
		}

		return array(
			'action' => (string) $mapped['action'],
			'args'   => isset( $mapped['args'] ) && is_array( $mapped['args'] ) ? $mapped['args'] : array(),
		);
	}

	/**
	 * Drop the caches that grow during a long batch run.
	 *
	 * @return void
	 */
	private function flushCaches(): void {
		global $wpdb, $wp_object_cache;

		if ( isset( $wpdb->queries ) && is_array( $wpdb->queries ) ) {
			$wpdb->queries = array();
		}

		if ( is_object( $wp_object_cache ) ) {
			foreach ( array( 'group_ops', 'memcache_debug', 'cache' ) as $property ) {
				if ( property_exists( $wp_object_cache, $property ) ) {
					$wp_object_cache->$property = array();
				}
			}

			if ( method_exists( $wp_object_cache, '__remoteset' ) ) {
				$wp_object_cache->__remoteset();
			}
		}

		LegacyApi::flush();
	}
}
