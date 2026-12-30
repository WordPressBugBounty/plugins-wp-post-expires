<?php
/**
 * Backward compatible facade for the 1.2.5 public API.
 *
 * This file is the single intentional exception to the "one file, one class"
 * rule: it declares the namespaced helper `WPPostExpires\Integration\LegacyApi`
 * and the global, legacy class `XNPostExpires` that themes built against
 * version 1.2.5 still call. Both must live here so that the global class is
 * loaded by the very same PSR-4 autoload entry as the helper it delegates to.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Integration {

	defined( 'ABSPATH' ) || exit;

	use DateTime;
	use DateTimeZone;
	use WPPostExpires\Plugin;

	/**
	 * Resolves expiration data the way 1.2.5 did, on top of the 2.0 storage.
	 *
	 * Reads the modern meta key first (`_wppe_expire_at`, UTC timestamp) and
	 * falls back to the legacy key (`xn-wppe-expiration`, "Y-m-d H:i" string in
	 * site time) so that sites which have not run the migration yet keep
	 * working exactly as before.
	 */
	final class LegacyApi {

		/**
		 * Modern meta key holding a UTC timestamp.
		 */
		const META_NEW = '_wppe_expire_at';

		/**
		 * Legacy meta key holding a "Y-m-d H:i" string in site time.
		 */
		const META_LEGACY = 'xn-wppe-expiration';

		/**
		 * Legacy meta key holding the action slug.
		 */
		const META_LEGACY_ACTION = 'xn-wppe-expiration-action';

		/**
		 * Legacy meta key holding the title prefix.
		 */
		const META_LEGACY_PREFIX = 'xn-wppe-expiration-prefix';

		/**
		 * Cached site timezone.
		 *
		 * @var DateTimeZone|null
		 */
		private static $timezone = null;

		/**
		 * Per-request cache of resolved timestamps, keyed by post ID.
		 *
		 * @var array<int, int|null>
		 */
		private static $cache = array();

		/**
		 * Resolve the expiration timestamp (UTC) for a post.
		 *
		 * @param int $post_id Post ID. 0 falls back to the current post.
		 * @return int|null UTC timestamp, or null when the post never expires.
		 */
		public static function timestamp( int $post_id = 0 ): ?int {
			$post_id = self::resolvePostId( $post_id );

			if ( $post_id <= 0 ) {
				return null;
			}

			if ( array_key_exists( $post_id, self::$cache ) ) {
				return self::$cache[ $post_id ];
			}

			$timestamp = self::readFromRepository( $post_id );

			if ( null === $timestamp ) {
				$timestamp = self::readFromMeta( $post_id );
			}

			/**
			 * Filters the resolved expiration timestamp.
			 *
			 * @param int|null $timestamp UTC timestamp or null.
			 * @param int      $post_id   Post ID.
			 */
			$filtered = apply_filters( 'wppe_expiration_date', $timestamp, $post_id );
			$filtered = ( null === $filtered ) ? null : (int) $filtered;

			self::$cache[ $post_id ] = $filtered;

			return $filtered;
		}

		/**
		 * Whether the post is expired right now.
		 *
		 * @param int $post_id Post ID.
		 * @return bool
		 */
		public static function isExpired( int $post_id = 0 ): bool {
			$timestamp = self::timestamp( $post_id );

			if ( null === $timestamp ) {
				return false;
			}

			return self::now() >= $timestamp;
		}

		/**
		 * Human readable expiration date, or the translated "never".
		 *
		 * @param int          $post_id Post ID.
		 * @param string|false $format  Date format. False uses the site format.
		 * @return string
		 */
		public static function dateExpiration( int $post_id = 0, $format = false ): string {
			$timestamp = self::timestamp( $post_id );

			if ( null === $timestamp ) {
				return __( 'never', 'wp-post-expires' );
			}

			if ( false === $format || '' === $format || ! is_string( $format ) ) {
				$format = (string) get_option( 'date_format' );
			}

			if ( function_exists( 'wp_date' ) ) {
				$formatted = wp_date( $format, $timestamp );

				if ( is_string( $formatted ) ) {
					return $formatted;
				}
			}

			return (string) date_i18n( $format, $timestamp + self::offsetSeconds( $timestamp ) );
		}

		/**
		 * Action slug stored for the post, legacy slugs translated to 2.0 ones.
		 *
		 * @param int $post_id Post ID.
		 * @return string Empty string when nothing is stored.
		 */
		public static function action( int $post_id = 0 ): string {
			$post_id = self::resolvePostId( $post_id );

			if ( $post_id <= 0 ) {
				return '';
			}

			$action = get_post_meta( $post_id, '_wppe_action', true );

			if ( is_string( $action ) && '' !== $action ) {
				return $action;
			}

			$legacy = get_post_meta( $post_id, self::META_LEGACY_ACTION, true );

			if ( ! is_string( $legacy ) || '' === $legacy ) {
				return '';
			}

			return self::mapLegacyAction( $legacy );
		}

		/**
		 * Translate a 1.2.5 action slug to its 2.0 equivalent.
		 *
		 * @param string $slug Legacy slug.
		 * @return string
		 */
		public static function mapLegacyAction( string $slug ): string {
			if ( class_exists( '\\WPPostExpires\\Domain\\ActionType' ) ) {
				$mapped = \WPPostExpires\Domain\ActionType::fromLegacy( $slug );

				if ( is_string( $mapped ) && '' !== $mapped ) {
					return $mapped;
				}
			}

			$map = array(
				'add_prefix' => 'title_prefix',
				'to_drafts'  => 'draft',
				'to_trash'   => 'trash',
			);

			return isset( $map[ $slug ] ) ? $map[ $slug ] : $slug;
		}

		/**
		 * Title prefix stored for the post, legacy key included.
		 *
		 * @param int $post_id Post ID.
		 * @return string
		 */
		public static function prefix( int $post_id = 0 ): string {
			$post_id = self::resolvePostId( $post_id );

			if ( $post_id <= 0 ) {
				return '';
			}

			$args = get_post_meta( $post_id, '_wppe_action_args', true );

			if ( is_array( $args ) && isset( $args['prefix'] ) && is_scalar( $args['prefix'] ) ) {
				return (string) $args['prefix'];
			}

			$legacy = get_post_meta( $post_id, self::META_LEGACY_PREFIX, true );

			return is_scalar( $legacy ) ? (string) $legacy : '';
		}

		/**
		 * Reset the per-request cache. Used by tests and by CLI loops.
		 *
		 * @param int $post_id Post ID, or 0 to flush everything.
		 * @return void
		 */
		/**
		 * Whether 1.2.5 content was saved with a deliberately empty prefix and
		 * has not been reconfigured since.
		 */
		public static function hasEmptyPrefix( int $post_id ): bool {
			return function_exists( 'metadata_exists' )
				&& ! metadata_exists( 'post', $post_id, '_wppe_action_args' )
				&& metadata_exists( 'post', $post_id, self::META_LEGACY_PREFIX )
				&& '' === get_post_meta( $post_id, self::META_LEGACY_PREFIX, true );
		}

		public static function flush( int $post_id = 0 ): void {
			if ( $post_id > 0 ) {
				unset( self::$cache[ $post_id ] );

				return;
			}

			self::$cache = array();
		}

		/**
		 * Ask the 2.0 repository for the expiration, when the plugin is booted.
		 *
		 * @param int $post_id Post ID.
		 * @return int|null
		 */
		private static function readFromRepository( int $post_id ): ?int {
			if ( ! class_exists( Plugin::class, false ) ) {
				return null;
			}

			try {
				$repository = Plugin::instance()->get( 'expirations' );

				if ( ! is_object( $repository ) || ! method_exists( $repository, 'find' ) ) {
					return null;
				}

				$expiration = $repository->find( $post_id );

				if ( ! is_object( $expiration ) || ! method_exists( $expiration, 'timestamp' ) ) {
					return null;
				}

				$timestamp = $expiration->timestamp();

				// A zeroed date marks an unparseable legacy value handled by
				// the migration: it means "no expiration", not 1970.
				return ( null === $timestamp || (int) $timestamp <= 0 ) ? null : (int) $timestamp;
			} catch ( \Throwable $e ) {
				// The core services are not available (very early hook, broken
				// install, unit test without a container). Fall back to meta.
				return null;
			}
		}

		/**
		 * Read the expiration straight from post meta.
		 *
		 * @param int $post_id Post ID.
		 * @return int|null
		 */
		private static function readFromMeta( int $post_id ): ?int {
			$modern = get_post_meta( $post_id, self::META_NEW, true );

			if ( is_numeric( $modern ) && (int) $modern > 0 ) {
				return (int) $modern;
			}

			$legacy = get_post_meta( $post_id, self::META_LEGACY, true );

			if ( ! is_string( $legacy ) || '' === $legacy ) {
				return null;
			}

			return self::parseLegacyDate( $legacy );
		}

		/**
		 * Parse a legacy "Y-m-d H:i" string, with 1.2.5 strictness.
		 *
		 * 1.2.5 refused anything that did not round-trip through the exact
		 * format, and that behaviour is preserved on purpose.
		 *
		 * @param string $value Stored value.
		 * @return int|null UTC timestamp.
		 */
		public static function parseLegacyDate( string $value ): ?int {
			$timezone = self::timezone();
			$date     = DateTime::createFromFormat( 'Y-m-d H:i', $value, $timezone );

			if ( ! $date instanceof DateTime ) {
				return null;
			}

			$date->setTimezone( $timezone );

			if ( $date->format( 'Y-m-d H:i' ) !== $value ) {
				return null;
			}

			return (int) $date->getTimestamp();
		}

		/**
		 * Current UTC timestamp.
		 *
		 * @return int
		 */
		private static function now(): int {
			if ( function_exists( 'current_time' ) ) {
				return (int) current_time( 'timestamp', true );
			}

			return time();
		}

		/**
		 * Site timezone offset in seconds at a given moment.
		 *
		 * @param int $timestamp UTC timestamp.
		 * @return int
		 */
		private static function offsetSeconds( int $timestamp ): int {
			$date = new DateTime( '@' . $timestamp );

			return (int) self::timezone()->getOffset( $date );
		}

		/**
		 * Site timezone, resolved the way 1.2.5 resolved it.
		 *
		 * @return DateTimeZone
		 */
		private static function timezone(): DateTimeZone {
			if ( self::$timezone instanceof DateTimeZone ) {
				return self::$timezone;
			}

			if ( function_exists( 'wp_timezone' ) ) {
				$timezone = wp_timezone();

				if ( $timezone instanceof DateTimeZone ) {
					return self::$timezone = $timezone;
				}
			}

			$timezone_string = (string) get_option( 'timezone_string' );

			if ( '' !== $timezone_string ) {
				try {
					return self::$timezone = new DateTimeZone( $timezone_string );
				} catch ( \Exception $e ) {
					$timezone_string = '';
				}
			}

			$offset  = (float) get_option( 'gmt_offset' );
			$hours   = (int) $offset;
			$minutes = (int) abs( ( $offset - (int) $offset ) * 60 );

			return self::$timezone = new DateTimeZone( sprintf( '%+03d:%02d', $hours, $minutes ) );
		}

		/**
		 * Normalise a post ID argument, honouring the global post.
		 *
		 * @param int $post_id Post ID.
		 * @return int
		 */
		private static function resolvePostId( int $post_id ): int {
			if ( $post_id > 0 ) {
				return $post_id;
			}

			if ( function_exists( 'get_the_ID' ) ) {
				$current = get_the_ID();

				if ( is_int( $current ) && $current > 0 ) {
					return $current;
				}
			}

			return 0;
		}
	}
}

namespace {

	if ( ! class_exists( 'XNPostExpires', false ) ) {

		/**
		 * Legacy public API of WP Post Expires 1.2.5.
		 *
		 * Kept as a thin facade over the 2.0 services so that themes and
		 * snippets written against 1.2.5 keep working untouched. No deprecation
		 * notice is emitted on purpose: thousands of live sites call these two
		 * methods from templates, and a notice there would be printed on the
		 * front end.
		 *
		 * @deprecated 2.0.0 Use WPPostExpires\Integration\LegacyApi or the
		 *             ExpirationRepository service instead. This class will be
		 *             kept for the whole 2.x cycle.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- the name is the 1.2.5 public contract that themes call; renaming it is the breakage this class exists to prevent.
	class XNPostExpires {

			/**
			 * Whether the given post is expired.
			 *
			 * @deprecated 2.0.0 Use WPPostExpires\Integration\LegacyApi::isExpired().
			 *
			 * @param int $post_id Post ID. 0 uses the current post.
			 * @return bool
			 */
			public static function isExpired( $post_id = 0 ): bool {
				return \WPPostExpires\Integration\LegacyApi::isExpired( (int) $post_id );
			}

			/**
			 * Formatted expiration date, or the translated "never".
			 *
			 * @deprecated 2.0.0 Use WPPostExpires\Integration\LegacyApi::dateExpiration().
			 *
			 * @param int          $post_id Post ID. 0 uses the current post.
			 * @param string|false $format  Date format, false for the site format.
			 * @return string
			 */
			public static function dateExpiration( $post_id = 0, $format = false ): string {
				return \WPPostExpires\Integration\LegacyApi::dateExpiration( (int) $post_id, $format );
			}

			/**
			 * No-op kept for the 1.2.5 bootstrap signature.
			 *
			 * Version 1.2.5 registered itself with
			 * `add_action( 'plugins_loaded', [ 'XNPostExpires', 'init' ] )`.
			 * Some sites copied that line into a theme or an mu-plugin, so the
			 * method must still exist and must do nothing.
			 *
			 * @deprecated 2.0.0 The plugin boots itself.
			 *
			 * @return null
			 */
			public static function init() {
				return null;
			}
		}
	}
}
