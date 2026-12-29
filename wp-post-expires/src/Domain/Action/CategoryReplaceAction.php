<?php
/**
 * Replace every term of a taxonomy on an expired post.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Domain\Action;

use WPPostExpires\Domain\ActionInterface;
use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Result;

/**
 * Overwrites the term set with the configured one.
 */
final class CategoryReplaceAction implements ActionInterface {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function slug(): string {
		return ActionType::CATEGORY_REPLACE;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Replace categories', 'wp-post-expires' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param \WP_Post            $post Post to act on.
	 * @param array<string,mixed> $args Expects "terms" and optionally "taxonomy".
	 * @return Result
	 */
	public function apply( \WP_Post $post, array $args ): Result {
		$taxonomy = isset( $args['taxonomy'] ) ? (string) $args['taxonomy'] : 'category';

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return Result::failed(
				sprintf(
					/* translators: %s: taxonomy slug. */
					__( 'Unknown taxonomy "%s".', 'wp-post-expires' ),
					$taxonomy
				)
			);
		}

		$wanted = $this->resolveTerms( isset( $args['terms'] ) ? $args['terms'] : array(), $taxonomy );

		if ( empty( $wanted ) ) {
			return Result::failed( __( 'No valid term was configured for this action.', 'wp-post-expires' ) );
		}

		$current = wp_get_object_terms( $post->ID, $taxonomy, array( 'fields' => 'ids' ) );
		$current = is_wp_error( $current ) ? array() : array_map( 'intval', $current );

		sort( $current );
		$target = $wanted;
		sort( $target );

		if ( $current === $target ) {
			return Result::skipped( __( 'The post already carries exactly the configured terms.', 'wp-post-expires' ) );
		}

		// append = false: this action is defined as a full replacement.
		$set = wp_set_object_terms( $post->ID, $wanted, $taxonomy, false );

		if ( is_wp_error( $set ) ) {
			return Result::failed( $set->get_error_message() );
		}

		return Result::success(
			sprintf(
				/* translators: %d: number of terms. */
				_n( 'Terms replaced with %d term.', 'Terms replaced with %d terms.', count( $wanted ), 'wp-post-expires' ),
				count( $wanted )
			)
		);
	}

	/**
	 * Turn a loose list of term identifiers, slugs or names into term IDs.
	 *
	 * @param mixed  $raw      Raw argument value.
	 * @param string $taxonomy Taxonomy slug.
	 * @return int[]
	 */
	private function resolveTerms( $raw, string $taxonomy ): array {
		if ( is_string( $raw ) ) {
			$raw = explode( ',', $raw );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array();

		foreach ( $raw as $candidate ) {
			if ( is_int( $candidate ) || ( is_string( $candidate ) && ctype_digit( trim( $candidate ) ) ) ) {
				$term = get_term( (int) $candidate, $taxonomy );
			} else {
				$term = get_term_by( 'slug', trim( (string) $candidate ), $taxonomy );
				if ( ! $term instanceof \WP_Term ) {
					$term = get_term_by( 'name', trim( (string) $candidate ), $taxonomy );
				}
			}

			if ( $term instanceof \WP_Term ) {
				$ids[] = (int) $term->term_id;
			}
		}

		return array_values( array_unique( $ids ) );
	}
}
