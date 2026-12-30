<?php
/**
 * Freemius SDK bootstrap, shipped in both packages since 2.1.0.
 *
 * The source is the paid build. scripts/build-wp-post-expires.sh generates the
 * WordPress.org package from it: premium flag off, paid-only settings and
 * src/Pro removed. In the free package the SDK runs
 * in WordPress.org-compliant mode: nothing is sent unless the site owner opts in.
 * No secret key is ever stored here.
 *
 * @package WPPostExpires
 */

defined( 'ABSPATH' ) || exit;

/**
 * Freemius instance for this plugin.
 *
 * @return Freemius
 */
function wppe_fs() {
	global $wppe_fs;

	if ( ! isset( $wppe_fs ) ) {
		require_once __DIR__ . '/vendor/freemius/start.php';

		$wppe_fs = fs_dynamic_init(
			array(
				'id'                  => '50709',
				'slug'                => 'wp-post-expires',
				'type'                => 'plugin',
				'public_key'          => 'pk_74c078567741c2e9e1c2200104f07',
				'is_premium'          => false,
				'premium_suffix'      => 'Pro',
				'has_premium_version' => true,
				'has_addons'          => false,
				'has_paid_plans'      => true,
				'is_premium_only'     => false,
				'trial'               => array(
					'days'               => 14,
					'is_require_payment' => false,
				),
				'has_affiliation'     => false,
				'is_org_compliant'    => true,
				'is_live'             => true,
				'has_feedback_form'   => true,
				'menu'                => array(
					'slug'    => 'wppe-upcoming',
					'contact' => false,
					'support' => false,
					// Freemius pricing page in the dashboard (menu "Upgrade"):
					// plans, free trial and checkout without leaving WordPress.
					'pricing' => true,
				),
			)
		);
	}

	return $wppe_fs;
}

wppe_fs();

/**
 * Data clean-up when the paid copy is deleted. Freemius refuses packages that
 * ship an uninstall.php, so the routine runs from its after_uninstall hook.
 *
 * @return void
 */
function wppe_fs_after_uninstall() {
	if ( is_readable( __DIR__ . '/src/uninstall-routine.php' ) ) {
		require_once __DIR__ . '/src/uninstall-routine.php';
		wppe_uninstall_all();
	}
}
wppe_fs()->add_action( 'after_uninstall', 'wppe_fs_after_uninstall' );

/**
 * Plugin icon on the Freemius screens (opt-in, pricing, account), bundled so
 * that nothing has to be fetched from WordPress.org.
 *
 * @return string
 */
function wppe_fs_plugin_icon() {
	return __DIR__ . '/assets/img/icon.png';
}
wppe_fs()->add_filter( 'plugin_icon', 'wppe_fs_plugin_icon' );

do_action( 'wppe_fs_loaded' );
