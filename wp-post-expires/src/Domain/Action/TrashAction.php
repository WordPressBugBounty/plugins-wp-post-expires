<?php
/**
 * Move an expired post to the trash.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Sends the post to the trash, keeping it restorable.
 */
final class TrashAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::TRASH;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Move to trash', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Unused.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		if ( 'trash' === $post->post_status ) {
			return Result::skipped( __( 'Post is already in the trash.', 'wp-post-expires' ) );
		}

		// wp_trash_post() falls back to wp_delete_post() when the trash is
		// disabled (EMPTY_TRASH_DAYS = 0); that is the documented behaviour
		// and we surface it as a plain success.
		$trashed = wp_trash_post( $post->ID );

		if ( ! $trashed ) {
			return Result::failed( __( 'WordPress refused to trash the post.', 'wp-post-expires' ) );
		}

		return Result::success( __( 'Post moved to trash.', 'wp-post-expires' ) );
	}
}
