<?php
/**
 * Environment requirements (canonical spec §3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks PHP, WordPress, WooCommerce and extension requirements.
 */
final class Requirements {

	public const MIN_PHP = '8.1';
	public const MIN_WP  = '6.9';
	public const MIN_WC  = '10.8';

	/**
	 * Constructor. Versions are injected so the checks can be unit tested.
	 *
	 * @param string      $php_version PHP version.
	 * @param string      $wp_version  WordPress version.
	 * @param string|null $wc_version  WooCommerce version, null when WooCommerce is inactive.
	 * @param bool        $has_sodium  Whether libsodium (or sodium_compat) is available.
	 */
	public function __construct(
		private readonly string $php_version,
		private readonly string $wp_version,
		private readonly ?string $wc_version,
		private readonly bool $has_sodium
	) {
	}

	/**
	 * Build from the running environment.
	 */
	public static function fromEnvironment(): self {
		global $wp_version;
		$wc = defined( 'WC_VERSION' ) ? (string) WC_VERSION : null;
		return new self( PHP_VERSION, (string) $wp_version, $wc, function_exists( 'sodium_crypto_secretbox' ) );
	}

	/**
	 * Unmet requirements as translated, human-readable messages. Empty when all are met.
	 *
	 * @return list<string>
	 */
	public function problems(): array {
		$problems = array();

		if ( version_compare( $this->php_version, self::MIN_PHP, '<' ) ) {
			/* translators: 1: required version, 2: current version. */
			$problems[] = sprintf( __( 'PHP %1$s or newer is required (this site runs %2$s).', 'svmpforge-product-sync-for-woocommerce' ), self::MIN_PHP, $this->php_version );
		}
		if ( version_compare( self::stripSuffix( $this->wp_version ), self::MIN_WP, '<' ) ) {
			/* translators: 1: required version, 2: current version. */
			$problems[] = sprintf( __( 'WordPress %1$s or newer is required (this site runs %2$s).', 'svmpforge-product-sync-for-woocommerce' ), self::MIN_WP, $this->wp_version );
		}
		if ( null === $this->wc_version ) {
			$problems[] = __( 'WooCommerce must be installed and active.', 'svmpforge-product-sync-for-woocommerce' );
		} elseif ( version_compare( self::stripSuffix( $this->wc_version ), self::MIN_WC, '<' ) ) {
			/* translators: 1: required version, 2: current version. */
			$problems[] = sprintf( __( 'WooCommerce %1$s or newer is required (this site runs %2$s).', 'svmpforge-product-sync-for-woocommerce' ), self::MIN_WC, $this->wc_version );
		}
		if ( ! $this->has_sodium ) {
			$problems[] = __( 'The PHP sodium extension (or the sodium_compat library bundled with WordPress) is required.', 'svmpforge-product-sync-for-woocommerce' );
		}

		return $problems;
	}

	/**
	 * Whether every requirement is met.
	 */
	public function met(): bool {
		return array() === $this->problems();
	}

	/**
	 * "7.0-RC1" → "7.0" so pre-releases compare by their base version.
	 *
	 * @param string $version Version string.
	 */
	private static function stripSuffix( string $version ): string {
		return (string) preg_replace( '/[-+].*$/', '', $version );
	}
}
