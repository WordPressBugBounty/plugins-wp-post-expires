<?php
/**
 * Front end rendering of expired content.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Integration;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Settings;

/**
 * Adds the `post-expired` CSS class and the title prefix on expired content.
 *
 * This class is display only. Version 1.2.5 did the same work from the
 * `the_post` hook and also wrote to the database from there, which is the root
 * cause of the data corruption this rewrite fixes. Nothing here writes, and no
 * query is issued beyond the post meta WordPress has already primed for the
 * loop.
 */
final class FrontendDisplay {

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $repository;

	/**
	 * Plugin settings.
	 *
	 * @var Settings
	 */
	private $settings;


	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $repository Expiration repository.
	 * @param Settings             $settings   Plugin settings.
	 */
	public function __construct( ExpirationRepository $repository, Settings $settings ) {
		$this->repository = $repository;
		$this->settings   = $settings;
	}

	/**
	 * Register the display filters.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'post_class', array( $this, 'filterPostClass' ), 10, 3 );
		add_filter( 'the_title', array( $this, 'filterTheTitle' ), 10, 2 );
		add_filter( 'display_post_states', array( $this, 'filterPostStates' ), 10, 2 );
	}

	/**
	 * Append the `post-expired` class on expired content.
	 *
	 * @param string[]          $classes Existing classes.
	 * @param string[]|string   $css_class Extra classes passed to post_class().
	 * @param int|\WP_Post|null $post_id Post ID.
	 * @return string[]
	 */
	public function filterPostClass( $classes, $css_class = array(), $post_id = 0 ): array {
		$classes = is_array( $classes ) ? $classes : array();
		$id      = $this->normalisePostId( $post_id );

		if ( $id <= 0 ) {
			return $classes;
		}

		$state = $this->state( $id );

		if ( $state['expired'] && ! in_array( 'post-expired', $classes, true ) ) {
			$classes[] = 'post-expired';
		}

		return $classes;
	}

	/**
	 * Prepend the configured prefix to the title of expired content.
	 *
	 * Only applied when the stored action is ActionType::TITLE_PREFIX, and
	 * never on the post edit screens, where the raw title must stay editable.
	 *
	 * @param string            $title   Post title.
	 * @param int|\WP_Post|null $post_id Post ID.
	 * @return string
	 */
	public function filterTheTitle( $title, $post_id = 0 ): string {
		$title = is_string( $title ) ? $title : '';
		$id    = $this->normalisePostId( $post_id );

		if ( $id <= 0 || '' === $title || $this->isEditScreen() ) {
			return $title;
		}

		$state = $this->state( $id );

		if ( ! $state['expired'] || ActionType::TITLE_PREFIX !== $state['action'] ) {
			return $title;
		}

		if ( '' === $state['prefix'] ) {
			return $title;
		}

		/**
		 * Filters the prefix prepended to an expired post title.
		 *
		 * @param string $prefix  Prefix, already escaped for attribute context.
		 * @param int    $post_id Post ID.
		 */
		$prefix = (string) apply_filters( 'wppe_title_prefix', $state['prefix'], $id );

		if ( '' === $prefix ) {
			return $title;
		}

		// The expiry job already writes the prefix into the stored title; adding
		// it again here would display it twice.
		$post = get_post( $id );
		if ( $post instanceof \WP_Post && 0 === strpos( (string) $post->post_title, $prefix ) ) {
			return $title;
		}

		// 1.2.5 escaped the prefix with esc_attr() and glued it with a
		// non-breaking space. Both are preserved so themes keep the same markup.
		return esc_attr( $prefix ) . '&nbsp;' . $title;
	}

	/**
	 * Flag expired content in the admin post list.
	 *
	 * @param string[] $post_states Existing states.
	 * @param \WP_Post $post        Post object.
	 * @return string[]
	 */
	public function filterPostStates( $post_states, $post = null ): array {
		$post_states = is_array( $post_states ) ? $post_states : array();

		if ( ! $post instanceof \WP_Post ) {
			return $post_states;
		}

		$state = $this->state( (int) $post->ID );

		if ( $state['expired'] ) {
			$post_states['wppe_expired'] = __( 'Expired', 'wp-post-expires' );
		}

		return $post_states;
	}

	/**
	 * Resolve and cache the display state of a post for this request.
	 *
	 * @param int $post_id Post ID.
	 * @return array{expired: bool, action: string, prefix: string}
	 */
	private function state( int $post_id ): array {
		$state = array(
			'expired' => false,
			'action'  => '',
			'prefix'  => '',
		);

		$expiration = $this->repository->find( $post_id );

		if ( $expiration->hasDate() ) {
			$timestamp = $expiration->timestamp();
			$expired   = ( null !== $timestamp ) && $expiration->isDue( $this->now() );

			if ( $expired ) {
				$args = $expiration->args();

				$state['expired'] = true;
				$state['action']  = $expiration->action();
				$state['prefix']  = $this->resolvePrefix( $post_id, $args );
			}
		}

		return $state;
	}

	/**
	 * Resolve the title prefix for a post.
	 *
	 * @param int                  $post_id Post ID.
	 * @param array<string, mixed> $args    Stored action arguments.
	 * @return string
	 */
	private function resolvePrefix( int $post_id, array $args ): string {
		// Checked first: without stored arguments, $args holds the site default.
		if ( LegacyApi::hasEmptyPrefix( $post_id ) ) {
			return '';
		}

		if ( isset( $args['prefix'] ) && is_scalar( $args['prefix'] ) && '' !== (string) $args['prefix'] ) {
			return (string) $args['prefix'];
		}

		$legacy = LegacyApi::prefix( $post_id );

		if ( '' !== $legacy ) {
			return $legacy;
		}

		$defaults = $this->settings->get( 'default_args', array() );

		if ( is_array( $defaults ) && isset( $defaults['prefix'] ) && is_scalar( $defaults['prefix'] ) ) {
			return (string) $defaults['prefix'];
		}

		return __( 'Expired:', 'wp-post-expires' );
	}

	/**
	 * Whether we are rendering a post edit screen.
	 *
	 * @return bool
	 */
	private function isEditScreen(): bool {
		if ( ! is_admin() ) {
			return false;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';

		return in_array( $pagenow, array( 'post.php', 'post-new.php' ), true );
	}

	/**
	 * Current UTC timestamp.
	 *
	 * @return int
	 */
	private function now(): int {
		return (int) current_time( 'timestamp', true );
	}

	/**
	 * Normalise the various shapes WordPress passes as a post reference.
	 *
	 * @param int|\WP_Post|null $post_id Post reference.
	 * @return int
	 */
	private function normalisePostId( $post_id ): int {
		if ( $post_id instanceof \WP_Post ) {
			return (int) $post_id->ID;
		}

		if ( is_numeric( $post_id ) && (int) $post_id > 0 ) {
			return (int) $post_id;
		}

		$current = get_the_ID();

		return is_int( $current ) && $current > 0 ? $current : 0;
	}
}
