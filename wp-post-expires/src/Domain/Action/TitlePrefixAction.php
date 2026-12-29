<?php
/**
 * Prepend a prefix to the title of an expired post.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;
use WPPostExpires\Integration\LegacyApi;

/**
 * Successor of the 1.2.5 "add_prefix" action.
 *
 * 1.2.5 only filtered the title at display time on `the_post`. 2.0 writes the
 * prefix into post_title once, so the change is visible everywhere (REST,
 * feeds, admin lists, search) and costs nothing on the front end.
 */
final class TitlePrefixAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::TITLE_PREFIX;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Add prefix to title', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Expects a "prefix" key.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		$prefix = isset( $args['prefix'] ) ? trim( (string) $args['prefix'] ) : '';

		// 1.2.5 allowed an empty prefix: the content only gets the expired class.
		if ( LegacyApi::hasEmptyPrefix( (int) $post->ID ) ) {
			return Result::skipped( __( 'The prefix is empty, the title was left unchanged.', 'wp-post-expires' ) );
		}

		if ( '' === $prefix ) {
			return Result::failed( __( 'No prefix was configured.', 'wp-post-expires' ) );
		}

		$title = (string) $post->post_title;

		// Idempotency guard: a replayed job must not stack "Expired: Expired: ".
		if ( 0 === strpos( $title, $prefix ) ) {
			return Result::skipped( __( 'Title already starts with the configured prefix.', 'wp-post-expires' ) );
		}

		$updated = wp_update_post(
			array(
				'ID'         => $post->ID,
				'post_title' => wp_slash( $prefix . ' ' . $title ),
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			return Result::failed( $updated->get_error_message() );
		}

		return Result::success( __( 'Prefix added to the title.', 'wp-post-expires' ) );
	}
}
