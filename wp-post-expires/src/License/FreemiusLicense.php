<?php
/**
 * Freemius-backed license.
 *
 * @package WPPostExpires
 */

declare( strict_types=1 );

namespace WPPostExpires\License;

/**
 * Thin adapter over the Freemius SDK. Every call is defensive: the SDK may be
 * absent (plain checkout, test run) or may not expose a method in the version
 * that happens to be loaded, and a licensing problem must never take the
 * plugin down.
 */
final class FreemiusLicense implements LicenseInterface {

	/**
	 * Freemius instance, or null when the SDK is unavailable.
	 *
	 * @var \Freemius|null
	 */
	private $fs;

	/**
	 * @param \Freemius|null $fs Freemius instance.
	 */
	public function __construct( $fs = null ) {
		$this->fs = $fs;
	}

	/**
	 * Build from the global helper, falling back to the free license when the
	 * SDK is not loaded.
	 *
	 * @return LicenseInterface
	 */
	public static function detect(): LicenseInterface {
		if ( ! function_exists( 'wppe_fs' ) ) {
			return new AlwaysFreeLicense();
		}

		try {
			$fs = wppe_fs();
		} catch ( \Throwable $e ) {
			return new AlwaysFreeLicense();
		}

		return is_object( $fs ) ? new self( $fs ) : new AlwaysFreeLicense();
	}

	/**
	 * {@inheritDoc}
	 */
	public function isPro(): bool {
		if ( self::forcedForDevelopment() ) {
			return true;
		}

		return $this->ask( 'can_use_premium_code__premium_only' ) || $this->ask( 'can_use_premium_code' );
	}

	/**
	 * Local testing switch: WPPE_FORCE_PRO is honoured only on a site whose
	 * environment type is "local" or "development", never in production.
	 *
	 * @return bool
	 */
	private static function forcedForDevelopment(): bool {
		return defined( 'WPPE_FORCE_PRO' ) && WPPE_FORCE_PRO
			&& function_exists( 'wp_get_environment_type' )
			&& in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/**
	 * {@inheritDoc}
	 */
	public function isPaying(): bool {
		return $this->ask( 'is_paying' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function isTrial(): bool {
		return $this->ask( 'is_trial' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function upgradeUrl(): string {
		return $this->url( 'get_upgrade_url' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function accountUrl(): string {
		return $this->url( 'get_account_url' );
	}

	/**
	 * Call a boolean method on the SDK, defensively.
	 *
	 * @param string $method Method name.
	 * @return bool
	 */
	private function ask( string $method ): bool {
		if ( ! is_object( $this->fs ) || ! method_exists( $this->fs, $method ) ) {
			return false;
		}

		try {
			return (bool) $this->fs->{$method}();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Call a URL-returning method on the SDK, defensively.
	 *
	 * @param string $method Method name.
	 * @return string
	 */
	private function url( string $method ): string {
		if ( ! is_object( $this->fs ) || ! method_exists( $this->fs, $method ) ) {
			return '';
		}

		try {
			return (string) $this->fs->{$method}();
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
