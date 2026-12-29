<?php
/**
 * Deactivation routine.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires;

/**
 * Cancels every queued job. No data is ever removed here: deactivating a
 * plugin is not uninstalling it, and an editor's expiration dates must survive
 * a toggle.
 */
final class Deactivator {

	/**
	 * Hooks whose pending jobs are dropped.
	 *
	 * @var string[]
	 */
	const HOOKS = array( 'wppe_run_expiration', 'wppe_send_notice', 'wppe_purge_log', 'wppe_migrate_batch', 'wppe_health_catchup', 'wppe_pro_rules_batch', 'wppe_bulk_edit_batch' );

	/**
	 * Not instantiable.
	 */
	private function __construct() {
	}

	/**
	 * Entry point registered with register_deactivation_hook().
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( self::HOOKS as $hook ) {
				// By hook only: with a group, Action Scheduler would match the jobs
				// without arguments and leave every per-post job queued.
				as_unschedule_all_actions( $hook );
			}
		}

		self::clearCronEvents();
	}

	/**
	 * Drop every WP-Cron event of our hooks, whatever arguments it carries.
	 *
	 * wp_clear_scheduled_hook() only removes events whose argument list
	 * matches exactly, so the cron array is walked instead: expiration jobs
	 * each carry their own post ID.
	 *
	 * @return void
	 */
	private static function clearCronEvents(): void {
		$crons = _get_cron_array();

		if ( ! is_array( $crons ) ) {
			return;
		}

		foreach ( $crons as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}

			foreach ( $hooks as $hook => $events ) {
				if ( ! in_array( $hook, self::HOOKS, true ) || ! is_array( $events ) ) {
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
