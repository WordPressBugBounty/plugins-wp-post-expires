<?php
/**
 * WP-Cron fallback scheduler.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Scheduler;

/**
 * Used when Action Scheduler is not loaded.
 *
 * WP-Cron arguments are passed as a positional list so that the hook callback
 * signature is identical under both backends: a single integer post ID.
 */
final class WpCronAdapter implements SchedulerInterface {

	const HOOK_EXPIRE = 'wppe_run_expiration';
	const HOOK_NOTICE = 'wppe_send_notice';

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function isAvailable(): bool {
		// WP-Cron is always present; even with DISABLE_WP_CRON the events are
		// stored and fired by whatever external runner the host configured.
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId    Post identifier.
	 * @param int $timestamp UTC timestamp.
	 * @return void
	 */
	public function schedule( int $postId, int $timestamp ): void {
		$args = array( $postId );

		$existing = wp_next_scheduled( self::HOOK_EXPIRE, $args );
		if ( false !== $existing ) {
			wp_unschedule_event( (int) $existing, self::HOOK_EXPIRE, $args );
		}

		wp_schedule_single_event( $timestamp, self::HOOK_EXPIRE, $args );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId    Post identifier.
	 * @param int $timestamp UTC timestamp.
	 * @return void
	 */
	public function scheduleNotice( int $postId, int $timestamp ): void {
		$args = array( $postId );

		$existing = wp_next_scheduled( self::HOOK_NOTICE, $args );
		if ( false !== $existing ) {
			wp_unschedule_event( (int) $existing, self::HOOK_NOTICE, $args );
		}

		wp_schedule_single_event( $timestamp, self::HOOK_NOTICE, $args );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId Post identifier.
	 * @return void
	 */
	public function cancel( int $postId ): void {
		$args = array( $postId );

		foreach ( array( self::HOOK_EXPIRE, self::HOOK_NOTICE ) as $hook ) {
			$timestamp = wp_next_scheduled( $hook, $args );
			while ( false !== $timestamp ) {
				wp_unschedule_event( (int) $timestamp, $hook, $args );
				$timestamp = wp_next_scheduled( $hook, $args );
			}
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId Post identifier.
	 * @return int|null
	 */
	public function next( int $postId ): ?int {
		$next = wp_next_scheduled( self::HOOK_EXPIRE, array( $postId ) );

		return false === $next ? null : (int) $next;
	}
}
