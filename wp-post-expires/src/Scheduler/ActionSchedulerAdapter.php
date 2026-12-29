<?php
/**
 * Action Scheduler backed scheduler.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Scheduler;

/**
 * Preferred backend: Action Scheduler survives traffic-less sites, retries
 * failed runs and keeps a queue that can be inspected from the admin.
 */
final class ActionSchedulerAdapter implements SchedulerInterface {

	const GROUP       = 'wp-post-expires';
	const HOOK_EXPIRE = 'wppe_run_expiration';
	const HOOK_NOTICE = 'wppe_send_notice';
	const META_ACTION = '_wppe_as_action_id';

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function isAvailable(): bool {
		return function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_unschedule_all_actions' )
			&& function_exists( 'as_next_scheduled_action' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId    Post identifier.
	 * @param int $timestamp UTC timestamp.
	 * @return void
	 */
	public function schedule( int $postId, int $timestamp ): void {
		if ( ! $this->isAvailable() ) {
			return;
		}

		// Clearing first keeps the queue free of duplicates when an editor
		// saves the same post several times in a row.
		as_unschedule_all_actions( self::HOOK_EXPIRE, array( 'post_id' => $postId ), self::GROUP );

		$actionId = as_schedule_single_action(
			$timestamp,
			self::HOOK_EXPIRE,
			array( 'post_id' => $postId ),
			self::GROUP
		);

		if ( is_numeric( $actionId ) && (int) $actionId > 0 ) {
			update_post_meta( $postId, self::META_ACTION, (int) $actionId );
		}
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId    Post identifier.
	 * @param int $timestamp UTC timestamp.
	 * @return void
	 */
	public function scheduleNotice( int $postId, int $timestamp ): void {
		if ( ! $this->isAvailable() ) {
			return;
		}

		as_unschedule_all_actions( self::HOOK_NOTICE, array( 'post_id' => $postId ), self::GROUP );

		as_schedule_single_action(
			$timestamp,
			self::HOOK_NOTICE,
			array( 'post_id' => $postId ),
			self::GROUP
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId Post identifier.
	 * @return void
	 */
	public function cancel( int $postId ): void {
		if ( ! $this->isAvailable() ) {
			return;
		}

		as_unschedule_all_actions( self::HOOK_EXPIRE, array( 'post_id' => $postId ), self::GROUP );
		as_unschedule_all_actions( self::HOOK_NOTICE, array( 'post_id' => $postId ), self::GROUP );

		delete_post_meta( $postId, self::META_ACTION );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $postId Post identifier.
	 * @return int|null
	 */
	public function next( int $postId ): ?int {
		if ( ! $this->isAvailable() ) {
			return null;
		}

		$next = as_next_scheduled_action( self::HOOK_EXPIRE, array( 'post_id' => $postId ), self::GROUP );

		// as_next_scheduled_action() returns true for an action due now, an
		// integer timestamp for a future one, and false when there is none.
		if ( true === $next ) {
			return time();
		}

		return is_numeric( $next ) ? (int) $next : null;
	}
}
