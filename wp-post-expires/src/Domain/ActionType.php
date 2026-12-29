<?php
/**
 * Catalogue of the action slugs supported by the plugin.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain;

/**
 * Enum-like holder. PHP 7.4 has no native enum, so class constants are used.
 */
final class ActionType {

	const DRAFT            = 'draft';
	const TRASH            = 'trash';
	const PRIVATE_STATUS   = 'private';
	const DELETE           = 'delete';
	const STATUS           = 'status';
	const CATEGORY_ADD     = 'category_add';
	const CATEGORY_REMOVE  = 'category_remove';
	const CATEGORY_REPLACE = 'category_replace';
	const TITLE_PREFIX     = 'title_prefix';
	const STICK            = 'stick';
	const UNSTICK          = 'unstick';
	const REDIRECT         = 'redirect';
	const GONE             = 'gone';

	/**
	 * Legacy 1.2.5 action slug => 2.0 slug.
	 *
	 * Kept here (rather than in the Migrator) so the admin layer can also
	 * resolve values that were saved by the old meta box but not migrated yet.
	 *
	 * @var array<string,string>
	 */
	const LEGACY_MAP = array(
		'add_prefix' => self::TITLE_PREFIX,
		'to_drafts'  => self::DRAFT,
		'to_trash'   => self::TRASH,
	);

	/**
	 * Not instantiable.
	 */
	private function __construct() {
	}

	/**
	 * All slugs with their translated labels.
	 *
	 * @return array<string,string>
	 */
	public static function all(): array {
		return array(
			self::DRAFT            => __( 'Move to drafts', 'wp-post-expires' ),
			self::TRASH            => __( 'Move to trash', 'wp-post-expires' ),
			self::PRIVATE_STATUS   => __( 'Make private', 'wp-post-expires' ),
			self::DELETE           => __( 'Delete permanently', 'wp-post-expires' ),
			self::STATUS           => __( 'Change status', 'wp-post-expires' ),
			self::CATEGORY_ADD     => __( 'Add categories', 'wp-post-expires' ),
			self::CATEGORY_REMOVE  => __( 'Remove categories', 'wp-post-expires' ),
			self::CATEGORY_REPLACE => __( 'Replace categories', 'wp-post-expires' ),
			self::TITLE_PREFIX     => __( 'Add prefix to title', 'wp-post-expires' ),
			self::STICK            => __( 'Stick to front page', 'wp-post-expires' ),
			self::UNSTICK          => __( 'Unstick from front page', 'wp-post-expires' ),
			self::REDIRECT         => __( 'Redirect visitors', 'wp-post-expires' ),
			self::GONE             => __( 'Show "no longer available" (410)', 'wp-post-expires' ),
		);
	}

	/**
	 * Whether a slug is part of the catalogue.
	 *
	 * @param string $slug Candidate slug.
	 * @return bool
	 */
	public static function isValid( string $slug ): bool {
		return array_key_exists( $slug, self::all() );
	}

	/**
	 * Names of the arguments an action requires in `_wppe_action_args`.
	 *
	 * @param string $slug Action slug.
	 * @return string[]
	 */
	public static function requiresArgs( string $slug ): array {
		switch ( $slug ) {
			case self::STATUS:
				return array( 'status' );
			case self::CATEGORY_ADD:
			case self::CATEGORY_REMOVE:
			case self::CATEGORY_REPLACE:
				return array( 'terms' );
			case self::TITLE_PREFIX:
				return array( 'prefix' );
			case self::REDIRECT:
				return array( 'url' );
			default:
				return array();
		}
	}

	/**
	 * Translate a legacy 1.2.5 slug. Returns null when unknown.
	 *
	 * @param string $legacy Legacy slug.
	 * @return string|null
	 */
	public static function fromLegacy( string $legacy ): ?string {
		return isset( self::LEGACY_MAP[ $legacy ] ) ? self::LEGACY_MAP[ $legacy ] : null;
	}
}
