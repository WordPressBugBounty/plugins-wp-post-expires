<?php
/**
 * Null license.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\License;

/**
 * Used when no licensing platform is loaded: unit tests, a plain checkout,
 * or a build deliberately shipped without Freemius. Everything premium stays
 * off and no upsell is shown.
 */
final class AlwaysFreeLicense implements LicenseInterface {

	/**
	 * {@inheritDoc}
	 */
	public function isPro(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function isPaying(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function isTrial(): bool {
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public function upgradeUrl(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function accountUrl(): string {
		return '';
	}
}
