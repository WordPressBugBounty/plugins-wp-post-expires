<?php
/**
 * Plugin container and bootstrap.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires;

use WPPostExpires\Domain\Action\CategoryAddAction;
use WPPostExpires\Domain\Action\CategoryRemoveAction;
use WPPostExpires\Domain\Action\CategoryReplaceAction;
use WPPostExpires\Domain\Action\DeleteAction;
use WPPostExpires\Domain\Action\DraftAction;
use WPPostExpires\Domain\Action\PrivateAction;
use WPPostExpires\Domain\Action\StatusAction;
use WPPostExpires\Domain\Action\StickAction;
use WPPostExpires\Domain\Action\TitlePrefixAction;
use WPPostExpires\Domain\Action\TrashAction;
use WPPostExpires\Domain\Action\UnstickAction;
use WPPostExpires\Domain\Action\RedirectAction;
use WPPostExpires\Domain\Action\GoneAction;
use WPPostExpires\Domain\ActionRegistry;
use WPPostExpires\Domain\ExpirationRunner;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Repository\LogRepository;
use WPPostExpires\Repository\Migrator;
use WPPostExpires\Scheduler\SchedulerFactory;
use WPPostExpires\Scheduler\SchedulerInterface;
use WPPostExpires\Integration\LegacyApi;
use WPPostExpires\License\FreemiusLicense;
use WPPostExpires\License\LicenseInterface;
use WPPostExpires\Integration\FrontendDisplay;
use WPPostExpires\Integration\ExpiredResponse;
use WPPostExpires\Notification\Templates;
use WPPostExpires\Notification\Mailer;
use WPPostExpires\Notification\NoticeScheduler;
use WPPostExpires\Cli\Commands;

/**
 * Minimal service locator. Nothing here touches the database until boot().
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static $instance;

	/**
	 * Resolved services, keyed by name.
	 *
	 * @var array<string,mixed>
	 */
	private $services = array();

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Private constructor: use instance().
	 */
	private function __construct() {
	}

	/**
	 * Singleton accessor.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Wire everything up. Called once, on `plugins_loaded`.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		// No load_plugin_textdomain(): WordPress loads the wp.org language
		// packs just in time (4.6+), and calling it on plugins_loaded
		// triggers the _load_textdomain_just_in_time notice on WP 6.7+.

		$settings  = new Settings();
		$log       = new LogRepository();
		$repo      = new ExpirationRepository( $settings );
		$scheduler = SchedulerFactory::make();

		$actions = array(
			new DraftAction(),
			new TrashAction(),
			new PrivateAction(),
			new DeleteAction(),
			new StatusAction(),
			new CategoryAddAction(),
			new CategoryRemoveAction(),
			new CategoryReplaceAction(),
			new TitlePrefixAction(),
			new StickAction(),
			new UnstickAction(),
			new RedirectAction(),
			new GoneAction(),
		);

		/**
		 * Filters the available expiration actions.
		 *
		 * @param array<int|string,\WPPostExpires\Domain\ActionInterface> $actions Actions.
		 */
		$actions = (array) apply_filters( 'wppe_actions', $actions );

		$registry = new ActionRegistry( $actions );
		$runner   = new ExpirationRunner( $repo, $registry, $log );
		$migrator = new Migrator( $settings, $repo, $scheduler );

		$license = FreemiusLicense::detect();

		$this->services = array(
			'license'     => $license,
			'settings'    => $settings,
			'log'         => $log,
			'expirations' => $repo,
			'scheduler'   => $scheduler,
			'actions'     => $registry,
			'runner'      => $runner,
			'migrator'    => $migrator,
		);

		// Meta registration waits for `init`: custom post types are not
		// registered yet on `plugins_loaded`, so post_type_exists() would be
		// false for every one of them.
		add_action( 'init', array( $this, 'registerMeta' ), 20 );

		// Job hooks. Both schedulers dispatch a single integer post ID.
		add_action( 'wppe_run_expiration', array( $this, 'handleRunExpiration' ), 10, 1 );
		add_action( 'wppe_purge_log', array( $this, 'handlePurgeLog' ) );

		// A post deleted before its date must not leave queued jobs behind
		// (they would only log "Post no longer exists" later).
		add_action( 'before_delete_post', array( $this, 'handleDeletedPost' ), 10, 1 );

		// Front-end display (post-expired class, title prefix, post states) is
		// owned by FrontendDisplay. 1.2.5 ran its logic on `the_post`, which
		// meant a write query inside a read request; that is gone.
		//
		// Loading LegacyApi is not optional: under PSR-4 the global
		// XNPostExpires class only exists once this file has been required,
		// and themes in the wild call it directly.
		class_exists( LegacyApi::class );

		( new FrontendDisplay( $repo, $settings ) )->register();
		( new ExpiredResponse( $repo ) )->register();

		$templates = new Templates();
		$mailer    = new Mailer( $settings, $templates, $repo );
		$mailer->register();

		( new NoticeScheduler( $repo, $mailer, $settings ) )->register();

		$this->services['templates'] = $templates;
		$this->services['mailer']    = $mailer;

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			Commands::register();
		}

		$migrator->register();

		// Missed-date catch-up and health report.
		if ( class_exists( '\\WPPostExpires\\Health\\Module' ) ) {
			\WPPostExpires\Health\Module::register( $this );
		}

		if ( is_admin() ) {
			\WPPostExpires\Upsell\Module::register( $this );
		}

		// Paid build only: the folder is absent from the WordPress.org package.
		if ( is_readable( WPPE_PATH . 'src/Pro/Loader.php' ) ) {
			\WPPostExpires\Pro\Loader::boot( $this );
		}

		// After Action Scheduler is ready (init, priority 1).
		add_action( 'init', array( $this, 'maybeUpgrade' ), 30 );

		// The admin layer bootstraps itself from a single entry point, which
		// resolves services through the container and only instantiates the
		// screens when is_admin() is true.
		add_action( 'wppe_booted', array( '\\WPPostExpires\\Admin\\MetaBox', 'bootstrap' ) );

		/**
		 * Fires once every core service is available.
		 *
		 * @param Plugin $plugin Plugin instance.
		 */
		do_action( 'wppe_booted', $this );
	}

	/**
	 * Service accessor: 'scheduler', 'expirations', 'log', 'actions',
	 * 'settings', plus 'runner' and 'migrator'.
	 *
	 * @param string $service Service name.
	 * @return mixed|null
	 */
	public function get( string $service ) {
		return isset( $this->services[ $service ] ) ? $this->services[ $service ] : null;
	}

	/**
	 * Scheduler shortcut, typed for static analysis.
	 *
	 * @return SchedulerInterface|null
	 */
	/**
	 * License state, typed for static analysis. Never null: the detector falls
	 * back to a free license when no platform is loaded.
	 *
	 * @return LicenseInterface
	 */
	public function license(): LicenseInterface {
		$license = $this->get( 'license' );

		return $license instanceof LicenseInterface ? $license : new \WPPostExpires\License\AlwaysFreeLicense();
	}

	public function scheduler(): ?SchedulerInterface {
		$scheduler = $this->get( 'scheduler' );

		return $scheduler instanceof SchedulerInterface ? $scheduler : null;
	}

	/**
	 * Run a due expiration. Idempotent, see ExpirationRunner::run().
	 *
	 * @param int $postId Post identifier.
	 * @return void
	 */
	public function handleRunExpiration( $postId = 0 ): void {
		$runner = $this->get( 'runner' );

		if ( $runner instanceof ExpirationRunner ) {
			$runner->run( (int) $postId );
		}
	}

	/**
	 * Daily log purge.
	 *
	 * @return void
	 */
	public function handlePurgeLog(): void {
		$log      = $this->get( 'log' );
		$settings = $this->get( 'settings' );

		if ( $log instanceof LogRepository && $settings instanceof Settings ) {
			$log->purge( (int) $settings->get( 'log_retention', 90 ) );
		}
	}

	/**
	 * Drop the queued jobs of a permanently deleted post.
	 *
	 * @param int $postId Post identifier.
	 * @return void
	 */
	public function handleDeletedPost( $postId = 0 ): void {
		$scheduler = $this->scheduler();
		$postId    = (int) $postId;

		// Revisions, menu items, etc. never carry a date: skip the queries.
		if ( null === $scheduler || $postId <= 0 || ! metadata_exists( 'post', $postId, ExpirationRepository::META_EXPIRE_AT ) ) {
			return;
		}

		$scheduler->cancel( $postId );
	}

	/**
	 * Add the `post-expired` class to expired content.
	 *
	 * @param string[]   $classes Existing classes.
	 * @param string[]   $class   Additional classes passed by the caller.
	 * @param int|string $postId  Post identifier.
	 * @return string[]
	 */
	public function filterPostClass( $classes, $class = array(), $postId = 0 ): array {
		$classes = (array) $classes;
		$postId  = (int) $postId;

		if ( $postId <= 0 ) {
			return $classes;
		}

		$repo = $this->get( 'expirations' );

		// in_array guard: the Integration layer may add the same class, and a
		// duplicated class name in the attribute looks like a bug to users.
		if ( $repo instanceof ExpirationRepository && ! in_array( 'post-expired', $classes, true ) && $repo->isExpired( $postId ) ) {
			$classes[] = 'post-expired';
		}

		return $classes;
	}

	/**
	 * Register the `_wppe_*` meta for every supported post type.
	 *
	 * Runs on `init` so that custom post types are already declared.
	 *
	 * @return void
	 */
	public function maybeUpgrade(): void {
		// Updating a plugin does not run the activation hook: without this a
		// site coming from 1.2.5 would have no log table.
		if ( (int) get_option( Activator::SCHEMA_OPTION, 0 ) < Activator::SCHEMA_VERSION ) {
			Activator::activate();
		}

		if ( get_option( Activator::RESCHEDULE_OPTION ) ) {
			delete_option( Activator::RESCHEDULE_OPTION );
			$this->rescheduleUpcoming();
		}

		$this->migrateNow();
	}

	/**
	 * Convert 1.2.5 data on the first request after an update instead of
	 * waiting for the background job: until then old settings are ignored and
	 * expired titles lose their prefix. Large sites finish in the background.
	 *
	 * @return void
	 */
	private function migrateNow(): void {
		$migrator = $this->get( 'migrator' );

		if ( ! $migrator instanceof Migrator || $migrator->isComplete() || get_transient( 'wppe_migrating' ) ) {
			return;
		}

		set_transient( 'wppe_migrating', 1, MINUTE_IN_SECONDS );

		$deadline = time() + 10;

		do {
			$count = $migrator->runBatch();
		} while ( $count > 0 && time() < $deadline );
	}

	/**
	 * Deactivation cancels every job: queue the future ones again.
	 *
	 * @return void
	 */
	private function rescheduleUpcoming(): void {
		$repo      = $this->get( 'expirations' );
		$scheduler = $this->scheduler();
		$settings  = $this->get( 'settings' );

		if ( ! $repo instanceof ExpirationRepository || null === $scheduler || ! $settings instanceof Settings ) {
			return;
		}

		$before = $settings->get( 'notify_enabled', false ) ? (int) $settings->get( 'notify_before', 0 ) : 0;

		foreach ( $repo->upcoming( -1 ) as $expiration ) {
			$timestamp = (int) $expiration->timestamp();

			if ( $timestamp <= time() ) {
				continue;
			}

			$scheduler->schedule( $expiration->postId(), $timestamp );

			if ( $before > 0 && $timestamp - $before * DAY_IN_SECONDS > time() ) {
				$scheduler->scheduleNotice( $expiration->postId(), $timestamp - $before * DAY_IN_SECONDS );
			}
		}
	}

	public function registerMeta(): void {
		$repo = $this->get( 'expirations' );

		if ( ! $repo instanceof ExpirationRepository ) {
			return;
		}

		// Internal state, written only by the plugin's own code. Letting a user
		// write it (XML-RPC custom fields) would skip the capability checks of
		// the screens: a contributor could publish or redirect content.
		$authCallback = '__return_false';

		$definitions = array(
			ExpirationRepository::META_EXPIRE_AT  => array(
				'type'   => 'integer',
				'single' => true,
				'rest'   => false,
			),
			ExpirationRepository::META_ACTION     => array(
				'type'   => 'string',
				'single' => true,
				'rest'   => false,
			),
			ExpirationRepository::META_ARGS       => array(
				'type'   => 'object',
				'single' => true,
				// Free-form arguments have no fixed REST schema; exposing them
				// without one would make the whole meta registration invalid.
				'rest'   => false,
			),
			ExpirationRepository::META_NOTIFIED   => array(
				'type'   => 'integer',
				'single' => true,
				'rest'   => false,
			),
			ExpirationRepository::META_AS_ACTION  => array(
				'type'   => 'integer',
				'single' => true,
				'rest'   => false,
			),
			ExpirationRepository::META_EXPIRED_AT => array(
				'type'   => 'integer',
				'single' => true,
				'rest'   => false,
			),
		);

		foreach ( $repo->supportedPostTypes() as $postType ) {
			if ( ! post_type_exists( $postType ) ) {
				continue;
			}

			// The block editor can only save meta on types with this support.
			if ( function_exists( 'add_post_type_support' ) && ! post_type_supports( $postType, 'custom-fields' ) ) {
				add_post_type_support( $postType, 'custom-fields' );
			}

			foreach ( $definitions as $key => $definition ) {
				register_post_meta(
					$postType,
					$key,
					array(
						'type'          => $definition['type'],
						'single'        => $definition['single'],
						'show_in_rest'  => $definition['rest'],
						'auth_callback' => $authCallback,
					)
				);
			}
		}
	}
}
