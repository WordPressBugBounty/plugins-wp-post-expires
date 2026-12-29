<?php
/**
 * Advance notice handler.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Notification;

use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Settings;

/**
 * Handles the `wppe_send_notice` task.
 *
 * A notice must go out at most once per expiration date. The `_wppe_notified_at`
 * meta is both the guard and the audit trail: when an editor moves the date
 * several times the scheduler may queue several tasks, and only the first one
 * that finds the guard empty actually sends. The guard stores the timestamp of
 * the date it was sent for, so a date moved further away correctly re-arms it.
 */
final class NoticeScheduler {

	/**
	 * Task hook name.
	 */
	const HOOK = 'wppe_send_notice';

	/**
	 * Guard meta key.
	 */
	const META_NOTIFIED = '_wppe_notified_at';

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $repository;

	/**
	 * Mailer.
	 *
	 * @var Mailer
	 */
	private $mailer;

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $repository Expiration repository.
	 * @param Mailer               $mailer     Mailer.
	 * @param Settings             $settings   Plugin settings.
	 */
	public function __construct( ExpirationRepository $repository, Mailer $mailer, Settings $settings ) {
		$this->repository = $repository;
		$this->mailer     = $mailer;
		$this->settings   = $settings;
	}

	/**
	 * Register the task callback.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'handle' ), 10, 1 );
	}

	/**
	 * Run the notice task.
	 *
	 * Action Scheduler passes the queued arguments positionally, so the
	 * callback receives either the post ID or the whole `['post_id' => int]`
	 * array depending on the queue backend. Both shapes are accepted.
	 *
	 * @param int|array<string, mixed> $args Task arguments.
	 * @return bool Whether a notice was actually sent.
	 */
	public function handle( $args = 0 ): bool {
		$post_id = $this->normalisePostId( $args );

		if ( $post_id <= 0 ) {
			return false;
		}

		if ( ! $this->mailer->isEnabled() ) {
			return false;
		}

		$before = (int) $this->settings->get( 'notify_before', 0 );

		if ( $before <= 0 ) {
			return false;
		}

		$expiration = $this->repository->find( $post_id );

		if ( ! $expiration->hasDate() ) {
			// The date was removed after the task was queued.
			delete_post_meta( $post_id, self::META_NOTIFIED );

			return false;
		}

		$timestamp = (int) $expiration->timestamp();
		$notified  = get_post_meta( $post_id, self::META_NOTIFIED, true );
		$notified  = is_numeric( $notified ) ? (int) $notified : 0;

		// Already notified for this very date: a duplicate task from an edit.
		if ( $notified > 0 && $notified === $timestamp ) {
			return false;
		}

		// The content already expired: the expiration e-mail covers it.
		if ( $expiration->isDue( (int) current_time( 'timestamp', true ) ) ) {
			return false;
		}

		$sent = $this->mailer->sendNotice( $post_id, $expiration );

		if ( ! $sent ) {
			return false;
		}

		update_post_meta( $post_id, self::META_NOTIFIED, $timestamp );

		return true;
	}

	/**
	 * Clear the guard, so a new date re-arms the notice.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function reset( int $post_id ): void {
		if ( $post_id > 0 ) {
			delete_post_meta( $post_id, self::META_NOTIFIED );
		}
	}

	/**
	 * Timestamp at which the notice for an expiration should be queued.
	 *
	 * @param int $expire_at UTC timestamp of the expiration.
	 * @return int|null Null when notices are disabled or the date is too close.
	 */
	public function noticeTimestamp( int $expire_at ): ?int {
		$before = (int) $this->settings->get( 'notify_before', 0 );

		if ( $before <= 0 || ! $this->mailer->isEnabled() ) {
			return null;
		}

		$notice_at = $expire_at - ( $before * DAY_IN_SECONDS );

		if ( $notice_at <= (int) current_time( 'timestamp', true ) ) {
			return null;
		}

		return $notice_at;
	}

	/**
	 * Accept both the positional and the associative task payload.
	 *
	 * @param mixed $args Task arguments.
	 * @return int
	 */
	private function normalisePostId( $args ): int {
		if ( is_array( $args ) ) {
			if ( isset( $args['post_id'] ) && is_numeric( $args['post_id'] ) ) {
				return (int) $args['post_id'];
			}

			$first = reset( $args );

			return is_numeric( $first ) ? (int) $first : 0;
		}

		return is_numeric( $args ) ? (int) $args : 0;
	}
}
