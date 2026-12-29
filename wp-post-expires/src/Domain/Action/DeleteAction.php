<?php
/**
 * Permanently delete an expired post.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Destructive action: bypasses the trash.
 */
final class DeleteAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::DELETE;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Delete permanently', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Unused.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		// The runner already loaded the post, but a concurrent request may have
		// deleted it in between. Re-read from the database before destroying
		// anything: this is the one place where a stale object is unforgiving.
		$fresh = get_post( $post->ID );

		if ( ! $fresh instanceof \WP_Post ) {
			return Result::skipped( __( 'Post no longer exists; nothing to delete.', 'wp-post-expires' ) );
		}

		$deleted = wp_delete_post( $post->ID, true );

		if ( ! $deleted ) {
			return Result::failed( __( 'WordPress refused to delete the post.', 'wp-post-expires' ) );
		}

		return Result::success( __( 'Post deleted permanently.', 'wp-post-expires' ) );
	}
}
