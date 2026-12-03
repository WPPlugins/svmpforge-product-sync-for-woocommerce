<?php
/**
 * Removes secrets from anything that is logged or exported (canonical spec §9.4, security.md §8).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Recursive redaction of keys and string patterns.
 */
final class Redactor {

	public const MASK = '[redacted]';

	/** Keys whose values are always masked (case-insensitive substring match). */
	private const SENSITIVE_KEYS = array(
		'authorization',
		'cookie',
		'x-svmp-signature',
		'x-svmp-response-signature',
		'x-wp-nonce',
		'secret',
		'password',
		'pass',
		'token',
		'private',
		'code_hash',
		'pairing_code',
		'mac',
		'api_key',
		'consumer_key',
		'consumer_secret',
	);

	/**
	 * Redact a value of any shape.
	 *
	 * @param mixed $value Value to clean.
	 * @return mixed
	 */
	public static function redact( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ $key ] = ( is_string( $key ) && self::isSensitiveKey( $key ) ) ? self::MASK : self::redact( $item );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			return self::redactString( $value );
		}
		return $value;
	}

	/**
	 * Whether a key name looks sensitive.
	 *
	 * @param string $key Key.
	 */
	public static function isSensitiveKey( string $key ): bool {
		$key = strtolower( $key );
		if ( in_array( $key, array( 'key_id', 'pair_id', 'nonce_hash' ), true ) ) {
			return false; // Identifiers, not secrets.
		}
		foreach ( self::SENSITIVE_KEYS as $needle ) {
			if ( str_contains( $key, $needle ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Mask secrets inside free text: header lines, pairing codes and long base64 blobs.
	 *
	 * @param string $text Text.
	 */
	public static function redactString( string $text ): string {
		$patterns = array(
			'/((?:Authorization|Cookie|X-Svmp-(?:Response-)?Signature|X-WP-Nonce)\s*:\s*)[^\r\n]+/i' => '$1' . self::MASK,
			'/\bSVMP(?:-[0-9A-Z]{2,4}){4,}\b/' => self::MASK,                       // Pairing codes.
			'/\bv1:[A-Za-z0-9+\/]{40,}={0,2}/' => self::MASK,                          // Encrypted secrets.
			'/"(secret|password|token|[a-z_]*mac)"\s*:\s*"[^"]*"/i' => '"$1":"' . self::MASK . '"',
		);
		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $text );
	}
}
