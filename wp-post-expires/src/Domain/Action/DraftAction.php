<?php
/**
 * Move an expired post to the draft status.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Sets post_status to "draft".
 */
final class DraftAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::DRAFT;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Move to drafts', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Unused.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		if ( 'draft' === $post->post_status ) {
			return Result::skipped( __( 'Post is already a draft.', 'wp-post-expires' ) );
		}

		$updated = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => 'draft',
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			return Result::failed( $updated->get_error_message() );
		}

		return Result::success( __( 'Post moved to drafts.', 'wp-post-expires' ) );
	}
}
