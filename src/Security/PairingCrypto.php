<?php
/**
 * Pairing cryptography: one-time code + X25519 + HKDF (canonical spec §9.1, api-specification §5.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use InvalidArgumentException;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;

/**
 * Stateless helpers for both sides of the pairing handshake.
 *
 * The code never travels on the wire: both sides prove knowledge of it with an HMAC over the
 * transcript. The shared secret comes from X25519, so the code alone is not enough to compute it.
 */
final class PairingCrypto {

	/** Crockford base32 alphabet for human-readable codes. */
	private const CODE_ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/** Random bytes in a pairing code (128 bits). */
	public const CODE_BYTES = 16;

	/** Prefix shown to users. */
	public const CODE_PREFIX = 'SVMP';

	/**
	 * A new one-time code, for example `SVMP-1A2B-…`.
	 *
	 * @return array{code: string, bytes: string}
	 */
	public static function generateCode(): array {
		$bytes = random_bytes( self::CODE_BYTES );
		return array(
			'code'  => self::formatCode( $bytes ),
			'bytes' => $bytes,
		);
	}

	/**
	 * Human-readable form of the code bytes: 26 base32 characters in groups of four.
	 *
	 * @param string $bytes 16 raw bytes.
	 * @throws InvalidArgumentException When not 16 bytes.
	 */
	public static function formatCode( string $bytes ): string {
		if ( self::CODE_BYTES !== strlen( $bytes ) ) {
			throw new InvalidArgumentException( 'Code must be 16 bytes.' );
		}
		$bits = '';
		foreach ( str_split( $bytes ) as $byte ) {
			$bits .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}
		$bits .= '00'; // Pad 128 bits to 130 (26 × 5).
		$chars = '';
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$chars .= self::CODE_ALPHABET[ bindec( $chunk ) ];
		}
		return self::CODE_PREFIX . '-' . implode( '-', str_split( $chars, 4 ) );
	}

	/**
	 * Parse a code typed by a user. Case-insensitive; ignores spaces and dashes; maps I/L to 1 and O to 0.
	 *
	 * @param string $code User input.
	 * @throws SyncException With E3101 when malformed.
	 */
	public static function parseCode( string $code ): string {
		$clean = strtoupper( preg_replace( '/[\s\-]+/', '', $code ) ?? '' );
		if ( str_starts_with( $clean, self::CODE_PREFIX ) ) {
			$clean = substr( $clean, strlen( self::CODE_PREFIX ) );
		}
		$clean = strtr(
			$clean,
			array(
				'I' => '1',
				'L' => '1',
				'O' => '0',
			)
		);
		if ( 26 !== strlen( $clean ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'The connection code is not valid.' );
		}
		$bits = '';
		foreach ( str_split( $clean ) as $char ) {
			$pos = strpos( self::CODE_ALPHABET, $char );
			if ( false === $pos ) {
				throw new SyncException( ErrorCode::InvalidField, 'The connection code is not valid.' );
			}
			$bits .= str_pad( decbin( $pos ), 5, '0', STR_PAD_LEFT );
		}
		if ( '00' !== substr( $bits, 128 ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'The connection code is not valid.' );
		}
		$bytes = '';
		foreach ( str_split( substr( $bits, 0, 128 ), 8 ) as $byte ) {
			$bytes .= chr( (int) bindec( $byte ) );
		}
		return $bytes;
	}

	/**
	 * Key derived from the code; its hex form is what the Node stores as `code_hash`.
	 *
	 * @param string $code_bytes 16 raw code bytes.
	 */
	public static function codeKey( string $code_bytes ): string {
		return hash_hkdf( 'sha256', $code_bytes, 32, 'code-key', 'svmp/v1 pair' );
	}

	/**
	 * A new X25519 key pair.
	 *
	 * @return array{public: string, private: string}
	 */
	public static function keyPair(): array {
		$pair = sodium_crypto_box_keypair();
		return array(
			'public'  => sodium_crypto_box_publickey( $pair ),
			'private' => sodium_crypto_box_secretkey( $pair ),
		);
	}

	/**
	 * Transcript the Hub authenticates (T1).
	 *
	 * @param array{pair_id: string, mode: string, hub_site_id: string, node_site_id: string, hub_host: string, node_host: string, hub_public_key: string, hub_nonce: string} $p Raw keys and nonce.
	 */
	public static function transcript1( array $p ): string {
		self::assertBytes( $p['hub_public_key'], 32 );
		self::assertBytes( $p['hub_nonce'], 32 );
		return implode(
			"\n",
			array(
				'svmp/v1/pair/1',
				$p['pair_id'],
				$p['mode'],
				$p['hub_site_id'],
				$p['node_site_id'],
				strtolower( $p['hub_host'] ),
				strtolower( $p['node_host'] ),
				base64_encode( $p['hub_public_key'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
				base64_encode( $p['hub_nonce'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
			)
		);
	}

	/**
	 * Transcript the Node authenticates (T2).
	 *
	 * @param string $t1                 Transcript 1.
	 * @param string $final_node_site_id The Node's site ID after pairing.
	 * @param string $node_public_key    32 raw bytes.
	 * @param string $node_nonce         32 raw bytes.
	 */
	public static function transcript2( string $t1, string $final_node_site_id, string $node_public_key, string $node_nonce ): string {
		self::assertBytes( $node_public_key, 32 );
		self::assertBytes( $node_nonce, 32 );
		return $t1 . "\n" . $final_node_site_id . "\n" . base64_encode( $node_public_key ) . "\n" . base64_encode( $node_nonce ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
	}

	/**
	 * Transcript bound into a key rotation's secret (api-specification §5.8).
	 *
	 * The exchange itself is authenticated by the current key: the request and the response are both
	 * signed, so neither public key can be swapped in transit.
	 *
	 * @param string $rotation_id  `rot_` ID.
	 * @param string $initiator    `hub` or `node`.
	 * @param string $hub_site_id  Hub site ID.
	 * @param string $node_site_id Node site ID.
	 * @param string $new_key_id   Key ID being created.
	 * @param string $hub_public   Hub X25519 public key, 32 raw bytes.
	 * @param string $hub_nonce    32 raw bytes.
	 * @param string $node_public  Node X25519 public key, 32 raw bytes.
	 * @param string $node_nonce   32 raw bytes.
	 */
	public static function rotationTranscript( string $rotation_id, string $initiator, string $hub_site_id, string $node_site_id, string $new_key_id, string $hub_public, string $hub_nonce, string $node_public, string $node_nonce ): string {
		foreach ( array( $hub_public, $hub_nonce, $node_public, $node_nonce ) as $bytes ) {
			self::assertBytes( $bytes, 32 );
		}
		return implode(
			"\n",
			array(
				'svmp/v1/rotate/1',
				$rotation_id,
				$initiator,
				$hub_site_id,
				$node_site_id,
				$new_key_id,
				base64_encode( $hub_public ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
				base64_encode( $hub_nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
				base64_encode( $node_public ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
				base64_encode( $node_nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
			)
		);
	}

	/**
	 * Strict base64 to exactly 32 raw bytes.
	 *
	 * @param string $value Base64 text.
	 * @throws SyncException With E3101 when malformed.
	 */
	public static function decode32( string $value ): string {
		$raw = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Protocol encoding.
		if ( false === $raw || 32 !== strlen( $raw ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Malformed key material.' );
		}
		return $raw;
	}

	/**
	 * MAC over a transcript, keyed with the code key.
	 *
	 * @param string $code_key   From codeKey().
	 * @param string $transcript T1 or T2.
	 */
	public static function mac( string $code_key, string $transcript ): string {
		return hash_hmac( 'sha256', $transcript, $code_key, true );
	}

	/**
	 * Constant-time MAC check.
	 *
	 * @param string $code_key   From codeKey().
	 * @param string $transcript T1 or T2.
	 * @param string $mac        Raw MAC received.
	 */
	public static function verifyMac( string $code_key, string $transcript, string $mac ): bool {
		return hash_equals( self::mac( $code_key, $transcript ), $mac );
	}

	/**
	 * The per-site 32-byte secret both sides derive.
	 *
	 * @param string $own_private  Own X25519 private key.
	 * @param string $peer_public  Peer X25519 public key.
	 * @param string $hub_nonce    32 raw bytes.
	 * @param string $node_nonce   32 raw bytes.
	 * @param string $hub_site_id  Hub site ID.
	 * @param string $node_site_id Final Node site ID.
	 * @param string $key_id       Key ID being created.
	 * @param string $t2           Transcript 2.
	 * @throws SyncException With E2001 for a degenerate key exchange.
	 */
	public static function deriveSecret( string $own_private, string $peer_public, string $hub_nonce, string $node_nonce, string $hub_site_id, string $node_site_id, string $key_id, string $t2 ): string {
		self::assertBytes( $own_private, 32 );
		self::assertBytes( $peer_public, 32 );
		try {
			$shared = sodium_crypto_scalarmult( $own_private, $peer_public );
		} catch ( \SodiumException $e ) {
			$shared = str_repeat( "\0", 32 ); // libsodium refuses low-order points.
		}
		if ( hash_equals( str_repeat( "\0", 32 ), $shared ) ) {
			throw new SyncException( ErrorCode::BadSignature, 'Invalid public key.' );
		}
		$info = "svmp/v1 site-secret\n" . $hub_site_id . "\n" . $node_site_id . "\n" . $key_id . "\n" . hash( 'sha256', $t2 );
		return hash_hkdf( 'sha256', $shared, 32, $info, $hub_nonce . $node_nonce );
	}

	/**
	 * Throw unless a value has the expected raw length.
	 *
	 * @param string $value  Raw bytes.
	 * @param int    $length Expected length.
	 * @throws InvalidArgumentException Otherwise.
	 */
	private static function assertBytes( string $value, int $length ): void {
		if ( strlen( $value ) !== $length ) {
			throw new InvalidArgumentException( sprintf( 'Expected %d raw bytes.', $length ) );
		}
	}
}
