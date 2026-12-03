<?php
/**
 * Finds the key a signed request claims to use.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\SyncException;

/**
 * Resolves (site ID, key ID) to key material.
 */
interface PeerKeyResolver {

	/**
	 * Look up a key.
	 *
	 * @param string $site_id Value of X-Svmp-Site.
	 * @param string $key_id  Value of X-Svmp-Key-Id.
	 * @throws SyncException With E2004 (unknown site), E2007 (disabled), E2003 (key revoked or unknown)
	 *                       or E2009 (stored secrets cannot be decrypted).
	 */
	public function resolve( string $site_id, string $key_id ): PeerKey;
}
