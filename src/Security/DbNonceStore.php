<?php
/**
 * Nonce store backed by the object cache and the `svmp_nonces` table.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;

/**
 * `wp_cache_add` is the fast path (atomic with a persistent object cache); the table, with a unique
 * key on the nonce hash, is the authority.
 */
final class DbNonceStore implements NonceStore {

	private const CACHE_GROUP = 'svmp_nonces';

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time source.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * Record a nonce.
	 *
	 * @param string $site_id Sender site ID.
	 * @param string $nonce   Nonce header value.
	 */
	public function add( string $site_id, string $nonce ): bool {
		$hash = self::hash( $site_id, $nonce );

		if ( ! wp_cache_add( $hash, 1, self::CACHE_GROUP, self::TTL ) ) {
			return false;
		}

		global $wpdb;
		$table   = $wpdb->prefix . 'svmp_nonces';
		$expires = $this->clock->now()->modify( '+' . self::TTL . ' seconds' )->format( 'Y-m-d H:i:s' );

		// INSERT IGNORE: affected rows is 0 when the unique key already exists.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (nonce_hash, site_id, expires_at) VALUES (%s, %s, %s)',
				$table,
				$hash,
				$site_id,
				$expires
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table, write path.

		return 1 === (int) $inserted;
	}

	/**
	 * Delete expired rows. Called by the daily cleanup and opportunistically.
	 *
	 * @param int $limit Maximum rows to delete in one call.
	 */
	public function purgeExpired( int $limit = 5000 ): int {
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_nonces';
		return (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at < %s LIMIT %d',
				$table,
				$this->clock->now()->format( 'Y-m-d H:i:s' ),
				$limit
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table cleanup.
	}

	/**
	 * Stored form of a nonce.
	 *
	 * @param string $site_id Sender site ID.
	 * @param string $nonce   Nonce.
	 */
	public static function hash( string $site_id, string $nonce ): string {
		return hash( 'sha256', $site_id . '|' . $nonce );
	}
}
