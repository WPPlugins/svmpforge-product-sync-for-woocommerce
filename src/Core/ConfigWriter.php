<?php
/**
 * Stores the Hub encryption key in WordPress options.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates a dedicated encryption key without editing wp-config.php or writing a PHP file.
 * The key is a random value in the options table. An existing `SVMP_ENCRYPTION_KEY` constant
 * still wins when someone has defined one.
 */
final class ConfigWriter {

	public const OPTION = 'svmp_encryption_key';

	/**
	 * A usable dedicated key is already loaded.
	 */
	public static function constantUsable(): bool {
		return defined( 'SVMP_ENCRYPTION_KEY' ) && is_string( SVMP_ENCRYPTION_KEY ) && strlen( SVMP_ENCRYPTION_KEY ) >= 32;
	}

	/**
	 * Create the Hub encryption key and keep it for the next request.
	 */
	public static function ensureDedicatedKey(): bool {
		if ( self::constantUsable() ) {
			return true;
		}
		// Defined but too short: do not replace it.
		if ( defined( 'SVMP_ENCRYPTION_KEY' ) ) {
			return false;
		}
		$existing = get_option( self::OPTION, '' );
		if ( is_string( $existing ) && strlen( $existing ) >= 32 ) {
			define( 'SVMP_ENCRYPTION_KEY', $existing );
			return true;
		}
		try {
			$value = base64_encode( random_bytes( 32 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Key encoding.
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( ! update_option( self::OPTION, $value, false ) ) {
			$saved = get_option( self::OPTION, '' );
			if ( ! is_string( $saved ) || $saved !== $value ) {
				return false;
			}
		}
		define( 'SVMP_ENCRYPTION_KEY', $value );
		return self::constantUsable();
	}
}
