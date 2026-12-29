<?php
/**
 * Turn an expired post private.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Sets post_status to "private".
 */
final class PrivateAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::PRIVATE_STATUS;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Make private', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Unused.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		if ( 'private' === $post->post_status ) {
			return Result::skipped( __( 'Post is already private.', 'wp-post-expires' ) );
		}

		if ( in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft' ), true ) ) {
			return Result::skipped( __( 'Post is not published, nothing was changed.', 'wp-post-expires' ) );
		}

		$updated = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => 'private',
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			return Result::failed( $updated->get_error_message() );
		}

		return Result::success( __( 'Post is now private.', 'wp-post-expires' ) );
	}
}
