<?php
/**
 * Data removal shared by uninstall.php (WordPress.org copy) and the Freemius
 * after_uninstall hook (paid copy, which cannot ship an uninstall.php).
 *
 * @package WPPostExpires
 */

defined( 'ABSPATH' ) || exit;

// Conditional declarations: an early `return` would not help, because PHP
// binds unconditional top-level functions before running the file.
if ( ! function_exists( 'wppe_uninstall_all' ) ) :

/**
 * Wipe the plugin data of the current site.
 *
 * @return void
 */
function wppe_uninstall_site() {
	global $wpdb;

	delete_option( '_wppe_settings' );
	delete_option( '_wppe_schema_version' );
	delete_option( '_wppe_needs_reschedule' );
	delete_option( '_wppe_legacy_settings_done' );
	delete_transient( 'wppe_migrating' );

	// Per-user admin notices and leftover renewal locks.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_wppe\\_notices\\_%' OR option_name LIKE '\\_transient\\_timeout\\_wppe\\_notices\\_%' OR option_name LIKE 'wppe\\_renewal\\_lock\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	foreach ( array( '_wppe_health_baseline', '_wppe_catchup_last', '_wppe_catchup_lock', '_wppe_pro_rules', '_wppe_pro_renewal', '_wppe_traffic_schema', 'wppe_conversion', 'wppe_last_sweep', 'wppe_log_db_version', 'wppe_pro_scheduled' ) as $option ) {
		delete_option( $option );
	}
	delete_transient( 'wppe_admin_sweep' );

	foreach ( array( 'wppe_traffic_urls', 'wppe_traffic_hits' ) as $name ) {
		// Fixed names behind $wpdb->prefix, never input.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$name}" );
	}

	foreach ( array( '_wppe_rule_optout', '_wppe_catchup_retry', '_wppe_pro_renewal_count' ) as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}

	// Legacy 1.2.5 data. It was kept through the 2.0 migration on purpose,
	// but an uninstall is an explicit request to remove everything.
	delete_option( 'xn_wppe_settings' );

	$meta_keys = array(
		'_wppe_expire_at',
		'_wppe_action',
		'_wppe_action_args',
		'_wppe_notified_at',
		'_wppe_as_action_id',
		'_wppe_expired_at',
		'_wppe_ui',
		'xn-wppe-expiration',
		'xn-wppe-expiration-action',
		'xn-wppe-expiration-prefix',
	);

	foreach ( $meta_keys as $meta_key ) {
		delete_post_meta_by_key( $meta_key );
	}

	// Notices each user chose to hide.
	delete_metadata( 'user', 0, '_wppe_dismissed_notices', '', true );

	$table = $wpdb->prefix . 'wppe_log';

	// The table name is built from $wpdb->prefix, never from input, and
	// DROP TABLE takes no bindable parameter.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query( "DROP TABLE IF EXISTS {$table}" );

	$hooks = array( 'wppe_run_expiration', 'wppe_send_notice', 'wppe_purge_log', 'wppe_migrate_batch', 'wppe_health_catchup', 'wppe_pro_rules_batch', 'wppe_bulk_edit_batch' );

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( $hooks as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}

	$crons = _get_cron_array();

	if ( is_array( $crons ) ) {
		foreach ( $crons as $timestamp => $cron_hooks ) {
			if ( ! is_array( $cron_hooks ) ) {
				continue;
			}

			foreach ( $cron_hooks as $hook => $events ) {
				if ( ! in_array( $hook, $hooks, true ) || ! is_array( $events ) ) {
					continue;
				}

				foreach ( $events as $event ) {
					$args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
					wp_unschedule_event( (int) $timestamp, (string) $hook, $args );
				}
			}
		}
	}
}

/**
 * Wipe the plugin data of every site of the network, or of the single site.
 *
 * @return void
 */
function wppe_uninstall_all() {
	if ( ! is_multisite() ) {
		wppe_uninstall_site();
		return;
	}

	$sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $sites as $site_id ) {
		switch_to_blog( (int) $site_id );
		wppe_uninstall_site();
		restore_current_blog();
	}
}

endif;
