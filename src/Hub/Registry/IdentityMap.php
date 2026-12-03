<?php
/**
 * `svmp_map`: global identity ↔ (site, local ID) on the Hub (data-model §4.5).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;

/**
 * GPIDs (`gp_`) and GVIDs (`gv_`) are assigned here on first intake (spec §4).
 */
final class IdentityMap {

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 * @param Ulid  $ulid  IDs.
	 */
	public function __construct( private readonly Clock $clock, private readonly Ulid $ulid ) {
	}

	/**
	 * Global ID of a site's local object, or null.
	 *
	 * @param string $site_id  Site.
	 * @param string $kind     `product` or `variation`.
	 * @param int    $local_id Local ID.
	 */
	public function find( string $site_id, string $kind, int $local_id ): ?string {
		global $wpdb;
		$gid = $wpdb->get_var( $wpdb->prepare( "SELECT gpid FROM %i WHERE site_id = %s AND kind = %s AND local_id = %d",$this->table(), $site_id, $kind, $local_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return is_string( $gid ) && '' !== $gid ? $gid : null;
	}

	/**
	 * The row of a global ID on one site, or null.
	 *
	 * @param string $gid     Global ID.
	 * @param string $site_id Site.
	 * @return array<string, mixed>|null
	 */
	public function row( string $gid, string $site_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE gpid = %s AND site_id = %s",$this->table(), $gid, $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The source row of a global ID, or null.
	 *
	 * @param string $gid Global ID.
	 * @return array<string, mixed>|null
	 */
	public function source( string $gid ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE gpid = %s AND role = 'source' LIMIT 1",$this->table(), $gid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Find or assign the global ID of a source object.
	 *
	 * @param string $site_id      Source site.
	 * @param string $kind         `product` or `variation`.
	 * @param int    $local_id     Local ID on the source.
	 * @param string $parent_gpid  Parent GPID for variations.
	 * @param string $product_type Product type.
	 * @return array{gid: string, created: bool}
	 */
	public function assign( string $site_id, string $kind, int $local_id, string $parent_gpid = '', string $product_type = '' ): array {
		$existing = $this->find( $site_id, $kind, $local_id );
		if ( null !== $existing ) {
			return array(
				'gid'     => $existing,
				'created' => false,
			);
		}
		$gid = $this->ulid->prefixed( 'variation' === $kind ? 'gv' : 'gp' );
		$now = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$ok  = Formats::insert(
			$this->table(),
			array(
				'gpid'         => $gid,
				'kind'         => $kind,
				'site_id'      => $site_id,
				'local_id'     => $local_id,
				'parent_gpid'  => $parent_gpid,
				'role'         => 'source',
				'product_type' => substr( $product_type, 0, 32 ),
				'link_method'  => 'created',
				'copy_state'   => 'in_sync',
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
		if ( false === $ok ) {
			// A concurrent intake assigned it first (unique site/kind/local_id).
			$gid = (string) $this->find( $site_id, $kind, $local_id );
		}
		return array(
			'gid'     => $gid,
			'created' => false !== $ok,
		);
	}

	/**
	 * Global ID of a source attachment (`gm_`), assigned on first use (spec §4).
	 *
	 * @param string $site_id  Source site.
	 * @param int    $local_id Attachment ID on the source.
	 * @param string $sha256   File checksum.
	 */
	public function media( string $site_id, int $local_id, string $sha256 ): string {
		$existing = $this->find( $site_id, 'media', $local_id );
		if ( null !== $existing ) {
			return $existing;
		}
		$gid = $this->ulid->prefixed( 'gm' );
		$now = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$ok  = Formats::insert(
			$this->table(),
			array(
				'gpid'       => $gid,
				'kind'       => 'media',
				'site_id'    => $site_id,
				'local_id'   => $local_id,
				'role'       => 'source',
				'sha256'     => substr( $sha256, 0, 64 ),
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		return false === $ok ? (string) $this->find( $site_id, 'media', $local_id ) : $gid;
	}

	/**
	 * Local IDs of global objects on one site.
	 *
	 * @param string[] $gids    Global IDs.
	 * @param string   $site_id Site.
	 * @return array<string, int>
	 */
	public function locals( array $gids, string $site_id ): array {
		global $wpdb;
		$gids = array_values( array_filter( array_unique( $gids ) ) );
		if ( array() === $gids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $gids ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gpid, local_id FROM %i WHERE site_id = %s AND gpid IN (" . $in . ")",array_merge( array( $this->table() ), array_merge( array( $site_id ), $gids ) )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Placeholders built above.
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['gpid'] ] = (int) $row['local_id'];
		}
		return $out;
	}

	/**
	 * Record or update a destination copy after an apply (spec §6 step 7).
	 *
	 * @param string               $gid     Global ID.
	 * @param string               $site_id Destination.
	 * @param string               $kind    `product`, `variation` or `media`.
	 * @param int                  $local_id Local ID there.
	 * @param array<string, mixed> $columns Extra columns (`applied_version`, `parent_gpid`, ...).
	 */
	public function upsertCopy( string $gid, string $site_id, string $kind, int $local_id, array $columns ): void {
		$now      = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$existing = $this->row( $gid, $site_id );
		if ( null !== $existing ) {
			Formats::update(
				$this->table(),
				array(
					'local_id'   => $local_id,
					'updated_at' => $now,
				) + $columns,
				array( 'id' => (int) $existing['id'] )
			);
			return;
		}
		Formats::insert(
			$this->table(),
			array(
				'gpid'       => $gid,
				'kind'       => $kind,
				'site_id'    => $site_id,
				'local_id'   => $local_id,
				'role'       => 'copy',
				'created_at' => $now,
				'updated_at' => $now,
			) + $columns
		);
	}

	/**
	 * Remove a store's copy rows of a product (and of its variations) after a permanent delete.
	 *
	 * @param string $gid     GPID or GVID.
	 * @param string $site_id Store.
	 */
	public function forget( string $gid, string $site_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE site_id = %s AND role = 'copy' AND ( gpid = %s OR parent_gpid = %s )",$this->table(), $site_id, $gid, $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
	}

	/**
	 * Forget the identity a store gave one of its own products (and its variations) when that
	 * product is linked as the copy of another source's product instead.
	 *
	 * @param string $gid     The store's own GPID.
	 * @param string $site_id Store.
	 */
	public function retire( string $gid, string $site_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE site_id = %s AND ( gpid = %s OR parent_gpid = %s )",$this->table(), $site_id, $gid, $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE source_site = %s AND ( gpid = %s OR parent_gpid = %s )",$wpdb->prefix . 'svmp_product_state', $site_id, $gid, $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Keep the source row's descriptive columns current.
	 *
	 * @param string               $gid     Global ID.
	 * @param string               $site_id Source site.
	 * @param array<string, mixed> $columns `product_type`, `sku`, `gtin`.
	 */
	public function touch( string $gid, string $site_id, array $columns ): void {
		$columns['updated_at'] = $this->clock->now()->format( 'Y-m-d H:i:s' );
		Formats::update(
			$this->table(),
			$columns,
			array(
				'gpid'    => $gid,
				'site_id' => $site_id,
			)
		);
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_map';
	}
}
