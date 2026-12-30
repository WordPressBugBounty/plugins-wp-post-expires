<?php
/**
 * Settings sub page.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Settings;

/**
 * "Expirations > Settings" screen, built on the WordPress Settings API.
 */
final class SettingsPage {

	/** Page slug. */
	const SLUG = 'wppe-settings';

	/** Settings group. */
	const GROUP = 'wppe_settings';

	/** Option name, shared with the Settings service. */
	const OPTION = '_wppe_settings';

	/** Capability required. */
	const CAPABILITY = 'manage_options';

	/**
	 * Screen hook suffix, filled in once the menu is registered.
	 *
	 * @var string
	 */
	public static $hook = '';

	/**
	 * Settings service.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings service.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'registerMenu' ), 11 );
		add_action( 'admin_init', array( $this, 'registerSettings' ) );
	}

	/**
	 * Alias of {@see SettingsPage::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Add the sub menu entry.
	 *
	 * @return void
	 */
	public function registerMenu(): void {
		$hook = add_submenu_page(
			UpcomingPage::SLUG,
			__( 'Expiration settings', 'wp-post-expires' ),
			__( 'Settings', 'wp-post-expires' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);

		self::$hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Register the option, the sections and the fields.
	 *
	 * @return void
	 */
	public function registerSettings(): void {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);

		add_settings_section(
			'wppe_content',
			__( 'What can expire', 'wp-post-expires' ),
			array( $this, 'renderContentIntro' ),
			self::SLUG
		);

		add_settings_field(
			'wppe_post_types',
			__( 'Content types', 'wp-post-expires' ),
			array( $this, 'fieldPostTypes' ),
			self::SLUG,
			'wppe_content',
			array( 'label_for' => 'wppe-post-types' )
		);

		add_settings_field(
			'wppe_default_action',
			__( 'Default action', 'wp-post-expires' ),
			array( $this, 'fieldDefaultAction' ),
			self::SLUG,
			'wppe_content',
			array( 'label_for' => 'wppe-default-action' )
		);

		add_settings_section(
			'wppe_notifications',
			__( 'E-mail reminders', 'wp-post-expires' ),
			array( $this, 'renderNotificationsIntro' ),
			self::SLUG
		);

		add_settings_field(
			'wppe_notify_enabled',
			__( 'Reminders', 'wp-post-expires' ),
			array( $this, 'fieldNotifyEnabled' ),
			self::SLUG,
			'wppe_notifications',
			array( 'label_for' => 'wppe-notify-enabled' )
		);

		add_settings_field(
			'wppe_notify_before',
			__( 'When', 'wp-post-expires' ),
			array( $this, 'fieldNotifyBefore' ),
			self::SLUG,
			'wppe_notifications',
			array(
				'label_for' => 'wppe-notify-before',
				'class'     => 'wppe-notify-dependent',
			)
		);

		add_settings_field(
			'wppe_notify_roles',
			__( 'Recipients', 'wp-post-expires' ),
			array( $this, 'fieldNotifyRoles' ),
			self::SLUG,
			'wppe_notifications',
			array(
				'label_for' => 'wppe-notify-roles',
				'class'     => 'wppe-notify-dependent',
			)
		);

		add_settings_field(
			'wppe_notify_emails',
			__( 'Other addresses', 'wp-post-expires' ),
			array( $this, 'fieldNotifyEmails' ),
			self::SLUG,
			'wppe_notifications',
			array(
				'label_for' => 'wppe-notify-emails',
				'class'     => 'wppe-notify-dependent',
			)
		);

		add_settings_section(
			'wppe_log',
			__( 'History', 'wp-post-expires' ),
			array( $this, 'renderLogIntro' ),
			self::SLUG
		);

		add_settings_field(
			'wppe_log_retention',
			__( 'Keep the log for', 'wp-post-expires' ),
			array( $this, 'fieldLogRetention' ),
			self::SLUG,
			'wppe_log',
			array( 'label_for' => 'wppe-log-retention' )
		);
	}

	/**
	 * Render the page.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		Onboarding::markSettingsSeen();

		Layout::open( self::SLUG, __( 'Settings', 'wp-post-expires' ), __( 'Choose what can expire, the default behaviour and the e-mail reminders.', 'wp-post-expires' ) );
		settings_errors();
		?>
		<form method="post" action="options.php" class="wppe-settings-form">
			<?php
			settings_fields( self::GROUP );
			self::renderSections( self::SLUG );
			?>
			<div class="wppe-settings-actions">
				<?php submit_button( __( 'Save settings', 'wp-post-expires' ), 'primary', 'submit', false ); ?>
			</div>
		</form>
		<?php
		do_action( 'wppe_screen_footer', self::SLUG );
		Layout::close();
	}

	/**
	 * Print the registered sections of a page as cards.
	 *
	 * Same output as do_settings_sections(), each section wrapped in a card
	 * with a stable anchor (#wppe-section-{id}).
	 *
	 * @param string $page Settings page slug.
	 * @return void
	 */
	public static function renderSections( string $page ): void {
		global $wp_settings_sections, $wp_settings_fields;

		if ( ! isset( $wp_settings_sections[ $page ] ) ) {
			return;
		}

		foreach ( (array) $wp_settings_sections[ $page ] as $section ) {
			$id = (string) $section['id'];
			?>
			<section class="wppe-card wppe-settings-card" id="<?php echo esc_attr( 'wppe-section-' . $id ); ?>" aria-labelledby="<?php echo esc_attr( 'wppe-section-title-' . $id ); ?>">
				<?php if ( ! empty( $section['title'] ) ) : ?>
					<h2 class="wppe-card__title" id="<?php echo esc_attr( 'wppe-section-title-' . $id ); ?>"><?php echo esc_html( (string) $section['title'] ); ?></h2>
				<?php endif; ?>
				<?php
				if ( ! empty( $section['callback'] ) && is_callable( $section['callback'] ) ) {
					call_user_func( $section['callback'], $section );
				}

				if ( isset( $wp_settings_fields[ $page ][ $id ] ) ) {
					echo '<table class="form-table" role="presentation">';
					do_settings_fields( $page, $id );
					echo '</table>';
				}
				?>
			</section>
			<?php
		}
	}

	/**
	 * Content section description.
	 *
	 * @return void
	 */
	public function renderContentIntro(): void {
		echo '<p class="description">' . esc_html__( 'Only the content types ticked here show the Expiration panel in the editor and the Expires column in the list.', 'wp-post-expires' ) . '</p>';
	}

	/**
	 * Notifications section description.
	 *
	 * @return void
	 */
	public function renderNotificationsIntro(): void {
		echo '<p class="description">' . esc_html__( 'Get an e-mail a few days before content expires, so that nothing disappears by surprise.', 'wp-post-expires' ) . '</p>';
	}

	/**
	 * Log section description.
	 *
	 * @return void
	 */
	public function renderLogIntro(): void {
		echo '<p class="description">' . esc_html__( 'Every expiration that runs is written to the log. Older entries are deleted automatically.', 'wp-post-expires' ) . '</p>';
	}

	/**
	 * Post types field.
	 *
	 * @return void
	 */
	public function fieldPostTypes(): void {
		$selected = (array) $this->settings->get( 'post_types', array() );
		$first    = true;

		echo '<fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Post types', 'wp-post-expires' ) . '</legend>';

		foreach ( self::availablePostTypes() as $slug => $label ) {
			$id = 'wppe-post-type-' . $slug;
			printf(
				'<label class="wppe-checkbox" for="%1$s"><input type="checkbox" id="%1$s" name="%2$s[post_types][%3$s]" value="1" %4$s /> %5$s</label>',
				esc_attr( $first ? 'wppe-post-types' : $id ),
				esc_attr( self::OPTION ),
				esc_attr( $slug ),
				checked( ! empty( $selected[ $slug ] ), true, false ),
				esc_html( $label )
			);
			$first = false;
		}

		echo '</fieldset>';
	}

	/**
	 * Default action field.
	 *
	 * @return void
	 */
	public function fieldDefaultAction(): void {
		$current = (string) $this->settings->get( 'default_action', ActionType::DRAFT );

		echo '<select id="wppe-default-action" name="' . esc_attr( self::OPTION ) . '[default_action]" aria-describedby="wppe-default-action-help">';
		Layout::actionOptions( $current );
		echo '</select>';
		echo '<p class="description" id="wppe-default-action-help">' . esc_html__( 'Pre-selected each time you set a date. You can still choose another action for each item.', 'wp-post-expires' ) . '</p>';
	}

	/**
	 * Notification toggle.
	 *
	 * @return void
	 */
	public function fieldNotifyEnabled(): void {
		printf(
			'<label for="wppe-notify-enabled"><input type="checkbox" id="wppe-notify-enabled" name="%1$s[notify_enabled]" value="1" %2$s /> %3$s</label>',
			esc_attr( self::OPTION ),
			checked( (bool) $this->settings->get( 'notify_enabled', false ), true, false ),
			esc_html__( 'Send an e-mail reminder before content expires', 'wp-post-expires' )
		);
	}

	/**
	 * Advance notice field.
	 *
	 * @return void
	 */
	public function fieldNotifyBefore(): void {
		printf(
			'<input type="number" id="wppe-notify-before" name="%1$s[notify_before]" value="%2$d" min="0" max="365" step="1" class="small-text" aria-describedby="wppe-notify-before-help" /> <span class="description" id="wppe-notify-before-help">%3$s</span>',
			esc_attr( self::OPTION ),
			(int) $this->settings->get( 'notify_before', 0 ),
			esc_html__( 'days before the expiration date. With 0, no reminder is sent.', 'wp-post-expires' )
		);
	}

	/**
	 * Recipients field.
	 *
	 * @return void
	 */
	public function fieldNotifyRoles(): void {
		$selected = array_map( 'strval', (array) $this->settings->get( 'notify_roles', array( 'author' ) ) );
		$choices  = array(
			'author' => __( 'The author of the content', 'wp-post-expires' ),
			'admin'  => __( 'The site administrator', 'wp-post-expires' ),
			'custom' => __( 'The addresses listed below', 'wp-post-expires' ),
		);
		$first    = true;

		echo '<fieldset>';
		echo '<legend class="screen-reader-text">' . esc_html__( 'Recipients', 'wp-post-expires' ) . '</legend>';

		foreach ( $choices as $slug => $label ) {
			printf(
				'<label class="wppe-checkbox" for="%1$s"><input type="checkbox" id="%1$s" name="%2$s[notify_roles][]" value="%3$s" %4$s /> %5$s</label>',
				esc_attr( $first ? 'wppe-notify-roles' : 'wppe-notify-role-' . $slug ),
				esc_attr( self::OPTION ),
				esc_attr( $slug ),
				checked( in_array( $slug, $selected, true ), true, false ),
				esc_html( $label )
			);
			$first = false;
		}

		echo '</fieldset>';
	}

	/**
	 * Additional e-mails field.
	 *
	 * @return void
	 */
	public function fieldNotifyEmails(): void {
		$emails = (array) $this->settings->get( 'notify_emails', array() );

		printf(
			'<textarea id="wppe-notify-emails" name="%1$s[notify_emails]" rows="3" class="large-text code" placeholder="%2$s">%3$s</textarea><p class="description">%4$s</p>',
			esc_attr( self::OPTION ),
			esc_attr__( 'one address per line', 'wp-post-expires' ),
			esc_textarea( implode( "\n", array_map( 'strval', $emails ) ) ),
			esc_html__( 'Invalid addresses are discarded when saving.', 'wp-post-expires' )
		);
	}

	/**
	 * Log retention field.
	 *
	 * @return void
	 */
	public function fieldLogRetention(): void {
		printf(
			'<input type="number" id="wppe-log-retention" name="%1$s[log_retention]" value="%2$d" min="0" max="3650" step="1" class="small-text" aria-describedby="wppe-log-retention-help" /> <span class="description" id="wppe-log-retention-help">%3$s</span>',
			esc_attr( self::OPTION ),
			(int) $this->settings->get( 'log_retention', 90 ),
			esc_html__( 'days. With 0, nothing is ever deleted.', 'wp-post-expires' )
		);
	}

	/**
	 * Strict sanitisation of the whole option.
	 *
	 * Unknown keys are dropped; `db_version` is carried over from the stored
	 * value so that the migration state can never be edited from the form.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize( $input ): array {
		$input   = is_array( $input ) ? $input : array();
		$current = $this->settings->all();
		$clean   = array();

		$available           = self::availablePostTypes();
		$clean['post_types'] = array();

		if ( isset( $input['post_types'] ) && is_array( $input['post_types'] ) ) {
			foreach ( $input['post_types'] as $slug => $enabled ) {
				$slug = sanitize_key( (string) $slug );

				if ( isset( $available[ $slug ] ) && ! empty( $enabled ) ) {
					$clean['post_types'][ $slug ] = 1;
				}
			}
		}

		$action                  = isset( $input['default_action'] ) ? sanitize_key( (string) $input['default_action'] ) : '';
		$clean['default_action'] = MetaBox::sanitizeAction( $action );
		$clean['default_args']   = isset( $current['default_args'] ) && is_array( $current['default_args'] ) ? $current['default_args'] : array();
		$clean['notify_enabled'] = ! empty( $input['notify_enabled'] );
		$clean['notify_before']  = isset( $input['notify_before'] ) ? min( 365, max( 0, (int) $input['notify_before'] ) ) : 0;

		$roles                 = isset( $input['notify_roles'] ) ? (array) $input['notify_roles'] : array();
		$clean['notify_roles'] = array_values(
			array_intersect(
				array( 'author', 'admin', 'custom' ),
				array_map( 'sanitize_key', array_map( 'strval', $roles ) )
			)
		);

		$emails = array();

		if ( isset( $input['notify_emails'] ) ) {
			$raw = is_array( $input['notify_emails'] )
				? $input['notify_emails']
				: preg_split( '/[\r\n,;]+/', (string) $input['notify_emails'] );

			foreach ( (array) $raw as $candidate ) {
				$candidate = sanitize_email( trim( (string) $candidate ) );

				if ( '' !== $candidate && is_email( $candidate ) ) {
					$emails[] = $candidate;
				}
			}
		}

		$clean['notify_emails'] = array_values( array_unique( $emails ) );
		$clean['log_retention'] = isset( $input['log_retention'] ) ? min( 3650, max( 0, (int) $input['log_retention'] ) ) : 90;
		$clean['db_version']    = isset( $current['db_version'] ) ? (int) $current['db_version'] : 1;

		return $clean;
	}

	/**
	 * Public post types that can carry an expiration date.
	 *
	 * @return array<string, string> Slug => label.
	 */
	public static function availablePostTypes(): array {
		$types   = array();
		$objects = get_post_types( array( 'public' => true ), 'objects' );

		foreach ( $objects as $slug => $object ) {
			if ( 'attachment' === $slug ) {
				continue;
			}

			$types[ (string) $slug ] = isset( $object->labels->name ) ? (string) $object->labels->name : (string) $slug;
		}

		return $types;
	}
}
