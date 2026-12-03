<?php
/**
 * `svmp_local_map`: global ID ↔ local ID cache on a store (data-model §5.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Outbox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A cache of `_svmp_gpid` meta for keyset scans and digests; meta stays authoritative.
 */
final class LocalMap {

	/**
	 * Insert or update an entry.
	 *
	 * @param string $gid             `gp_`, `gv_`, `gm_` or `gt_` ID.
	 * @param string $kind            `product`, `variation`, `media`, `term` or `attribute_taxonomy`.
	 * @param int    $local_id        Local ID.
	 * @param int    $parent_local_id Parent for variations.
	 * @param string $role            `source`, `copy` or `detached`.
	 */
	public static function put( string $gid, string $kind, int $local_id, int $parent_local_id, string $role ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_local_map';
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (gid, kind, local_id, parent_local_id, role, updated_at) VALUES (%s, %s, %d, %d, %s, %s) ON DUPLICATE KEY UPDATE gid = VALUES(gid), kind = VALUES(kind), local_id = VALUES(local_id), parent_local_id = VALUES(parent_local_id), role = VALUES(role), updated_at = VALUES(updated_at)',
				$table,
				$gid,
				$kind,
				$local_id,
				$parent_local_id,
				$role,
				gmdate( 'Y-m-d H:i:s' )
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table upsert.
	}

	/**
	 * Remove a product's entries and its variations' (after a permanent delete).
	 *
	 * @param int $local_id Local product ID.
	 */
	public static function forget( int $local_id ): void {
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_local_map';
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE kind IN (%s,%s) AND ( local_id = %d OR parent_local_id = %d )', $table, 'product', 'variation', $local_id, $local_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}
}
