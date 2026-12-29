<?php
/**
 * Redirect visitors of an expired post.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;
use WPPostExpires\Integration\ExpiredResponse;

/**
 * Leaves the post untouched: once it is marked as expired, ExpiredResponse
 * redirects the visitors.
 */
final class RedirectAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::REDIRECT;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Redirect visitors', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args `url` or `page`, optional `code`.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		if ( '' === ExpiredResponse::configuredUrl( $args ) ) {
			return Result::failed( __( 'No valid redirect address was provided.', 'wp-post-expires' ) );
		}

		// Page caches only learn about the change if told.
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $post->ID );
		}

		return Result::success( __( 'Visitors are now redirected.', 'wp-post-expires' ) );
	}
}
