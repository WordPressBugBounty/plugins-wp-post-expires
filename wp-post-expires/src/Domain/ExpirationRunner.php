<?php
/**
 * Executes a due expiration.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain;

use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Repository\LogRepository;

/**
 * The single entry point that applies an expiration to a post.
 *
 * run() is idempotent by contract: it may be called any number of times, from
 * the scheduler, from WP-CLI or from a manual admin action, and will only ever
 * apply the configured action once.
 */
final class ExpirationRunner {

	/**
	 * Expiration storage.
	 *
	 * @var ExpirationRepository
	 */
	private $repo;

	/**
	 * Action catalogue.
	 *
	 * @var ActionRegistry
	 */
	private $registry;

	/**
	 * Log storage.
	 *
	 * @var LogRepository
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $repo     Expiration storage.
	 * @param ActionRegistry       $registry Action catalogue.
	 * @param LogRepository        $log      Log storage.
	 */
	public function __construct( ExpirationRepository $repo, ActionRegistry $registry, LogRepository $log ) {
		$this->repo     = $repo;
		$this->registry = $registry;
		$this->log      = $log;
	}

	/**
	 * Apply the expiration configured for a post.
	 *
	 * Execution order is part of the public contract:
	 *   guards -> `wppe_should_expire` -> `wppe_before_expire` -> apply
	 *   -> `_wppe_expired_at` -> log -> `wppe_after_expire`.
	 *
	 * @param int $postId Post identifier.
	 * @return Result
	 */
	public function run( int $postId ): Result {
		$expiration = $this->repo->find( $postId );

		// Guard 1: the post may have been deleted since the job was queued.
		$post = get_post( $postId );
		if ( ! $post instanceof \WP_Post ) {
			return $this->finish( $postId, $expiration, Result::skipped( __( 'Post no longer exists.', 'wp-post-expires' ) ), false );
		}

		// Guard 2: `_wppe_expired_at` is the idempotency marker. Its presence
		// means a previous run already applied the action successfully.
		if ( $this->repo->isExpired( $postId ) ) {
			return $this->finish( $postId, $expiration, Result::skipped( __( 'Expiration was already applied to this post.', 'wp-post-expires' ) ), false );
		}

		// Guard 3: nothing scheduled any more (the editor cleared the date
		// after the job was queued).
		if ( ! $expiration->hasDate() ) {
			return $this->finish( $postId, $expiration, Result::skipped( __( 'No expiration date is set for this post.', 'wp-post-expires' ) ), false );
		}

		// Guard 4: never act ahead of time, whatever woke us up.
		if ( ! $expiration->isDue( time() ) ) {
			return $this->finish( $postId, $expiration, Result::skipped( __( 'Expiration date has not been reached yet.', 'wp-post-expires' ) ), false );
		}

		// A trashed post was removed on purpose: moving it to draft or private
		// would bring it back. Only a permanent deletion still makes sense.
		if ( 'trash' === ( $post->post_status ?? '' ) && ! in_array( $expiration->action(), array( ActionType::TRASH, ActionType::DELETE ), true ) ) {
			return $this->finish( $postId, $expiration, Result::skipped( __( 'Post is in the trash, nothing was changed.', 'wp-post-expires' ) ), true );
		}

		$action = $this->registry->get( $expiration->action() );
		if ( null === $action ) {
			return $this->finish(
				$postId,
				$expiration,
				Result::failed(
					sprintf(
						/* translators: %s: action slug. */
						__( 'Unknown expiration action "%s".', 'wp-post-expires' ),
						$expiration->action()
					)
				),
				false
			);
		}

		/**
		 * Filters whether the expiration should actually run.
		 *
		 * @param bool $should  Whether to proceed.
		 * @param int  $post_id Post identifier.
		 */
		$should = (bool) apply_filters( 'wppe_should_expire', true, $postId );
		if ( ! $should ) {
			return $this->finish( $postId, $expiration, Result::skipped( __( 'Expiration was cancelled by the wppe_should_expire filter.', 'wp-post-expires' ) ), false );
		}

		/**
		 * Fires right before the action is applied.
		 *
		 * @param int        $post_id    Post identifier.
		 * @param Expiration $expiration Expiration being applied.
		 */
		do_action( 'wppe_before_expire', $postId, $expiration );

		// The job runs without a logged-in user, so WordPress would "clean" the
		// content on re-save and silently strip iframes, embeds and scripts that
		// an authorised editor had put there. Only the status or title changes,
		// so the content filters are lifted for the duration of the action.
		$kses = function_exists( 'has_filter' ) && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			kses_remove_filters();
		}

		try {
			$result = $action->apply( $post, $expiration->args() );
		} catch ( \Throwable $e ) {
			// An action implemented by a third party must never take the whole
			// queue down; the failure is logged and the job can be retried.
			$result = Result::failed( $e->getMessage() );
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}

		// A failure leaves `_wppe_expired_at` unset on purpose, so the job can
		// be rescheduled. A skip issued by the action itself still marks the
		// post as handled: the post is already in the target state.
		$mark = Result::FAILED !== $result->status();

		return $this->finish( $postId, $expiration, $result, $mark );
	}

	/**
	 * Common tail: persist the marker, write the log, fire the after hook.
	 *
	 * @param int        $postId     Post identifier.
	 * @param Expiration $expiration Expiration involved.
	 * @param Result     $result     Outcome.
	 * @param bool       $mark       Whether to write `_wppe_expired_at`.
	 * @return Result
	 */
	private function finish( int $postId, Expiration $expiration, Result $result, bool $mark ): Result {
		$now = time();

		// get_post() is re-checked because DeleteAction may have just removed
		// the row; writing meta for a missing post would create an orphan.
		if ( $mark && get_post( $postId ) instanceof \WP_Post ) {
			$this->repo->markExpired( $postId, $now );
		}

		$this->log->record( $postId, $expiration->timestamp(), $expiration->action(), $result );

		/**
		 * Fires once the expiration attempt is complete, successful or not.
		 *
		 * @param int    $post_id Post identifier.
		 * @param Result $result  Outcome.
		 */
		do_action( 'wppe_after_expire', $postId, $result );

		return $result;
	}
}
