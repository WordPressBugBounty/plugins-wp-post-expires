<?php
/**
 * Upgrade routine from the 1.2.5 data model.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Repository;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Expiration;
use WPPostExpires\Scheduler\SchedulerInterface;
use WPPostExpires\Settings;

/**
 * Converts the legacy `xn-wppe-*` meta and the `xn_wppe_settings` option to
 * the 2.0 model, in batches, without ever deleting legacy data.
 *
 * The legacy keys are kept on purpose until 2.1: a site that rolls back to
 * 1.2.5 must keep working, and the migration must stay replayable.
 */
final class Migrator {

	/**
	 * Target schema revision. Stored in `_wppe_settings['db_version']`.
	 *
	 * 1 = fresh 2.0 schema, legacy data not converted yet.
	 * 2 = legacy conversion finished.
	 */
	const DB_VERSION = 2;

	/**
	 * Number of posts converted per batch.
	 */
	const BATCH_SIZE = 200;

	/**
	 * Recurring hook that drives the batches.
	 */
	const HOOK = 'wppe_migrate_batch';

	const LEGACY_DATE   = 'xn-wppe-expiration';
	const LEGACY_ACTION = 'xn-wppe-expiration-action';
	const LEGACY_PREFIX = 'xn-wppe-expiration-prefix';
	const LEGACY_OPTION = 'xn_wppe_settings';
	const OPTION_DONE   = '_wppe_legacy_settings_done';

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Expiration storage.
	 *
	 * @var ExpirationRepository
	 */
	private $repo;

	/**
	 * Scheduler used to requeue migrated future dates.
	 *
	 * @var SchedulerInterface
	 */
	private $scheduler;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings  Plugin settings.
	 * @param ExpirationRepository $repo      Expiration storage.
	 * @param SchedulerInterface   $scheduler Scheduler.
	 */
	public function __construct( Settings $settings, ExpirationRepository $repo, SchedulerInterface $scheduler ) {
		$this->settings  = $settings;
		$this->repo      = $repo;
		$this->scheduler = $scheduler;
	}

	/**
	 * Whether the legacy conversion is finished.
	 *
	 * @return bool
	 */
	public function isComplete(): bool {
		return (int) $this->settings->get( 'db_version', 1 ) >= self::DB_VERSION;
	}

	/**
	 * Register the hooks that drive the migration.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'runBatch' ) );

		// Nothing to do here: runBatch() removes its own job when it finishes,
		// and Action Scheduler cannot be called this early.
		if ( $this->isComplete() ) {
			return;
		}

		// Not admin_init: after an automatic update nobody may open wp-admin.
		add_action( 'init', array( $this, 'ensureScheduled' ), 30 );
	}

	/**
	 * Queue the recurring migration task if it is not queued already.
	 *
	 * @return void
	 */
	public function ensureScheduled(): void {
		if ( $this->isComplete() ) {
			$this->unschedule();
			return;
		}

		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( self::HOOK, array(), 'wp-post-expires' ) ) {
				as_schedule_recurring_action( time() + 60, 5 * MINUTE_IN_SECONDS, self::HOOK, array(), 'wp-post-expires' );
			}

			return;
		}

		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, 'hourly', self::HOOK );
		}
	}

	/**
	 * Remove the recurring migration task.
	 *
	 * @return void
	 */
	public function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), 'wp-post-expires' );
		}

		$timestamp = wp_next_scheduled( self::HOOK );
		while ( false !== $timestamp ) {
			wp_unschedule_event( (int) $timestamp, self::HOOK );
			$timestamp = wp_next_scheduled( self::HOOK );
		}
	}

	/**
	 * Convert one batch of posts.
	 *
	 * @return int Number of posts converted in this batch.
	 */
	public function runBatch( $force = false ): int {
		// $force (WP-CLI): convert posts left behind after a rollback to
		// 1.2.5 and a new upgrade, which the "complete" flag would hide.
		if ( true !== $force && $this->isComplete() ) {
			$this->unschedule();
			return 0;
		}

		$this->migrateOption();

		$ids = $this->legacyPostIds( self::BATCH_SIZE );

		if ( empty( $ids ) ) {
			$this->settings->set( 'db_version', self::DB_VERSION );
			$this->settings->save();
			$this->unschedule();
			return 0;
		}

		foreach ( $ids as $postId ) {
			$this->migratePost( (int) $postId );
		}

		return count( $ids );
	}

	/**
	 * Convert the legacy settings option. Idempotent.
	 *
	 * @return void
	 */
	public function migrateOption(): void {
		$legacy = get_option( self::LEGACY_OPTION );

		// Once only: a later batch must not undo what was changed since in the
		// 2.0 settings screen.
		if ( ! is_array( $legacy ) || empty( $legacy ) || get_option( self::OPTION_DONE ) ) {
			return;
		}

		update_option( self::OPTION_DONE, 1 );

		$dirty = false;

		if ( ! empty( $legacy['post_types'] ) && is_array( $legacy['post_types'] ) ) {
			$current = (array) $this->settings->get( 'post_types', array() );
			$merged  = $current;

			foreach ( $legacy['post_types'] as $type => $enabled ) {
				if ( ! isset( $merged[ $type ] ) ) {
					$merged[ (string) $type ] = $enabled ? 1 : 0;
					$dirty                    = true;
				}
			}

			if ( $dirty ) {
				$this->settings->set( 'post_types', $merged );
			}
		}

		if ( ! empty( $legacy['action'] ) ) {
			$mapped = ActionType::fromLegacy( (string) $legacy['action'] );
			if ( null !== $mapped ) {
				$this->settings->set( 'default_action', $mapped );
				$dirty = true;
			}
		}

		if ( isset( $legacy['prefix'] ) && '' !== (string) $legacy['prefix'] ) {
			$defaults = (array) $this->settings->get( 'default_args', array() );
			if ( ! isset( $defaults['prefix'] ) ) {
				$defaults['prefix'] = (string) $legacy['prefix'];
				$this->settings->set( 'default_args', $defaults );
				$dirty = true;
			}
		}

		if ( $dirty ) {
			$this->settings->save();
		}
	}

	/**
	 * Convert a single post. Safe to replay.
	 *
	 * @param int $postId Post identifier.
	 * @return bool Whether anything was written.
	 */
	public function migratePost( int $postId ): bool {
		// Never overwrite a 2.0 value: an editor may already have re-saved
		// the post through the new meta box.
		$existing = get_post_meta( $postId, ExpirationRepository::META_EXPIRE_AT, true );
		if ( '' !== $existing && null !== $existing ) {
			return false;
		}

		$legacyDate = (string) get_post_meta( $postId, self::LEGACY_DATE, true );
		$timestamp  = '' === $legacyDate ? null : $this->toUtcTimestamp( $legacyDate );

		if ( null === $timestamp ) {
			// The legacy value is empty or unparseable. Writing a zeroed
			// `_wppe_expire_at` marks the post as handled (hasDate() stays
			// false) and keeps the batch query from returning it forever.
			update_post_meta( $postId, ExpirationRepository::META_EXPIRE_AT, 0 );
			return false;
		}

		$legacyAction = (string) get_post_meta( $postId, self::LEGACY_ACTION, true );
		$action       = ActionType::fromLegacy( $legacyAction );

		if ( null === $action ) {
			$action = (string) $this->settings->get( 'default_action', ActionType::DRAFT );
		}

		$args = array();
		if ( ActionType::TITLE_PREFIX === $action ) {
			$prefix = (string) get_post_meta( $postId, self::LEGACY_PREFIX, true );
			// A prefix saved empty on purpose stays empty.
			if ( '' === $prefix && ! metadata_exists( 'post', $postId, self::LEGACY_PREFIX ) ) {
				$defaults = (array) $this->settings->get( 'default_args', array() );
				$prefix   = isset( $defaults['prefix'] ) ? (string) $defaults['prefix'] : '';
			}
			if ( '' !== $prefix ) {
				$args['prefix'] = $prefix;
			}
		}

		$this->repo->save( new Expiration( $postId, $timestamp, $action, $args ) );

		// What 1.2.5 had already applied (display prefix, or post already moved)
		// is recorded as done, so that saving the post does not apply it again.
		$status  = (string) get_post_status( $postId );
		$applied = ActionType::TITLE_PREFIX === $action
			|| 'trash' === $status
			|| ( ActionType::DRAFT === $action && 'draft' === $status );

		if ( $timestamp <= time() && $applied ) {
			$this->repo->markExpired( $postId, $timestamp );
		}

		if ( $timestamp > time() ) {
			// Future dates must get a job: 1.2.5 had none, it only acted when
			// the post happened to be rendered.
			$this->scheduler->schedule( $postId, $timestamp );

			// Same warning e-mail as a date saved from the editor.
			$before = $this->settings->get( 'notify_enabled', false ) ? (int) $this->settings->get( 'notify_before', 0 ) : 0;
			if ( $before > 0 && $timestamp - $before * DAY_IN_SECONDS > time() ) {
				$this->scheduler->scheduleNotice( $postId, $timestamp - $before * DAY_IN_SECONDS );
			}
		}

		return true;
	}

	/**
	 * Convert a legacy 'Y-m-d H:i' site-local string to a UTC timestamp.
	 *
	 * strtotime() is deliberately avoided: it would resolve the string against
	 * the server timezone, which is almost never the site timezone.
	 *
	 * @param string $value Legacy value.
	 * @return int|null
	 */
	public function toUtcTimestamp( string $value ): ?int {
		$value = trim( $value );

		if ( '' === $value ) {
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $value, wp_timezone() );

		if ( false === $date ) {
			// 1.2.5 sometimes stored seconds as well.
			$date = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $value, wp_timezone() );
		}

		if ( false === $date ) {
			return null;
		}

		return $date->getTimestamp();
	}

	/**
	 * IDs of posts that still carry legacy-only data.
	 *
	 * @param int $limit Batch size.
	 * @return int[]
	 */
	private function legacyPostIds( int $limit ): array {
		$query = new \WP_Query(
			array(
				// Not 'any': that would leave out the trash and the types hidden from search.
				'post_type'              => array_values( get_post_types() ),
				'post_status'            => array_values( get_post_stati() ),
				'posts_per_page'         => $limit,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'             => array(
					array(
						'key'     => self::LEGACY_DATE,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => ExpirationRepository::META_EXPIRE_AT,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		return array_map( 'intval', $query->posts );
	}
}
