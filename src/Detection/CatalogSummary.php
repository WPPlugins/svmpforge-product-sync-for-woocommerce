<?php
/**
 * A store's catalogue at a glance: how many products, of which types and statuses, and how a
 * job filter would split them (the sync wizard's live count, api-specification §5.9).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counted in SQL with one grouped query: every product falls into the first reason that skips it
 * (in the same order as the export's skip reasons), or counts as eligible. No product object is
 * loaded, so it stays fast on catalogues with hundreds of thousands of products.
 */
final class CatalogSummary {

	/** Most product IDs an exclusion list expands to (ranges included). */
	public const MAX_IDS = 10000;

	/** Most terms listed per taxonomy for the wizard's pickers. */
	private const MAX_TERMS = 300;

	/**
	 * Counts, the split under a filter, and the terms to choose exclusions from.
	 *
	 * @param array<string, mixed> $filter Job filter (see ExportService::mismatch()).
	 * @param bool                 $terms  Whether to list categories, tags and brands.
	 * @return array<string, mixed>
	 */
	public static function build( array $filter = array(), bool $terms = true ): array {
		global $wpdb;
		$supported = self::supportedTypes();
		$ident     = static fn ( string $table ): string => (string) $wpdb->prepare( '%i', $table );
		$tr        = $ident( $wpdb->term_relationships );
		$tt        = $ident( $wpdb->term_taxonomy );
		$terms     = $ident( $wpdb->terms );
		$pm        = $ident( $wpdb->postmeta );
		$posts     = $ident( $wpdb->posts );
		$type_sql  = 'COALESCE((SELECT t.slug FROM ' . $tr . ' tr JOIN ' . $tt . ' tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = \'product_type\' JOIN ' . $terms . ' t ON t.term_id = tt.term_id WHERE tr.object_id = p.ID LIMIT 1), \'simple\')';

		$cases = array();
		$args  = array();
		$in    = static function ( array $values ) use ( &$args ): string {
			foreach ( $values as $v ) {
				$args[] = $v;
			}
			return implode( ',', array_fill( 0, count( $values ), is_int( $values[0] ?? null ) ? '%d' : '%s' ) );
		};

		$cases[] = 'WHEN ' . $type_sql . ' NOT IN (' . $in( $supported ) . ') THEN \'type\'';
		$cases[] = 'WHEN EXISTS (SELECT 1 FROM ' . $pm . ' r WHERE r.post_id = p.ID AND r.meta_key = \'' . DurableCapture::META_ROLE . '\' AND r.meta_value IN (\'copy\',\'detached\')) THEN \'excluded\'';
		$types   = self::strings( $filter['types'] ?? array() );
		if ( array() !== $types ) {
			$cases[] = 'WHEN ' . $type_sql . ' NOT IN (' . $in( $types ) . ') THEN \'type_filter\'';
		}
		$status = self::strings( $filter['status'] ?? array() );
		if ( array() !== $status ) {
			$cases[] = 'WHEN p.post_status NOT IN (' . $in( $status ) . ') THEN \'status\'';
		}
		foreach ( array(
			'exclude_categories' => array( 'product_cat', 'category' ),
			'exclude_tags'       => array( 'product_tag', 'tag' ),
			'exclude_brands'     => array( 'product_brand', 'brand' ),
		) as $key => $def ) {
			$ids = self::ints( $filter[ $key ] ?? array() );
			if ( array() !== $ids ) {
				$cases[] = 'WHEN EXISTS (SELECT 1 FROM ' . $tr . ' xr JOIN ' . $tt . ' xt ON xt.term_taxonomy_id = xr.term_taxonomy_id WHERE xr.object_id = p.ID AND xt.taxonomy = \'' . $def[0] . '\' AND xt.term_id IN (' . $in( $ids ) . ')) THEN \'' . $def[1] . '\'';
			}
		}
		$ids = self::idList( $filter['exclude_ids'] ?? array() );
		if ( array() !== $ids ) {
			$cases[] = 'WHEN p.ID IN (' . $in( $ids ) . ') THEN \'ids\'';
		}
		$sku = trim( (string) ( $filter['exclude_sku'] ?? '' ) );
		if ( '' !== $sku ) {
			$args[]  = self::like( $sku );
			$cases[] = 'WHEN EXISTS (SELECT 1 FROM ' . $pm . ' s WHERE s.post_id = p.ID AND s.meta_key = \'_sku\' AND s.meta_value LIKE %s) THEN \'sku\'';
		}
		foreach ( array(
			'categories' => 'product_cat',
			'tags'       => 'product_tag',
		) as $key => $taxonomy ) {
			$want = self::ints( $filter[ $key ] ?? array() );
			if ( array() !== $want ) {
				$cases[] = 'WHEN NOT EXISTS (SELECT 1 FROM ' . $tr . ' ir JOIN ' . $tt . ' it ON it.term_taxonomy_id = ir.term_taxonomy_id WHERE ir.object_id = p.ID AND it.taxonomy = \'' . $taxonomy . '\' AND it.term_id IN (' . $in( $want ) . ')) THEN \'filter\'';
			}
		}
		$only = self::idList( $filter['ids'] ?? array() );
		if ( array() !== $only ) {
			$cases[] = 'WHEN p.ID NOT IN (' . $in( $only ) . ') THEN \'filter\'';
		}

		$sql  = 'SELECT CASE ' . implode( ' ', $cases ) . ' ELSE \'eligible\' END AS reason, p.post_status AS st, COUNT(*) AS n FROM ' . $posts . ' p WHERE p.post_type = \'product\' AND p.post_status NOT IN (\'trash\',\'auto-draft\') GROUP BY reason, st';
		$rows = (array) $wpdb->get_results( array() === $args ? $sql : $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Placeholders built above; identifiers quoted with %i.

		$skipped   = array();
		$by_status = array();
		$eligible  = 0;
		$total     = 0;
		foreach ( $rows as $row ) {
			$n                                = (int) $row['n'];
			$total                           += $n;
			$by_status[ (string) $row['st'] ] = ( $by_status[ (string) $row['st'] ] ?? 0 ) + $n;
			if ( 'eligible' === $row['reason'] ) {
				$eligible += $n;
			} else {
				$skipped[ (string) $row['reason'] ] = ( $skipped[ (string) $row['reason'] ] ?? 0 ) + $n;
			}
		}

		$by_type = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT " . $type_sql . " AS ty, COUNT(*) AS n FROM %i p WHERE p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft') GROUP BY ty",$wpdb->posts), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Core tables; no input.
			$by_type[ (string) $row['ty'] ] = (int) $row['n'];
		}
		$variations = (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = 'product_variation' AND post_status NOT IN ('trash','auto-draft')" ,$wpdb->posts)); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core table, type_status_date index.

		$out = array(
			'products'   => $total,
			'variations' => $variations,
			'copies'     => (int) ( $skipped['excluded'] ?? 0 ),
			'eligible'   => $eligible,
			'skipped'    => (object) $skipped,
			'by_status'  => (object) $by_status,
			'by_type'    => (object) $by_type,
			'supported'  => $supported,
		);
		if ( $terms ) {
			$out['categories'] = self::terms( 'product_cat' );
			$out['tags']       = self::terms( 'product_tag' );
			$out['brands']     = taxonomy_exists( 'product_brand' ) ? self::terms( 'product_brand' ) : array();
		}
		return $out;
	}

	/**
	 * Product IDs from a list that may hold ranges ("10450-10460"), capped at MAX_IDS.
	 *
	 * @param mixed $value List or comma-separated string.
	 * @return list<int>
	 */
	public static function idList( mixed $value ): array {
		$parts = is_array( $value ) ? $value : explode( ',', (string) $value );
		$out   = array();
		foreach ( $parts as $part ) {
			$part = trim( (string) $part );
			if ( 1 === preg_match( '/^(\d+)\s*-\s*(\d+)$/', $part, $m ) ) {
				$from = min( (int) $m[1], (int) $m[2] );
				$to   = min( max( (int) $m[1], (int) $m[2] ), $from + self::MAX_IDS - 1 - count( $out ) );
				$out  = array_merge( $out, $to >= $from ? range( $from, $to ) : array() );
			} elseif ( ctype_digit( $part ) && (int) $part > 0 && count( $out ) < self::MAX_IDS ) {
				$out[] = (int) $part;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Product types that can be synced (filterable, as in SnapshotBuilder::supports()).
	 *
	 * @return list<string>
	 */
	private static function supportedTypes(): array {
		/** This filter is documented in src/Detection/SnapshotBuilder.php */
		$types = (array) apply_filters( 'svmp_supported_product_types', SnapshotBuilder::SUPPORTED_TYPES );
		return array_values( array_filter( array_map( 'strval', $types ), static fn ( string $t ): bool => '' !== $t ) );
	}

	/**
	 * Terms to pick exclusions from, most used first.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return list<array{id: int, name: string, slug: string, count: int}>
	 */
	private static function terms( string $taxonomy ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::MAX_TERMS,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$out[] = array(
					'id'    => (int) $term->term_id,
					'name'  => html_entity_decode( $term->name, ENT_QUOTES ),
					'slug'  => $term->slug,
					'count' => (int) $term->count,
				);
			}
		}
		return $out;
	}

	/**
	 * Non-empty strings.
	 *
	 * @param mixed $value List.
	 * @return list<string>
	 */
	private static function strings( mixed $value ): array {
		return array_values( array_filter( array_map( 'strval', (array) $value ), static fn ( string $v ): bool => '' !== $v ) );
	}

	/**
	 * Positive integers.
	 *
	 * @param mixed $value List.
	 * @return list<int>
	 */
	private static function ints( mixed $value ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', (array) $value ), static fn ( int $v ): bool => $v > 0 ) ) );
	}

	/**
	 * SQL LIKE pattern from a SKU glob (`*` and `?`).
	 *
	 * @param string $glob Pattern.
	 */
	private static function like( string $glob ): string {
		global $wpdb;
		return strtr(
			$wpdb->esc_like( $glob ),
			array(
				'*' => '%',
				'?' => '_',
			)
		);
	}
}
