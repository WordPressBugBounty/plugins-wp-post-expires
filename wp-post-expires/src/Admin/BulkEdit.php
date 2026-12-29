<?php
/**
 * Bulk Edit integration.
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
 * Adds three bulk operations to the Bulk Edit panel: set a date, shift the
 * existing dates by N days, or remove the date.
 *
 * Above {@see BulkEdit::INLINE_LIMIT} selected posts the work is handed over to
 * a background batch so that the request never times out.
 */
final class BulkEdit {

	/** Nonce action. */
	const NONCE_ACTION = 'wppe_bulk_edit';

	/** Nonce request field. */
	const NONCE_FIELD = 'wppe_bulk_edit_nonce';

	/** Background hook processing a deferred batch. */
	const BATCH_HOOK = 'wppe_bulk_edit_batch';

	/** Action Scheduler group. */
	const GROUP = 'wp-post-expires';

	/** Maximum number of posts processed synchronously. */
	const INLINE_LIMIT = 50;

	/** Supported modes. */
	const MODE_NONE  = '';
	const MODE_SET   = 'set';
	const MODE_SHIFT = 'shift';
	const MODE_CLEAR = 'clear';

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
	 * Register the admin hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'bulk_edit_custom_box', array( $this, 'render' ), 10, 2 );
		add_action( 'load-edit.php', array( $this, 'handleRequest' ) );
		$this->registerBatchHandler();
	}

	/**
	 * Alias of {@see BulkEdit::hooks()}, matching the `register()` convention used
	 * by the other services of the plugin.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Register only the background batch handler.
	 *
	 * Call this from the bootstrap outside of the `is_admin()` guard so that
	 * deferred batches also run from cron or from the Action Scheduler queue.
	 *
	 * @return void
	 */
	public function registerBatchHandler(): void {
		add_action( self::BATCH_HOOK, array( $this, 'runBatch' ), 10, 1 );
	}

	/**
	 * Render the Bulk Edit fieldset.
	 *
	 * @param string $column    Column key.
	 * @param string $post_type Post type.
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
		<fieldset class="inline-edit-col-right wppe-bulk-edit" data-wppe-bulk-edit="1">
			<div class="inline-edit-col">
				<span class="title"><?php esc_html_e( 'Expiration', 'wp-post-expires' ); ?></span>

				<label class="wppe-bulk-edit__field" for="wppe-bulk-mode">
					<span class="title"><?php esc_html_e( 'Operation', 'wp-post-expires' ); ?></span>
					<select id="wppe-bulk-mode" name="wppe_bulk_mode">
						<option value="<?php echo esc_attr( self::MODE_NONE ); ?>"><?php esc_html_e( '— No change —', 'wp-post-expires' ); ?></option>
						<option value="<?php echo esc_attr( self::MODE_SET ); ?>"><?php esc_html_e( 'Set an expiration date', 'wp-post-expires' ); ?></option>
						<option value="<?php echo esc_attr( self::MODE_SHIFT ); ?>"><?php esc_html_e( 'Shift existing dates by N days', 'wp-post-expires' ); ?></option>
						<option value="<?php echo esc_attr( self::MODE_CLEAR ); ?>"><?php esc_html_e( 'Remove the expiration date', 'wp-post-expires' ); ?></option>
					</select>
				</label>

				<label class="wppe-bulk-edit__field" for="wppe-bulk-date" data-wppe-bulk-field="<?php echo esc_attr( self::MODE_SET ); ?>" hidden>
					<span class="title"><?php esc_html_e( 'Date', 'wp-post-expires' ); ?></span>
					<input type="datetime-local" id="wppe-bulk-date" name="wppe_expire_at" class="wppe-datetime" value="" />
				</label>

				<label class="wppe-bulk-edit__field" for="wppe-bulk-action" data-wppe-bulk-field="<?php echo esc_attr( self::MODE_SET ); ?>" hidden>
					<span class="title"><?php esc_html_e( 'Action', 'wp-post-expires' ); ?></span>
					<select id="wppe-bulk-action" name="wppe_action" class="wppe-action">
						<?php foreach ( MetaBox::actionLabels() as $slug => $label ) : ?>
							<option value="<?php echo esc_attr( (string) $slug ); ?>" <?php selected( $default_action, (string) $slug ); ?>>
								<?php echo esc_html( (string) $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</label>

				<?php MetaBox::renderArgFields( 'wppe-bulk', 'wppe_args', array() ); ?>

				<label class="wppe-bulk-edit__field" for="wppe-bulk-days" data-wppe-bulk-field="<?php echo esc_attr( self::MODE_SHIFT ); ?>" hidden>
					<span class="title"><?php esc_html_e( 'Days', 'wp-post-expires' ); ?></span>
					<input type="number" id="wppe-bulk-days" name="wppe_shift_days" step="1" min="-3650" max="3650" value="0" />
				</label>

				<p class="description wppe-bulk-edit__help" role="status">
					<?php
					printf(
						/* translators: %d: maximum number of posts processed synchronously. */
						esc_html__( 'Above %d items the update runs in the background and the list may take a moment to reflect the change.', 'wp-post-expires' ),
						(int) self::INLINE_LIMIT
					);
					?>
				</p>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Intercept the Bulk Edit submission on `edit.php`.
	 *
	 * @return void
	 */
	public function handleRequest(): void {
		if ( ! isset( $_REQUEST['bulk_edit'] ) ) {
			return;
		}

		if ( ! isset( $_REQUEST[ self::NONCE_FIELD ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( (string) $_REQUEST[ self::NONCE_FIELD ] ) );

		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		$mode = isset( $_REQUEST['wppe_bulk_mode'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['wppe_bulk_mode'] ) ) : self::MODE_NONE;

		if ( ! in_array( $mode, array( self::MODE_SET, self::MODE_SHIFT, self::MODE_CLEAR ), true ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to int by the absint() map on the next line.
		$ids = isset( $_REQUEST['post'] ) ? (array) wp_unslash( $_REQUEST['post'] ) : array();
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );

		// Checked here because the background batches run without a user.
		$ids = array_values(
			array_filter(
				$ids,
				static function ( $id ) {
					return current_user_can( 'edit_post', $id );
				}
			)
		);

		if ( empty( $ids ) ) {
			return;
		}

		$raw_date = isset( $_REQUEST['wppe_expire_at'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['wppe_expire_at'] ) ) : '';
		$raw_act  = isset( $_REQUEST['wppe_action'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['wppe_action'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised by MetaBox::sanitizeArgs() below: unknown keys are dropped and every value goes through absint or sanitize_text_field.
		$raw_args = isset( $_REQUEST['wppe_args'] ) && is_array( $_REQUEST['wppe_args'] ) ? wp_unslash( $_REQUEST['wppe_args'] ) : array();

		$action = MetaBox::sanitizeAction( $raw_act );

		$payload = array(
			'mode'       => $mode,
			'ids'        => $ids,
			'timestamp'  => MetaBox::wireToUtc( $raw_date ),
			'action'     => $action,
			'args'       => MetaBox::sanitizeArgs( $action, (array) $raw_args ),
			'shift_days' => isset( $_REQUEST['wppe_shift_days'] ) ? (int) $_REQUEST['wppe_shift_days'] : 0,
			'user'       => get_current_user_id(),
		);

		if ( self::MODE_SET === $mode && null === $payload['timestamp'] ) {
			AdminNotices::queue( __( 'No valid expiration date was provided, nothing was changed.', 'wp-post-expires' ), 'error' );
			return;
		}

		if ( self::MODE_SHIFT === $mode && 0 === $payload['shift_days'] ) {
			AdminNotices::queue( __( 'The number of days to shift was zero, nothing was changed.', 'wp-post-expires' ), 'warning' );
			return;
		}

		if ( self::MODE_SET === $mode ) {
			foreach ( $ids as $id ) {
				if ( ! MetaBox::userMayUse( $id, $payload['action'], $payload['args'] ) ) {
					AdminNotices::queue( __( 'Your role does not allow this expiration action, nothing was changed.', 'wp-post-expires' ), 'error' );
					return;
				}
			}
		}

		if ( count( $ids ) > self::INLINE_LIMIT && $this->defer( $payload ) ) {
			AdminNotices::queue(
				sprintf(
					/* translators: %d: number of posts. */
					__( '%d items queued: the expiration dates are being updated in the background.', 'wp-post-expires' ),
					count( $ids )
				),
				'info'
			);
			return;
		}

		$changed = $this->process( $payload );

		AdminNotices::queue(
			sprintf(
				/* translators: %d: number of posts. */
				_n( 'Expiration updated for %d item.', 'Expiration updated for %d items.', $changed, 'wp-post-expires' ),
				$changed
			),
			'success'
		);
	}

	/**
	 * Hand the payload over to a background batch.
	 *
	 * @param array $payload Normalised payload.
	 * @return bool True when the batch was queued.
	 */
	private function defer( array $payload ): bool {
		$chunks = array_chunk( $payload['ids'], self::INLINE_LIMIT );
		$queued = false;
		$delay  = 0;

		foreach ( $chunks as $chunk ) {
			$batch        = $payload;
			$batch['ids'] = $chunk;

			if ( function_exists( 'as_schedule_single_action' ) ) {
				as_schedule_single_action( time() + $delay, self::BATCH_HOOK, array( $batch ), self::GROUP );
				$queued = true;
			} elseif ( ! wp_next_scheduled( self::BATCH_HOOK, array( $batch ) ) ) {
				wp_schedule_single_event( time() + max( 1, $delay ), self::BATCH_HOOK, array( $batch ) );
				$queued = true;
			}

			$delay += 30;
		}

		return $queued;
	}

	/**
	 * Background batch entry point.
	 *
	 * @param array $payload Normalised payload.
	 * @return void
	 */
	public function runBatch( $payload = array() ): void {
		if ( ! is_array( $payload ) || empty( $payload['ids'] ) ) {
			return;
		}

		// Act as whoever asked, so that persist() applies the same role limits
		// as for a selection processed at once.
		$previous = get_current_user_id();

		if ( ! empty( $payload['user'] ) ) {
			wp_set_current_user( (int) $payload['user'] );
		}

		try {
			$this->process( $payload, false );
		} finally {
			wp_set_current_user( $previous );
		}
	}

	/**
	 * Apply the payload to every post.
	 *
	 * @param array $payload       Normalised payload.
	 * @param bool  $check_caps    Whether the current user capability must be checked.
	 * @return int Number of posts changed.
	 */
	private function process( array $payload, bool $check_caps = true ): int {
		$supported = $this->expirations->supportedPostTypes();
		$changed   = 0;

		foreach ( (array) $payload['ids'] as $post_id ) {
			$post_id = (int) $post_id;
			$post    = get_post( $post_id );

			if ( ! $post instanceof \WP_Post ) {
				continue;
			}

			if ( ! in_array( $post->post_type, $supported, true ) ) {
				continue;
			}

			if ( $check_caps && ! current_user_can( 'edit_post', $post_id ) ) {
				continue;
			}

			$current = $this->expirations->find( $post_id );

			if ( self::MODE_CLEAR === $payload['mode'] ) {
				MetaBox::persist( $this->expirations, $this->scheduler, $this->settings, $post_id, null, $current->action(), $current->args() );
				++$changed;
				continue;
			}

			if ( self::MODE_SET === $payload['mode'] ) {
				MetaBox::persist(
					$this->expirations,
					$this->scheduler,
					$this->settings,
					$post_id,
					(int) $payload['timestamp'],
					(string) $payload['action'],
					(array) $payload['args']
				);
				++$changed;
				continue;
			}

			// Shift mode: only posts that already have a date are touched.
			if ( ! $current->hasDate() ) {
				continue;
			}

			$shifted = (int) $current->timestamp() + ( (int) $payload['shift_days'] * DAY_IN_SECONDS );

			MetaBox::persist(
				$this->expirations,
				$this->scheduler,
				$this->settings,
				$post_id,
				$shifted,
				$current->action(),
				$current->args()
			);
			++$changed;
		}

		return $changed;
	}
}
