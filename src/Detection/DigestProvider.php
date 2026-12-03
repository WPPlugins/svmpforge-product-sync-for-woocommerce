<?php
/**
 * `GET /node/digest`: keyset-paged digest of linked products (api-specification §5.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Product;

/**
 * Read from `svmp_local_map` (index `role_kind_local`) and one meta prime per page. Drift (synced
 * fields edited locally on a copy since the last apply) needs the product's fields, so it is
 * computed only when asked (`drift=1`, pages of at most 100).
 */
final class DigestProvider {

	/**
	 * Constructor.
	 *
	 * @param SnapshotBuilder $builder Field reader (drift only).
	 */
	public function __construct( private readonly SnapshotBuilder $builder ) {
	}

	/**
	 * One page.
	 *
	 * @param string   $cursor   Opaque cursor ('' for the first page).
	 * @param int      $per_page 50–1000.
	 * @param string   $role     `source`, `copy` or `all`.
	 * @param bool     $drift    Whether to compute drift fields.
	 * @param string[] $gpids    Only these products (≤ 200), instead of paging.
	 * @return array{items: list<array<string, mixed>>, next_cursor: string|null, generated_at: string}
	 */
	public function page( string $cursor, int $per_page, string $role, bool $drift, array $gpids = array() ): array {
		global $wpdb;
		$table    = $wpdb->prefix . 'svmp_local_map';
		$per_page = $drift ? max( 1, min( 100, $per_page ) ) : max( 50, min( 1000, $per_page ) );
		$after    = self::decode( $cursor );

		if ( array() !== $gpids ) {
			$gpids = array_slice( array_values( array_filter( array_map( 'strval', $gpids ), static fn ( string $g ): bool => str_starts_with( $g, 'gp_' ) ) ), 0, 200 );
			$rows  = array();
			if ( array() !== $gpids ) {
				$in   = implode( ',', array_fill( 0, count( $gpids ), '%s' ) );
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gid, local_id, role FROM %i WHERE kind = 'product' AND gid IN (" . $in . ") ORDER BY local_id",array_merge( array( $table ), $gpids )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
			}
			$more = false;
		} else {
			$roles = 'all' === $role ? array( 'source', 'copy' ) : array( $role );
			$rows  = array();
			foreach ( $roles as $r ) {
				$part = $wpdb->get_results( $wpdb->prepare( "SELECT gid, local_id, role FROM %i WHERE role = %s AND kind = 'product' AND local_id > %d ORDER BY local_id LIMIT %d",$table, $r, $after, $per_page + 1 ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, role_kind_local index.
				$rows = array_merge( $rows, is_array( $part ) ? $part : array() );
			}
			usort( $rows, static fn ( array $a, array $b ): int => (int) $a['local_id'] <=> (int) $b['local_id'] );
			$more = count( $rows ) > $per_page;
			$rows = array_slice( $rows, 0, $per_page );
		}
		$rows = is_array( $rows ) ? $rows : array();

		$ids      = array_map( static fn ( array $r ): int => (int) $r['local_id'], $rows );
		$children = $this->variations( $ids );
		$all      = array_merge( $ids, array_merge( array(), ...array_values( array_map( static fn ( array $v ): array => array_column( $v, 'local_id' ), $children ) ) ) );
		update_meta_cache( 'post', $all );
		$pending = $this->stockPending( $all );

		$items = array();
		foreach ( $rows as $row ) {
			$id   = (int) $row['local_id'];
			$item = self::entry( $id, (string) $row['gid'], (string) $row['role'], isset( $pending[ $id ] ) ) + array( 'kind' => 'product' );
			if ( 'copy' === $row['role'] ) {
				// Recorded local edits are cheap (one meta value); drift also reads the fields.
				$item['modified_fields'] = array_keys( CopyEdits::modified( $id ) );
				if ( $drift ) {
					$item['drift_fields'] = $this->drift( $id );
				}
			}
			$item['variations'] = array();
			foreach ( $children[ $id ] ?? array() as $child ) {
				$v = self::entry( (int) $child['local_id'], (string) $child['gid'], (string) $row['role'], isset( $pending[ (int) $child['local_id'] ] ) );
				unset( $v['role'], $v['local_id'] );
				$item['variations'][] = array(
					'gvid'     => (string) $child['gid'],
					'local_id' => (int) $child['local_id'],
				) + $v;
			}
			$items[] = $item;
		}

		return array(
			'items'        => $items,
			'next_cursor'  => $more && array() !== $rows ? self::encode( (int) end( $rows )['local_id'] ) : null,
			'generated_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
	}

	/**
	 * One entry from primed meta.
	 *
	 * @param int    $id      Local ID.
	 * @param string $gid     Global ID.
	 * @param string $role    Role.
	 * @param bool   $pending Whether a stock change of this object is not sent yet.
	 * @return array<string, mixed>
	 */
	private static function entry( int $id, string $gid, string $role, bool $pending ): array {
		$manage = get_post_meta( $id, '_manage_stock', true );
		$stock  = get_post_meta( $id, '_stock', true );
		return array(
			'gpid'          => $gid,
			'local_id'      => $id,
			'role'          => $role,
			'version'       => (int) get_post_meta( $id, DurableCapture::META_VERSION, true ),
			'hash'          => (string) get_post_meta( $id, DurableCapture::META_HASH, true ),
			'manage_stock'  => 'yes' === $manage,
			'stock'         => 'yes' === $manage && '' !== $stock ? (int) $stock : null,
			'stock_seq'     => (int) get_post_meta( $id, DurableCapture::META_SEQ, true ),
			'stock_status'  => (string) get_post_meta( $id, '_stock_status', true ),
			// A stock change still in the outbox: the quantity is ahead of the Hub's sequence (no stock reconcile).
			'stock_pending' => $pending,
		);
	}

	/**
	 * Objects with an unsent stock change in the outbox.
	 *
	 * @param int[] $ids Local IDs.
	 * @return array<int, true>
	 */
	private function stockPending( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT object_id FROM %i WHERE status IN ('collecting','ready','sending') AND type IN ('stock.adjusted','stock.set') AND object_id IN (" . $in . ")",array_merge( array( $wpdb->prefix . 'svmp_outbox' ), $ids )) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, status index; placeholders built above.
		return array_fill_keys( array_map( 'intval', (array) $rows ), true );
	}

	/**
	 * Linked variations of a page's products.
	 *
	 * @param int[] $parents Product IDs.
	 * @return array<int, list<array{gid: string, local_id: int}>>
	 */
	private function variations( array $parents ): array {
		if ( array() === $parents ) {
			return array();
		}
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $parents ), '%d' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT gid, local_id, parent_local_id FROM %i WHERE kind = %s AND parent_local_id IN (' . $in . ') ORDER BY local_id', array_merge( array( $wpdb->prefix . 'svmp_local_map', 'variation' ), $parents ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders built above.
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['parent_local_id'] ][] = array(
				'gid'      => (string) $row['gid'],
				'local_id' => (int) $row['local_id'],
			);
		}
		return $out;
	}

	/**
	 * Synced fields whose current value differs from what the last apply wrote.
	 *
	 * @param int $id Copy product ID.
	 * @return list<string>
	 */
	private function drift( int $id ): array {
		$product = wc_get_product( $id );
		$applied = json_decode( (string) get_post_meta( $id, DurableCapture::META_HASHES, true ), true );
		if ( ! $product instanceof WC_Product || ! is_array( $applied ) ) {
			return array();
		}
		$out = array_keys( CopyEdits::modified( $id ) );
		if ( '' !== (string) get_post_meta( $id, CopyEdits::META_LOCAL, true ) ) {
			// Edits not seen by the change hooks (direct database writes) since the last apply.
			$out = array_merge( $out, array_keys( ( new CopyEdits( $this->builder ) )->changed( $product ) ) );
		} else {
			// Copies applied before local baselines existed: compare with the applied values.
			$now = FieldHasher::hashAll( $this->builder->fields( $product ) );
			foreach ( $applied as $field => $hash ) {
				if ( isset( $now[ $field ] ) && $now[ $field ] !== $hash ) {
					$out[] = (string) $field;
				}
			}
		}
		$out = array_values( array_unique( array_map( 'strval', $out ) ) );
		sort( $out );
		return $out;
	}

	/**
	 * Cursor from a local ID.
	 *
	 * @param int $id Last local ID of the page.
	 */
	public static function encode( int $id ): string {
		return rtrim( strtr( base64_encode( (string) wp_json_encode( array( 'id' => $id ) ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Opaque cursor, not obfuscation.
	}

	/**
	 * Local ID from a cursor (0 for none or invalid).
	 *
	 * @param string $cursor Cursor.
	 */
	public static function decode( string $cursor ): int {
		if ( '' === $cursor ) {
			return 0;
		}
		$data = json_decode( (string) base64_decode( strtr( $cursor, '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Opaque cursor.
		return is_array( $data ) ? max( 0, (int) ( $data['id'] ?? 0 ) ) : 0;
	}
}
