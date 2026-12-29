<?php
/**
 * Quick Edit integration.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Scheduler\SchedulerInterface;
use WPPostExpires\Settings;

/**
 * Adds the expiration fields to the Quick Edit form.
 *
 * WordPress never passes the current values of custom fields to the inline
 * form, so `quick-edit.js` reads them back from the `data-wppe-*` attributes
 * rendered by {@see PostListColumn}.
 */
final class QuickEdit {

	/** Nonce action. */
	const NONCE_ACTION = 'wppe_quick_edit';

	/** Nonce request field. */
	const NONCE_FIELD = 'wppe_quick_edit_nonce';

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
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'quick_edit_custom_box', array( $this, 'render' ), 10, 2 );
		add_action( 'save_post', array( $this, 'onSavePost' ), 10, 2 );
	}

	/**
	 * Alias of {@see QuickEdit::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Render the Quick Edit fieldset.
	 *
	 * @param string $column    Column key being rendered.
	 * @param string $post_type Current post type.
	 * @return void
	 */
	public function render( $column, $post_type ): void {
		if ( PostListColumn::COLUMN !== $column ) {
			return;
		}

		if ( ! in_array( (string) $post_type, $this->expirations->supportedPostTypes(), true ) ) {
			return;
		}

		$default_action = (string) $this->settings->get( 'default_action', ActionType::DRAFT );

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false );
		?>
		<fieldset class="inline-edit-col-right wppe-quick-edit" data-wppe-quick-edit="1">
			<div class="inline-edit-col">
				<span class="title"><?php esc_html_e( 'Expiration', 'wp-post-expires' ); ?></span>
				<label class="wppe-quick-edit__field" for="wppe-quick-expire-at">
					<span class="title"><?php esc_html_e( 'Date', 'wp-post-expires' ); ?></span>
					<input
						type="datetime-local"
						id="wppe-quick-expire-at"
						name="wppe_expire_at"
						class="wppe-datetime"
						value=""
					/>
				</label>
				<label class="wppe-quick-edit__field" for="wppe-quick-action">
					<span class="title"><?php esc_html_e( 'Action', 'wp-post-expires' ); ?></span>
					<select id="wppe-quick-action" name="wppe_action" class="wppe-action">
						<?php foreach ( MetaBox::actionLabels() as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $slug ); ?>" <?php selected( $default_action, (string) $slug ); ?>>
								<?php echo esc_html( (string) $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>
				<?php MetaBox::renderArgFields( 'wppe-quick', 'wppe_args', array() ); ?>
				<p class="wppe-quick-edit__help description">
					<?php
					printf(
						/* translators: %s: site time zone name. */
						esc_html__( 'Site time zone: %s. Clear the field to remove the expiration.', 'wp-post-expires' ),
						esc_html( MetaBox::timezoneLabel() )
					);
					?>
				</p>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Persist the Quick Edit values.
	 *
	 * Quick Edit posts through the `inline-save` AJAX action, so this handler
	 * deliberately accepts AJAX requests, unlike the meta box handler.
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

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$requested_action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( (string) $_POST['action'] ) ) : '';

		if ( 'inline-save' !== $requested_action ) {
			return;
		}

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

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
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by MetaBox::sanitizeArgs() below: unknown keys are dropped and every value goes through absint or sanitize_text_field.
		$raw_args = isset( $_POST['wppe_args'] ) && is_array( $_POST['wppe_args'] ) ? wp_unslash( $_POST['wppe_args'] ) : array();

		$timestamp = MetaBox::wireToUtc( $raw_date );
		$action    = MetaBox::sanitizeAction( $raw_act );
		$args      = MetaBox::sanitizeArgs( $action, (array) $raw_args );

		MetaBox::persist( $this->expirations, $this->scheduler, $this->settings, $post_id, $timestamp, $action, $args );
	}
}
