<?php
/**
 * Admin scripts and styles.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Settings;

/**
 * Registers and conditionally enqueues the admin assets.
 *
 * Nothing is ever loaded on the front end, and every file is served from the
 * plugin directory: no remote resource is used anywhere.
 */
final class AdminAssets {

	/** Stylesheet handle. */
	const STYLE = 'wppe-admin';

	/** Block editor script handle. */
	const SCRIPT_EDITOR = 'wppe-editor';

	/** Classic editor script handle. */
	const SCRIPT_CLASSIC = 'wppe-classic';

	/** Quick edit script handle. */
	const SCRIPT_QUICK_EDIT = 'wppe-quick-edit';

	/** Bulk edit script handle. */
	const SCRIPT_BULK_EDIT = 'wppe-bulk-edit';

	/** Shared date helpers handle. */
	const SCRIPT_SHARED = 'wppe-shared';

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Expiration repository.
	 *
	 * @var ExpirationRepository
	 */
	private $expirations;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings    Settings service.
	 * @param ExpirationRepository $expirations Expiration repository.
	 */
	public function __construct( Settings $settings, ExpirationRepository $expirations ) {
		$this->settings    = $settings;
		$this->expirations = $expirations;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Alias of {@see AdminAssets::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Enqueue what the current screen needs, and nothing else.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue( $hook ): void {
		wp_register_script( self::SCRIPT_SHARED, $this->url( 'assets/js/shared.js' ), array(), $this->version(), true );

		$hook   = (string) $hook;
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		$plugin_hooks = array_filter(
			array(
				UpcomingPage::$hook,
				LogPage::$hook,
				SettingsPage::$hook,
			)
		);

		// Every screen of the plugin menu (Pro screens included) shares the header styles.
		if ( in_array( $hook, $plugin_hooks, true ) || false !== strpos( $hook, '_page_wppe-' ) || 'toplevel_page_' . UpcomingPage::SLUG === $hook ) {
			$this->enqueueStyle();

			// Confirmation of the destructive row actions lives in this file.
			wp_enqueue_script(
				self::SCRIPT_BULK_EDIT,
				$this->url( 'assets/js/bulk-edit.js' ),
				array(),
				$this->version(),
				true
			);

			$this->attachData( self::SCRIPT_BULK_EDIT );
			$this->setTranslations( self::SCRIPT_BULK_EDIT );

			return;
		}

		if ( ! $screen instanceof \WP_Screen ) {
			return;
		}

		$post_type = (string) $screen->post_type;

		if ( ! in_array( $post_type, $this->expirations->supportedPostTypes(), true ) ) {
			return;
		}

		if ( 'post.php' === $hook || 'post-new.php' === $hook ) {
			$this->enqueueStyle();

			if ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
				$this->enqueueEditor();
			} else {
				$this->enqueueClassic();
			}

			return;
		}

		if ( 'edit.php' === $hook ) {
			$this->enqueueStyle();
			$this->enqueueListScripts();
		}
	}

	/**
	 * Enqueue the shared stylesheet.
	 *
	 * @return void
	 */
	private function enqueueStyle(): void {
		wp_enqueue_style(
			self::STYLE,
			$this->url( 'assets/css/admin.css' ),
			array(),
			$this->version()
		);
	}

	/**
	 * Enqueue the block editor panel.
	 *
	 * @return void
	 */
	private function enqueueEditor(): void {
		wp_enqueue_script(
			self::SCRIPT_EDITOR,
			$this->url( 'assets/js/editor.js' ),
			array(
				self::SCRIPT_SHARED,
				'wp-plugins',
				'wp-edit-post',
				'wp-element',
				'wp-components',
				'wp-data',
				'wp-core-data',
				'wp-i18n',
			),
			$this->version(),
			true
		);

		$this->attachData( self::SCRIPT_SHARED );
	}

	/**
	 * Enqueue the classic editor script.
	 *
	 * @return void
	 */
	private function enqueueClassic(): void {
		wp_enqueue_script(
			self::SCRIPT_CLASSIC,
			$this->url( 'assets/js/classic.js' ),
			array( self::SCRIPT_SHARED ),
			$this->version(),
			true
		);

		$this->attachData( self::SCRIPT_SHARED );
	}

	/**
	 * Enqueue the quick edit and bulk edit scripts.
	 *
	 * @return void
	 */
	private function enqueueListScripts(): void {
		wp_enqueue_script(
			self::SCRIPT_QUICK_EDIT,
			$this->url( 'assets/js/quick-edit.js' ),
			array( 'jquery', 'inline-edit-post' ),
			$this->version(),
			true
		);

		wp_enqueue_script(
			self::SCRIPT_BULK_EDIT,
			$this->url( 'assets/js/bulk-edit.js' ),
			array(),
			$this->version(),
			true
		);

		$this->attachData( self::SCRIPT_QUICK_EDIT );
		$this->setTranslations( self::SCRIPT_QUICK_EDIT );
		$this->setTranslations( self::SCRIPT_BULK_EDIT );
	}

	/**
	 * Expose the shared configuration object to a script.
	 *
	 * @param string $handle Script handle.
	 * @return void
	 */
	private function attachData( string $handle ): void {
		$data = array(
			'actions'       => MetaBox::actionLabels(),
			'actionArgs'    => MetaBox::actionArgsMap(),
			'argFields'     => MetaBox::argDefinitions(),
			'defaultAction' => (string) $this->settings->get( 'default_action', ActionType::DRAFT ),
			'timezone'      => MetaBox::timezoneLabel(),
			'postTypes'     => array_values( $this->expirations->supportedPostTypes() ),
			'column'        => PostListColumn::COLUMN,
			'groups'        => Presenter::groupActions( MetaBox::actionLabels() ),
			'sentences'     => Presenter::sentences(),
			'icons'         => self::icons(),
			'siteNow'       => MetaBox::utcToWire( time() ),
			'locale'        => str_replace( '_', '-', (string) get_user_locale() ),
			'strings'       => self::strings(),
		);

		wp_add_inline_script(
			$handle,
			'window.wppeAdmin = window.wppeAdmin || ' . wp_json_encode( $data ) . ';',
			'before'
		);
	}

	/**
	 * Dashicon of every registered action.
	 *
	 * @return array<string,string>
	 */
	private static function icons(): array {
		$icons = array();

		foreach ( array_keys( MetaBox::actionLabels() ) as $slug ) {
			$icons[ (string) $slug ] = Presenter::actionIcon( (string) $slug );
		}

		return $icons;
	}

	/**
	 * Strings of the editor scripts, translated by PHP so that no JSON
	 * translation file is required.
	 *
	 * @return array<string,string>
	 */
	public static function strings(): array {
		return array(
			'panel'          => __( 'Expiration', 'wp-post-expires' ),
			'date'           => __( 'Expires on', 'wp-post-expires' ),
			/* translators: %s: site time zone name. */
			'timezone'       => sprintf( __( 'Site time zone: %s.', 'wp-post-expires' ), MetaBox::timezoneLabel() ),
			'action'         => __( 'When the date is reached', 'wp-post-expires' ),
			'shortcuts'      => __( 'Date shortcuts', 'wp-post-expires' ),
			'shortcut_week'  => __( 'In 1 week', 'wp-post-expires' ),
			'shortcut_month' => __( 'In 1 month', 'wp-post-expires' ),
			'shortcut_eom'   => __( 'End of month', 'wp-post-expires' ),
			'remove'         => __( 'Remove the date', 'wp-post-expires' ),
			'none'           => __( 'No expiration date: this content stays online as it is.', 'wp-post-expires' ),
			'never'          => __( 'Never', 'wp-post-expires' ),
			'expires'        => __( 'Expires', 'wp-post-expires' ),
			'past'           => __( 'This date is in the past: if the expiration has not run yet, it will run as soon as you save.', 'wp-post-expires' ),
			'past_short'     => __( 'Date passed', 'wp-post-expires' ),
			/* translators: 1: what will happen, such as "This content will be moved to drafts". 2: date and time. */
			'summary'        => __( '%1$s on %2$s.', 'wp-post-expires' ),
			/* translators: %s: name of the expiration action. */
			'generic'        => __( 'This content will get the action "%s"', 'wp-post-expires' ),
		);
	}

	/**
	 * Wire the JavaScript translations of a handle.
	 *
	 * @param string $handle Script handle.
	 * @return void
	 */
	private function setTranslations( string $handle ): void {
		if ( ! function_exists( 'wp_set_script_translations' ) ) {
			return;
		}

		wp_set_script_translations( $handle, 'wp-post-expires', $this->path( 'languages' ) );
	}

	/**
	 * Absolute URL of a plugin file.
	 *
	 * @param string $relative Relative path.
	 * @return string
	 */
	private function url( string $relative ): string {
		if ( defined( 'WPPE_URL' ) ) {
			return rtrim( (string) constant( 'WPPE_URL' ), '/' ) . '/' . ltrim( $relative, '/' );
		}

		return plugins_url( $relative, dirname( __DIR__, 2 ) . '/wp-post-expires.php' );
	}

	/**
	 * Absolute path of a plugin directory.
	 *
	 * @param string $relative Relative path.
	 * @return string
	 */
	private function path( string $relative ): string {
		if ( defined( 'WPPE_PATH' ) ) {
			return rtrim( (string) constant( 'WPPE_PATH' ), '/' ) . '/' . ltrim( $relative, '/' );
		}

		return dirname( __DIR__, 2 ) . '/' . ltrim( $relative, '/' );
	}

	/**
	 * Asset version used for cache busting.
	 *
	 * @return string
	 */
	private function version(): string {
		return defined( 'WPPE_VERSION' ) ? (string) constant( 'WPPE_VERSION' ) : '2.0.0';
	}
}
