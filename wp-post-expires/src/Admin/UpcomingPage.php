<?php
/**
 * Expirations dashboard (top level menu).
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

use WPPostExpires\Domain\Expiration;
use WPPostExpires\Domain\Result;
use WPPostExpires\Repository\ExpirationRepository;
use WPPostExpires\Repository\LogRepository;
use WPPostExpires\Scheduler\SchedulerInterface;

/**
 * Registers the top level "Expirations" menu and renders the dashboard:
 * summary cards, getting started checklist and the scheduled items grouped
 * by day, with one-click actions.
 */
final class UpcomingPage {

	/** Page slug, also used as the parent slug of the whole menu. */
	const SLUG = 'wppe-upcoming';

	/** Capability required. */
	const CAPABILITY = 'edit_posts';

	/** `admin_post` action used to cancel a single expiration. */
	const CANCEL_ACTION = 'wppe_cancel_expiration';

	/** `admin_post` action used to run a single expiration immediately. */
	const RUN_ACTION = 'wppe_run_expiration_now';

	/** `admin_post` action used to postpone a single expiration. */
	const POSTPONE_ACTION = 'wppe_postpone_expiration';

	/** Rows read from the repository. */
	const WINDOW = 500;

	/** Rows per page. */
	const PER_PAGE = 25;

	/**
	 * Screen hook suffix, filled in once the menu is registered.
	 *
	 * @var string
	 */
	public static $hook = '';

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
	 * Log repository.
	 *
	 * @var LogRepository|null
	 */
	private $log;

	/**
	 * Constructor.
	 *
	 * @param ExpirationRepository $expirations Expiration repository.
	 * @param SchedulerInterface   $scheduler   Scheduler.
	 * @param LogRepository|null   $log         Log repository.
	 */
	public function __construct( ExpirationRepository $expirations, SchedulerInterface $scheduler, ?LogRepository $log = null ) {
		$this->expirations = $expirations;
		$this->scheduler   = $scheduler;
		$this->log         = $log;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'registerMenu' ), 9 );
		add_action( 'admin_post_' . self::CANCEL_ACTION, array( $this, 'handleCancel' ) );
		add_action( 'admin_post_' . self::RUN_ACTION, array( $this, 'handleRunNow' ) );
		add_action( 'admin_post_' . self::POSTPONE_ACTION, array( $this, 'handlePostpone' ) );
		Onboarding::hooks();
	}

	/**
	 * Alias of {@see UpcomingPage::hooks()}.
	 *
	 * @return void
	 */
	public function register(): void {
		$this->hooks();
	}

	/**
	 * Register the top level menu and its first sub page.
	 *
	 * @return void
	 */
	public function registerMenu(): void {
		$hook = add_menu_page(
			__( 'Expirations', 'wp-post-expires' ),
			__( 'Expirations', 'wp-post-expires' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-clock',
			76
		);

		self::$hook = is_string( $hook ) ? $hook : '';

		add_submenu_page(
			self::SLUG,
			__( 'Expirations overview', 'wp-post-expires' ),
			__( 'Overview', 'wp-post-expires' ),
			self::CAPABILITY,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Current view filter.
	 *
	 * @return string
	 */
	private static function requestView(): string {
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( (string) $_GET['view'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.

		return in_array( $view, array( 'all', 'overdue', 'today', 'week', 'month' ), true ) ? $view : 'all';
	}

	/**
	 * Rows the current user may see, soonest first.
	 *
	 * @return array<int, array<string,mixed>>
	 */
	private function rows(): array {
		$now    = time();
		$today  = (string) wp_date( 'Y-m-d', $now );
		$labels = MetaBox::actionLabels();
		$type   = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$search = isset( $_GET['s'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$rows   = array();

		foreach ( $this->expirations->upcoming( self::WINDOW, 0 ) as $expiration ) {
			if ( ! $expiration instanceof Expiration || ! $expiration->hasDate() ) {
				continue;
			}

			$post = get_post( $expiration->postId() );

			if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}

			if ( '' !== $type && $post->post_type !== $type ) {
				continue;
			}

			$title = '' !== $post->post_title ? $post->post_title : __( '(no title)', 'wp-post-expires' );

			if ( '' !== $search && false === stripos( $title, $search ) ) {
				continue;
			}

			$timestamp = (int) $expiration->timestamp();
			$day       = (string) wp_date( 'Y-m-d', $timestamp );

			$rows[] = array(
				'post_id'   => $post->ID,
				'title'     => $title,
				'post_type' => $post->post_type,
				'status'    => $post->post_status,
				'timestamp' => $timestamp,
				'day'       => $day,
				'urgency'   => Presenter::urgency( $timestamp, $now, $today, $day ),
				'action'    => $expiration->action(),
				'label'     => Presenter::actionLabel( $expiration->action(), $labels ),
				'args'      => $expiration->args(),
			);
		}

		return $rows;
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

		$now      = time();
		$stats    = new DashboardStats( $this->expirations, $this->log );
		$view     = self::requestView();
		$all      = $this->rows();
		$rows     = Presenter::filterView( $all, $view, $now );
		$total    = count( $rows );
		$page     = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- pagination.
		$pages    = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page     = min( $page, $pages );
		$visible  = array_slice( $rows, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		$filtered = 'all' !== $view || ! empty( $_GET['s'] ) || ! empty( $_GET['post_type'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.

		$subtitle = sprintf(
			/* translators: %s: site time zone name. */
			__( 'What expires, when, and what happens then. Times are in the site time zone (%s).', 'wp-post-expires' ),
			MetaBox::timezoneLabel()
		);

		Layout::open( self::SLUG, __( 'Overview', 'wp-post-expires' ), $subtitle );

		if ( current_user_can( 'manage_options' ) ) {
			$settings = function_exists( 'wppe' ) ? wppe()->get( 'settings' ) : null;

			if ( $settings instanceof \WPPostExpires\Settings ) {
				( new Onboarding( $settings, $this->expirations, $stats ) )->render();
			}
		}

		$this->renderCards( $stats, $now );

		if ( array() === $all && ! $filtered ) {
			$this->renderEmpty();
		} else {
			$this->renderToolbar( $view, $all, $now );

			if ( array() === $visible ) {
				Layout::emptyState(
					'search',
					__( 'Nothing matches these filters', 'wp-post-expires' ),
					__( 'Try another period or clear the search.', 'wp-post-expires' ),
					array(
						array(
							'url'   => admin_url( 'admin.php?page=' . self::SLUG ),
							'label' => __( 'Show everything', 'wp-post-expires' ),
						),
					)
				);
			} else {
				$this->renderList( $visible, $now );
				$this->renderPagination( $page, $pages, $total );
			}
		}

		do_action( 'wppe_screen_footer', self::SLUG );

		Layout::close();
	}

	/**
	 * Summary cards.
	 *
	 * @param DashboardStats $stats Figures.
	 * @param int            $now   Current UTC timestamp.
	 * @return void
	 */
	private function renderCards( DashboardStats $stats, int $now ): void {
		$base    = admin_url( 'admin.php?page=' . self::SLUG );
		$overdue = $stats->overdue();
		$failed  = $stats->logged( Result::FAILED, 30 );
		$cards   = array();

		if ( $overdue > 0 ) {
			$cards[] = array(
				'value' => $overdue,
				'label' => __( 'Overdue', 'wp-post-expires' ),
				'hint'  => __( 'Date passed, not applied yet', 'wp-post-expires' ),
				'url'   => add_query_arg( 'view', 'overdue', $base ),
				'tone'  => 'critical',
				'icon'  => 'warning',
			);
		}

		$cards[] = array(
			'value' => $stats->pending( $now + 7 * DAY_IN_SECONDS, $now ),
			'label' => __( 'Next 7 days', 'wp-post-expires' ),
			'hint'  => __( 'Expiring this week', 'wp-post-expires' ),
			'url'   => add_query_arg( 'view', 'week', $base ),
			'tone'  => 'attention',
			'icon'  => 'calendar-alt',
		);
		$cards[] = array(
			'value' => $stats->pending( $now + 30 * DAY_IN_SECONDS, $now ),
			'label' => __( 'Next 30 days', 'wp-post-expires' ),
			'hint'  => __( 'Expiring this month', 'wp-post-expires' ),
			'url'   => add_query_arg( 'view', 'month', $base ),
			'tone'  => 'neutral',
			'icon'  => 'calendar',
		);
		$cards[] = array(
			'value' => $stats->undated(),
			'label' => __( 'Without a date', 'wp-post-expires' ),
			'hint'  => __( 'Published, online forever', 'wp-post-expires' ),
			'url'   => add_query_arg( PostListColumn::FILTER_VAR, 'none', admin_url( 'edit.php' ) ),
			'tone'  => 'neutral',
			'icon'  => 'admin-page',
		);

		if ( current_user_can( LogPage::CAPABILITY ) ) {
			$cards[] = array(
				'value' => $failed,
				'label' => __( 'Failed', 'wp-post-expires' ),
				'hint'  => __( 'Last 30 days', 'wp-post-expires' ),
				'url'   => add_query_arg(
					array(
						'wppe_status' => Result::FAILED,
						'wppe_period' => 30,
					),
					admin_url( 'admin.php?page=' . LogPage::SLUG )
				),
				'tone'  => $failed > 0 ? 'critical' : 'good',
				'icon'  => $failed > 0 ? 'dismiss' : 'yes-alt',
			);
		}
		?>
		<ul class="wppe-cards" aria-label="<?php esc_attr_e( 'Summary', 'wp-post-expires' ); ?>">
			<?php foreach ( $cards as $card ) : ?>
				<li class="wppe-stat wppe-stat--<?php echo esc_attr( $card['tone'] ); ?>">
					<a class="wppe-stat__link" href="<?php echo esc_url( $card['url'] ); ?>">
						<span class="wppe-stat__icon dashicons dashicons-<?php echo esc_attr( $card['icon'] ); ?>" aria-hidden="true"></span>
						<span class="wppe-stat__value"><?php echo esc_html( number_format_i18n( (int) $card['value'] ) ); ?></span>
						<span class="wppe-stat__label"><?php echo esc_html( $card['label'] ); ?></span>
						<span class="wppe-stat__hint"><?php echo esc_html( $card['hint'] ); ?></span>
					</a>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}

	/**
	 * Empty state of a site with nothing scheduled.
	 *
	 * @return void
	 */
	private function renderEmpty(): void {
		$types = $this->expirations->supportedPostTypes();
		$first = array() !== $types ? (string) reset( $types ) : 'post';

		Layout::emptyState(
			'clock',
			__( 'Nothing is scheduled to expire', 'wp-post-expires' ),
			__( 'Open a post, find the Expiration panel in the editor sidebar, and pick a date. You can also set dates for many posts at once with Bulk Edit in the post list.', 'wp-post-expires' ),
			array(
				array(
					'url'     => 'post' === $first ? admin_url( 'edit.php' ) : admin_url( 'edit.php?post_type=' . $first ),
					'label'   => __( 'Open my content', 'wp-post-expires' ),
					'primary' => true,
				),
				array(
					'url'   => 'post' === $first ? admin_url( 'post-new.php' ) : admin_url( 'post-new.php?post_type=' . $first ),
					'label' => __( 'Write a new post', 'wp-post-expires' ),
				),
			)
		);
	}

	/**
	 * Period chips, type filter and search.
	 *
	 * @param string                          $view Current view.
	 * @param array<int, array<string,mixed>> $all  Every visible row.
	 * @param int                             $now  Current UTC timestamp.
	 * @return void
	 */
	private function renderToolbar( string $view, array $all, int $now ): void {
		$views = array(
			'all'     => __( 'All', 'wp-post-expires' ),
			'overdue' => __( 'Overdue', 'wp-post-expires' ),
			'today'   => __( 'Today', 'wp-post-expires' ),
			'week'    => __( '7 days', 'wp-post-expires' ),
			'month'   => __( '30 days', 'wp-post-expires' ),
		);

		$type   = isset( $_GET['post_type'] ) ? sanitize_key( wp_unslash( (string) $_GET['post_type'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$types  = $this->expirations->supportedPostTypes();
		?>
		<div class="wppe-toolbar">
			<nav class="wppe-chips" aria-label="<?php esc_attr_e( 'Period', 'wp-post-expires' ); ?>">
				<?php
				foreach ( $views as $slug => $label ) :
					$count = count( Presenter::filterView( $all, $slug, $now ) );

					if ( 'overdue' === $slug && 0 === $count ) {
						continue;
					}

					$url = remove_query_arg( 'paged', add_query_arg( 'view', $slug ) );
					?>
					<a class="wppe-chip<?php echo $slug === $view ? ' is-active' : ''; ?><?php echo 'overdue' === $slug ? ' wppe-chip--critical' : ''; ?>" href="<?php echo esc_url( $url ); ?>"<?php echo $slug === $view ? ' aria-current="true"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
						<span class="wppe-chip__count"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
					</a>
				<?php endforeach; ?>
			</nav>
			<form method="get" class="wppe-toolbar__search" role="search">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
				<input type="hidden" name="view" value="<?php echo esc_attr( $view ); ?>" />
				<?php if ( count( $types ) > 1 ) : ?>
					<label class="screen-reader-text" for="wppe-filter-type"><?php esc_html_e( 'Content type', 'wp-post-expires' ); ?></label>
					<select name="post_type" id="wppe-filter-type">
						<option value=""><?php esc_html_e( 'All content types', 'wp-post-expires' ); ?></option>
						<?php foreach ( $types as $slug ) : ?>
							<?php $object = get_post_type_object( $slug ); ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $type, $slug ); ?>><?php echo esc_html( null !== $object ? (string) $object->labels->name : $slug ); ?></option>
						<?php endforeach; ?>
					</select>
				<?php endif; ?>
				<label class="screen-reader-text" for="wppe-search"><?php esc_html_e( 'Search by title', 'wp-post-expires' ); ?></label>
				<input type="search" id="wppe-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search by title', 'wp-post-expires' ); ?>" />
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'wp-post-expires' ); ?></button>
			</form>
		</div>
		<?php
	}

	/**
	 * Heading of a day group.
	 *
	 * @param string $day Y-m-d in the site time zone.
	 * @param int    $now Current UTC timestamp.
	 * @return string
	 */
	private static function dayHeading( string $day, int $now ): string {
		$today    = (string) wp_date( 'Y-m-d', $now );
		$tomorrow = (string) wp_date( 'Y-m-d', $now + DAY_IN_SECONDS );
		$date     = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $day . ' 12:00', wp_timezone() );
		$label    = false !== $date ? (string) wp_date( (string) get_option( 'date_format' ), $date->getTimestamp() ) : $day;

		if ( $day < $today ) {
			return __( 'Overdue', 'wp-post-expires' );
		}

		if ( $day === $today ) {
			/* translators: %s: date. */
			return sprintf( __( 'Today — %s', 'wp-post-expires' ), $label );
		}

		if ( $day === $tomorrow ) {
			/* translators: %s: date. */
			return sprintf( __( 'Tomorrow — %s', 'wp-post-expires' ), $label );
		}

		return false !== $date ? (string) wp_date( 'l', $date->getTimestamp() ) . ' — ' . $label : $label;
	}

	/**
	 * The scheduled items, grouped by day.
	 *
	 * @param array<int, array<string,mixed>> $rows Rows of the current page.
	 * @param int                             $now  Current UTC timestamp.
	 * @return void
	 */
	private function renderList( array $rows, int $now ): void {
		$today = (string) wp_date( 'Y-m-d', $now );
		$time  = (string) get_option( 'time_format' );

		// Every overdue item goes under one heading, whatever its day.
		foreach ( $rows as &$row ) {
			if ( $row['day'] < $today ) {
				$row['day'] = '0000-00-00';
			}
		}
		unset( $row );

		echo '<div class="wppe-timeline">';

		foreach ( Presenter::groupByDay( $rows ) as $day => $items ) {
			$heading_day = '0000-00-00' === $day ? '0000-00-00' : (string) $day;
			$heading_id  = 'wppe-day-' . sanitize_html_class( $heading_day );
			?>
			<section class="wppe-day<?php echo '0000-00-00' === $day ? ' wppe-day--overdue' : ''; ?>" aria-labelledby="<?php echo esc_attr( $heading_id ); ?>">
				<h2 class="wppe-day__title" id="<?php echo esc_attr( $heading_id ); ?>">
					<?php echo esc_html( self::dayHeading( (string) $day, $now ) ); ?>
					<span class="wppe-day__count"><?php echo esc_html( number_format_i18n( count( $items ) ) ); ?></span>
				</h2>
				<ul class="wppe-items">
					<?php
					foreach ( $items as $item ) {
						$this->renderItem( $item, $now, $time );
					}
					?>
				</ul>
			</section>
			<?php
		}

		echo '</div>';
	}

	/**
	 * One scheduled item.
	 *
	 * @param array<string,mixed> $item Row.
	 * @param int                 $now  Current UTC timestamp.
	 * @param string              $time Time format.
	 * @return void
	 */
	private function renderItem( array $item, int $now, string $time ): void {
		$post_id   = (int) $item['post_id'];
		$timestamp = (int) $item['timestamp'];
		$edit      = get_edit_post_link( $post_id );
		$object    = get_post_type_object( (string) $item['post_type'] );
		$type      = null !== $object ? (string) $object->labels->singular_name : (string) $item['post_type'];
		$urgency   = (string) $item['urgency'];
		$queued    = $timestamp > $now ? $this->scheduler->next( $post_id ) : 0;
		$detail    = self::detail( (string) $item['action'], (array) $item['args'] );
		?>
		<li class="wppe-item wppe-item--<?php echo esc_attr( $urgency ); ?>">
			<div class="wppe-item__time">
				<time datetime="<?php echo esc_attr( gmdate( 'c', $timestamp ) ); ?>" title="<?php echo esc_attr( Layout::dateTime( $timestamp ) ); ?>"><?php echo esc_html( (string) wp_date( Presenter::URGENCY_OVERDUE === $urgency ? (string) get_option( 'date_format' ) : $time, $timestamp ) ); ?></time>
				<span class="wppe-badge wppe-badge--<?php echo esc_attr( $urgency ); ?>"><?php echo esc_html( Layout::relative( $timestamp, $now ) ); ?></span>
			</div>
			<div class="wppe-item__main">
				<p class="wppe-item__title">
					<?php if ( is_string( $edit ) && '' !== $edit ) : ?>
						<a href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( (string) $item['title'] ); ?></a>
					<?php else : ?>
						<?php echo esc_html( (string) $item['title'] ); ?>
					<?php endif; ?>
					<span class="wppe-pill"><?php echo esc_html( $type ); ?></span>
					<?php if ( 'publish' !== $item['status'] ) : ?>
						<?php $status = get_post_status_object( (string) $item['status'] ); ?>
						<span class="wppe-pill wppe-pill--muted"><?php echo esc_html( null !== $status ? (string) $status->label : (string) $item['status'] ); ?></span>
					<?php endif; ?>
				</p>
				<p class="wppe-item__action">
					<span class="dashicons dashicons-<?php echo esc_attr( Presenter::actionIcon( (string) $item['action'] ) ); ?>" aria-hidden="true"></span>
					<?php echo esc_html( (string) $item['label'] ); ?>
					<?php if ( '' !== $detail ) : ?>
						<span class="wppe-item__detail"><?php echo esc_html( $detail ); ?></span>
					<?php endif; ?>
					<?php if ( null === $queued ) : ?>
						<span class="wppe-item__warning" title="<?php esc_attr_e( 'This item is missing from the background queue. The hourly check will still apply it, or use "Run now".', 'wp-post-expires' ); ?>">
							<span class="dashicons dashicons-info-outline" aria-hidden="true"></span><?php esc_html_e( 'Not in the queue', 'wp-post-expires' ); ?>
						</span>
					<?php endif; ?>
				</p>
			</div>
			<div class="wppe-item__actions">
				<?php if ( current_user_can( 'edit_post', $post_id ) ) : ?>
					<a class="button button-small" href="<?php echo esc_url( self::actionUrl( self::POSTPONE_ACTION, $post_id, array( 'days' => 7 ) ) ); ?>">
						<?php esc_html_e( '+7 days', 'wp-post-expires' ); ?>
						<span class="screen-reader-text">
							<?php
							/* translators: %s: content title. */
							echo esc_html( sprintf( __( 'Postpone "%s" by 7 days', 'wp-post-expires' ), (string) $item['title'] ) );
							?>
						</span>
					</a>
					<a class="button button-small" href="<?php echo esc_url( self::actionUrl( self::RUN_ACTION, $post_id ) ); ?>" data-wppe-confirm="<?php echo esc_attr( sprintf( /* translators: 1: action label, 2: content title. */ __( '"%1$s" will be applied to "%2$s" right now. Continue?', 'wp-post-expires' ), (string) $item['label'], (string) $item['title'] ) ); ?>">
						<?php esc_html_e( 'Run now', 'wp-post-expires' ); ?>
					</a>
					<a class="button button-small button-link-delete wppe-button-quiet" href="<?php echo esc_url( self::actionUrl( self::CANCEL_ACTION, $post_id ) ); ?>" data-wppe-confirm="<?php echo esc_attr( sprintf( /* translators: %s: content title. */ __( 'Remove the expiration date of "%s"? The content will stay as it is.', 'wp-post-expires' ), (string) $item['title'] ) ); ?>">
						<?php esc_html_e( 'Remove date', 'wp-post-expires' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</li>
		<?php
	}

	/**
	 * Short detail of an action: target of a redirect, new status, prefix.
	 *
	 * @param string              $action Action slug.
	 * @param array<string,mixed> $args   Arguments.
	 * @return string
	 */
	private static function detail( string $action, array $args ): string {
		if ( 'redirect' === $action ) {
			if ( ! empty( $args['page'] ) ) {
				$title = get_the_title( (int) $args['page'] );
				return '→ ' . ( '' !== $title ? $title : '#' . (int) $args['page'] );
			}

			return ! empty( $args['url'] ) ? '→ ' . (string) $args['url'] : '';
		}

		if ( 'status' === $action && ! empty( $args['status'] ) ) {
			$status = get_post_status_object( (string) $args['status'] );
			return '→ ' . ( null !== $status ? (string) $status->label : (string) $args['status'] );
		}

		if ( 'title_prefix' === $action && ! empty( $args['prefix'] ) ) {
			return '“' . (string) $args['prefix'] . '”';
		}

		return '';
	}

	/**
	 * Nonce-protected URL of a row action.
	 *
	 * @param string              $action  admin-post action.
	 * @param int                 $post_id Post id.
	 * @param array<string,mixed> $extra   Extra query arguments.
	 * @return string
	 */
	public static function actionUrl( string $action, int $post_id, array $extra = array() ): string {
		return wp_nonce_url(
			add_query_arg(
				array_merge(
					array(
						'action'  => $action,
						'post_id' => $post_id,
					),
					$extra
				),
				admin_url( 'admin-post.php' )
			),
			$action . '_' . $post_id
		);
	}

	/**
	 * Previous / next links.
	 *
	 * @param int $page  Current page.
	 * @param int $pages Page count.
	 * @param int $total Row count.
	 * @return void
	 */
	private function renderPagination( int $page, int $pages, int $total ): void {
		if ( $pages <= 1 ) {
			return;
		}
		?>
		<nav class="wppe-pagination" aria-label="<?php esc_attr_e( 'Pages', 'wp-post-expires' ); ?>">
			<?php if ( $page > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1 ) ); ?>">&larr; <?php esc_html_e( 'Previous', 'wp-post-expires' ); ?></a>
			<?php endif; ?>
			<span class="wppe-pagination__info">
				<?php
				printf(
					/* translators: 1: current page, 2: page count, 3: item count. */
					esc_html__( 'Page %1$d of %2$d · %3$s items', 'wp-post-expires' ),
					(int) $page,
					(int) $pages,
					esc_html( number_format_i18n( $total ) )
				);
				?>
			</span>
			<?php if ( $page < $pages ) : ?>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1 ) ); ?>"><?php esc_html_e( 'Next', 'wp-post-expires' ); ?> &rarr;</a>
			<?php endif; ?>
		</nav>
		<?php
	}

	/**
	 * Read and check the post id of a row action.
	 *
	 * @param string $action admin-post action.
	 * @return int
	 */
	private function verifiedPostId( string $action ): int {
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;

		if ( 0 === $post_id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG ) );
			exit;
		}

		check_admin_referer( $action . '_' . $post_id );

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to edit this content.', 'wp-post-expires' ), '', array( 'response' => 403 ) );
		}

		return $post_id;
	}

	/**
	 * Back to where the user came from.
	 *
	 * @return void
	 */
	private function back(): void {
		$referer = wp_get_referer();
		wp_safe_redirect( false !== $referer ? $referer : admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/**
	 * Title of a post for a notice.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function titleOf( int $post_id ): string {
		$title = get_the_title( $post_id );

		return '' !== $title ? $title : __( '(no title)', 'wp-post-expires' );
	}

	/**
	 * Cancel a single expiration.
	 *
	 * @return void
	 */
	public function handleCancel(): void {
		$post_id = $this->verifiedPostId( self::CANCEL_ACTION );

		$this->scheduler->cancel( $post_id );
		$this->expirations->clear( $post_id );

		/* translators: %s: content title. */
		AdminNotices::queue( esc_html( sprintf( __( '"%s" no longer has an expiration date.', 'wp-post-expires' ), self::titleOf( $post_id ) ) ), 'success' );

		$this->back();
	}

	/**
	 * Postpone a single expiration by a few days.
	 *
	 * @return void
	 */
	public function handlePostpone(): void {
		$post_id = $this->verifiedPostId( self::POSTPONE_ACTION );
		$days    = isset( $_GET['days'] ) ? absint( wp_unslash( $_GET['days'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked in verifiedPostId().

		$expiration = $this->expirations->find( $post_id );

		if ( ! Presenter::isPostponeAllowed( $days ) || ! $expiration->hasDate() || $this->expirations->isExpired( $post_id ) ) {
			AdminNotices::queue( esc_html__( 'This expiration cannot be postponed.', 'wp-post-expires' ), 'warning' );
			$this->back();
		}

		$settings = function_exists( 'wppe' ) ? wppe()->get( 'settings' ) : null;
		$next     = Presenter::postpone( (int) $expiration->timestamp(), $days, time() );

		if ( $settings instanceof \WPPostExpires\Settings ) {
			MetaBox::persist( $this->expirations, $this->scheduler, $settings, $post_id, $next, $expiration->action(), $expiration->args() );
		}

		AdminNotices::queue(
			esc_html(
				sprintf(
					/* translators: 1: content title, 2: new date. */
					__( '"%1$s" now expires on %2$s.', 'wp-post-expires' ),
					self::titleOf( $post_id ),
					Layout::dateTime( $next )
				)
			),
			'success'
		);

		$this->back();
	}

	/**
	 * Run a scheduled expiration immediately.
	 *
	 * The runner refuses to act on a date that is still in the future, so the
	 * stored date is first moved one minute into the past through the
	 * repository, exactly as the platform contract requires.
	 *
	 * @return void
	 */
	public function handleRunNow(): void {
		$post_id    = $this->verifiedPostId( self::RUN_ACTION );
		$expiration = $this->expirations->find( $post_id );

		if ( ! $expiration->hasDate() ) {
			AdminNotices::queue( esc_html__( 'This content has no expiration date.', 'wp-post-expires' ), 'warning' );
		} else {
			$this->scheduler->cancel( $post_id );
			$this->expirations->save( $expiration->withTimestamp( time() - MINUTE_IN_SECONDS ) );

			$runner = function_exists( 'wppe' ) ? wppe()->get( 'runner' ) : null;

			if ( is_object( $runner ) && method_exists( $runner, 'run' ) ) {
				$result = $runner->run( $post_id );

				$message = is_object( $result ) && method_exists( $result, 'message' ) ? (string) $result->message() : '';
				$success = is_object( $result ) && method_exists( $result, 'isSuccess' ) ? $result->isSuccess() : false;

				AdminNotices::queue(
					esc_html(
						'' !== $message
							? $message
							: ( $success
								? __( 'The expiration has been applied.', 'wp-post-expires' )
								: __( 'The expiration could not be applied.', 'wp-post-expires' ) )
					),
					$success ? 'success' : 'error'
				);
			} else {
				AdminNotices::queue( esc_html__( 'The expiration runner is unavailable.', 'wp-post-expires' ), 'error' );
			}
		}

		$this->back();
	}
}
