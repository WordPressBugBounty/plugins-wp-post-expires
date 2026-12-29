<?php
/**
 * Stick an expired post to the front page.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Adds the post to the sticky list.
 */
final class StickAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::STICK;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Stick to front page', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Unused.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		// WordPress only supports sticky entries for the "post" type; the
		// sticky_posts option is ignored for anything else.
		if ( 'post' !== $post->post_type ) {
			return Result::skipped( __( 'Only standard posts can be sticky.', 'wp-post-expires' ) );
		}

		if ( is_sticky( $post->ID ) ) {
			return Result::skipped( __( 'Post is already sticky.', 'wp-post-expires' ) );
		}

		stick_post( $post->ID );

		return Result::success( __( 'Post stuck to the front page.', 'wp-post-expires' ) );
	}
}
