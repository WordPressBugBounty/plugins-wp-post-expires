<?php
/**
 * Classic editor meta box, meta registration and shared persistence helpers.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Expiration;
use WPPostExpires\Integration\ExpiredResponse;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Scheduler\SchedulerInterface;
use WPPostExpires\Settings;

/**
 * Renders the "Expires" meta box in the classic editor and owns every
 * server side write performed by the admin UI (meta box, quick edit, bulk edit).
 *
 * All date values exchanged with the browser are expressed in the site time zone
 * using the `datetime-local` wire format (`Y-m-d\TH:i`). The conversion to the
 * UTC timestamp stored in `_wppe_expire_at` always happens here, server side.
 */
final class MetaBox {

	/** Nonce action used by the classic meta box. */
	const NONCE_ACTION = 'wppe_save_expiration';

	/** Nonce request field used by the classic meta box. */
	const NONCE_FIELD = 'wppe_nonce';

	/** Wire format used by `<input type="datetime-local">`. */
	const WIRE_FORMAT = 'Y-m-d\TH:i';

	/** Meta box id. */
	const BOX_ID = 'wppe_expiration';

	/**
	 * Meta owned by the admin layer and exposed to the REST API.
	 *
	 * It mirrors the expiration as a JSON payload expressed in the site time
	 * zone: `{"date":"Y-m-d\\TH:i","action":"slug","args":{}}`. The block editor
	 * writes this field through `useEntityProp()` and the server converts it
	 * into `_wppe_expire_at` / `_wppe_action` / `_wppe_action_args`.
	 */
	const UI_META = '_wppe_ui';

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
	 * Scheduler.
	 *
	 * @var SchedulerInterface
	 */
	private $scheduler;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings    Settings service.
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param SchedulerInterface   $scheduler   Scheduler.
	 */
	public function __construct( Settings $settings, ExpirationRepository $expirations, SchedulerInterface $scheduler ) {
		$this->settings    = $settings;
		$this->expirations = $expirations;
		$this->scheduler   = $scheduler;
	}

	/**
	 * Single entry point of the admin layer.
	 *
	 * Call it once, unconditionally (for instance on `wppe_booted`): the REST
	 * and background hooks are always registered, while every screen class is
	 * only instantiated inside the admin.
	 *
	 * @return void
	 */
	public static function bootstrap(): void {
		if ( ! function_exists( 'wppe' ) ) {
			return;
		}

		$container = wppe();

		if ( ! is_object( $container ) || ! method_exists( $container, 'get' ) ) {
			return;
		}

		$settings    = $container->get( 'settings' );
		$expirations = $container->get( 'expirations' );
		$scheduler   = $container->get( 'scheduler' );
		$log         = $container->get( 'log' );

		if ( null === $settings || null === $expirations || null === $scheduler ) {
			return;
		}

		$meta_box = new self( $settings, $expirations, $scheduler );
		$bulk     = new BulkEdit( $settings, $expirations, $scheduler );

		// Always on: REST (block editor), the deferred bulk batches and the
		// save handler all run outside of the admin.
		//
		// save_post is deliberately registered unconditionally. It fires on
		// paths that are not wp-admin — front-end editors, form plugins,
		// WP-CLI, anything calling wp_update_post() with the editor fields in
		// $_POST. Gating it on is_admin() made those saves drop the expiration
		// date without a word. The handler is safe to register everywhere: it
		// checks the nonce, the capability and the post type before writing,
		// so it is a no-op for any request that does not carry the fields.
		$meta_box->restHooks();
		$meta_box->saveHooks();
		$bulk->registerBatchHandler();

		if ( ! is_admin() ) {
			return;
		}

		$meta_box->screenHooks();
		$bulk->hooks();

		( new PostListColumn( $expirations ) )->hooks();
		( new QuickEdit( $settings, $expirations, $scheduler ) )->hooks();
		( new UpcomingPage( $expirations, $scheduler, $log instanceof \WPPostExpires\Repository\LogRepository ? $log : null ) )->hooks();
		( new SettingsPage( $settings ) )->hooks();
		( new AdminAssets( $settings, $expirations ) )->hooks();
		( new AdminNotices( $settings, $expirations, $scheduler ) )->hooks();

		if ( null !== $log ) {
			( new LogPage( $log ) )->hooks();
		}
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		$this->screenHooks();
		$this->saveHooks();
	}

	/**
	 * Hooks that only make sense on an admin screen.
	 *
	 * @return void
	 */
	public function screenHooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'registerMetaBox' ) );
	}

	/**
	 * The write path. Registered on every request, admin or not: see the note
	 * in bootstrap(). Guarded by nonce, capability and post type.
	 *
	 * @return void
	 */
	public function saveHooks(): void {
		if ( ! has_action( 'save_post', array( $this, 'onSavePost' ) ) ) {
			add_action( 'save_post', array( $this, 'onSavePost' ), 10, 2 );
		}
	}

	/**
	 * Alias of {@see MetaBox::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Register the hooks that must also run outside of the admin.
	 *
	 * REST requests are not `is_admin()`, so the bootstrap has to call this one
	 * unconditionally for the block editor panel to work.
	 *
	 * @return void
	 */
	public function restHooks(): void {
		add_action( 'init', array( $this, 'registerMeta' ), 21 );
		add_action( 'rest_api_init', array( $this, 'registerRestSync' ) );
	}

	/**
	 * Attach the post-save synchronisation to every supported post type.
	 *
	 * @return void
	 */
	public function registerRestSync(): void {
		foreach ( $this->expirations->supportedPostTypes() as $post_type ) {
			add_action( "rest_after_insert_{$post_type}", array( $this, 'syncFromRest' ), 10, 2 );
		}
	}

	/**
	 * Convert the block editor input into a UTC timestamp and reschedule.
	 *
	 * Runs once per REST save, after every meta value has been written, and
	 * bails out when nothing related to the expiration actually changed.
	 *
	 * @param \WP_Post              $post    Saved post.
	 * @param \WP_REST_Request|null $request Request that saved it.
	 * @return void
	 */
	public function syncFromRest( $post, $request = null ): void {
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		// Only apply what this request actually sends: a mirror written by some
		// other route must not take effect under the rights of this user.
		if ( $request instanceof \WP_REST_Request ) {
			$meta = $request->get_param( 'meta' );

			if ( ! is_array( $meta ) || ! array_key_exists( self::UI_META, $meta ) ) {
				return;
			}
		}

		$post_id = (int) $post->ID;

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$payload = self::decodeUi( (string) get_post_meta( $post_id, self::UI_META, true ) );

		if ( null === $payload ) {
			return;
		}

		$timestamp = self::wireToUtc( $payload['date'] );
		$action    = self::sanitizeAction( $payload['action'] );
		$args      = self::sanitizeArgs( $action, $payload['args'] );

		$current = $this->expirations->find( $post_id );

		// The editor shows a default value without storing it until the field is
		// touched: what the user sees is what must be saved.
		$definitions = self::argDefinitions();
		foreach ( self::argNames( $action ) as $name ) {
			if ( ! isset( $args[ $name ] ) && in_array( $name, array( 'prefix', 'status', 'code' ), true ) ) {
				$args[ $name ] = (string) $definitions[ $name ]['default'];
			}
		}

		if ( null !== $timestamp && self::isUnchanged( $current, $timestamp, $action, $args ) ) {
			return;
		}

		if ( null === $timestamp && null === $current->timestamp() && $current->action() === $action && $current->args() === $args ) {
			return;
		}

		self::persist( $this->expirations, $this->scheduler, $this->settings, $post_id, $timestamp, $action, $args );
	}

	/**
	 * Register the post meta used by the block editor panel.
	 *
	 * Must run on `init` for every request type (including REST), not only in
	 * the admin, otherwise `useEntityProp()` cannot persist the values.
	 *
	 * @return void
	 */
	public function registerMeta(): void {
		$auth = static function ( $allowed, $meta_key, $post_id ) {
			return current_user_can( 'edit_post', (int) $post_id );
		};

		foreach ( $this->expirations->supportedPostTypes() as $post_type ) {
			register_post_meta(
				$post_type,
				self::UI_META,
				array(
					'type'              => 'string',
					'single'            => true,
					'default'           => '',
					// Edit context only: visitors must not read the planned date,
					// action or redirect target of published content.
					'show_in_rest'      => array(
						'schema' => array(
							'type'    => 'string',
							'context' => array( 'edit' ),
						),
					),
					'sanitize_callback' => array( __CLASS__, 'sanitizeUi' ),
					'auth_callback'     => $auth,
				)
			);
		}
	}

	/**
	 * Add the side meta box on supported post types (classic editor only).
	 *
	 * @return void
	 */
	public function registerMetaBox(): void {
		$post_types = $this->expirations->supportedPostTypes();

		if ( empty( $post_types ) ) {
			return;
		}

		add_meta_box(
			self::BOX_ID,
			__( 'Expiration', 'wp-post-expires' ),
			array( $this, 'render' ),
			$post_types,
			'side',
			'high',
			array( '__back_compat_meta_box' => true )
		);
	}

	/**
	 * Render the meta box.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( \WP_Post $post ): void {
		$expiration = $this->expirations->find( (int) $post->ID );
		$action     = $expiration->action();

		if ( '' === $action ) {
			$action = (string) $this->settings->get( 'default_action', ActionType::DRAFT );
		}

		$args  = $expiration->args();
		$value = self::utcToWire( $expiration->timestamp() );

		$timestamp = $expiration->timestamp();
		$has_date  = null !== $timestamp && $timestamp > 0;

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		?>
		<div class="wppe-box" data-wppe-box="1">
			<div class="wppe-summary is-<?php echo esc_attr( ! $has_date ? 'empty' : ( $timestamp <= time() ? 'past' : 'set' ) ); ?>" data-wppe-summary role="status" aria-live="polite">
				<span class="wppe-summary__icon dashicons dashicons-<?php echo esc_attr( $has_date ? Presenter::actionIcon( $action ) : 'clock' ); ?>" aria-hidden="true"></span>
				<span class="wppe-summary__body">
					<span class="wppe-summary__text"><?php echo esc_html( $has_date ? Layout::summary( $action, (int) $timestamp ) : __( 'No expiration date: this content stays online as it is.', 'wp-post-expires' ) ); ?></span>
					<span class="wppe-summary__meta"<?php echo $has_date ? '' : ' hidden'; ?>><?php echo esc_html( $has_date ? Layout::relative( (int) $timestamp, time() ) : '' ); ?></span>
				</span>
			</div>

			<div class="wppe-field">
				<label for="wppe-expire-at"><?php esc_html_e( 'Expires on', 'wp-post-expires' ); ?></label>
				<input
					type="datetime-local"
					class="widefat wppe-datetime"
					id="wppe-expire-at"
					name="wppe_expire_at"
					value="<?php echo esc_attr( $value ); ?>"
					aria-describedby="wppe-expire-at-help"
				/>
				<div class="wppe-shortcuts" data-wppe-shortcuts role="group" aria-label="<?php esc_attr_e( 'Date shortcuts', 'wp-post-expires' ); ?>" hidden>
					<button type="button" class="button button-small" data-wppe-shortcut="week"><?php esc_html_e( 'In 1 week', 'wp-post-expires' ); ?></button>
					<button type="button" class="button button-small" data-wppe-shortcut="month"><?php esc_html_e( 'In 1 month', 'wp-post-expires' ); ?></button>
					<button type="button" class="button button-small" data-wppe-shortcut="eom"><?php esc_html_e( 'End of month', 'wp-post-expires' ); ?></button>
					<button type="button" class="button-link wppe-shortcuts__clear" data-wppe-shortcut="clear"<?php echo $has_date ? '' : ' hidden'; ?>><?php esc_html_e( 'Remove the date', 'wp-post-expires' ); ?></button>
				</div>
				<p class="description" id="wppe-expire-at-help">
					<?php
					printf(
						/* translators: %s: site time zone name. */
						esc_html__( 'Site time zone: %s.', 'wp-post-expires' ),
						esc_html( self::timezoneLabel() )
					);
					?>
				</p>
				<p class="wppe-inline-warning" data-wppe-past<?php echo $has_date && $timestamp <= time() ? '' : ' hidden'; ?>><?php esc_html_e( 'This date is in the past: if the expiration has not run yet, it will run as soon as you save.', 'wp-post-expires' ); ?></p>
			</div>

			<div class="wppe-field" data-wppe-when-date>
				<label for="wppe-action"><?php esc_html_e( 'When the date is reached', 'wp-post-expires' ); ?></label>
				<select class="widefat wppe-action" id="wppe-action" name="wppe_action">
					<?php Layout::actionOptions( $action ); ?>
				</select>
			</div>

			<?php self::renderArgFields( 'wppe', 'wppe_args', $args ); ?>

		</div>
		<?php
	}

	/**
	 * Render the conditional argument fields for every action that needs them.
	 *
	 * Every field is rendered once and hidden by JavaScript depending on the
	 * selected action, so that no round trip is required.
	 *
	 * @param string $id_prefix   Prefix used to build unique DOM ids.
	 * @param string $name_prefix Prefix used to build the request field names.
	 * @param array  $args        Current argument values.
	 * @param array  $only        Names of the fields to render, all when empty.
	 * @return void
	 */
	public static function renderArgFields( string $id_prefix, string $name_prefix, array $args, array $only = array() ): void {
		foreach ( self::argDefinitions() as $name => $definition ) {
			if ( ! empty( $only ) && ! in_array( $name, $only, true ) ) {
				continue;
			}

			$field_id = $id_prefix . '-arg-' . $name;
			$field_nm = $name_prefix . '[' . $name . ']';
			$value    = isset( $args[ $name ] ) ? $args[ $name ] : $definition['default'];
			?>
			<p class="wppe-field wppe-arg" data-wppe-arg="<?php echo esc_attr( $name ); ?>" hidden>
				<label for="<?php echo esc_attr( $field_id ); ?>"><?php echo esc_html( $definition['label'] ); ?></label>
				<?php if ( 'select' === $definition['type'] ) : ?>
					<select class="widefat" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $field_nm ); ?>">
						<?php foreach ( $definition['options'] as $option_value => $option_label ) : ?>
							<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php selected( (string) $value, (string) $option_value ); ?>>
								<?php echo esc_html( $option_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php elseif ( 'terms' === $definition['type'] ) : ?>
					<select class="widefat" id="<?php echo esc_attr( $field_id ); ?>" name="<?php echo esc_attr( $field_nm ); ?>[]" multiple size="5">
						<?php
						$selected = is_array( $value ) ? array_map( 'strval', $value ) : array();
						foreach ( $definition['options'] as $option_value => $option_label ) :
							?>
							<option value="<?php echo esc_attr( (string) $option_value ); ?>" <?php echo in_array( (string) $option_value, $selected, true ) ? 'selected' : ''; ?>>
								<?php echo esc_html( $option_label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				<?php else : ?>
					<input
						type="text"
						class="widefat"
						id="<?php echo esc_attr( $field_id ); ?>"
						name="<?php echo esc_attr( $field_nm ); ?>"
						value="<?php echo esc_attr( is_scalar( $value ) ? (string) $value : '' ); ?>"
					/>
				<?php endif; ?>
				<?php if ( ! empty( $definition['help'] ) ) : ?>
					<span class="description"><?php echo esc_html( $definition['help'] ); ?></span>
				<?php endif; ?>
			</p>
			<?php
		}
	}

	/**
	 * Definitions of every known action argument.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function argDefinitions(): array {
		$statuses = array();

		foreach ( get_post_stati( array( 'internal' => false ), 'objects' ) as $slug => $object ) {
			// "Scheduled" would be published again at once (the date is
			// past), and WooCommerce order statuses do not apply to content.
			if ( 'future' === $slug || 0 === strpos( (string) $slug, 'wc-' ) ) {
				continue;
			}
			$statuses[ $slug ] = isset( $object->label ) ? (string) $object->label : (string) $slug;
		}

		$terms      = array();
		$taxonomies = function_exists( 'get_taxonomies' )
			? get_taxonomies(
				array(
					'hierarchical' => true,
					'show_ui'      => true,
				),
				'objects'
			)
			: array();

		if ( empty( $taxonomies ) ) {
			$taxonomies = array( 'category' => null );
		}

		foreach ( $taxonomies as $taxonomy => $object ) {
			$found = get_terms(
				array(
					'taxonomy'   => (string) $taxonomy,
					'hide_empty' => false,
					'number'     => 200,
				)
			);

			if ( ! is_array( $found ) ) {
				continue;
			}

			$group = ( count( $taxonomies ) > 1 && isset( $object->labels->singular_name ) )
				? $object->labels->singular_name . ': '
				: '';

			foreach ( $found as $term ) {
				if ( $term instanceof \WP_Term ) {
					$terms[ (string) $term->term_id ] = $group . $term->name;
				}
			}
		}

		$pages = array( '0' => __( '— Use the address below —', 'wp-post-expires' ) );

		if ( function_exists( 'get_posts' ) ) {
			$published = get_posts(
				array(
					'post_type'   => 'page',
					'post_status' => 'publish',
					'numberposts' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- size of a select list.
					'orderby'     => 'title',
					'order'       => 'ASC',
				)
			);

			foreach ( $published as $page ) {
				$pages[ (string) $page->ID ] = '' !== $page->post_title ? $page->post_title : '#' . $page->ID;
			}
		}

		return array(
			'page'   => array(
				'type'    => 'select',
				'label'   => __( 'Redirect to a page', 'wp-post-expires' ),
				'options' => $pages,
				'default' => '0',
			),
			'url'    => array(
				'type'    => 'text',
				'label'   => __( 'Or to this address', 'wp-post-expires' ),
				'options' => array(),
				'default' => '',
				'help'    => __( 'Full address starting with http:// or https://, or a path starting with /.', 'wp-post-expires' ),
			),
			'code'   => array(
				'type'    => 'select',
				'label'   => __( 'Redirect type', 'wp-post-expires' ),
				'options' => array(
					'301' => __( '301 (permanent)', 'wp-post-expires' ),
					'302' => __( '302 (temporary)', 'wp-post-expires' ),
				),
				'default' => '301',
			),
			'status' => array(
				'type'    => 'select',
				'label'   => __( 'New status', 'wp-post-expires' ),
				'options' => $statuses,
				'default' => 'draft',
			),
			'prefix' => array(
				'type'    => 'text',
				'label'   => __( 'Title prefix', 'wp-post-expires' ),
				'options' => array(),
				'default' => __( 'Expired:', 'wp-post-expires' ),
			),
			'terms'  => array(
				'type'    => 'terms',
				'label'   => __( 'Categories', 'wp-post-expires' ),
				'options' => $terms,
				'default' => array(),
			),
		);
	}

	/**
	 * Labels of the actions that are actually registered.
	 *
	 * Uses the action registry (which honours the `wppe_actions` filter) and
	 * falls back to the full {@see ActionType} list when it is unavailable.
	 *
	 * @return array<string, string> Slug => label.
	 */
	public static function actionLabels(): array {
		if ( function_exists( 'wppe' ) ) {
			$container = wppe();

			if ( is_object( $container ) && method_exists( $container, 'get' ) ) {
				$registry = $container->get( 'actions' );

				if ( is_object( $registry ) && method_exists( $registry, 'labels' ) ) {
					$labels = $registry->labels();

					if ( is_array( $labels ) && ! empty( $labels ) ) {
						return array_map( 'strval', $labels );
					}
				}
			}
		}

		return array_map( 'strval', ActionType::all() );
	}

	/**
	 * Argument names an action accepts: the required ones, plus the optional
	 * ones the shipped actions understand.
	 *
	 * @param string $action Action slug.
	 * @return array<int, string>
	 */
	public static function argNames( string $action ): array {
		$names = array_map( 'strval', (array) ActionType::requiresArgs( $action ) );

		$optional = array(
			ActionType::CATEGORY_ADD     => array( 'taxonomy' ),
			ActionType::CATEGORY_REMOVE  => array( 'taxonomy' ),
			ActionType::CATEGORY_REPLACE => array( 'taxonomy' ),
			// Listed first: this is also the order the fields are shown in.
			ActionType::REDIRECT         => array( 'page', 'url', 'code' ),
		);

		if ( isset( $optional[ $action ] ) ) {
			$names = array_merge( $optional[ $action ], $names );
		}

		return array_values( array_unique( $names ) );
	}

	/**
	 * Map of action slug => list of argument names it accepts.
	 *
	 * Consumed by the JavaScript layer to show or hide the argument fields.
	 *
	 * @return array<string, array<int, string>>
	 */
	public static function actionArgsMap(): array {
		$map = array();

		foreach ( array_keys( self::actionLabels() ) as $slug ) {
			// The taxonomy is deduced from the chosen terms, it has no field.
			$map[ (string) $slug ] = array_values( array_diff( self::argNames( (string) $slug ), array( 'taxonomy' ) ) );
		}

		return $map;
	}

	/**
	 * Handle the classic editor save.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function onSavePost( $post_id, $post = null ): void {
		$post_id = (int) $post_id;

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( defined( 'DOING_AJAX' ) && DOING_AJAX ) {
			// Quick edit and the block editor have their own, separate handlers.
			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		// A save can trigger saves of other posts in the same request: the
		// submitted fields belong to the edited post only.
		if ( isset( $_POST['post_ID'] ) && absint( wp_unslash( $_POST['post_ID'] ) ) !== $post_id ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( ! in_array( $post->post_type, $this->expirations->supportedPostTypes(), true ) ) {
			return;
		}

		$raw_date = isset( $_POST['wppe_expire_at'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['wppe_expire_at'] ) ) : '';
		$raw_act  = isset( $_POST['wppe_action'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['wppe_action'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by sanitizeArgs() on the next lines: unknown keys are dropped and every value goes through absint or sanitize_text_field.
		$raw_args = isset( $_POST['wppe_args'] ) && is_array( $_POST['wppe_args'] ) ? wp_unslash( $_POST['wppe_args'] ) : array();

		$timestamp = self::wireToUtc( $raw_date );
		$action    = self::sanitizeAction( $raw_act );
		$args      = self::sanitizeArgs( $action, (array) $raw_args );

		self::persist( $this->expirations, $this->scheduler, $this->settings, $post_id, $timestamp, $action, $args );
	}

	/**
	 * Persist an expiration and (re)schedule the related background jobs.
	 *
	 * Shared by the meta box, quick edit and bulk edit.
	 *
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param SchedulerInterface   $scheduler   Scheduler.
	 * @param Settings             $settings    Settings service.
	 * @param int                  $post_id     Post id.
	 * @param int|null             $timestamp   UTC timestamp, null to clear.
	 * @param string               $action      Action slug.
	 * @param array                $args        Action arguments.
	 * @return void
	 */
	public static function persist(
		ExpirationRepository $expirations,
		SchedulerInterface $scheduler,
		Settings $settings,
		int $post_id,
		?int $timestamp,
		string $action,
		array $args
	): void {
		if ( null !== $timestamp ) {
			$unchanged = self::isUnchanged( $expirations->find( $post_id ), $timestamp, $action, $args );

			// Saving an already expired post again must not apply the action a
			// second time (which would unpublish a post just republished).
			if ( $unchanged && $expirations->isExpired( $post_id ) ) {
				return;
			}

			if ( ActionType::REDIRECT === $action && '' === ExpiredResponse::configuredUrl( $args ) ) {
				AdminNotices::queue( __( 'No valid redirect address: visitors will not be redirected until you choose a page or enter an address.', 'wp-post-expires' ), 'warning' );
			}

			if ( ! $unchanged && ! self::userMayUse( $post_id, $action, $args ) ) {
				$action = ActionType::DRAFT;
				$args   = array();
				AdminNotices::queue( __( 'Your role does not allow this expiration action: "Move to drafts" was saved instead.', 'wp-post-expires' ), 'warning' );
			}
		}

		$scheduler->cancel( $post_id );

		if ( null === $timestamp ) {
			$expirations->clear( $post_id );
			update_post_meta( $post_id, self::UI_META, wp_slash( self::encodeUi( null, $action, $args ) ) );
			return;
		}

		$expirations->save( new Expiration( $post_id, $timestamp, $action, $args ) );
		$scheduler->schedule( $post_id, $timestamp );

		$notify_enabled = (bool) $settings->get( 'notify_enabled', false );
		$notify_before  = (int) $settings->get( 'notify_before', 0 );

		if ( $notify_enabled && $notify_before > 0 ) {
			$notice_at = $timestamp - ( $notify_before * DAY_IN_SECONDS );

			if ( $notice_at > time() ) {
				$scheduler->scheduleNotice( $post_id, $notice_at );
			}
		}
	}

	/**
	 * Sanitize an action slug, falling back to the configured default.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitizeAction( $value ): string {
		$slug = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';

		// The registry also holds the actions added through `wppe_actions`.
		if ( '' !== $slug && ( ActionType::isValid( $slug ) || array_key_exists( $slug, self::actionLabels() ) ) ) {
			return $slug;
		}

		return ActionType::DRAFT;
	}

	/**
	 * Whether the configuration matches what is stored, to the minute (the date
	 * fields have no seconds).
	 *
	 * @param Expiration $current   Stored configuration.
	 * @param int        $timestamp Submitted UTC timestamp.
	 * @param string     $action    Submitted action.
	 * @param array      $args      Submitted arguments.
	 * @return bool
	 */
	private static function isUnchanged( Expiration $current, int $timestamp, string $action, array $args ): bool {
		return $current->hasDate()
			&& intdiv( (int) $current->timestamp(), 60 ) === intdiv( $timestamp, 60 )
			&& $current->action() === $action
			&& self::sanitizeArgs( $action, $current->args() ) === self::sanitizeArgs( $action, $args );
	}

	/**
	 * An expiry action runs later without any user, so the rights needed to do
	 * the same thing by hand are checked when it is chosen. Without this a
	 * contributor could publish a post by setting "Change status".
	 *
	 * @param int    $post_id Post id.
	 * @param string $action  Action slug.
	 * @param array  $args    Action arguments.
	 * @return bool
	 */
	public static function userMayUse( int $post_id, string $action, array $args ): bool {
		if ( ! function_exists( 'get_current_user_id' ) || 0 === get_current_user_id() ) {
			return true;
		}

		$type = get_post_type_object( (string) get_post_type( $post_id ) );
		if ( null === $type ) {
			return true;
		}

		$status = ActionType::STATUS === $action ? (string) ( $args['status'] ?? '' ) : '';

		if ( ActionType::TRASH === $action || ActionType::DELETE === $action || 'trash' === $status ) {
			// The job runs once the content is published: a contributor may
			// delete a draft, but not the published post it will become.
			$published = isset( $type->cap->delete_published_posts ) ? $type->cap->delete_published_posts : $type->cap->publish_posts;
			return current_user_can( 'delete_post', $post_id ) && current_user_can( $published );
		}

		if ( ActionType::STICK === $action ) {
			return current_user_can( $type->cap->edit_others_posts ) && current_user_can( $type->cap->publish_posts );
		}

		if ( ActionType::PRIVATE_STATUS === $action || ActionType::REDIRECT === $action || ( '' !== $status && ! in_array( $status, array( 'draft', 'pending' ), true ) ) ) {
			return current_user_can( $type->cap->publish_posts );
		}

		return true;
	}

	/**
	 * Sanitize the REST facing UI payload.
	 *
	 * @param mixed $value Raw JSON string.
	 * @return string Normalised JSON, or an empty string when unusable.
	 */
	public static function sanitizeUi( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$payload = self::decodeUi( (string) $value );

		if ( null === $payload ) {
			return '';
		}

		$action = self::sanitizeAction( $payload['action'] );

		return self::encodeUi(
			self::wireToUtc( $payload['date'] ),
			$action,
			self::sanitizeArgs( $action, $payload['args'] )
		);
	}

	/**
	 * Decode the UI payload.
	 *
	 * @param string $raw Raw JSON string.
	 * @return array|null Normalised payload, or null when unusable.
	 */
	public static function decodeUi( string $raw ): ?array {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			return null;
		}

		$date = isset( $decoded['date'] ) && is_scalar( $decoded['date'] ) ? trim( (string) $decoded['date'] ) : '';

		if ( '' !== $date && preg_match( '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2})(?::\d{2})?$/', $date, $matches ) === 1 ) {
			$date = $matches[1];
		} elseif ( '' !== $date ) {
			$date = '';
		}

		return array(
			'date'   => $date,
			'action' => isset( $decoded['action'] ) && is_scalar( $decoded['action'] ) ? (string) $decoded['action'] : '',
			'args'   => isset( $decoded['args'] ) && is_array( $decoded['args'] ) ? $decoded['args'] : array(),
		);
	}

	/**
	 * Encode the UI payload.
	 *
	 * @param int|null $timestamp UTC timestamp.
	 * @param string   $action    Action slug.
	 * @param array    $args      Action arguments.
	 * @return string JSON string.
	 */
	public static function encodeUi( ?int $timestamp, string $action, array $args ): string {
		return (string) wp_json_encode(
			array(
				'date'   => self::utcToWire( $timestamp ),
				'action' => $action,
				'args'   => (object) $args,
			)
		);
	}

	/**
	 * Sanitize the action arguments, keeping only what the action requires.
	 *
	 * @param string $action Action slug.
	 * @param array  $raw    Raw arguments.
	 * @return array
	 */
	public static function sanitizeArgs( string $action, array $raw ): array {
		$clean = array();

		foreach ( self::argNames( $action ) as $name ) {
			if ( ! isset( $raw[ $name ] ) ) {
				continue;
			}

			$value = $raw[ $name ];

			// sanitize_text_field() would strip the %XX sequences of an address.
			if ( 'url' === $name ) {
				$url = ExpiredResponse::sanitizeUrl( $value );

				if ( '' !== $url ) {
					$clean[ $name ] = $url;
				}
				continue;
			}

			if ( 'page' === $name ) {
				if ( is_numeric( $value ) && (int) $value > 0 ) {
					$clean[ $name ] = (string) (int) $value;
				}
				continue;
			}

			if ( 'code' === $name ) {
				$clean[ $name ] = (string) ExpiredResponse::statusCode( array( 'code' => $value ) );
				continue;
			}

			if ( is_array( $value ) ) {
				$clean[ $name ] = array_values(
					array_filter(
						array_map(
							static function ( $item ) {
								return is_numeric( $item ) ? (int) $item : sanitize_text_field( (string) $item );
							},
							$value
						),
						static function ( $item ) {
							return '' !== $item && 0 !== $item;
						}
					)
				);
				continue;
			}

			$clean[ $name ] = sanitize_text_field( (string) $value );
		}

		// The picker lists terms of every hierarchical taxonomy: the taxonomy is
		// the one of the selected terms.
		if ( isset( $clean['terms'][0] ) && is_int( $clean['terms'][0] ) && function_exists( 'get_term' ) ) {
			$term = get_term( $clean['terms'][0] );
			if ( $term instanceof \WP_Term ) {
				$clean['taxonomy'] = $term->taxonomy;
			}
		}

		return $clean;
	}

	/**
	 * Convert a `datetime-local` value expressed in the site time zone into a
	 * UTC timestamp.
	 *
	 * @param string $value Raw wire value.
	 * @return int|null Null when empty or unparsable.
	 */
	public static function wireToUtc( string $value ): ?int {
		$value = trim( $value );

		if ( '' === $value ) {
			return null;
		}

		// Some browsers append seconds.
		if ( preg_match( '/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2})(?::\d{2})?$/', $value, $matches ) !== 1 ) {
			return null;
		}

		$date = \DateTimeImmutable::createFromFormat( self::WIRE_FORMAT, $matches[1], wp_timezone() );

		if ( false === $date ) {
			return null;
		}

		// A round-trip mismatch means one of two very different things, and
		// conflating them loses a date the user actually typed.
		//
		// 1. The input is not a real calendar instant (2026-13-45, 99:99).
		// PHP rolls it over silently, so it must be rejected.
		// 2. The input falls in the hour that does not exist on the night the
		// clocks go forward (02:30 in Europe/Paris on the last Sunday of
		// March). PHP has already moved it to the first instant that does
		// exist, which is the behaviour a user expects. Keep it.
		if ( $date->format( self::WIRE_FORMAT ) !== $matches[1] ) {
			$parts = array();

			if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})$/', $matches[1], $parts ) !== 1 ) {
				return null;
			}

			$isRealCalendarTime = checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
				&& (int) $parts[4] < 24
				&& (int) $parts[5] < 60;

			if ( ! $isRealCalendarTime ) {
				return null;
			}
		}

		return (int) $date->setTime(
			(int) $date->format( 'H' ),
			(int) $date->format( 'i' ),
			0
		)->getTimestamp();
	}

	/**
	 * Convert a UTC timestamp into a `datetime-local` value in the site time zone.
	 *
	 * @param int|null $timestamp UTC timestamp.
	 * @return string Empty string when there is no date.
	 */
	public static function utcToWire( ?int $timestamp ): string {
		if ( null === $timestamp || $timestamp <= 0 ) {
			return '';
		}

		return (string) wp_date( self::WIRE_FORMAT, $timestamp );
	}

	/**
	 * Human readable label of the site time zone.
	 *
	 * @return string
	 */
	public static function timezoneLabel(): string {
		$timezone = wp_timezone();
		$name     = $timezone->getName();

		return '' !== $name ? $name : 'UTC';
	}
}
