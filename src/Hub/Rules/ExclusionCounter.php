<?php
/**
 * How many products (and copies) an exclusion or filter condition matches.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pages through the canonical state of parent products within a time budget and evaluates the
 * conditions on the same facts the rules use (term slugs, SKU, type, status, stock status, price,
 * source product ID). Results are cached for a few minutes, keyed by the catalogue's last change.
 */
final class ExclusionCounter {

	private const PAGE = 300;

	/** Matching products listed per condition, for "Preview affected products". */
	private const SAMPLES = 20;

	/**
	 * Count matches.
	 *
	 * @param array<string, array<string, mixed>> $conditions ID => normalised condition.
	 * @param string[]                            $sites      Stores whose copies count ([] for all).
	 * @param float                               $budget     Seconds to spend at most.
	 * @return array{counts: array<string, array{products: int, copies: int, samples: list<array{gid: string, name: string, sku: string, source_site: string}>}>, scanned: int, total: int, complete: bool}
	 */
	public function count( array $conditions, array $sites, float $budget = 4.0 ): array {
		global $wpdb;
		$p     = $wpdb->prefix;
		$stamp = (string) $wpdb->get_var($wpdb->prepare( "SELECT CONCAT(COUNT(*), '|', COALESCE(MAX(updated_at), '')) FROM %i WHERE parent_gpid = ''" ,$p . 'svmp_product_state')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$key   = 'svmp_exc_count_' . md5( (string) wp_json_encode( array( $conditions, $sites, $stamp ) ) );
		$hit   = get_transient( $key );
		if ( is_array( $hit ) ) {
			return $hit;
		}

		$total   = (int) strtok( $stamp, '|' );
		$until   = microtime( true ) + $budget;
		$after   = 0;
		$scanned = 0;
		$matched = array_fill_keys( array_keys( $conditions ), array() );
		$samples = array_fill_keys( array_keys( $conditions ), array() );
		$rows    = array();
		$full    = false;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, gpid, source_site, product_type, title, sku, fields_encoding, fields_blob FROM %i WHERE parent_gpid = '' AND id > %d ORDER BY id LIMIT %d",$p . 'svmp_product_state', $after, self::PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, primary key.
			$ids  = $this->sourceIds( array_column( $rows, 'gpid' ) );
			foreach ( $rows as $r ) {
				$after = (int) $r['id'];
				++$scanned;
				$blob   = (string) $r['fields_blob'];
				$json   = 'gzip' === $r['fields_encoding'] && '' !== $blob ? (string) @gzinflate( $blob ) : $blob; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged blob matches nothing.
				$fields = json_decode( $json, true );
				$facts  = self::facts( is_array( $fields ) ? $fields : array(), (string) $r['product_type'], $ids[ (string) $r['gpid'] ] ?? 0 );
				foreach ( $conditions as $id => $c ) {
					if ( EffectiveRules::matches( $c, $facts ) ) {
						$matched[ $id ][] = (string) $r['gpid'];
						if ( count( $samples[ $id ] ) < self::SAMPLES ) {
							$samples[ $id ][] = array(
								'gid'         => (string) $r['gpid'],
								'name'        => (string) $r['title'],
								'sku'         => (string) $r['sku'],
								'source_site' => (string) $r['source_site'],
							);
						}
					}
				}
			}
			$full = count( $rows ) === self::PAGE;
		} while ( $full && microtime( true ) < $until );

		$counts = array();
		foreach ( $matched as $id => $gpids ) {
			$counts[ $id ] = array(
				'products' => count( $gpids ),
				'copies'   => $this->copies( $gpids, $sites ),
				'samples'  => $samples[ $id ],
			);
		}
		$out = array(
			'counts'   => $counts,
			'scanned'  => $scanned,
			'total'    => $total,
			'complete' => ! $full,
		);
		if ( $out['complete'] ) {
			set_transient( $key, $out, 5 * MINUTE_IN_SECONDS );
		}
		return $out;
	}

	/**
	 * How many of a source's products a set of rules lets through (product types, named
	 * exclusions that skip, the product filter).
	 *
	 * @param EffectiveRules $rules  Rules of one relationship (possibly a draft).
	 * @param string         $source Source store.
	 * @param float          $budget Seconds to spend at most.
	 * @return array{eligible: int, total: int, scanned: int, complete: bool}
	 */
	public function eligible( EffectiveRules $rules, string $source, float $budget = 4.0 ): array {
		global $wpdb;
		$p     = $wpdb->prefix;
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE parent_gpid = '' AND source_site = %s",$p . 'svmp_product_state', $source ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, source_updated index.
		$until = microtime( true ) + $budget;
		$after = 0;
		$seen  = 0;
		$ok    = 0;
		$full  = false;
		do {
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, gpid, product_type, fields_encoding, fields_blob FROM %i WHERE parent_gpid = '' AND source_site = %s AND id > %d ORDER BY id LIMIT %d",$p . 'svmp_product_state', $source, $after, self::PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			$ids  = $this->sourceIds( array_column( $rows, 'gpid' ) );
			foreach ( $rows as $r ) {
				$after = (int) $r['id'];
				++$seen;
				$blob   = (string) $r['fields_blob'];
				$json   = 'gzip' === $r['fields_encoding'] && '' !== $blob ? (string) @gzinflate( $blob ) : $blob; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A damaged blob is not eligible.
				$fields = json_decode( $json, true );
				if ( is_array( $fields ) && $rules->eligibility( self::facts( $fields, (string) $r['product_type'], $ids[ (string) $r['gpid'] ] ?? 0 ) )['eligible'] ) {
					++$ok;
				}
			}
			$full = count( $rows ) === self::PAGE;
		} while ( $full && microtime( true ) < $until );
		return array(
			'eligible' => $ok,
			'total'    => $total,
			'scanned'  => $seen,
			'complete' => ! $full,
		);
	}

	/**
	 * Facts of a product from its canonical fields (terms by slug).
	 *
	 * @param array<string, mixed> $fields    Canonical fields.
	 * @param string               $type      Product type.
	 * @param int                  $source_id Product ID on the source store.
	 * @return array<string, mixed>
	 */
	public static function facts( array $fields, string $type, int $source_id ): array {
		$facts = array(
			'type'               => $type,
			'sku'                => (string) ( $fields['sku'] ?? '' ),
			'status'             => (string) ( $fields['status'] ?? '' ),
			'stock_status'       => (string) ( $fields['stock_status'] ?? '' ),
			'price'              => (string) ( $fields['regular_price'] ?? '' ),
			'product_id'         => (string) $source_id,
			'catalog_visibility' => (string) ( $fields['catalog_visibility'] ?? '' ),
			'shipping_class'     => (string) ( $fields['shipping_class'] ?? '' ),
		);
		foreach ( array(
			'category' => 'categories',
			'tag'      => 'tags',
			'brand'    => 'brands',
		) as $attr => $key ) {
			$facts[ $attr ] = array_values(
				array_map(
					static fn ( $t ): string => (string) ( is_array( $t ) ? ( $t['slug'] ?? '' ) : $t ),
					(array) ( $fields[ $key ] ?? array() )
				)
			);
		}
		return $facts;
	}

	/**
	 * Product IDs on the source store.
	 *
	 * @param string[] $gpids Products.
	 * @return array<string, int>
	 */
	private function sourceIds( array $gpids ): array {
		global $wpdb;
		if ( array() === $gpids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $gpids ), '%s' ) );
		$out   = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT gpid, local_id FROM %i WHERE role = 'source' AND gpid IN (" . $marks . ")",array_merge( array( $wpdb->prefix . 'svmp_map' ), $gpids )), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, gpid_site index; placeholders built above.
			$out[ (string) $r['gpid'] ] = (int) $r['local_id'];
		}
		return $out;
	}

	/**
	 * Copies of these products on the stores.
	 *
	 * @param string[] $gpids Products.
	 * @param string[] $sites Stores ([] for all).
	 */
	private function copies( array $gpids, array $sites ): int {
		global $wpdb;
		$n = 0;
		foreach ( array_chunk( $gpids, 500 ) as $chunk ) {
			$args  = $chunk;
			$where = '';
			if ( array() !== $sites ) {
				$where = ' AND site_id IN (' . implode( ',', array_fill( 0, count( $sites ), '%s' ) ) . ')';
				$args  = array_merge( $args, array_values( $sites ) );
			}
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$n    += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE role = 'copy' AND kind = 'product' AND gpid IN (" . $marks . ")" . $where ,array_merge( array( $wpdb->prefix . 'svmp_map' ), $args )) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, gpid_site index; placeholders built above.
		}
		return $n;
	}
}
