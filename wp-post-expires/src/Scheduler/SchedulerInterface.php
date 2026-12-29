<?php
/**
 * Scheduling backend contract.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Scheduler;

/**
 * Abstraction over Action Scheduler and WP-Cron.
 *
 * Every timestamp exchanged with a scheduler is a UTC Unix timestamp.
 * Implementations dispatch to the `wppe_run_expiration` and `wppe_send_notice`
 * hooks, both of which receive a single integer post ID.
 */
interface SchedulerInterface {

	/**
	 * Queue the expiration job for a post, replacing any pending one.
	 *
	 * @param int $postId    Post identifier.
	 * @param int $timestamp UTC timestamp.
	 * @return void
	 */
	public function schedule( int $postId, int $timestamp ): void;

	/**
	 * Queue the advance-notice job for a post.
	 *
	 * @param int $postId    Post identifier.
	 * @param int $timestamp UTC timestamp.
	 * @return void
	 */
	public function scheduleNotice( int $postId, int $timestamp ): void;

	/**
	 * Cancel every pending job for a post, expiration and notice alike.
	 *
	 * @param int $postId Post identifier.
	 * @return void
	 */
	public function cancel( int $postId ): void;

	/**
	 * Timestamp of the next pending expiration job, null when there is none.
	 *
	 * @param int $postId Post identifier.
	 * @return int|null
	 */
	public function next( int $postId ): ?int;

	/**
	 * Whether this backend can be used on the current installation.
	 *
	 * @return bool
	 */
	public function isAvailable(): bool;
}
