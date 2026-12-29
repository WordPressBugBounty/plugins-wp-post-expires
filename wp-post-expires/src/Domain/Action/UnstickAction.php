<?php
/**
 * Unstick an expired post from the front page.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Removes the post from the sticky list. The common "featured until" case.
 */
final class UnstickAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::UNSTICK;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Unstick from front page', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Unused.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		if ( 'post' !== $post->post_type ) {
			return Result::skipped( __( 'Only standard posts can be sticky.', 'wp-post-expires' ) );
		}

		if ( ! is_sticky( $post->ID ) ) {
			return Result::skipped( __( 'Post is not sticky.', 'wp-post-expires' ) );
		}

		unstick_post( $post->ID );

		return Result::success( __( 'Post removed from the front page.', 'wp-post-expires' ) );
	}
}
