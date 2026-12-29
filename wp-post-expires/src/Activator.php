<?php
/**
 * Activation routine.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires;

use WPPostExpires\Repository\LogRepository;

/**
 * Creates the log table, seeds the settings and queues the daily purge.
 *
 * Runs on a bare WordPress: no plugin service is available here, so
 * everything is done with core functions only.
 */
final class Activator {

	/**
	 * Option holding the log table schema revision.
	 */
	const SCHEMA_OPTION = '_wppe_schema_version';

	/**
	 * Current schema revision of the log table.
	 */
	const SCHEMA_VERSION = 1;

	/**
	 * Flag asking the next request to queue the pending jobs again.
	 */
	const RESCHEDULE_OPTION = '_wppe_needs_reschedule';

	/**
	 * Not instantiable.
	 */
	private function __construct() {
	}

	/**
	 * Entry point registered with register_activation_hook().
	 *
	 * @return void
	 */
	public static function activate(): void {
		self::createTable();
		self::seedSettings();
		self::schedulePurge();
		update_option( self::RESCHEDULE_OPTION, 1 );
	}

	/**
	 * Create or update the log table.
	 *
	 * @return void
	 */
	public static function createTable(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = LogRepository::tableName();
		$collate = $wpdb->get_charset_collate();

		// dbDelta is picky: two spaces after PRIMARY KEY, one field per line,
		// uppercase types, no backticks around the table name.
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			scheduled_at datetime NULL DEFAULT NULL,
			executed_at datetime NULL DEFAULT NULL,
			action varchar(32) NOT NULL DEFAULT '',
			status varchar(16) NOT NULL DEFAULT '',
			message text NULL,
			PRIMARY KEY  (id),
			KEY post_id (post_id),
			KEY executed_at (executed_at)
		) {$collate};";

		dbDelta( $sql );

		update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION );
	}

	/**
	 * Write the default settings if the option does not exist yet.
	 *
	 * @return void
	 */
	private static function seedSettings(): void {
		$existing = get_option( Settings::OPTION, null );

		if ( is_array( $existing ) ) {
			return;
		}

		add_option( Settings::OPTION, Settings::defaults() );
	}

	/**
	 * Queue the daily `wppe_purge_log` task.
	 *
	 * @return void
	 */
	private static function schedulePurge(): void {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( 'wppe_purge_log', array(), 'wp-post-expires' ) ) {
				as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, 'wppe_purge_log', array(), 'wp-post-expires' );
			}

			return;
		}

		if ( ! wp_next_scheduled( 'wppe_purge_log' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'wppe_purge_log' );
		}
	}
}
