<?php
/**
 * WP-CLI commands.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Cli;

use WPPostExpires\Domain\ActionType;
use WPPostExpires\Domain\Expiration;
use WPPostExpires\Domain\Result;
use WPPostExpires\Integration\FutureImporter;
use WPPostExpires\Integration\LegacyApi;
use WPPostExpires\Plugin;
use WP_CLI;

/**
 * Manage content expiration dates from the command line.
 *
 * The whole class is only loaded when WP_CLI is defined, see register().
 */
final class Commands {

	/**
	 * Batch size used by the migration command.
	 */
	const BATCH_SIZE = 200;

	/**
	 * Register the command namespace with WP-CLI.
	 *
	 * @return void
	 */
	public static function register(): void {
		if ( ! defined( 'WP_CLI' ) || ! constant( 'WP_CLI' ) || ! class_exists( '\\WP_CLI' ) ) {
			return;
		}

		WP_CLI::add_command( 'post-expires', self::class );
	}

	/**
	 * Lists the content that has an expiration date.
	 *
	 * ## OPTIONS
	 *
	 * [--limit=<number>]
	 * : How many rows to show. Default 50.
	 *
	 * [--offset=<number>]
	 * : How many rows to skip. Default 0.
	 *
	 * [--due-only]
	 * : Only list content whose date is already in the past.
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 *   - count
	 *   - ids
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp post-expires list
	 *     wp post-expires list --due-only --format=ids
	 *
	 * @subcommand list
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function list( $args, $assoc_args ): void {
		$limit  = (int) $this->flag( $assoc_args, 'limit', '50' );
		$offset = (int) $this->flag( $assoc_args, 'offset', '0' );
		$format = (string) $this->flag( $assoc_args, 'format', 'table' );
		$due    = isset( $assoc_args['due-only'] );
		$now    = (int) current_time( 'timestamp', true );

		$limit  = ( $limit > 0 ) ? $limit : 50;
		$offset = max( 0, $offset );

		$expirations = $this->repository()->upcoming( $limit, $offset );
		$rows        = array();

		foreach ( $expirations as $expiration ) {
			if ( ! $expiration instanceof Expiration || ! $expiration->hasDate() ) {
				continue;
			}

			if ( $due && ! $expiration->isDue( $now ) ) {
				continue;
			}

			$post_id = $expiration->postId();
			$post    = get_post( $post_id );

			$rows[] = array(
				'id'        => $post_id,
				'post_type' => ( $post instanceof \WP_Post ) ? $post->post_type : '-',
				'status'    => ( $post instanceof \WP_Post ) ? $post->post_status : '-',
				'title'     => ( $post instanceof \WP_Post ) ? $post->post_title : '-',
				'expire_at' => $this->formatTimestamp( $expiration->timestamp() ),
				'action'    => $expiration->action(),
				'due'       => $expiration->isDue( $now ) ? 'yes' : 'no',
			);
		}

		if ( empty( $rows ) ) {
			WP_CLI::log( __( 'No content with an expiration date was found.', 'wp-post-expires' ) );

			return;
		}

		if ( 'ids' === $format ) {
			WP_CLI::log( implode( ' ', wp_list_pluck( $rows, 'id' ) ) );

			return;
		}

		\WP_CLI\Utils\format_items(
			$format,
			$rows,
			array( 'id', 'post_type', 'status', 'title', 'expire_at', 'action', 'due' )
		);
	}

	/**
	 * Sets the expiration date of one piece of content.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : The post ID.
	 *
	 * <date>
	 * : The expiration date, in site time. Anything strtotime() understands,
	 * for instance "2027-01-31 08:00" or "+30 days".
	 *
	 * [--action=<action>]
	 * : The action to apply. Defaults to the configured default action.
	 *
	 * [--args=<json>]
	 * : Action arguments, as a JSON object, for instance '{"prefix":"Expired:"}'.
	 *
	 * ## EXAMPLES
	 *
	 *     wp post-expires set 42 "2027-01-31 08:00" --action=draft
	 *     wp post-expires set 42 "+30 days" --action=title_prefix --args='{"prefix":"Old:"}'
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function set( $args, $assoc_args ): void {
		$post_id = isset( $args[0] ) ? (int) $args[0] : 0;
		$raw     = isset( $args[1] ) ? (string) $args[1] : '';
		$post    = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			WP_CLI::error( sprintf( /* translators: %d: post ID. */ __( 'No content found with ID %d.', 'wp-post-expires' ), $post_id ) );
		}

		$timestamp = $this->parseDate( $raw );

		if ( null === $timestamp ) {
			WP_CLI::error( sprintf( /* translators: %s: user supplied date. */ __( 'Could not understand the date "%s".', 'wp-post-expires' ), $raw ) );
		}

		$action = (string) $this->flag( $assoc_args, 'action', (string) $this->settings()->get( 'default_action', ActionType::DRAFT ) );

		// The registry also holds the Pro and `wppe_actions` slugs.
		$known = array_keys( \WPPostExpires\Admin\MetaBox::actionLabels() );

		if ( ! ActionType::isValid( $action ) && ! in_array( $action, $known, true ) ) {
			WP_CLI::error(
				sprintf(
					/* translators: 1: action slug, 2: comma separated list of valid slugs. */
					__( 'Unknown action "%1$s". Valid actions: %2$s.', 'wp-post-expires' ),
					$action,
					implode( ', ', array_unique( array_merge( array_keys( ActionType::all() ), $known ) ) )
				)
			);
		}

		$action_args = $this->parseArgs( (string) $this->flag( $assoc_args, 'args', '' ) );
		$missing     = array_diff( ActionType::requiresArgs( $action ), array_keys( $action_args ) );

		if ( ! empty( $missing ) ) {
			WP_CLI::error(
				sprintf(
					/* translators: 1: action slug, 2: comma separated argument names. */
					__( 'The action "%1$s" requires the following arguments: %2$s.', 'wp-post-expires' ),
					$action,
					implode( ', ', $missing )
				)
			);
		}

		$this->repository()->save( new Expiration( $post_id, $timestamp, $action, $action_args ) );
		$this->rescheduleNotice( $post_id, $timestamp );

		WP_CLI::success(
			sprintf(
				/* translators: 1: post ID, 2: formatted date, 3: action slug. */
				__( 'Content %1$d expires on %2$s, action "%3$s".', 'wp-post-expires' ),
				$post_id,
				$this->formatTimestamp( $timestamp ),
				$action
			)
		);
	}

	/**
	 * Removes the expiration date of one piece of content.
	 *
	 * ## OPTIONS
	 *
	 * <post_id>
	 * : The post ID.
	 *
	 * [--yes]
	 * : Do not prompt for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp post-expires clear 42
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function clear( $args, $assoc_args ): void {
		$post_id = isset( $args[0] ) ? (int) $args[0] : 0;

		if ( ! get_post( $post_id ) instanceof \WP_Post ) {
			WP_CLI::error( sprintf( /* translators: %d: post ID. */ __( 'No content found with ID %d.', 'wp-post-expires' ), $post_id ) );
		}

		if ( ! $this->repository()->find( $post_id )->hasDate() ) {
			WP_CLI::warning( sprintf( /* translators: %d: post ID. */ __( 'Content %d has no expiration date.', 'wp-post-expires' ), $post_id ) );

			return;
		}

		WP_CLI::confirm(
			sprintf( /* translators: %d: post ID. */ __( 'Remove the expiration date of content %d?', 'wp-post-expires' ), $post_id ),
			$assoc_args
		);

		$this->repository()->clear( $post_id );

		$scheduler = $this->service( 'scheduler' );

		if ( is_object( $scheduler ) && method_exists( $scheduler, 'cancel' ) ) {
			$scheduler->cancel( $post_id );
		}

		delete_post_meta( $post_id, '_wppe_notified_at' );

		WP_CLI::success( sprintf( /* translators: %d: post ID. */ __( 'Expiration date removed from content %d.', 'wp-post-expires' ), $post_id ) );
	}

	/**
	 * Runs the expiration action now, without waiting for the scheduler.
	 *
	 * ## OPTIONS
	 *
	 * [<post_id>]
	 * : Only run this piece of content. Omit to run every scheduled one.
	 *
	 * [--due-only]
	 * : Only run content whose date is already in the past. Implied when no
	 * post ID is given.
	 *
	 * [--yes]
	 * : Do not prompt for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp post-expires run 42
	 *     wp post-expires run --due-only
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function run( $args, $assoc_args ): void {
		$runner = $this->runner();
		$now    = (int) current_time( 'timestamp', true );

		if ( isset( $args[0] ) ) {
			$post_id = (int) $args[0];

			if ( ! get_post( $post_id ) instanceof \WP_Post ) {
				WP_CLI::error( sprintf( /* translators: %d: post ID. */ __( 'No content found with ID %d.', 'wp-post-expires' ), $post_id ) );
			}

			$expiration = $this->repository()->find( $post_id );

			if ( ! $expiration->hasDate() ) {
				WP_CLI::error( sprintf( /* translators: %d: post ID. */ __( 'Content %d has no expiration date.', 'wp-post-expires' ), $post_id ) );
			}

			if ( isset( $assoc_args['due-only'] ) && ! $expiration->isDue( $now ) ) {
				WP_CLI::warning( sprintf( /* translators: %d: post ID. */ __( 'Content %d is not due yet, nothing was run.', 'wp-post-expires' ), $post_id ) );

				return;
			}

			WP_CLI::confirm(
				sprintf(
					/* translators: 1: post ID, 2: action slug. */
					__( 'Run the action "%2$s" on content %1$d now? This changes the content.', 'wp-post-expires' ),
					$post_id,
					$expiration->action()
				),
				$assoc_args
			);

			// The runner never acts ahead of time: bring a future date back
			// one minute, as the "Run now" button of the Upcoming screen does.
			if ( ! $expiration->isDue( $now ) ) {
				$scheduler = $this->schedulerOrNull();
				if ( null !== $scheduler ) {
					$scheduler->cancel( $post_id );
				}
				$this->repository()->save( $expiration->withTimestamp( time() - MINUTE_IN_SECONDS ) );
			}

			$this->reportResult( $post_id, $runner->run( $post_id ) );

			return;
		}

		$due_only    = true;
		$expirations = array();
		$offset      = 0;

		do {
			$batch = $this->repository()->upcoming( self::BATCH_SIZE, $offset );

			foreach ( $batch as $expiration ) {
				if ( $expiration instanceof Expiration && $expiration->hasDate() && ( ! $due_only || $expiration->isDue( $now ) ) ) {
					$expirations[] = $expiration;
				}
			}

			$offset += self::BATCH_SIZE;
		} while ( count( $batch ) === self::BATCH_SIZE );

		if ( empty( $expirations ) ) {
			WP_CLI::success( __( 'Nothing is due.', 'wp-post-expires' ) );

			return;
		}

		WP_CLI::confirm(
			sprintf(
				/* translators: %d: number of posts. */
				_n(
					'Run the expiration action on %d piece of content now? This changes the content.',
					'Run the expiration action on %d pieces of content now? This changes the content.',
					count( $expirations ),
					'wp-post-expires'
				),
				count( $expirations )
			),
			$assoc_args
		);

		$progress = \WP_CLI\Utils\make_progress_bar( __( 'Running expirations', 'wp-post-expires' ), count( $expirations ) );
		$counts   = array(
			Result::SUCCESS => 0,
			Result::SKIPPED => 0,
			Result::FAILED  => 0,
		);

		foreach ( $expirations as $expiration ) {
			$result = $runner->run( $expiration->postId() );
			$status = ( $result instanceof Result ) ? $result->status() : Result::FAILED;

			if ( isset( $counts[ $status ] ) ) {
				++$counts[ $status ];
			}

			$progress->tick();
		}

		$progress->finish();

		WP_CLI::success(
			sprintf(
				/* translators: 1: success count, 2: skipped count, 3: failed count. */
				__( 'Done. %1$d succeeded, %2$d skipped, %3$d failed.', 'wp-post-expires' ),
				$counts[ Result::SUCCESS ],
				$counts[ Result::SKIPPED ],
				$counts[ Result::FAILED ]
			)
		);
	}

	/**
	 * Migrates the 1.2.5 expiration data to the 2.0 storage.
	 *
	 * The legacy meta is left in place so that the migration can be run again
	 * safely and so that a rollback stays possible.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be migrated without writing anything.
	 *
	 * [--overwrite]
	 * : Overwrite content that already has a 2.0 expiration date.
	 *
	 * [--yes]
	 * : Do not prompt for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp post-expires migrate --dry-run
	 *     wp post-expires migrate
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function migrate( $args, $assoc_args ): void {
		global $wpdb;

		$dry_run   = isset( $assoc_args['dry-run'] );
		$overwrite = isset( $assoc_args['overwrite'] );

		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> ''",
				LegacyApi::META_LEGACY
			)
		);

		if ( 0 === $total ) {
			WP_CLI::success( __( 'No 1.2.5 data to migrate.', 'wp-post-expires' ) );

			return;
		}

		WP_CLI::log(
			sprintf(
				/* translators: %d: number of posts. */
				_n( '%d piece of content carries 1.2.5 data.', '%d pieces of content carry 1.2.5 data.', $total, 'wp-post-expires' ),
				$total
			)
		);

		if ( $dry_run ) {
			WP_CLI::success( __( 'Dry run: nothing was written.', 'wp-post-expires' ) );

			return;
		}

		WP_CLI::confirm( __( 'Migrate this data to the 2.0 storage?', 'wp-post-expires' ), $assoc_args );

		$delegated = $this->delegateMigration( $overwrite );

		if ( null !== $delegated ) {
			WP_CLI::success( $delegated );

			return;
		}

		$migrated  = 0;
		$skipped   = 0;
		$failed    = 0;
		$last_id   = 0;
		$progress  = \WP_CLI\Utils\make_progress_bar( __( 'Migrating', 'wp-post-expires' ), $total );
		$scheduler = $this->service( 'scheduler' );

		do {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta}
					WHERE meta_key = %s AND meta_value <> '' AND post_id > %d
					ORDER BY post_id ASC LIMIT %d",
					LegacyApi::META_LEGACY,
					$last_id,
					self::BATCH_SIZE
				)
			);

			if ( ! is_array( $ids ) || empty( $ids ) ) {
				break;
			}

			foreach ( $ids as $raw_id ) {
				$post_id = (int) $raw_id;
				$last_id = max( $last_id, $post_id );
				$progress->tick();

				if ( ! get_post( $post_id ) instanceof \WP_Post ) {
					++$skipped;
					continue;
				}

				if ( ! $overwrite && $this->repository()->find( $post_id )->hasDate() ) {
					++$skipped;
					continue;
				}

				$raw       = get_post_meta( $post_id, LegacyApi::META_LEGACY, true );
				$timestamp = is_string( $raw ) ? LegacyApi::parseLegacyDate( $raw ) : null;

				if ( null === $timestamp ) {
					++$failed;
					continue;
				}

				$action = LegacyApi::action( $post_id );
				$action = ActionType::isValid( $action ) ? $action : ActionType::DRAFT;

				$action_args = array();
				$prefix      = LegacyApi::prefix( $post_id );

				if ( ActionType::TITLE_PREFIX === $action && '' !== $prefix ) {
					$action_args['prefix'] = $prefix;
				}

				try {
					$this->repository()->save( new Expiration( $post_id, $timestamp, $action, $action_args ) );

					if ( is_object( $scheduler ) && method_exists( $scheduler, 'schedule' ) && $scheduler->isAvailable() ) {
						$scheduler->schedule( $post_id, $timestamp );
					}

					++$migrated;
				} catch ( \Throwable $e ) {
					++$failed;
					WP_CLI::debug( sprintf( '#%d: %s', $post_id, $e->getMessage() ), 'post-expires' );
				}
			}

			LegacyApi::flush();
		} while ( count( $ids ) === self::BATCH_SIZE );

		$progress->finish();

		WP_CLI::success(
			sprintf(
				/* translators: 1: migrated count, 2: skipped count, 3: failed count. */
				__( 'Migration finished. %1$d migrated, %2$d skipped, %3$d failed.', 'wp-post-expires' ),
				$migrated,
				$skipped,
				$failed
			)
		);
	}

	/**
	 * Imports the expiration dates of PublishPress Future.
	 *
	 * PublishPress Future is never modified nor deactivated by this command.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would be imported without writing anything.
	 *
	 * [--overwrite]
	 * : Overwrite content that already has a WP Post Expires date.
	 *
	 * [--yes]
	 * : Do not prompt for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     wp post-expires import-future --dry-run
	 *     wp post-expires import-future --overwrite
	 *
	 * @subcommand import-future
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function import_future( $args, $assoc_args ): void {
		$importer = new FutureImporter( $this->repository(), $this->schedulerOrNull() );
		$preview  = $importer->preview();

		if ( ! $preview['detected'] ) {
			WP_CLI::warning( __( 'PublishPress Future was not detected on this site.', 'wp-post-expires' ) );
		}

		if ( 0 === $preview['total'] ) {
			WP_CLI::success( __( 'No PublishPress Future expiration date to import.', 'wp-post-expires' ) );

			return;
		}

		$rows = array();

		foreach ( $preview['by_post_type'] as $post_type => $count ) {
			$object = get_post_type_object( (string) $post_type );

			$rows[] = array(
				'post_type' => $post_type,
				'label'     => ( null !== $object ) ? $object->labels->name : $post_type,
				'count'     => $count,
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'post_type', 'label', 'count' ) );

		WP_CLI::log(
			sprintf(
				/* translators: %d: number of posts. */
				__( '%d already have a WP Post Expires date and will be skipped unless --overwrite is used.', 'wp-post-expires' ),
				$preview['conflicts']
			)
		);

		if ( isset( $assoc_args['dry-run'] ) ) {
			WP_CLI::success( __( 'Dry run: nothing was written.', 'wp-post-expires' ) );

			return;
		}

		WP_CLI::confirm(
			sprintf(
				/* translators: %d: number of posts. */
				_n(
					'Import %d expiration date from PublishPress Future?',
					'Import %d expiration dates from PublishPress Future?',
					$preview['total'],
					'wp-post-expires'
				),
				$preview['total']
			),
			$assoc_args
		);

		$progress = \WP_CLI\Utils\make_progress_bar( __( 'Importing', 'wp-post-expires' ), $preview['total'] );

		$report = $importer->import(
			isset( $assoc_args['overwrite'] ),
			static function () use ( $progress ) {
				$progress->tick();
			}
		);

		$progress->finish();

		foreach ( $report['errors'] as $error ) {
			WP_CLI::warning( $error );
		}

		WP_CLI::success(
			sprintf(
				/* translators: 1: imported count, 2: skipped count, 3: failed count. */
				__( 'Import finished. %1$d imported, %2$d skipped, %3$d failed.', 'wp-post-expires' ),
				$report['imported'],
				$report['skipped'],
				$report['failed']
			)
		);
	}

	/**
	 * Hand the migration over to a dedicated service when the core provides one.
	 *
	 * @param bool $overwrite Overwrite flag.
	 * @return string|null A success message, or null to run the fallback.
	 */
	private function delegateMigration( bool $overwrite ): ?string {
		$migrator = $this->service( 'migrator' );

		if ( ! is_object( $migrator ) ) {
			return null;
		}

		// The core migrator owns the canonical conversion. It never overwrites
		// a 2.0 value, so --overwrite falls back to the local loop below.
		if ( $overwrite || ! method_exists( $migrator, 'runBatch' ) ) {
			return null;
		}

		$processed = 0;
		$guard     = 0;

		do {
			$count      = (int) $migrator->runBatch( true );
			$processed += $count;
			++$guard;

			LegacyApi::flush();
		} while ( $count > 0 && $guard < 10000 );

		return sprintf(
			/* translators: %d: number of posts. */
			_n(
				'Migration finished, %d piece of content processed.',
				'Migration finished, %d pieces of content processed.',
				$processed,
				'wp-post-expires'
			),
			$processed
		);
	}

	/**
	 * Print a run result with the right WP-CLI severity.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $result  Result returned by the runner.
	 * @return void
	 */
	private function reportResult( int $post_id, $result ): void {
		if ( ! $result instanceof Result ) {
			WP_CLI::error( sprintf( /* translators: %d: post ID. */ __( 'The runner returned no result for content %d.', 'wp-post-expires' ), $post_id ) );
		}

		$message = '' !== $result->message()
			? $result->message()
			: sprintf( /* translators: %d: post ID. */ __( 'Content %d processed.', 'wp-post-expires' ), $post_id );

		if ( $result->isSuccess() ) {
			WP_CLI::success( $message );

			return;
		}

		if ( Result::SKIPPED === $result->status() ) {
			WP_CLI::warning( $message );

			return;
		}

		WP_CLI::error( $message );
	}

	/**
	 * Re-arm the advance notice after a date change.
	 *
	 * @param int $post_id   Post ID.
	 * @param int $timestamp New expiration timestamp.
	 * @return void
	 */
	private function rescheduleNotice( int $post_id, int $timestamp ): void {
		delete_post_meta( $post_id, '_wppe_notified_at' );

		$scheduler = $this->service( 'scheduler' );

		if ( ! is_object( $scheduler ) || ! method_exists( $scheduler, 'schedule' ) ) {
			return;
		}

		if ( method_exists( $scheduler, 'isAvailable' ) && ! $scheduler->isAvailable() ) {
			WP_CLI::warning( __( 'The scheduler is not available, the date was stored but no task was queued.', 'wp-post-expires' ) );

			return;
		}

		$scheduler->schedule( $post_id, $timestamp );

		$before = (int) $this->settings()->get( 'notify_before', 0 );

		if ( $before > 0 && method_exists( $scheduler, 'scheduleNotice' ) ) {
			$notice_at = $timestamp - ( $before * DAY_IN_SECONDS );

			if ( $notice_at > (int) current_time( 'timestamp', true ) ) {
				$scheduler->scheduleNotice( $post_id, $notice_at );
			}
		}
	}

	/**
	 * Parse a user supplied date, interpreted in site time.
	 *
	 * @param string $raw Raw value.
	 * @return int|null UTC timestamp.
	 */
	private function parseDate( string $raw ): ?int {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return null;
		}

		if ( ctype_digit( $raw ) ) {
			return (int) $raw;
		}

		try {
			$date = new \DateTimeImmutable( $raw, wp_timezone() );
		} catch ( \Exception $e ) {
			return null;
		}

		return $date->getTimestamp();
	}

	/**
	 * Parse the --args JSON object.
	 *
	 * @param string $raw Raw JSON.
	 * @return array<string, mixed>
	 */
	private function parseArgs( string $raw ): array {
		$raw = trim( $raw );

		if ( '' === $raw ) {
			return array();
		}

		$decoded = json_decode( $raw, true );

		if ( ! is_array( $decoded ) ) {
			WP_CLI::error( __( 'The --args value must be a JSON object.', 'wp-post-expires' ) );
		}

		return $decoded;
	}

	/**
	 * Format a UTC timestamp in site time.
	 *
	 * @param int|null $timestamp UTC timestamp.
	 * @return string
	 */
	private function formatTimestamp( ?int $timestamp ): string {
		if ( null === $timestamp ) {
			return '-';
		}

		return (string) wp_date( 'Y-m-d H:i', $timestamp );
	}

	/**
	 * Read an associative argument with a default.
	 *
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @param string                $key        Argument name.
	 * @param string                $default    Default value.
	 * @return string
	 */
	private function flag( array $assoc_args, string $key, string $default ): string {
		return isset( $assoc_args[ $key ] ) && is_scalar( $assoc_args[ $key ] )
			? (string) $assoc_args[ $key ]
			: $default;
	}

	/**
	 * Fetch a service from the plugin container.
	 *
	 * @param string $name Service name.
	 * @return mixed|null
	 */
	private function service( string $name ) {
		try {
			return Plugin::instance()->get( $name );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * The expiration repository.
	 *
	 * @return \WPPostExpires\Repository\ExpirationRepository
	 */
	private function repository() {
		$repository = $this->service( 'expirations' );

		if ( ! is_object( $repository ) ) {
			WP_CLI::error( __( 'WP Post Expires is not fully loaded, the repository is missing.', 'wp-post-expires' ) );
		}

		return $repository;
	}

	/**
	 * The plugin settings.
	 *
	 * @return \WPPostExpires\Settings
	 */
	private function settings() {
		$settings = $this->service( 'settings' );

		if ( ! is_object( $settings ) ) {
			WP_CLI::error( __( 'WP Post Expires is not fully loaded, the settings are missing.', 'wp-post-expires' ) );
		}

		return $settings;
	}

	/**
	 * The expiration runner.
	 *
	 * @return \WPPostExpires\Domain\ExpirationRunner
	 */
	private function runner() {
		$runner = $this->service( 'runner' );

		if ( is_object( $runner ) && method_exists( $runner, 'run' ) ) {
			return $runner;
		}

		$registry = $this->service( 'actions' );
		$log      = $this->service( 'log' );

		if ( ! is_object( $registry ) || ! is_object( $log ) ) {
			WP_CLI::error( __( 'WP Post Expires is not fully loaded, the runner is missing.', 'wp-post-expires' ) );
		}

		return new \WPPostExpires\Domain\ExpirationRunner( $this->repository(), $registry, $log );
	}

	/**
	 * The scheduler, when the container exposes one.
	 *
	 * @return \WPPostExpires\Scheduler\SchedulerInterface|null
	 */
	private function schedulerOrNull() {
		$scheduler = $this->service( 'scheduler' );

		return ( $scheduler instanceof \WPPostExpires\Scheduler\SchedulerInterface ) ? $scheduler : null;
	}
}
