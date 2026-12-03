<?php
/**
 * Full verification of an inbound signed request (api-specification §3.4).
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
 * Header checks → key lookup → timestamp and HMAC → nonce replay check, in that order.
 *
 * The nonce is recorded only after the signature is valid, so forged traffic cannot fill the store.
 */
final class SignedRequestVerifier {

	/**
	 * Constructor.
	 *
	 * @param Signer          $signer   HMAC and timestamp checks.
	 * @param PeerKeyResolver $resolver Key lookup.
	 * @param NonceStore      $nonces   Replay protection.
	 */
	public function __construct(
		private readonly Signer $signer,
		private readonly PeerKeyResolver $resolver,
		private readonly NonceStore $nonces
	) {
	}

	/**
	 * Verify a request and return the authenticated peer key.
	 *
	 * @param array<string, string|array<int, string>> $headers Request headers.
	 * @param string                                   $method  HTTP method.
	 * @param string                                   $route   REST route.
	 * @param array<string, mixed>                     $query   Query parameters.
	 * @param string                                   $body    Raw body.
	 * @throws SyncException On any failure.
	 */
	public function verify( array $headers, string $method, string $route, array $query, string $body ): PeerKey {
		$h       = Signer::normalizeHeaders( $headers );
		$site_id = $h[ strtolower( Signer::H_SITE ) ] ?? '';
		$key_id  = $h[ strtolower( Signer::H_KEY_ID ) ] ?? '';

		if ( '' === $site_id || '' === $key_id ) {
			throw new SyncException( ErrorCode::BadSignature, 'Missing signature headers.' );
		}

		$key = $this->resolver->resolve( $site_id, $key_id );

		$this->signer->verifyRequest( $key->secret, $headers, $method, $route, $query, $body );

		$nonce = $h[ strtolower( Signer::H_NONCE ) ] ?? '';
		if ( ! $this->nonces->add( $key->site_id, $nonce ) ) {
			throw new SyncException( ErrorCode::ReplayedNonce, 'Nonce already used.' );
		}

		return $key;
	}
}
