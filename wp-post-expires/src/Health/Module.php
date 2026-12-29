<?php
/**
 * Wiring of the health layer.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Health;

use WPPostExpires\Domain\ExpirationRunner;
use WPPostExpires\Plugin;
use WPPostExpires\Repository\ExpirationRepository;

/**
 * Catches up missed expirations and reports on the health of the scheduling.
 */
final class Module {

	/**
	 * Recurring WP-Cron hook.
	 */
	const HOOK = 'wppe_health_catchup';

	/**
	 * Name of the custom cron interval.
	 */
	const INTERVAL = 'wppe_five_minutes';

	/**
	 * Option holding the time of the last catch-up pass.
	 */
	const LAST_OPTION = '_wppe_catchup_last';

	/**
	 * Admin requests run a pass when the last one is older than this (seconds).
	 */
	const ADMIN_STALE = 300;

	/**
	 * Front-end requests only step in when cron has clearly stopped doing it.
	 */
	const FRONT_STALE = 900;

	/**
	 * Catch-up service.
	 *
	 * @var CatchUp
	 */
	private static $catchUp;

	/**
	 * Hook everything up.
	 *
	 * @param Plugin $plugin Plugin container.
	 * @return void
	 */
	public static function register( Plugin $plugin ): void {
		$repo      = $plugin->get( 'expirations' );
		$runner    = $plugin->get( 'runner' );
		$scheduler = $plugin->scheduler();

		if ( ! $repo instanceof ExpirationRepository || ! $runner instanceof ExpirationRunner || null === $scheduler ) {
			return;
		}

		self::$catchUp = new CatchUp( $repo, $runner, $scheduler );

		// Must exist before the legacy migration runs (`init`): see CatchUp.
		if ( false === get_option( CatchUp::BASELINE_OPTION ) ) {
			add_option( CatchUp::BASELINE_OPTION, time() );
		}

		// phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- one indexed query per pass.
		add_filter( 'cron_schedules', array( self::class, 'addInterval' ) );
		add_action( 'init', array( self::class, 'ensureScheduled' ), 40 );
		add_action( self::HOOK, array( self::class, 'runScheduled' ) );
		add_action( 'shutdown', array( self::class, 'onShutdown' ), 100 );

		register_deactivation_hook( WPPE_FILE, array( self::class, 'deactivate' ) );

		( new Report( self::$catchUp ) )->register();
	}

	/**
	 * Add the five minute interval.
	 *
	 * @param array<string,array<string,mixed>> $schedules Known intervals.
	 * @return array<string,array<string,mixed>>
	 */
	public static function addInterval( $schedules ): array {
		$schedules                   = (array) $schedules;
		$schedules[ self::INTERVAL ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes', 'wp-post-expires' ),
		);

		return $schedules;
	}

	/**
	 * Queue the recurring pass.
	 *
	 * @return void
	 */
	public static function ensureScheduled(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public static function runScheduled(): void {
		update_option( self::LAST_OPTION, time() );
		self::$catchUp->run();
	}

	/**
	 * Fallback for sites where WP-Cron does not fire. Runs after the page has
	 * been rendered, never during it.
	 *
	 * @return void
	 */
	public static function onShutdown(): void {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';

		// Form submissions are left alone: other save handlers could mistake the
		// posted fields for those of the post being expired.
		if ( 'get' !== $method || wp_doing_cron() || wp_doing_ajax()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) ) {
			return;
		}

		if ( ! self::isStale( is_admin() ? self::ADMIN_STALE : self::FRONT_STALE ) ) {
			return;
		}

		// Release the visitor before doing any work, where the server allows it.
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}

		self::runScheduled();
	}

	/**
	 * Whether the last pass is older than the given age. Costs no query: the
	 * option is autoloaded.
	 *
	 * @param int $age Seconds.
	 * @return bool
	 */
	public static function isStale( int $age ): bool {
		return (int) get_option( self::LAST_OPTION, 0 ) <= time() - $age;
	}

	/**
	 * Remove the recurring pass.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}
}
