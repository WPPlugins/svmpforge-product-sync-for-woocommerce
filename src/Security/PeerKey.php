<?php
/**
 * A peer's signing key.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Decrypted key material for one peer site and key ID.
 */
final class PeerKey {

	/**
	 * Constructor.
	 *
	 * @param string $site_id Peer site ID.
	 * @param string $key_id  Key ID.
	 * @param string $secret  32 raw bytes.
	 */
	public function __construct(
		public readonly string $site_id,
		public readonly string $key_id,
		#[\SensitiveParameter]
		public readonly string $secret
	) {
	}

	/**
	 * Never print secrets in dumps.
	 *
	 * @return array<string, string>
	 */
	public function __debugInfo(): array {
		return array(
			'site_id' => $this->site_id,
			'key_id'  => $this->key_id,
			'secret'  => '[redacted]',
		);
	}
}
