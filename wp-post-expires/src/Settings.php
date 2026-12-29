<?php
/**
 * Plugin settings access.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires;

use WPPostExpires\Domain\ActionType;

/**
 * Thin wrapper around the single `_wppe_settings` option.
 *
 * The option is read once and cached in the instance; set() only mutates
 * memory, save() is what writes. That lets the migration change several keys
 * and pay for a single update_option().
 */
final class Settings {

	const OPTION = '_wppe_settings';

	/**
	 * Cached settings.
	 *
	 * @var array<string,mixed>|null
	 */
	private $data;

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'post_types'     => array(
				'post' => 1,
				'page' => 1,
			),
			'default_action' => ActionType::DRAFT,
			'default_args'   => array(),
			'notify_enabled' => false,
			'notify_before'  => 0,
			'notify_roles'   => array( 'author' ),
			'notify_emails'  => array(),
			'log_retention'  => 90,
			'db_version'     => 1,
		);
	}

	/**
	 * All settings, defaults merged in.
	 *
	 * @return array<string,mixed>
	 */
	public function all(): array {
		if ( null === $this->data ) {
			$stored = get_option( self::OPTION, array() );

			if ( ! is_array( $stored ) ) {
				$stored = array();
			}

			$this->data = array_merge( self::defaults(), $stored );
		}

		return $this->data;
	}

	/**
	 * Read one setting.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback when the key is unknown.
	 * @return mixed
	 */
	public function get( string $key, $default = null ) {
		$all = $this->all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * Change one setting in memory.
	 *
	 * @param string $key   Setting key.
	 * @param mixed  $value New value.
	 * @return void
	 */
	public function set( string $key, $value ): void {
		$all         = $this->all();
		$all[ $key ] = $value;
		$this->data  = $all;
	}

	/**
	 * Persist the settings.
	 *
	 * @return void
	 */
	public function save(): void {
		if ( null === $this->data ) {
			return;
		}

		update_option( self::OPTION, $this->data );
	}

	/**
	 * Drop the in-memory copy, forcing a re-read.
	 *
	 * @return void
	 */
	public function refresh(): void {
		$this->data = null;
	}
}
