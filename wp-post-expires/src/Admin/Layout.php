<?php
/**
 * Shared chrome of the plugin screens.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Header with navigation, empty states and the grouped action picker, so that
 * every screen (free and Pro) looks and behaves the same.
 */
final class Layout {

	/**
	 * Submenu slugs that never appear as a tab (account, pricing and support
	 * screens added by the licensing SDK).
	 */
	const HIDDEN_TABS = array( 'wp-post-expires-account', 'wp-post-expires-pricing', 'wp-post-expires-contact', 'wp-post-expires-affiliation', 'wp-post-expires-wp-support-forum', 'wppe-pro' );

	/**
	 * Open the page: wrapper, header bar, navigation and title.
	 *
	 * Admin notices are moved by WordPress right after `.wp-header-end`, so
	 * they show up under the navigation instead of above the brand.
	 *
	 * @param string $current  Slug of the current screen.
	 * @param string $title    Page title.
	 * @param string $subtitle Optional one-line description.
	 * @param string $actions  Optional HTML of buttons shown next to the title (already escaped).
	 * @return void
	 */
	public static function open( string $current, string $title, string $subtitle = '', string $actions = '' ): void {
		$tabs = self::tabs();
		$cta  = (array) apply_filters( 'wppe_header_cta', array() );
		?>
		<div class="wrap wppe-wrap">
			<div class="wppe-header">
				<div class="wppe-header__bar">
					<span class="wppe-header__brand">
						<span class="wppe-header__logo dashicons dashicons-clock" aria-hidden="true"></span>
						<span class="wppe-header__name"><?php esc_html_e( 'Expirations', 'wp-post-expires' ); ?></span>
					</span>
					<?php if ( count( $tabs ) > 1 ) : ?>
						<nav class="wppe-tabs" aria-label="<?php esc_attr_e( 'Expiration screens', 'wp-post-expires' ); ?>">
							<?php foreach ( $tabs as $slug => $label ) : ?>
								<a class="wppe-tabs__link<?php echo $slug === $current ? ' is-active' : ''; ?>" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
							<?php endforeach; ?>
						</nav>
					<?php endif; ?>
					<?php if ( ! empty( $cta['url'] ) && ! empty( $cta['label'] ) ) : ?>
						<a class="wppe-header__cta" href="<?php echo esc_url( (string) $cta['url'] ); ?>">
							<span class="wppe-pill wppe-pill--pro" aria-hidden="true"><?php esc_html_e( 'Pro', 'wp-post-expires' ); ?></span>
							<?php echo esc_html( (string) $cta['label'] ); ?>
						</a>
					<?php endif; ?>
				</div>
			</div>
			<div class="wppe-titlebar">
				<div class="wppe-titlebar__text">
					<h1 class="wppe-title"><?php echo esc_html( $title ); ?></h1>
					<?php if ( '' !== $subtitle ) : ?>
						<p class="wppe-subtitle"><?php echo esc_html( $subtitle ); ?></p>
					<?php endif; ?>
				</div>
				<?php if ( '' !== $actions ) : ?>
					<div class="wppe-titlebar__actions"><?php echo $actions; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the caller. ?></div>
				<?php endif; ?>
			</div>
			<hr class="wp-header-end" />
		<?php
	}

	/**
	 * Close the page opened by open().
	 *
	 * @return void
	 */
	public static function close(): void {
		echo '</div>';
	}

	/**
	 * Visible tabs: the plugin submenu the current user may open.
	 *
	 * @return array<string,string> Slug => label.
	 */
	public static function tabs(): array {
		global $submenu;

		$tabs = array();

		if ( ! isset( $submenu[ UpcomingPage::SLUG ] ) || ! is_array( $submenu[ UpcomingPage::SLUG ] ) ) {
			return $tabs;
		}

		foreach ( $submenu[ UpcomingPage::SLUG ] as $item ) {
			if ( ! is_array( $item ) || ! isset( $item[0], $item[1], $item[2] ) ) {
				continue;
			}

			$slug = (string) $item[2];

			// The licensing SDK adds its screens as "<menu slug>-pricing", "-account"...
			$sdk = 0 === strpos( $slug, UpcomingPage::SLUG . '-' );

			if ( $sdk || in_array( $slug, self::HIDDEN_TABS, true ) || ! current_user_can( (string) $item[1] ) ) {
				continue;
			}

			// Menu titles may carry markup (counters, arrows).
			$tabs[ $slug ] = trim( wp_strip_all_tags( (string) $item[0] ) );
		}

		/**
		 * Filters the tabs of the plugin screens.
		 *
		 * @param array<string,string> $tabs Page slug => label.
		 */
		return (array) apply_filters( 'wppe_admin_tabs', $tabs );
	}

	/**
	 * Print an empty state.
	 *
	 * @param string                                $icon    Dashicon suffix.
	 * @param string                                $title   Heading.
	 * @param string                                $text    Explanation.
	 * @param array<int, array{url:string,label:string,primary?:bool}> $buttons Calls to action.
	 * @return void
	 */
	public static function emptyState( string $icon, string $title, string $text, array $buttons = array() ): void {
		?>
		<div class="wppe-empty">
			<span class="wppe-empty__icon dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
			<h2 class="wppe-empty__title"><?php echo esc_html( $title ); ?></h2>
			<p class="wppe-empty__text"><?php echo esc_html( $text ); ?></p>
			<?php if ( array() !== $buttons ) : ?>
				<p class="wppe-empty__actions">
					<?php foreach ( $buttons as $button ) : ?>
						<a class="button<?php echo ! empty( $button['primary'] ) ? ' button-primary' : ''; ?>" href="<?php echo esc_url( $button['url'] ); ?>"><?php echo esc_html( $button['label'] ); ?></a>
					<?php endforeach; ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Print the `<option>` list of the actions, grouped.
	 *
	 * @param string $current Selected slug.
	 * @return void
	 */
	public static function actionOptions( string $current ): void {
		foreach ( Presenter::groupActions( MetaBox::actionLabels() ) as $group ) {
			echo '<optgroup label="' . esc_attr( $group['label'] ) . '">';

			foreach ( $group['options'] as $slug => $label ) {
				printf(
					'<option value="%1$s" %2$s>%3$s</option>',
					esc_attr( (string) $slug ),
					selected( $current, (string) $slug, false ),
					esc_html( (string) $label )
				);
			}

			echo '</optgroup>';
		}
	}

	/**
	 * Date and time in the site format.
	 *
	 * @param int $timestamp UTC timestamp.
	 * @return string
	 */
	public static function dateTime( int $timestamp ): string {
		return (string) wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $timestamp );
	}

	/**
	 * "in 3 days" / "2 hours ago".
	 *
	 * @param int $timestamp UTC timestamp.
	 * @param int $now       Current UTC timestamp.
	 * @return string
	 */
	public static function relative( int $timestamp, int $now ): string {
		if ( $timestamp > $now ) {
			/* translators: %s: human readable time difference, such as "3 days". */
			return sprintf( __( 'in %s', 'wp-post-expires' ), human_time_diff( $now, $timestamp ) );
		}

		/* translators: %s: human readable time difference, such as "3 days". */
		return sprintf( __( '%s ago', 'wp-post-expires' ), human_time_diff( $timestamp, $now ) );
	}

	/**
	 * One-line summary: "This content will be moved to drafts on 12 January 2027 6:00 pm."
	 *
	 * @param string $action    Action slug.
	 * @param int    $timestamp UTC timestamp.
	 * @return string
	 */
	public static function summary( string $action, int $timestamp ): string {
		$label = Presenter::actionLabel( $action, MetaBox::actionLabels() );

		return sprintf(
			/* translators: 1: what will happen, such as "This content will be moved to drafts". 2: date and time. */
			__( '%1$s on %2$s.', 'wp-post-expires' ),
			Presenter::actionSentence( $action, $label ),
			self::dateTime( $timestamp )
		);
	}
}
