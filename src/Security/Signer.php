<?php
/**
 * HMAC-SHA256 request and response signatures (canonical spec §9.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;

/**
 * Signs outbound requests and verifies inbound ones.
 *
 * The nonce store and site lookups live in SignedRequestVerifier; this class is pure crypto plus
 * the timestamp window, so it can be tested against the published vectors.
 */
final class Signer {

	/** Allowed clock difference in seconds (spec §9.2). */
	public const MAX_SKEW = 300;

	/** Header names. */
	public const H_SITE      = 'X-Svmp-Site';
	public const H_KEY_ID    = 'X-Svmp-Key-Id';
	public const H_TIMESTAMP = 'X-Svmp-Timestamp';
	public const H_NONCE     = 'X-Svmp-Nonce';
	public const H_SIGNATURE = 'X-Svmp-Signature';
	public const H_RESPONSE  = 'X-Svmp-Response-Signature';

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time source.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * Sign an outbound request and return the X-Svmp-* headers.
	 *
	 * @param string               $secret  32 raw secret bytes.
	 * @param string               $site_id Value for X-Svmp-Site.
	 * @param string               $key_id  Value for X-Svmp-Key-Id.
	 * @param string               $method  HTTP method.
	 * @param string               $route   REST route, e.g. `/svmp/v1/node/apply`.
	 * @param array<string, mixed> $query   Query parameters.
	 * @param string               $body    Raw body bytes.
	 * @param string|null          $nonce   Nonce to use; random when null (tests pass a fixed one).
	 * @return array<string, string>
	 */
	public function signRequest( string $secret, string $site_id, string $key_id, string $method, string $route, array $query, string $body, ?string $nonce = null ): array {
		self::assertSecret( $secret );
		$timestamp = $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' );
		$nonce     = $nonce ?? bin2hex( random_bytes( 16 ) );
		$canonical = CanonicalRequest::build( $method, $route, $query, $timestamp, $nonce, $body );

		return array(
			self::H_SITE      => $site_id,
			self::H_KEY_ID    => $key_id,
			self::H_TIMESTAMP => $timestamp,
			self::H_NONCE     => $nonce,
			self::H_SIGNATURE => self::mac( $secret, $canonical ),
		);
	}

	/**
	 * Verify the signature and timestamp of an inbound request.
	 *
	 * Checks the header shapes, the ±300 s window and the HMAC. Nonce replay, site and key lookups
	 * are the caller's job (they need storage).
	 *
	 * @param string                $secret  32 raw secret bytes for the presented key ID.
	 * @param array<string, string> $headers Request headers (case-insensitive names).
	 * @param string                $method  HTTP method.
	 * @param string                $route   REST route.
	 * @param array<string, mixed>  $query   Query parameters.
	 * @param string                $body    Raw body bytes as received.
	 * @throws SyncException With E2001 or E2002.
	 */
	public function verifyRequest( string $secret, array $headers, string $method, string $route, array $query, string $body ): void {
		self::assertSecret( $secret );
		$h = self::normalizeHeaders( $headers );

		$timestamp = $h[ strtolower( self::H_TIMESTAMP ) ] ?? '';
		$nonce     = $h[ strtolower( self::H_NONCE ) ] ?? '';
		$signature = $h[ strtolower( self::H_SIGNATURE ) ] ?? '';

		if ( ! self::isValidNonce( $nonce ) || '' === $signature || '' === $timestamp ) {
			throw new SyncException( ErrorCode::BadSignature, 'Missing or malformed signature headers.' );
		}

		$sent = self::parseTimestamp( $timestamp );
		if ( null === $sent ) {
			throw new SyncException( ErrorCode::BadSignature, 'Malformed timestamp.' );
		}
		$skew = abs( $this->clock->now()->getTimestamp() - $sent->getTimestamp() );
		if ( $skew > self::MAX_SKEW ) {
			throw new SyncException( ErrorCode::ClockSkew, 'Request timestamp is outside the allowed window.', array( 'skew_seconds' => $skew ) );
		}

		$expected = self::mac( $secret, CanonicalRequest::build( $method, $route, $query, $timestamp, $nonce, $body ) );
		if ( ! hash_equals( $expected, $signature ) ) {
			throw new SyncException( ErrorCode::BadSignature, 'Signature verification failed.' );
		}
	}

	/**
	 * Signature for a response to a signed request.
	 *
	 * @param string $secret        32 raw secret bytes.
	 * @param string $request_nonce Nonce of the request being answered.
	 * @param int    $status        HTTP status.
	 * @param string $body          Raw response body.
	 */
	public function signResponse( string $secret, string $request_nonce, int $status, string $body ): string {
		self::assertSecret( $secret );
		return self::mac( $secret, CanonicalRequest::response( $request_nonce, $status, $body ) );
	}

	/**
	 * Whether a response signature is valid. Callers treat an invalid one as E2001.
	 *
	 * @param string $secret        32 raw secret bytes.
	 * @param string $request_nonce Nonce we sent.
	 * @param int    $status        HTTP status received.
	 * @param string $body          Raw body received.
	 * @param string $signature     X-Svmp-Response-Signature value received.
	 */
	public function verifyResponse( string $secret, string $request_nonce, int $status, string $body, string $signature ): bool {
		if ( '' === $signature ) {
			return false;
		}
		return hash_equals( $this->signResponse( $secret, $request_nonce, $status, $body ), $signature );
	}

	/**
	 * Base64 of the raw HMAC-SHA256.
	 *
	 * @param string $secret Raw key bytes.
	 * @param string $data   Data to sign.
	 */
	private static function mac( string $secret, string $data ): string {
		return base64_encode( hash_hmac( 'sha256', $data, $secret, true ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Signature encoding, not obfuscation.
	}

	/**
	 * Nonces are 32 lower-case hex characters (128 bits).
	 *
	 * @param string $nonce Candidate.
	 */
	public static function isValidNonce( string $nonce ): bool {
		return 1 === preg_match( '/^[0-9a-f]{32}$/', $nonce );
	}

	/**
	 * Parse an RFC 3339 timestamp; accepts fractional seconds and offsets.
	 *
	 * @param string $value Header value.
	 */
	public static function parseTimestamp( string $value ): ?DateTimeImmutable {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value ) ) {
			return null;
		}
		try {
			return ( new DateTimeImmutable( $value ) )->setTimezone( new DateTimeZone( 'UTC' ) );
		} catch ( \Exception $e ) {
			return null;
		}
	}

	/**
	 * Lower-case header names; first value wins for repeated headers.
	 *
	 * @param array<string, string|array<int, string>> $headers Raw headers.
	 * @return array<string, string>
	 */
	public static function normalizeHeaders( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $value ) {
			$name = strtolower( str_replace( '_', '-', (string) $name ) );
			if ( is_array( $value ) ) {
				$value = (string) reset( $value );
			}
			if ( ! isset( $out[ $name ] ) ) {
				$out[ $name ] = trim( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * Secrets must be exactly 32 raw bytes.
	 *
	 * @param string $secret Raw key.
	 * @throws InvalidArgumentException Otherwise.
	 */
	private static function assertSecret( string $secret ): void {
		if ( 32 !== strlen( $secret ) ) {
			throw new InvalidArgumentException( 'Secret must be 32 bytes.' );
		}
	}
}
