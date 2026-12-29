<?php
/**
 * License contract.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\License;

/**
 * The rest of the plugin asks these questions and never talks to a licensing
 * vendor directly. Swapping Freemius for another platform means writing one
 * more implementation of this interface and nothing else.
 */
interface LicenseInterface {

	/**
	 * Whether premium features may run.
	 *
	 * @return bool
	 */
	public function isPro(): bool;

	/**
	 * Whether the site holds a paying, non-expired license.
	 *
	 * @return bool
	 */
	public function isPaying(): bool;

	/**
	 * Whether the user is in a trial.
	 *
	 * @return bool
	 */
	public function isTrial(): bool;

	/**
	 * URL of the upgrade screen, or an empty string when there is none.
	 *
	 * @return string
	 */
	public function upgradeUrl(): string;

	/**
	 * URL of the account screen, or an empty string when there is none.
	 *
	 * @return string
	 */
	public function accountUrl(): string;
}
