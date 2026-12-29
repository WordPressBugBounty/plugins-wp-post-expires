<?php
/**
 * Answer "410 Gone" for an expired post.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Leaves the post untouched: once it is marked as expired, ExpiredResponse
 * answers visitors with a 410 page.
 */
final class GoneAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::GONE;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Show "no longer available" (410)', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Unused.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		// Page caches only learn about the change if told.
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post->ID );
		}

		return Result::success( __( 'Visitors now see that the content is no longer available.', 'wp-post-expires' ) );
	}
}
