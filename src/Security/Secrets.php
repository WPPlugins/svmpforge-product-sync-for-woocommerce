<?php
/**
 * Encryption of secrets at rest (canonical spec §9.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;

/**
 * Encrypts site secrets and pairing keys with libsodium secretbox.
 *
 * The key comes from `SVMP_ENCRYPTION_KEY` when that constant is defined, including the key this
 * plugin stores in the options table. Without a dedicated key the key is derived from the
 * WordPress salts and an admin warning is shown; the Hub refuses to run in that state. A stored key
 * check value detects a changed key or rotated salts, and the site then needs re-pairing (E2009).
 */
final class Secrets {

	/** Ciphertext format prefix. */
	private const FORMAT = 'v1:';

	/** Domain-separation labels. */
	private const KDF_CONTEXT       = 'svmp/v1 secrets-key';
	private const KEY_CHECK_CONTEXT = 'svmp/v1 key-check';

	/**
	 * The 32-byte encryption key.
	 *
	 * @var string
	 */
	private string $key;

	/**
	 * `constant` when a dedicated key is loaded, `salts` when derived.
	 *
	 * @var string
	 */
	private string $source;

	/**
	 * Constructor.
	 *
	 * @param string $key_material Raw key material (any length; hashed to 32 bytes).
	 * @param string $source       `constant` when from SVMP_ENCRYPTION_KEY, `salts` when derived.
	 * @throws \InvalidArgumentException When the key material is shorter than 16 bytes.
	 */
	public function __construct( string $key_material, string $source ) {
		if ( strlen( $key_material ) < 16 ) {
			throw new \InvalidArgumentException( 'Key material is too short.' );
		}
		$this->source = $source;
		$this->key    = sodium_crypto_generichash( $key_material, self::KDF_CONTEXT, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Switch this process onto a dedicated key that was just created.
	 * The constant is loaded on the next request; pairing in this request must use it too.
	 */
	public function adoptConstant(): void {
		if ( ! defined( 'SVMP_ENCRYPTION_KEY' ) || ! is_string( SVMP_ENCRYPTION_KEY ) || strlen( SVMP_ENCRYPTION_KEY ) < 32 ) {
			return;
		}
		$material = SVMP_ENCRYPTION_KEY;
		$decoded  = base64_decode( $material, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Key encoding.
		if ( false !== $decoded && strlen( $decoded ) >= 32 ) {
			$material = $decoded;
		}
		if ( strlen( $material ) < 16 ) {
			return;
		}
		$this->source = 'constant';
		$this->key    = sodium_crypto_generichash( $material, self::KDF_CONTEXT, SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Build from the WordPress environment.
	 */
	public static function fromEnvironment(): self {
		if ( defined( 'SVMP_ENCRYPTION_KEY' ) && is_string( SVMP_ENCRYPTION_KEY ) && strlen( SVMP_ENCRYPTION_KEY ) >= 32 ) {
			$material = SVMP_ENCRYPTION_KEY;
			$decoded  = base64_decode( $material, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Key encoding.
			if ( false !== $decoded && strlen( $decoded ) >= 32 ) {
				$material = $decoded;
			}
			return new self( $material, 'constant' );
		}
		$auth = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '';
		$salt = defined( 'SECURE_AUTH_SALT' ) ? (string) SECURE_AUTH_SALT : '';
		return new self( $auth . '|' . $salt . '|svmp-fallback', 'salts' );
	}

	/**
	 * Whether the key comes from the dedicated constant (required on the Hub).
	 */
	public function usesDedicatedKey(): bool {
		return 'constant' === $this->source;
	}

	/**
	 * Encrypt a value.
	 *
	 * @param string $plaintext Raw bytes.
	 */
	public function encrypt( string $plaintext ): string {
		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( $plaintext, $nonce, $this->key );
		return self::FORMAT . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Ciphertext encoding.
	}

	/**
	 * Decrypt a value produced by encrypt().
	 *
	 * @param string $stored Stored ciphertext.
	 * @throws SyncException With E2009 when the key cannot decrypt it.
	 */
	public function decrypt( string $stored ): string {
		if ( ! str_starts_with( $stored, self::FORMAT ) ) {
			throw new SyncException( ErrorCode::KeyCheckFailed, 'Unknown secret format.' );
		}
		$raw = base64_decode( substr( $stored, strlen( self::FORMAT ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Ciphertext encoding.
		if ( false === $raw || strlen( $raw ) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
			throw new SyncException( ErrorCode::KeyCheckFailed, 'Corrupt secret.' );
		}
		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, $this->key );
		if ( false === $plain ) {
			throw new SyncException( ErrorCode::KeyCheckFailed, 'The encryption key cannot decrypt stored secrets. Re-pairing is required.' );
		}
		return $plain;
	}

	/**
	 * Key check value stored next to encrypted secrets (no secret material).
	 */
	public function keyCheckValue(): string {
		return substr( hash_hmac( 'sha256', self::KEY_CHECK_CONTEXT, $this->key ), 0, 16 );
	}

	/**
	 * Whether the current key matches a previously stored key check value.
	 *
	 * @param string $stored Stored value; empty means none stored yet.
	 */
	public function matchesKeyCheck( string $stored ): bool {
		return '' === $stored || hash_equals( $stored, $this->keyCheckValue() );
	}
}
