<?php
/**
 * Post meta storage for expirations.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Repository;

use WPPostExpires\Admin\MetaBox;
use WPPostExpires\Domain\Expiration;
use WPPostExpires\Settings;

/**
 * Reads and writes the `_wppe_*` post meta.
 *
 * This repository never talks to the scheduler: callers are responsible for
 * queueing or cancelling jobs after a save. Keeping the two apart is what
 * makes the migration and the CLI able to write without side effects.
 */
final class ExpirationRepository {

	const META_EXPIRE_AT  = '_wppe_expire_at';
	const META_ACTION     = '_wppe_action';
	const META_ARGS       = '_wppe_action_args';
	const META_NOTIFIED   = '_wppe_notified_at';
	const META_AS_ACTION  = '_wppe_as_action_id';
	const META_EXPIRED_AT = '_wppe_expired_at';

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Plugin settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Load the expiration configured for a post.
	 *
	 * @param int $postId Post identifier.
	 * @return Expiration
	 */
	public function find( int $postId ): Expiration {
		$raw = get_post_meta( $postId, self::META_EXPIRE_AT, true );

		$timestamp = ( '' === $raw || null === $raw ) ? null : (int) $raw;

		/**
		 * Filters the expiration timestamp read for a post.
		 *
		 * @param int|null $timestamp UTC timestamp or null.
		 * @param int      $post_id   Post identifier.
		 */
		$timestamp = apply_filters( 'wppe_expiration_date', $timestamp, $postId );
		$timestamp = ( null === $timestamp ) ? null : (int) $timestamp;

		$action = (string) get_post_meta( $postId, self::META_ACTION, true );
		if ( '' === $action ) {
			$action = (string) $this->settings->get( 'default_action', '' );
		}

		$args = get_post_meta( $postId, self::META_ARGS, true );
		if ( ! is_array( $args ) ) {
			$args = (array) $this->settings->get( 'default_args', array() );
		}

		return new Expiration( $postId, $timestamp, $action, $args );
	}

	/**
	 * Persist an expiration.
	 *
	 * A null timestamp removes the date but keeps the action, so an editor can
	 * clear a date without losing the configuration.
	 *
	 * @param Expiration $expiration Expiration to store.
	 * @return void
	 */
	public function save( Expiration $expiration ): void {
		$postId = $expiration->postId();

		if ( $expiration->hasDate() ) {
			update_post_meta( $postId, self::META_EXPIRE_AT, (int) $expiration->timestamp() );
		} else {
			delete_post_meta( $postId, self::META_EXPIRE_AT );
		}

		if ( '' !== $expiration->action() ) {
			update_post_meta( $postId, self::META_ACTION, $expiration->action() );
		} else {
			delete_post_meta( $postId, self::META_ACTION );
		}

		if ( array() !== $expiration->args() ) {
			update_post_meta( $postId, self::META_ARGS, wp_slash( $expiration->args() ) );
		} else {
			delete_post_meta( $postId, self::META_ARGS );
		}

		// A new date makes any previous run and notice irrelevant: clearing
		// the markers is what allows a post to be expired again later.
		delete_post_meta( $postId, self::META_EXPIRED_AT );
		delete_post_meta( $postId, self::META_NOTIFIED );

		// The block editor reads this mirror. Writing it here keeps the editor
		// in step with WP-CLI, the migration, the importer and "Expire now".
		update_post_meta(
			$postId,
			MetaBox::UI_META,
			wp_slash( MetaBox::encodeUi( $expiration->timestamp(), $expiration->action(), $expiration->args() ) )
		);
	}

	/**
	 * Remove every piece of expiration state for a post.
	 *
	 * @param int $postId Post identifier.
	 * @return void
	 */
	public function clear( int $postId ): void {
		// On migrated content the 1.2.5 copy goes too, otherwise the legacy
		// template functions keep reporting the removed date. Content not yet
		// migrated is left alone: its date has never been shown to the editor.
		if ( metadata_exists( 'post', $postId, self::META_EXPIRE_AT ) ) {
			foreach ( array( 'xn-wppe-expiration', 'xn-wppe-expiration-action', 'xn-wppe-expiration-prefix' ) as $key ) {
				delete_post_meta( $postId, $key );
			}
		}

		foreach ( array( self::META_EXPIRE_AT, self::META_ACTION, self::META_ARGS, self::META_NOTIFIED, self::META_AS_ACTION, self::META_EXPIRED_AT, MetaBox::UI_META ) as $key ) {
			delete_post_meta( $postId, $key );
		}
	}

	/**
	 * Write the idempotency marker.
	 *
	 * @param int $postId    Post identifier.
	 * @param int $timestamp UTC timestamp of the run.
	 * @return void
	 */
	public function markExpired( int $postId, int $timestamp ): void {
		update_post_meta( $postId, self::META_EXPIRED_AT, $timestamp );
	}

	/**
	 * Whether the expiration has already been applied.
	 *
	 * @param int $postId Post identifier.
	 * @return bool
	 */
	public function isExpired( int $postId ): bool {
		$marker = get_post_meta( $postId, self::META_EXPIRED_AT, true );

		return '' !== $marker && null !== $marker && (int) $marker > 0;
	}

	/**
	 * Post types the plugin is enabled for.
	 *
	 * @return string[]
	 */
	public function supportedPostTypes(): array {
		$configured = (array) $this->settings->get( 'post_types', array() );

		$types = array();
		foreach ( $configured as $type => $enabled ) {
			if ( $enabled ) {
				$types[] = (string) $type;
			}
		}

		/**
		 * Filters the post types that support expiration.
		 *
		 * @param string[] $types Post type slugs.
		 */
		$types = (array) apply_filters( 'wppe_supported_post_types', $types );

		return array_values( array_unique( array_map( 'strval', $types ) ) );
	}

	/**
	 * Posts with a pending expiration, soonest first.
	 *
	 * WP_Query is used rather than hand-written SQL so that caching, post type
	 * registration and multisite switching all behave as expected.
	 *
	 * @param int $limit  Maximum number of rows.
	 * @param int $offset Offset.
	 * @return Expiration[]
	 */
	public function upcoming( int $limit = 50, int $offset = 0 ): array {
		$types = $this->supportedPostTypes();

		if ( empty( $types ) ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'              => $types,
				'post_status'            => 'any',
				'posts_per_page'         => $limit,
				'offset'                 => $offset,
				// The ID tie-breaker keeps pages stable when several posts
				// share the same date (bulk edit): without it MySQL may
				// return them in any order and offsets skip or repeat rows.
				'orderby'                => array(
					'meta_value_num' => 'ASC',
					'ID'             => 'ASC',
				),
				'meta_key'               => self::META_EXPIRE_AT, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'             => array(
					// > 0, not EXISTS: the migration writes 0 for unparseable
					// legacy dates, and those rows would eat into $limit.
					array(
						'key'     => self::META_EXPIRE_AT,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => self::META_EXPIRED_AT,
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);

		$out = array();
		foreach ( $query->posts as $postId ) {
			$out[] = $this->find( (int) $postId );
		}

		return $out;
	}
}
