<?php
/**
 * Human wording and small calculations shared by the admin screens.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\Admin;

defined( 'ABSPATH' ) || exit;

use WPPostExpires\Domain\ActionType;

/**
 * Turns slugs and timestamps into words people read: labels, icons, one-line
 * summaries, urgency levels and day groups. Pure functions only, so that the
 * unit suite can cover them without WordPress.
 */
final class Presenter {

	/** Expiration already reached. */
	const URGENCY_OVERDUE = 'overdue';

	/** Expires later today (site time). */
	const URGENCY_TODAY = 'today';

	/** Expires within the next seven days. */
	const URGENCY_SOON = 'soon';

	/** Expires later than that. */
	const URGENCY_LATER = 'later';

	/** Day counts accepted by the "postpone" buttons. */
	const POSTPONE_DAYS = array( 1, 7, 30 );

	/** Actions shown as cards first in the editors. */
	const FEATURED = array( ActionType::DRAFT, ActionType::PRIVATE_STATUS, ActionType::REDIRECT, ActionType::TRASH );

	/**
	 * Dashicon of an action.
	 *
	 * @param string $slug Action slug.
	 * @return string Dashicon class suffix, without the `dashicons-` prefix.
	 */
	public static function actionIcon( string $slug ): string {
		$icons = array(
			ActionType::DRAFT            => 'hidden',
			ActionType::PRIVATE_STATUS   => 'lock',
			ActionType::STATUS           => 'post-status',
			ActionType::REDIRECT         => 'redo',
			ActionType::GONE             => 'dismiss',
			ActionType::TRASH            => 'trash',
			ActionType::DELETE           => 'warning',
			ActionType::CATEGORY_ADD     => 'category',
			ActionType::CATEGORY_REMOVE  => 'category',
			ActionType::CATEGORY_REPLACE => 'category',
			ActionType::TITLE_PREFIX     => 'edit',
			ActionType::STICK            => 'sticky',
			ActionType::UNSTICK          => 'sticky',
			'wc_end_sale'                => 'tag',
			'wc_hide_from_catalog'       => 'hidden',
			'wc_out_of_stock'            => 'products',
			'renew'                      => 'update',
		);

		return isset( $icons[ $slug ] ) ? $icons[ $slug ] : 'clock';
	}

	/**
	 * Group of an action, used to build `<optgroup>` lists.
	 *
	 * @return array<string, array{label:string, slugs:array<int,string>}>
	 */
	public static function actionGroups(): array {
		return array(
			'unpublish' => array(
				'label' => __( 'Take it offline', 'wp-post-expires' ),
				'slugs' => array( ActionType::DRAFT, ActionType::PRIVATE_STATUS, ActionType::STATUS ),
			),
			'visitors'  => array(
				'label' => __( 'Send visitors elsewhere', 'wp-post-expires' ),
				'slugs' => array( ActionType::REDIRECT, ActionType::GONE ),
			),
			'organize'  => array(
				'label' => __( 'Keep it online, but change it', 'wp-post-expires' ),
				'slugs' => array( ActionType::TITLE_PREFIX, ActionType::CATEGORY_ADD, ActionType::CATEGORY_REMOVE, ActionType::CATEGORY_REPLACE, ActionType::STICK, ActionType::UNSTICK ),
			),
			'products'  => array(
				'label' => __( 'Products', 'wp-post-expires' ),
				'slugs' => array( 'wc_end_sale', 'wc_hide_from_catalog', 'wc_out_of_stock' ),
			),
			'remove'    => array(
				'label' => __( 'Remove it', 'wp-post-expires' ),
				'slugs' => array( ActionType::TRASH, ActionType::DELETE ),
			),
		);
	}

	/**
	 * Sort a slug => label map into groups. Unknown slugs land in "Other".
	 *
	 * @param array<string,string> $labels Slug => label.
	 * @return array<int, array{label:string, options:array<string,string>}>
	 */
	public static function groupActions( array $labels ): array {
		$out  = array();
		$seen = array();

		foreach ( self::actionGroups() as $group ) {
			$options = array();

			foreach ( $group['slugs'] as $slug ) {
				if ( isset( $labels[ $slug ] ) ) {
					$options[ $slug ] = (string) $labels[ $slug ];
					$seen[ $slug ]    = true;
				}
			}

			if ( array() !== $options ) {
				$out[] = array(
					'label'   => $group['label'],
					'options' => $options,
				);
			}
		}

		$other = array_diff_key( $labels, $seen );

		if ( array() !== $other ) {
			$out[] = array(
				'label'   => __( 'Other', 'wp-post-expires' ),
				'options' => array_map( 'strval', $other ),
			);
		}

		return $out;
	}

	/**
	 * Readable label of any slug, including the ones of modules that are not
	 * loaded right now (a Pro action seen in the log of the free version).
	 *
	 * @param string               $slug   Action slug.
	 * @param array<string,string> $labels Registered labels.
	 * @return string
	 */
	public static function actionLabel( string $slug, array $labels ): string {
		if ( isset( $labels[ $slug ] ) && '' !== (string) $labels[ $slug ] ) {
			return (string) $labels[ $slug ];
		}

		$known = array(
			'wc_end_sale'          => __( 'End the sale (remove sale price)', 'wp-post-expires' ),
			'wc_hide_from_catalog' => __( 'Hide product from catalog', 'wp-post-expires' ),
			'wc_out_of_stock'      => __( 'Mark product out of stock', 'wp-post-expires' ),
			'renew'                => __( 'Date extended', 'wp-post-expires' ),
		);

		if ( isset( $known[ $slug ] ) ) {
			return $known[ $slug ];
		}

		$all = ActionType::all();

		if ( isset( $all[ $slug ] ) ) {
			return $all[ $slug ];
		}

		if ( '' === $slug ) {
			return __( 'Unknown action', 'wp-post-expires' );
		}

		return ucfirst( str_replace( array( '_', '-' ), ' ', $slug ) );
	}

	/**
	 * What the action will do, as the start of a sentence.
	 *
	 * @param string $slug  Action slug.
	 * @param string $label Label used when the slug has no dedicated sentence.
	 * @return string
	 */
	public static function actionSentence( string $slug, string $label = '' ): string {
		$sentences = self::sentences();

		if ( isset( $sentences[ $slug ] ) ) {
			return $sentences[ $slug ];
		}

		return sprintf(
			/* translators: %s: name of the expiration action. */
			__( 'This content will get the action "%s"', 'wp-post-expires' ),
			'' !== $label ? $label : $slug
		);
	}

	/**
	 * Every dedicated sentence, keyed by action slug.
	 *
	 * @return array<string,string>
	 */
	public static function sentences(): array {
		return array(
			ActionType::DRAFT            => __( 'This content will be moved to drafts', 'wp-post-expires' ),
			ActionType::PRIVATE_STATUS   => __( 'This content will become private', 'wp-post-expires' ),
			ActionType::STATUS           => __( 'This content will change status', 'wp-post-expires' ),
			ActionType::REDIRECT         => __( 'Visitors will be redirected', 'wp-post-expires' ),
			ActionType::GONE             => __( 'Visitors will see a "no longer available" page', 'wp-post-expires' ),
			ActionType::TRASH            => __( 'This content will be moved to the trash', 'wp-post-expires' ),
			ActionType::DELETE           => __( 'This content will be deleted permanently', 'wp-post-expires' ),
			ActionType::CATEGORY_ADD     => __( 'Categories will be added to this content', 'wp-post-expires' ),
			ActionType::CATEGORY_REMOVE  => __( 'Categories will be removed from this content', 'wp-post-expires' ),
			ActionType::CATEGORY_REPLACE => __( 'The categories of this content will be replaced', 'wp-post-expires' ),
			ActionType::TITLE_PREFIX     => __( 'A prefix will be added to the title', 'wp-post-expires' ),
			ActionType::STICK            => __( 'This content will be stuck to the front page', 'wp-post-expires' ),
			ActionType::UNSTICK          => __( 'This content will be unstuck from the front page', 'wp-post-expires' ),
			'wc_end_sale'                => __( 'The sale price of this product will end', 'wp-post-expires' ),
			'wc_hide_from_catalog'       => __( 'This product will be hidden from the catalog', 'wp-post-expires' ),
			'wc_out_of_stock'            => __( 'This product will be marked out of stock', 'wp-post-expires' ),
		);
	}

	/**
	 * How close an expiration is.
	 *
	 * @param int    $timestamp UTC timestamp of the expiration.
	 * @param int    $now       Current UTC timestamp.
	 * @param string $today     Today's date in the site time zone (Y-m-d).
	 * @param string $day       Expiration date in the site time zone (Y-m-d).
	 * @return string One of the URGENCY_* constants.
	 */
	public static function urgency( int $timestamp, int $now, string $today, string $day ): string {
		if ( $timestamp <= $now ) {
			return self::URGENCY_OVERDUE;
		}

		if ( $day === $today ) {
			return self::URGENCY_TODAY;
		}

		if ( $timestamp - $now <= 7 * 86400 ) {
			return self::URGENCY_SOON;
		}

		return self::URGENCY_LATER;
	}

	/**
	 * New date after a "postpone by N days" click.
	 *
	 * The delay counts from the current date, or from now when that date has
	 * already passed: postponing an overdue item must not leave it overdue.
	 *
	 * @param int $timestamp Current UTC timestamp of the expiration.
	 * @param int $days      Days to add.
	 * @param int $now       Current UTC timestamp.
	 * @return int UTC timestamp, rounded down to the minute.
	 */
	public static function postpone( int $timestamp, int $days, int $now ): int {
		$base = max( $timestamp, $now );
		$next = $base + ( max( 0, $days ) * 86400 );

		return $next - ( $next % 60 );
	}

	/**
	 * Whether a day count is accepted by the postpone handler.
	 *
	 * @param int $days Day count.
	 * @return bool
	 */
	public static function isPostponeAllowed( int $days ): bool {
		return in_array( $days, self::POSTPONE_DAYS, true );
	}

	/**
	 * Group rows by their `day` key, keeping the incoming order.
	 *
	 * @param array<int, array<string,mixed>> $rows Rows carrying a `day` key (Y-m-d).
	 * @return array<string, array<int, array<string,mixed>>>
	 */
	public static function groupByDay( array $rows ): array {
		$groups = array();

		foreach ( $rows as $row ) {
			$day = isset( $row['day'] ) ? (string) $row['day'] : '';

			if ( ! isset( $groups[ $day ] ) ) {
				$groups[ $day ] = array();
			}

			$groups[ $day ][] = $row;
		}

		return $groups;
	}

	/**
	 * Keep the rows matching a dashboard view.
	 *
	 * @param array<int, array<string,mixed>> $rows Rows carrying `timestamp`, `urgency`.
	 * @param string                          $view all|overdue|today|week|month.
	 * @param int                             $now  Current UTC timestamp.
	 * @return array<int, array<string,mixed>>
	 */
	public static function filterView( array $rows, string $view, int $now ): array {
		if ( ! in_array( $view, array( 'overdue', 'today', 'week', 'month' ), true ) ) {
			return array_values( $rows );
		}

		return array_values(
			array_filter(
				$rows,
				static function ( array $row ) use ( $view, $now ): bool {
					$timestamp = (int) $row['timestamp'];

					switch ( $view ) {
						case 'overdue':
							return self::URGENCY_OVERDUE === $row['urgency'];
						case 'today':
							return in_array( $row['urgency'], array( self::URGENCY_OVERDUE, self::URGENCY_TODAY ), true );
						case 'week':
							return $timestamp <= $now + 7 * 86400;
						default:
							return $timestamp <= $now + 30 * 86400;
					}
				}
			)
		);
	}
}
