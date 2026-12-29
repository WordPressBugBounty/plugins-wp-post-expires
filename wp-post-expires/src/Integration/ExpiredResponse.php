<?php
/**
 * What visitors receive for content expired with "redirect" or "gone".
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Integration;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Repository\ExpirationRepository;

/**
 * Front end redirect (301/302) and "410 Gone" answers.
 *
 * The content stays published: everything happens at request time, and users
 * who can edit the content always see it as usual.
 */
final class ExpiredResponse {

	/** Longest chain of expired redirects followed to detect a loop. */
	const MAX_HOPS = 10;

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $repository Expiration repository.
	 */
	public function __construct( ExpirationRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Register the front end hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		// Before redirect_canonical (10).
		add_action( 'template_redirect', array( $this, 'handle' ), 1 );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'filterSitemapArgs' ), 10, 2 );
		add_filter( 'posts_where', array( $this, 'filterListings' ), 10, 2 );
		add_action( 'rest_api_init', array( $this, 'registerRestFilters' ) );
	}

	/**
	 * Keep an address only when it is an http(s) URL or a path of this site.
	 *
	 * @param mixed $value Raw value.
	 * @return string Empty string when unusable.
	 */
	public static function sanitizeUrl( $value ): string {
		$url = is_scalar( $value ) ? trim( (string) $value ) : '';

		// Browsers read a backslash as a slash.
		if ( '' === $url || false !== strpos( $url, '\\' ) ) {
			return '';
		}

		$relative = '/' === $url[0];

		if ( ! $relative && 1 !== preg_match( '#^https?://#i', $url ) ) {
			return '';
		}

		$url = (string) esc_url_raw( $url, array( 'http', 'https' ) );

		if ( $relative ) {
			// "//host" would leave the site.
			return 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ? $url : '';
		}

		return '' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
	}

	/**
	 * Absolute address configured in the action arguments: the chosen page when
	 * it is published, otherwise the typed address.
	 *
	 * @param array<string,mixed> $args Action arguments.
	 * @return string Empty string when there is none.
	 */
	public static function configuredUrl( array $args ): string {
		$page = isset( $args['page'] ) && is_numeric( $args['page'] ) ? (int) $args['page'] : 0;

		if ( $page > 0 && 'publish' === get_post_status( $page ) ) {
			return (string) get_permalink( $page );
		}

		$url = self::sanitizeUrl( $args['url'] ?? '' );

		if ( '' !== $url && '/' === $url[0] ) {
			return self::origin() . $url;
		}

		return $url;
	}

	/**
	 * HTTP status of a redirect.
	 *
	 * @param array<string,mixed> $args Action arguments.
	 * @return int 301 or 302.
	 */
	public static function statusCode( array $args ): int {
		return isset( $args['code'] ) && '302' === (string) $args['code'] ? 302 : 301;
	}

	/**
	 * Which special answer visitors get for a post.
	 *
	 * @param \WP_Post $post Post.
	 * @return string ActionType::REDIRECT, ActionType::GONE or an empty string.
	 */
	public function stateFor( \WP_Post $post ): string {
		if ( ! in_array( $post->post_type, $this->repository->supportedPostTypes(), true ) ) {
			return '';
		}

		if ( ! $this->repository->isExpired( (int) $post->ID ) ) {
			return '';
		}

		$expiration = $this->repository->find( (int) $post->ID );
		$action     = $expiration->action();

		if ( ! $expiration->hasDate() || ! in_array( $action, array( ActionType::REDIRECT, ActionType::GONE ), true ) ) {
			return '';
		}

		return $action;
	}

	/**
	 * Where an expired post redirects to, loops excluded.
	 *
	 * @param \WP_Post $post    Post.
	 * @param string   $current Address being requested.
	 * @return string Empty string when visitors must not be redirected.
	 */
	public function redirectTarget( \WP_Post $post, string $current = '' ): string {
		$target = self::configuredUrl( $this->repository->find( (int) $post->ID )->args() );

		if ( '' === $target || $this->loops( $post, $target, $current ) ) {
			return '';
		}

		return $target;
	}

	/**
	 * Answer the current request when it shows expired content.
	 *
	 * @return void
	 */
	public function handle(): void {
		// No is_preview() exception: anyone can add ?preview=true to an address,
		// and real previews are of drafts or by editors, both excluded below.
		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();

		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return;
		}

		if ( current_user_can( 'edit_post', (int) $post->ID ) ) {
			return;
		}

		$state = $this->stateFor( $post );

		if ( ActionType::GONE === $state ) {
			$this->gone();
		} elseif ( ActionType::REDIRECT === $state ) {
			$this->redirect( $post );
		}
	}

	/**
	 * Leave expired redirected or gone content out of the core XML sitemap.
	 *
	 * @param array<string,mixed> $args      Query arguments.
	 * @param string              $post_type Post type.
	 * @return array<string,mixed>
	 */
	public function filterSitemapArgs( $args, $post_type = '' ): array {
		$args = (array) $args;

		if ( ! in_array( (string) $post_type, $this->repository->supportedPostTypes(), true ) ) {
			return $args;
		}

		$excluded = get_posts(
			array(
				'post_type'   => (string) $post_type,
				'post_status' => 'publish',
				'numberposts' => -1,
				'fields'      => 'ids',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'meta_query'  => array(
					array(
						'key'     => ExpirationRepository::META_EXPIRED_AT,
						'compare' => 'EXISTS',
					),
					array(
						'key'     => ExpirationRepository::META_ACTION,
						'value'   => array( ActionType::REDIRECT, ActionType::GONE ),
						'compare' => 'IN',
					),
				),
			)
		);

		if ( ! empty( $excluded ) ) {
			// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
			$args['post__not_in'] = array_merge( (array) ( $args['post__not_in'] ?? array() ), $excluded );
		}

		return $args;
	}

	/**
	 * Leave expired redirected or gone content out of the home page, archives,
	 * search, feeds and REST collections. Editors keep seeing everything.
	 *
	 * @param mixed $where SQL WHERE clause.
	 * @param mixed $query Query being built.
	 * @return string
	 */
	public function filterListings( $where, $query = null ): string {
		global $wpdb;

		$where = (string) $where;

		if ( ! $query instanceof \WP_Query || $query->is_singular() || ! $this->hidesFromListings() ) {
			return $where;
		}

		return $where . $wpdb->prepare(
			" AND NOT EXISTS ( SELECT 1 FROM {$wpdb->postmeta} AS wppe_done INNER JOIN {$wpdb->postmeta} AS wppe_what ON wppe_what.post_id = wppe_done.post_id WHERE wppe_done.post_id = {$wpdb->posts}.ID AND wppe_done.meta_key = %s AND wppe_what.meta_key = %s AND wppe_what.meta_value IN ( %s, %s ) )",
			ExpirationRepository::META_EXPIRED_AT,
			ExpirationRepository::META_ACTION,
			ActionType::REDIRECT,
			ActionType::GONE
		);
	}

	/**
	 * A collection is filtered above; a single item asked by ID is answered here.
	 *
	 * @return void
	 */
	public function registerRestFilters(): void {
		foreach ( $this->repository->supportedPostTypes() as $type ) {
			add_filter( "rest_prepare_{$type}", array( $this, 'filterRestItem' ), 10, 2 );
		}
	}

	/**
	 * Replace the REST representation of gone or redirected content.
	 *
	 * @param mixed $response Response being prepared.
	 * @param mixed $post     Post.
	 * @return mixed
	 */
	public function filterRestItem( $response, $post = null ) {
		if ( ! $post instanceof \WP_Post || ! $this->hidesFromListings() || '' === $this->stateFor( $post ) ) {
			return $response;
		}

		return new \WP_REST_Response(
			array(
				'code'    => 'wppe_gone',
				'message' => __( 'Content no longer available', 'wp-post-expires' ),
			),
			410
		);
	}

	/**
	 * Whether the current visitor must not find expired content in lists.
	 *
	 * @return bool
	 */
	private function hidesFromListings(): bool {
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || current_user_can( 'edit_posts' ) ) {
			return false;
		}

		/**
		 * Filters whether gone and redirected content is left out of lists.
		 *
		 * @param bool $hide Default true.
		 */
		return (bool) apply_filters( 'wppe_hide_expired_from_listings', true );
	}

	/**
	 * Send the redirect and stop.
	 *
	 * @param \WP_Post $post Expired post.
	 * @return void
	 */
	private function redirect( \WP_Post $post ): void {
		$request = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		$target  = $this->redirectTarget( $post, '' === $request ? '' : self::origin() . $request );

		// A loop or an unusable address must not put the expired content back
		// online: answer "410 Gone" instead.
		if ( '' === $target ) {
			$this->gone();
			return;
		}

		// The external host was chosen by someone allowed to publish: allow it
		// for this redirect only.
		$host  = (string) wp_parse_url( $target, PHP_URL_HOST );
		$allow = static function ( $hosts ) use ( $host ) {
			$hosts[] = $host;

			return $hosts;
		};

		add_filter( 'allowed_redirect_hosts', $allow );

		// Without this check wp_safe_redirect() would send visitors to wp-admin.
		if ( '' !== wp_validate_redirect( $target, '' ) && wp_safe_redirect( $target, self::statusCode( $this->repository->find( (int) $post->ID )->args() ), 'WP Post Expires' ) ) {
			exit;
		}

		remove_filter( 'allowed_redirect_hosts', $allow );
		$this->gone();
	}

	/**
	 * Turn the current request into a "410 Gone" page.
	 *
	 * @return void
	 */
	private function gone(): void {
		status_header( 410 );
		nocache_headers();

		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex' );
		}

		add_filter(
			'wp_robots',
			static function ( $robots ) {
				$robots['noindex'] = true;

				return $robots;
			}
		);
		add_filter(
			'pre_get_document_title',
			static function () {
				return __( 'Content no longer available', 'wp-post-expires' );
			},
			99
		);

		// Nothing in the page head should point back to the removed content.
		remove_action( 'wp_head', 'rel_canonical' );
		remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
		remove_action( 'wp_head', 'wp_oembed_add_discovery_links' );
		remove_action( 'wp_head', 'rest_output_link_wp_head', 10 );

		add_filter( 'template_include', array( $this, 'goneTemplate' ), 99 );
	}

	/**
	 * Template of the "410 Gone" page. A theme can provide its own `410.php`.
	 *
	 * @return string
	 */
	public function goneTemplate(): string {
		$theme = locate_template( '410.php' );

		return '' !== $theme ? $theme : __DIR__ . '/templates/gone.php';
	}

	/**
	 * Whether following the target would come back to an address already seen.
	 *
	 * @param \WP_Post $post    Expired post.
	 * @param string   $target  Where it redirects to.
	 * @param string   $current Address being requested.
	 * @return bool
	 */
	private function loops( \WP_Post $post, string $target, string $current ): bool {
		$seen_urls = array( self::comparable( (string) get_permalink( $post ) ) );
		$seen_ids  = array( (int) $post->ID );
		$home_host = self::host( home_url() );

		if ( '' !== $current ) {
			$seen_urls[] = self::comparable( $current );
		}

		for ( $hop = 0; $hop < self::MAX_HOPS; $hop++ ) {
			if ( in_array( self::comparable( $target ), $seen_urls, true ) ) {
				return true;
			}

			$id = self::host( $target ) === $home_host ? url_to_postid( $target ) : 0;

			if ( 0 === $id ) {
				return false;
			}

			if ( in_array( $id, $seen_ids, true ) ) {
				return true;
			}

			$next = get_post( $id );

			if ( ! $next instanceof \WP_Post || ActionType::REDIRECT !== $this->stateFor( $next ) ) {
				return false;
			}

			$seen_urls[] = self::comparable( $target );
			$seen_ids[]  = $id;
			$target      = self::configuredUrl( $this->repository->find( $id )->args() );

			if ( '' === $target ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Scheme, host and port of the site.
	 *
	 * @return string
	 */
	private static function origin(): string {
		$parts = (array) wp_parse_url( home_url() );
		$port  = isset( $parts['port'] ) ? ':' . $parts['port'] : '';

		return ( $parts['scheme'] ?? 'http' ) . '://' . ( $parts['host'] ?? '' ) . $port;
	}

	/**
	 * Host of a URL, ignoring case and a leading "www.".
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function host( string $url ): string {
		return (string) preg_replace( '#^www\.#', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
	}

	/**
	 * URL reduced to what distinguishes two pages.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function comparable( string $url ): string {
		$path  = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return self::host( $url ) . rtrim( $path, '/' ) . '?' . $query;
	}
}
