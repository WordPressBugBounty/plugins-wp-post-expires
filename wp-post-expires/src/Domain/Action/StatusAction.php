<?php
/**
 * Move an expired post to an arbitrary registered status.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Generic status change, including statuses registered by other plugins.
 */
final class StatusAction implements ActionInterface {

	/**
	 * Statuses that WordPress registers internally and that are safe targets.
	 *
	 * @var string[]
	 */
	const CORE_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::STATUS;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Change status', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Expects a "status" key.
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		$status = isset( $args['status'] ) ? (string) $args['status'] : '';

		if ( '' === $status ) {
			return Result::failed( __( 'No target status was configured.', 'wp-post-expires' ) );
		}

		// Custom statuses registered by other plugins are accepted, which is
		// why get_post_status_object() is consulted rather than a hard list.
		if ( ! in_array( $status, self::CORE_STATUSES, true ) && null === get_post_status_object( $status ) ) {
			return Result::failed(
				sprintf(
					/* translators: %s: post status slug. */
					__( 'Unknown post status "%s".', 'wp-post-expires' ),
					$status
				)
			);
		}

		if ( $status === $post->post_status ) {
			return Result::skipped(
				sprintf(
					/* translators: %s: post status slug. */
					__( 'Post already has the status "%s".', 'wp-post-expires' ),
					$status
				)
			);
		}

		// WordPress empties the slug of a post moved to "pending" when the
		// current user cannot publish it, which is always the case under cron
		// or WP-CLI: keep the existing slug so the address survives.
		$keep_slug = static function ( $data, $postarr ) use ( $post ) {
			if ( isset( $postarr['ID'] ) && (int) $postarr['ID'] === (int) $post->ID && '' === (string) $data['post_name'] && '' !== (string) $post->post_name ) {
				$data['post_name'] = $post->post_name;
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $keep_slug, 10, 2 );

		$updated = wp_update_post(
			array(
				'ID'          => $post->ID,
				'post_status' => $status,
			),
			true
		);

		remove_filter( 'wp_insert_post_data', $keep_slug, 10 );

		if ( is_wp_error( $updated ) ) {
			return Result::failed( $updated->get_error_message() );
		}

		return Result::success(
			sprintf(
				/* translators: %s: post status slug. */
				__( 'Post status changed to "%s".', 'wp-post-expires' ),
				$status
			)
		);
	}
}
