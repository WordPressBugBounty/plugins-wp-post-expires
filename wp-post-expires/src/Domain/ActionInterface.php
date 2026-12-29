<?php
/**
 * Contract implemented by every expiration action.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain;

/**
 * An action mutates a post once its expiration date is reached.
 *
 * Implementations MUST be idempotent: applying them twice must leave the post
 * in the same state and return a skipped Result the second time whenever the
 * target state can be detected. They MUST NOT perform capability checks; the
 * admin layer owns authorization.
 */
interface ActionInterface {

	/**
	 * Action slug, one of the ActionType constants.
	 *
	 * @return string
	 */
	public function slug(): string;

	/**
	 * Translated human label.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Apply the action to a post.
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Action arguments.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result;
}
