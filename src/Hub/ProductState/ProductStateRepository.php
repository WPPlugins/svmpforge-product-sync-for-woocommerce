<?php
/**
 * `svmp_product_state`: canonical state per GPID/GVID on the Hub (data-model §4.13).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\ProductState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Detection\FieldHasher;

/**
 * Field values are stored gzip-compressed (`gzdeflate`) JSON; versions and hashes as JSON.
 */
final class ProductStateRepository {

	/** Set once every row saved before schema 3 has its title and SKU. */
	public const BACKFILLED = 'svmp_state_titles_done';

	/** Last row ID the title backfill reached. */
	private const BACKFILL_CURSOR = 'svmp_state_titles_cursor';

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * Load a state, optionally locking the row for the current transaction.
	 *
	 * @param string $gid        `gp_` or `gv_`.
	 * @param bool   $for_update Lock with SELECT … FOR UPDATE.
	 * @return array{gpid: string, parent_gpid: string, source_site: string, product_type: string, version: int, fields: array<string, mixed>, field_versions: array<string, int>, field_changed: array<string, string>, field_hashes: array<string, string>, stock_seq: int, needs_snapshot: bool}|null
	 */
	public function get( string $gid, bool $for_update = false ): ?array {
		global $wpdb;
		$sql = $wpdb->prepare( "SELECT * FROM %i WHERE gpid = %s",$this->table(), $gid ) . ( $for_update ? ' FOR UPDATE' : '' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$row = $wpdb->get_row( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( ! is_array( $row ) ) {
			return null;
		}
		$blob   = (string) $row['fields_blob'];
		$json   = 'gzip' === $row['fields_encoding'] && '' !== $blob ? (string) gzinflate( $blob ) : $blob;
		$fields = json_decode( $json, true );
		return array(
			'gpid'           => (string) $row['gpid'],
			'parent_gpid'    => (string) $row['parent_gpid'],
			'source_site'    => (string) $row['source_site'],
			'product_type'   => (string) $row['product_type'],
			'version'        => (int) $row['version'],
			'fields'         => is_array( $fields ) ? $fields : array(),
			'field_versions' => self::json( $row['field_versions'] ),
			'field_changed'  => self::json( $row['field_changed_at'] ),
			'field_hashes'   => self::json( $row['field_hashes'] ),
			'stock_seq'      => (int) $row['stock_seq'],
			'needs_snapshot' => (bool) (int) $row['needs_snapshot'],
		);
	}

	/**
	 * Insert or update a state.
	 *
	 * @param string                $gid            `gp_` or `gv_`.
	 * @param string                $parent_gpid    Parent for variations.
	 * @param string                $source_site    Source site.
	 * @param string                $product_type   Product type.
	 * @param int                   $version        Version.
	 * @param array<string, mixed>  $fields         Values.
	 * @param array<string, int>    $field_versions Versions.
	 * @param array<string, string> $field_changed Change times.
	 * @param array<string, string> $field_hashes  Hashes of the stored values.
	 * @param bool                  $needs_snapshot Whether a full snapshot must be fetched.
	 */
	public function save( string $gid, string $parent_gpid, string $source_site, string $product_type, int $version, array $fields, array $field_versions, array $field_changed, array $field_hashes, bool $needs_snapshot ): void {
		global $wpdb;
		$data   = array(
			'parent_gpid'      => $parent_gpid,
			'source_site'      => $source_site,
			'product_type'     => substr( $product_type, 0, 32 ),
			'title'            => self::title( $fields ),
			'sku'              => self::sku( $fields ),
			'version'          => $version,
			'fields_encoding'  => 'gzip',
			'fields_blob'      => (string) gzdeflate( (string) wp_json_encode( $fields, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
			'field_versions'   => (string) wp_json_encode( $field_versions ),
			'field_hashes'     => (string) wp_json_encode( $field_hashes ),
			'field_changed_at' => (string) wp_json_encode( $field_changed ),
			'state_hash'       => FieldHasher::stateHash( $field_hashes ),
			'needs_snapshot'   => $needs_snapshot ? 1 : 0,
			'updated_at'       => $this->clock->now()->format( 'Y-m-d H:i:s' ),
		);
		$exists = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE gpid = %s",$this->table(), $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( $exists ) {
			Formats::update( $this->table(), $data, array( 'gpid' => $gid ) );
		} else {
			Formats::insert( $this->table(), array( 'gpid' => $gid ) + $data );
		}
	}

	/**
	 * Assign the next `stock_seq` for a stock target, atomically (data-model §4.13).
	 *
	 * @param string $gid         Stock target.
	 * @param string $source_site Source site (used when the state row does not exist yet).
	 * @return int The assigned sequence number.
	 */
	public function nextStockSeq( string $gid, string $source_site ): int {
		global $wpdb;
		$now = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (gpid, source_site, stock_seq, needs_snapshot, updated_at) VALUES (%s, %s, LAST_INSERT_ID(1), 1, %s) ON DUPLICATE KEY UPDATE stock_seq = LAST_INSERT_ID(stock_seq + 1)',
				$this->table(),
				$gid,
				$source_site,
				$now
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic counter.
		return (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Value of the counter just set.
	}

	/**
	 * Fill `title` and `sku` on rows saved before schema 3, a batch at a time, until none are left.
	 *
	 * @param int $limit Rows per call.
	 * @return int Rows updated (0 once everything is filled; the option then stops further calls).
	 */
	public function backfillTitles( int $limit = 300 ): int {
		if ( get_option( self::BACKFILLED ) ) {
			return 0;
		}
		global $wpdb;
		$after = (int) get_option( self::BACKFILL_CURSOR, 0 );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, fields_encoding, fields_blob FROM %i WHERE id > %d AND title = '' AND sku = '' ORDER BY id LIMIT %d",$this->table(), $after, max( 1, $limit ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, primary key range.
		if ( ! is_array( $rows ) || array() === $rows ) {
			update_option( self::BACKFILLED, 1, true );
			delete_option( self::BACKFILL_CURSOR );
			return 0;
		}
		$done = 0;
		foreach ( $rows as $row ) {
			$blob   = (string) $row['fields_blob'];
			$json   = 'gzip' === $row['fields_encoding'] && '' !== $blob ? (string) @gzinflate( $blob ) : $blob; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged blob stays without a title.
			$fields = json_decode( $json, true );
			$fields = is_array( $fields ) ? $fields : array();
			$title  = self::title( $fields );
			$sku    = self::sku( $fields );
			if ( '' !== $title || '' !== $sku ) {
				Formats::update(
					$this->table(),
					array(
						'title' => $title,
						'sku'   => $sku,
					),
					array( 'id' => (int) $row['id'] )
				);
				++$done;
			}
		}
		update_option( self::BACKFILL_CURSOR, (int) end( $rows )['id'], false );
		return max( 1, $done );
	}

	/**
	 * Whether older rows still wait for their title (the queue then searches what is filled so far).
	 */
	public static function titlesPending(): bool {
		return ! get_option( self::BACKFILLED );
	}

	/**
	 * The product name kept for search (variations have none; they are found through their parent).
	 *
	 * @param array<string, mixed> $fields Values.
	 */
	private static function title( array $fields ): string {
		$name = $fields['name'] ?? '';
		return is_scalar( $name ) ? mb_substr( trim( wp_strip_all_tags( (string) $name ) ), 0, 190 ) : '';
	}

	/**
	 * The SKU kept for search.
	 *
	 * @param array<string, mixed> $fields Values.
	 */
	private static function sku( array $fields ): string {
		$sku = $fields['sku'] ?? '';
		return is_scalar( $sku ) ? mb_substr( trim( (string) $sku ), 0, 100 ) : '';
	}

	/**
	 * States waiting for a full snapshot.
	 *
	 * @param int $limit Maximum.
	 * @return list<string>
	 */
	public function needingSnapshot( int $limit = 50 ): array {
		global $wpdb;
		return array_map( 'strval', $wpdb->get_col( $wpdb->prepare( "SELECT gpid FROM %i WHERE needs_snapshot = 1 ORDER BY updated_at LIMIT %d",$this->table(), $limit ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
	}

	/**
	 * Decode a JSON column into an array.
	 *
	 * @param mixed $value Column value.
	 * @return array<string, mixed>
	 */
	private static function json( mixed $value ): array {
		$data = json_decode( (string) $value, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_product_state';
	}
}
