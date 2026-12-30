<?php
/**
 * Plugin Name:       WP Post Expires
 * Plugin URI:        https://wordpress.org/plugins/wp-post-expires/
 * Description:       Schedule an expiration date for posts, pages and custom post types, and choose what happens when the date is reached.
 * Version:           2.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            XNicON
 * Author URI:        https://xnicon.ru
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-post-expires
 * Domain Path:       /languages
 *
 * @package WPPostExpires
 */

/*
Copyright 2016-2020  XNicON  (xnicon@gmail.com)
Copyright 2026       WP Post Expires contributors

Originally written by XNicON. Maintenance of this plugin was taken over in
2026 with the author's plugin left unmaintained on WordPress.org; the original
authorship and the GPL licensing are preserved in full.

WP Post Expires is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation; either version 2 of the License, or
(at your option) any later version.

WP Post Expires is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with WP Post Expires; if not, write to the Free Software
Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA
*/

defined( 'ABSPATH' ) || exit;

/*
 * Hard guard. The plugin header already states Requires PHP, but a site that
 * updated from 1.2.5 on PHP 7.0 would otherwise fatal on the typed code below.
 */
if ( version_compare( PHP_VERSION, '7.4', '<' ) ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: %s: current PHP version. */
					__( 'WP Post Expires requires PHP 7.4 or newer. This site runs PHP %s, so the plugin stays inactive.', 'wp-post-expires' ),
					PHP_VERSION
				)
			);
			echo '</p></div>';
		}
	);

	return;
}

// With both the free and the paid copy installed, let Freemius deactivate the
// other one.
if ( function_exists( 'wppe_fs' ) ) {
	wppe_fs()->set_basename( false, __FILE__ );
} elseif ( is_readable( __DIR__ . '/freemius.php' ) && is_readable( __DIR__ . '/vendor/freemius/start.php' ) ) {
	require_once __DIR__ . '/freemius.php';
}

// A second copy of the plugin must not declare everything again.
if ( ! defined( 'WPPE_VERSION' ) ) {
	define( 'WPPE_VERSION', '2.2.0' );
	define( 'WPPE_FILE', __FILE__ );
	define( 'WPPE_PATH', plugin_dir_path( __FILE__ ) );
	define( 'WPPE_URL', plugin_dir_url( __FILE__ ) );

	/*
	* Composer autoloader when the plugin was built with `composer install`,
	* otherwise a minimal PSR-4 loader so that a plain checkout still runs.
	*/
	if ( is_readable( WPPE_PATH . 'vendor/autoload.php' ) ) {
		require_once WPPE_PATH . 'vendor/autoload.php';
	} else {
		spl_autoload_register(
			static function ( $class ) {
				$prefix = 'WPPostExpires\\';

				if ( 0 !== strpos( $class, $prefix ) ) {
					return;
				}

				$relative = substr( $class, strlen( $prefix ) );
				$path     = WPPE_PATH . 'src/' . str_replace( '\\', '/', $relative ) . '.php';

				if ( is_readable( $path ) ) {
					require_once $path;
				}
			}
		);
	}

	/*
	* Action Scheduler ships as a Composer dependency but is a library, not a
	* plugin: it has to be required explicitly. When another plugin (WooCommerce,
	* for instance) already loaded it, the function_exists() check keeps us from
	* loading a second copy.
	*/
	if ( ! function_exists( 'as_schedule_single_action' ) && is_readable( WPPE_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php' ) ) {
		require_once WPPE_PATH . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
	}

	register_activation_hook( __FILE__, array( \WPPostExpires\Activator::class, 'activate' ) );
	register_deactivation_hook( __FILE__, array( \WPPostExpires\Deactivator::class, 'deactivate' ) );

	/**
	 * Boot the plugin.
	 *
	 * Priority 20 leaves room for Action Scheduler, which other plugins load at
	 * the default priority, and for add-ons hooking `wppe_actions` earlier.
	 *
	 * @return void
	 */
	function wppe_boot() {
		\WPPostExpires\Plugin::instance()->boot();
	}
	add_action( 'plugins_loaded', 'wppe_boot', 20 );

	/**
	 * Plugin container accessor for third-party code.
	 *
	 * @return \WPPostExpires\Plugin
	 */
	function wppe() {
		return \WPPostExpires\Plugin::instance();
	}

	/**
	 * Declare the legacy facade, unless something already provided it.
	 *
	 * Runs after boot() so that the Integration layer, which owns the richer
	 * implementation, gets the first chance to declare the class. This copy is a
	 * safety net: the 1.2.5 public API must exist even on a partial install.
	 *
	 * @return void
	 */
	function wppe_register_legacy_facade() {
		if ( class_exists( 'XNPostExpires', false ) ) {
			return;
		}

		/**
		 * Backwards compatible facade for the 1.2.5 public API.
		 *
		 * Themes and snippets in the wild call these two static methods; they are
		 * kept verbatim in signature and behaviour. Everything else from the old
		 * class is gone, including the `the_post` hook that applied expirations
		 * during rendering.
		 */
		class XNPostExpires {

			/**
			 * Whether a post has expired.
			 *
			 * @param int $post_id Post identifier.
			 * @return bool
			 */
			public static function isExpired( $post_id = 0 ) {
				$post_id = (int) $post_id;

				if ( $post_id <= 0 ) {
					$post_id = (int) get_the_ID();
				}

				if ( $post_id <= 0 ) {
					return false;
				}

				$repo = wppe()->get( 'expirations' );

				if ( $repo instanceof \WPPostExpires\Repository\ExpirationRepository ) {
					if ( $repo->isExpired( $post_id ) ) {
						return true;
					}

					return $repo->find( $post_id )->isDue( time() );
				}

				return false;
			}

			/**
			 * Formatted expiration date, or the translated word "never".
			 *
			 * @param int          $post_id Post identifier.
			 * @param string|false $format  Date format; false uses the site format.
			 * @return string
			 */
			public static function dateExpiration( $post_id = 0, $format = false ) {
				$post_id = (int) $post_id;

				if ( $post_id <= 0 ) {
					$post_id = (int) get_the_ID();
				}

				$never = __( 'never', 'wp-post-expires' );

				if ( $post_id <= 0 ) {
					return $never;
				}

				$repo = wppe()->get( 'expirations' );

				if ( ! $repo instanceof \WPPostExpires\Repository\ExpirationRepository ) {
					return $never;
				}

				$expiration = $repo->find( $post_id );

				if ( ! $expiration->hasDate() ) {
					return $never;
				}

				if ( false === $format || '' === $format ) {
					$format = (string) get_option( 'date_format' );
				}

				// wp_date() renders a UTC timestamp in the site timezone and the
				// site locale; date_i18n() on a local string, as 1.2.5 did, was
				// the source of the off-by-one-day reports.
				return (string) wp_date( (string) $format, $expiration->timestamp() );
			}
		}
	}
	add_action( 'plugins_loaded', 'wppe_register_legacy_facade', 30 );
}

if ( ! function_exists( 'wppe_is_pro' ) ) {
	/**
	 * Whether premium features may run on this site.
	 *
	 * Single place the rest of the plugin asks. Use it instead of calling the
	 * Freemius SDK directly, so that the licensing platform stays swappable.
	 *
	 * @return bool
	 */
	function wppe_is_pro(): bool {
		if ( ! function_exists( 'wppe' ) ) {
			return false;
		}

		$plugin = wppe();

		return is_object( $plugin ) && method_exists( $plugin, 'license' )
			? $plugin->license()->isPro()
			: false;
	}
}
