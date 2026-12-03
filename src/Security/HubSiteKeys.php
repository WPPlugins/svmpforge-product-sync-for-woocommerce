<?php
/**
 * Key lookup on the Hub from `svmp_sites`.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;

/**
 * Resolves keys of registered stores; Node → Hub requests carry the sender's site ID.
 */
final class HubSiteKeys implements PeerKeyResolver {

	/**
	 * Constructor.
	 *
	 * @param Secrets $secrets Encryption.
	 */
	public function __construct( private readonly Secrets $secrets ) {
	}

	/**
	 * Resolve a store's key.
	 *
	 * @param string $site_id X-Svmp-Site.
	 * @param string $key_id  X-Svmp-Key-Id.
	 * @throws SyncException On failure.
	 */
	public function resolve( string $site_id, string $key_id ): PeerKey {
		if ( ! Ulid::isValidSiteId( $site_id ) ) {
			throw new SyncException( ErrorCode::UnknownSite, 'Unknown site.' );
		}
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_sites';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT site_id, status, key_id, secret_enc, prev_key_id, prev_secret_enc, prev_secret_expires_at FROM %i WHERE site_id = %s',
				$table,
				$site_id
			),
			ARRAY_A
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table; hot path keeps a narrow column list.

		if ( ! is_array( $row ) ) {
			throw new SyncException( ErrorCode::UnknownSite, 'Unknown site.' );
		}
		if ( 'revoked' === $row['status'] ) {
			throw new SyncException( ErrorCode::KeyRevoked, 'This site was disconnected.' );
		}
		if ( 'disabled' === $row['status'] ) {
			throw new SyncException( ErrorCode::SiteDisabled, 'Site is disabled.' );
		}

		if ( '' !== (string) $row['key_id'] && hash_equals( (string) $row['key_id'], $key_id ) && '' !== (string) $row['secret_enc'] ) {
			return new PeerKey( $site_id, $key_id, $this->secrets->decrypt( (string) $row['secret_enc'] ) );
		}

		$grace_ok = ! empty( $row['prev_secret_expires_at'] ) && strtotime( $row['prev_secret_expires_at'] . ' UTC' ) > time();
		if ( '' !== (string) $row['prev_key_id'] && hash_equals( (string) $row['prev_key_id'], $key_id ) && $grace_ok ) {
			return new PeerKey( $site_id, $key_id, $this->secrets->decrypt( (string) $row['prev_secret_enc'] ) );
		}

		throw new SyncException( ErrorCode::KeyRevoked, 'Unknown or revoked key.' );
	}
}
