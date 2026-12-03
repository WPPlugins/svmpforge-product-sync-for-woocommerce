<?php
/**
 * Replay protection for signed requests (canonical spec §9.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records nonces; a nonce can be added only once within its lifetime.
 */
interface NonceStore {

	/** Nonce lifetime in seconds. */
	public const TTL = 900;

	/**
	 * Record a nonce.
	 *
	 * @param string $site_id Sender site ID.
	 * @param string $nonce   Nonce header value.
	 * @return bool False when the nonce was already used (replay).
	 */
	public function add( string $site_id, string $nonce ): bool;
}
