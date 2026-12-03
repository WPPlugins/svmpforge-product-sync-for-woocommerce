<?php
/**
 * Hub-pulled export for jobs (canonical spec §17.3, api-specification §5.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Runtime;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Outbox\LocalMap;
use WC_Product;
use WC_Product_Variation;

/**
 * Pages are read with keyset pagination on the post ID, never OFFSET. Each (job, mode) has a row in
 * `svmp_export_cursors`: a repeated `page_seq` returns the same page with the same event IDs, so a
 * Hub retry after a lost response is idempotent. Only this store's own products are exported;
 * copies and detached products never are.
 */
final class ExportService {

	public const MODES = array( 'ids', 'link', 'snapshots', 'variations' );

	public const ID_PAGE = 500;

	public const SNAPSHOT_PRODUCTS = 25;

	public const SNAPSHOT_OBJECTS = 200;

	public const VARIATION_PAGE = 100;

	/** Time budget per request (ms); the page is then `incomplete`. */
	private const BUDGET_MS = 20000;

	/** Largest export item after gzip (spec §11, E3106). */
	private const MAX_ITEM_BYTES = 1048576;

	/**
	 * Constructor.
	 *
	 * @param SnapshotBuilder $builder Field reader.
	 * @param Clock           $clock   Time.
	 * @param Ulid            $ulid    Event IDs.
	 */
	public function __construct(
		private readonly SnapshotBuilder $builder,
		private readonly Clock $clock,
		private readonly Ulid $ulid
	) {
	}

	/**
	 * One export page.
	 *
	 * @param array<string, string> $q Query (`job_id`, `mode`, `cursor`, `page_seq`, `filter` | `filter_hash`, `parent`).
	 * @return array<string, mixed>
	 * @throws SyncException With `reason` export_filter_mismatch / export_page_gap (409) or invalid input.
	 */
	public function page( array $q ): array {
		$job  = (string) ( $q['job_id'] ?? '' );
		$mode = (string) ( $q['mode'] ?? 'snapshots' );
		$seq  = (int) ( $q['page_seq'] ?? 0 );
		if ( ! preg_match( '/^job_[0-9A-HJKMNP-TV-Z]{26}$/', $job ) || ! in_array( $mode, self::MODES, true ) || $seq < 1 ) {
			throw new SyncException( ErrorCode::InvalidField, 'job_id, mode and page_seq are required.' );
		}
		Runtime::forWork();
		try {
			return $this->servePage( $q, $job, $mode, $seq );
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * One export page after the request's time limit is set.
	 *
	 * @param array<string, mixed> $q    Query.
	 * @param string               $job  Job id.
	 * @param string               $mode Mode.
	 * @param int                  $seq  Page sequence.
	 * @return array<string, mixed>
	 */
	private function servePage( array $q, string $job, string $mode, int $seq ): array {
		$parent = 'variations' === $mode ? (int) ( $q['parent'] ?? 0 ) : 0;
		if ( 'variations' === $mode && $parent <= 0 ) {
			throw new SyncException( ErrorCode::MissingField, 'parent is required for mode=variations.' );
		}
		$action = 'variations' === $mode ? 'v' . $parent : $mode;
		$filter = $this->filter( $q );
		$hash   = isset( $q['filter'] ) ? hash( 'sha256', (string) wp_json_encode( $filter ) ) : (string) ( $q['filter_hash'] ?? '' );
		$row    = $this->cursorRow( $job, $action );

		if ( null === $row ) {
			if ( 1 !== $seq || ! isset( $q['filter'] ) ) {
				throw new SyncException( ErrorCode::InvalidField, 'The first page needs page_seq=1 and the filter.', array( 'reason' => 'export_page_gap' ) );
			}
			$cursor_in = DigestProvider::decode( (string) ( $q['cursor'] ?? '' ) );
			$row       = $this->openCursor( $job, $action, $parent, $hash, $cursor_in, $filter );
			$repeat    = false;
		} else {
			if ( '' !== $hash && ! hash_equals( (string) $row['filter_hash'], $hash ) ) {
				throw new SyncException( ErrorCode::InvalidField, 'A different filter was used for this job.', array( 'reason' => 'export_filter_mismatch' ) );
			}
			$filter = (array) ( json_decode( (string) $row['last_page_ids'], true )['filter'] ?? $filter );
			if ( 1 === $seq && isset( $q['filter'] ) && (int) $row['page_seq'] > 1 ) {
				// Page 1 with its filter again: the Hub starts this walk over (a job retried or
				// restarted), it did not lose a page.
				$repeat    = false;
				$cursor_in = DigestProvider::decode( (string) ( $q['cursor'] ?? '' ) );
			} elseif ( (int) $row['page_seq'] === $seq ) {
				$repeat    = true;
				$cursor_in = (int) $row['cursor_in'];
			} elseif ( (int) $row['page_seq'] + 1 === $seq ) {
				$repeat    = false;
				$cursor_in = (int) $row['cursor_out'];
			} else {
				throw new SyncException( ErrorCode::InvalidField, sprintf( 'Expected page %d or %d.', (int) $row['page_seq'], (int) $row['page_seq'] + 1 ), array( 'reason' => 'export_page_gap' ) );
			}
		}

		$stored = (array) ( json_decode( (string) $row['last_page_ids'], true )['events'] ?? array() );
		$out    = match ( $mode ) {
			'ids'        => $this->ids( $cursor_in, $filter ),
			'link'       => $this->linkCandidates( $cursor_in ),
			'variations' => $this->variationPage( $parent, $cursor_in, $repeat ? $stored : array() ),
			default      => $this->snapshots( $cursor_in, $filter, $repeat ? $stored : array() ),
		};

		Formats::update(
			$this->table(),
			array(
				'page_seq'      => $seq,
				'cursor_in'     => $cursor_in,
				'cursor_out'    => (int) $out['last_id'],
				'last_page_ids' => (string) wp_json_encode(
					array(
						'filter' => $filter,
						'events' => $out['events'] ?? array(),
					)
				),
				'items_served'  => (int) $row['items_served'] + ( $repeat ? 0 : count( $out['items'] ) ),
				'status'        => $out['done'] ? 'done' : 'open',
				'updated_at'    => $this->now(),
			),
			array( 'id' => (int) $row['id'] )
		);

		return array(
			'job_id'      => $job,
			'mode'        => $mode,
			'page_seq'    => $seq,
			'items'       => $out['items'],
			'next_cursor' => $out['done'] ? null : DigestProvider::encode( (int) $out['last_id'] ),
			'done'        => $out['done'],
			'incomplete'  => $out['incomplete'] ?? false,
			'skipped'     => $out['skipped'] ?? array(),
			'counts'      => array(
				'served'  => count( $out['items'] ),
				'objects' => (int) ( $out['objects'] ?? count( $out['items'] ) ),
			),
		);
	}

	/**
	 * `POST /node/export/assign`: store the global IDs the Hub assigned (no event is emitted).
	 *
	 * @param list<array<string, mixed>> $assignments `{ local_id, gpid, gvids: { local_id: gvid } }`.
	 * @return array{stored: int, conflicts: list<array{local_id: int, existing_gpid: string}>}
	 */
	public function assign( array $assignments ): array {
		$stored    = 0;
		$conflicts = array();
		foreach ( array_slice( $assignments, 0, 500 ) as $a ) {
			$a     = (array) $a;
			$local = (int) ( $a['local_id'] ?? 0 );
			$gpid  = (string) ( $a['gpid'] ?? '' );
			if ( $local <= 0 || ! preg_match( '/^gp_[0-9A-HJKMNP-TV-Z]{26}$/', $gpid ) ) {
				continue;
			}
			$existing = (string) get_post_meta( $local, DurableCapture::META_GPID, true );
			if ( '' !== $existing && $existing !== $gpid ) {
				$conflicts[] = array(
					'local_id'      => $local,
					'existing_gpid' => $existing,
				);
				continue;
			}
			update_post_meta( $local, DurableCapture::META_GPID, $gpid );
			LocalMap::put( $gpid, 'product', $local, 0, 'source' );
			foreach ( (array) ( $a['gvids'] ?? array() ) as $vid => $gvid ) {
				if ( preg_match( '/^gv_[0-9A-HJKMNP-TV-Z]{26}$/', (string) $gvid ) && (int) wp_get_post_parent_id( (int) $vid ) === $local ) {
					update_post_meta( (int) $vid, DurableCapture::META_GPID, (string) $gvid );
					LocalMap::put( (string) $gvid, 'variation', (int) $vid, $local, 'source' );
				}
			}
			++$stored;
		}
		return array(
			'stored'    => $stored,
			'conflicts' => $conflicts,
		);
	}

	/**
	 * Discover: product IDs with eligibility (ID-only reads plus one meta prime per page).
	 *
	 * @param int                  $after  Cursor.
	 * @param array<string, mixed> $filter Job filter.
	 * @return array<string, mixed>
	 */
	private function ids( int $after, array $filter ): array {
		$ids   = $this->productIds( $after, self::ID_PAGE );
		$items = array();
		update_meta_cache( 'post', $ids );
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$skip    = $this->skipReason( $product, $filter );
			$items[] = array(
				'local_id'        => $id,
				'type'            => $product->get_type(),
				'status'          => $product->get_status(),
				'sku'             => (string) $product->get_sku( 'edit' ),
				'gtin'            => method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id( 'edit' ) : '',
				'variation_count' => $product->is_type( 'variable' ) ? count( $product->get_children() ) : 0,
				'eligible'        => null === $skip,
				'skip_reason'     => $skip,
			);
		}
		return array(
			'items'   => $items,
			'last_id' => array() === $ids ? $after : (int) end( $ids ),
			'done'    => count( $ids ) < self::ID_PAGE,
		);
	}

	/**
	 * Link candidates on a destination: its products with the global ID and role they carry, if
	 * any. The Hub decides which to link: unlinked ones, and also ones whose ID it does not know
	 * (left from before a reset or from another Hub) or that this store only reported as its own
	 * without being the source of any sync. Variations follow their parent.
	 *
	 * @param int $after Cursor.
	 * @return array<string, mixed>
	 */
	private function linkCandidates( int $after ): array {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID FROM %i p WHERE p.ID > %d AND p.post_type = 'product' AND p.post_status NOT IN ('trash','auto-draft') ORDER BY p.ID LIMIT %d",$wpdb->posts, $after, self::ID_PAGE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Keyset read on the primary key.
		$rows  = is_array( $rows ) ? $rows : array();
		$items = array();
		update_meta_cache( 'post', array_map( 'intval', array_column( $rows, 'ID' ) ) );
		foreach ( $rows as $r ) {
			$id      = (int) $r['ID'];
			$product = wc_get_product( $id );
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$items[] = array(
				'local_id'        => $id,
				'type'            => $product->get_type(),
				'sku'             => trim( (string) $product->get_sku( 'edit' ) ),
				'name'            => (string) $product->get_name( 'edit' ),
				'gtin'            => method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id( 'edit' ) : '',
				'parent_local_id' => 0,
				'gpid'            => (string) get_post_meta( $id, DurableCapture::META_GPID, true ),
				'role'            => (string) get_post_meta( $id, DurableCapture::META_ROLE, true ),
			);
		}
		$last = array() === $rows ? $after : (int) end( $rows )['ID'];
		return array(
			'items'   => $items,
			'last_id' => $last,
			'done'    => count( $rows ) < self::ID_PAGE,
		);
	}

	/**
	 * Transfer: full snapshots, ≤ 25 products and ≤ 200 objects; a larger parent comes alone.
	 *
	 * @param int                   $after  Cursor.
	 * @param array<string, mixed>  $filter Job filter.
	 * @param array<string, string> $events Event IDs of this page from an earlier serve (retry).
	 * @return array<string, mixed>
	 */
	private function snapshots( int $after, array $filter, array $events ): array {
		$start   = microtime( true );
		$items   = array();
		$skipped = array();
		$ids_out = array();
		$objects = 0;
		$last    = $after;
		$done    = false;
		$partial = false;
		while ( true ) {
			$ids = $this->productIds( $last, self::SNAPSHOT_PRODUCTS );
			if ( array() === $ids ) {
				$done = true;
				break;
			}
			update_meta_cache( 'post', $ids );
			foreach ( $ids as $id ) {
				$product = wc_get_product( $id );
				if ( ! $product instanceof WC_Product || null !== $this->skipReason( $product, $filter ) ) {
					$last = $id;
					continue;
				}
				$children = $product->is_type( 'variable' ) ? count( $product->get_children() ) : 0;
				$large    = $children > self::SNAPSHOT_OBJECTS;
				$weight   = 1 + ( $large ? 0 : $children );
				if ( array() !== $items && ( $large || $objects + $weight > self::SNAPSHOT_OBJECTS ) ) {
					break 2;
				}
				$item = $this->snapshot( $product, ! $large, (string) ( $events[ (string) $id ] ?? '' ) );
				$last = $id;
				if ( strlen( (string) gzencode( (string) wp_json_encode( $item ) ) ) > self::MAX_ITEM_BYTES ) {
					update_post_meta( $id, DurableCapture::META_EXCLUDE, 'too_large' );
					$skipped[] = array(
						'local_id'  => $id,
						'svmp_code' => ErrorCode::EventTooLarge->value,
					);
					continue;
				}
				$items[]                 = $item;
				$ids_out[ (string) $id ] = (string) $item['event_id'];
				$objects                += $weight;
				if ( $large || count( $items ) >= self::SNAPSHOT_PRODUCTS || $objects >= self::SNAPSHOT_OBJECTS ) {
					break 2;
				}
				if ( ( microtime( true ) - $start ) * 1000 > self::BUDGET_MS ) {
					$partial = true;
					break 2;
				}
			}
		}
		if ( ! $done && array() === $this->productIds( $last, 1 ) ) {
			$done = true;
		}
		return array(
			'items'      => $items,
			'skipped'    => $skipped,
			'events'     => $ids_out,
			'objects'    => $objects,
			'last_id'    => $last,
			'done'       => $done,
			'incomplete' => $partial,
		);
	}

	/**
	 * Variations of one large parent, 100 per page.
	 *
	 * @param int                   $parent_id Parent product.
	 * @param int                   $after  Cursor (variation ID).
	 * @param array<string, string> $events Earlier event IDs (retry).
	 * @return array<string, mixed>
	 * @throws SyncException When the parent is not a variable product.
	 */
	private function variationPage( int $parent_id, int $after, array $events ): array {
		$product = wc_get_product( $parent_id );
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'variable' ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Not a variable product.' );
		}
		$children = array_values( array_filter( array_map( 'intval', $product->get_children() ), static fn ( int $id ): bool => $id > $after ) );
		sort( $children );
		$page  = array_slice( $children, 0, self::VARIATION_PAGE );
		$event = '' !== (string) ( $events['page'] ?? '' ) ? (string) $events['page'] : $this->ulid->prefixed( 'evt' );
		$items = array();
		foreach ( $page as $vid ) {
			$variation = wc_get_product( $vid );
			if ( $variation instanceof WC_Product_Variation ) {
				$items[] = $this->variation( $variation );
			}
		}
		return array(
			'items'   => array() === $items ? array() : array(
				array(
					'event_id'   => $event,
					'local_id'   => $parent_id,
					'gpid'       => DurableCapture::gid( $parent_id ),
					'variations' => $items,
				),
			),
			'events'  => array( 'page' => $event ),
			'objects' => count( $items ),
			'last_id' => array() === $page ? $after : (int) end( $page ),
			'done'    => count( $children ) <= self::VARIATION_PAGE,
		);
	}

	/**
	 * Full snapshot of a source product, recording its sync baseline when it has none.
	 *
	 * @param WC_Product $product    Product.
	 * @param bool       $variations Whether to include variations.
	 * @param string     $event_id   Event ID to reuse ('' for a new one).
	 * @return array<string, mixed>
	 */
	private function snapshot( WC_Product $product, bool $variations, string $event_id ): array {
		$fields = $this->builder->fields( $product );
		$hashes = FieldHasher::hashAll( $fields );
		$out    = array(
			'event_id'         => '' !== $event_id ? $event_id : $this->ulid->prefixed( 'evt' ),
			'local_id'         => $product->get_id(),
			'gpid'             => DurableCapture::gid( $product->get_id() ),
			'type'             => $product->get_type(),
			'version'          => $this->baseline( $product, $hashes ),
			'fields'           => $fields,
			'field_hashes'     => $hashes,
			'stock'            => self::stock( $product ),
			'variations'       => array(),
			'variations_paged' => false,
		);
		if ( $product->is_type( 'variable' ) ) {
			if ( ! $variations ) {
				$out['variations_paged'] = true;
				return $out;
			}
			foreach ( $product->get_children() as $vid ) {
				$variation = wc_get_product( (int) $vid );
				if ( $variation instanceof WC_Product_Variation ) {
					$out['variations'][] = $this->variation( $variation );
				}
			}
		}
		return $out;
	}

	/**
	 * Snapshot of one variation.
	 *
	 * @param WC_Product_Variation $variation Variation.
	 * @return array<string, mixed>
	 */
	private function variation( WC_Product_Variation $variation ): array {
		$fields = $this->builder->fields( $variation );
		$hashes = FieldHasher::hashAll( $fields );
		return array(
			'local_id'     => $variation->get_id(),
			'gvid'         => DurableCapture::gid( $variation->get_id() ),
			'version'      => $this->baseline( $variation, $hashes ),
			'fields'       => $fields,
			'field_hashes' => $hashes,
			'stock'        => self::stock( $variation ),
		);
	}

	/**
	 * The version of a product, recording version 1 and its hashes the first time it is exported,
	 * so later saves are diffed against what the Hub received (spec §5.3 rule 1).
	 *
	 * @param WC_Product            $product Product or variation.
	 * @param array<string, string> $hashes  Current hashes.
	 */
	private function baseline( WC_Product $product, array $hashes ): int {
		$id      = $product->get_id();
		$version = (int) get_post_meta( $id, DurableCapture::META_VERSION, true );
		if ( $version > 0 ) {
			return $version;
		}
		update_post_meta( $id, DurableCapture::META_VERSION, 1 );
		update_post_meta( $id, DurableCapture::META_HASHES, (string) wp_json_encode( $hashes ) );
		update_post_meta( $id, DurableCapture::META_HASH, FieldHasher::stateHash( $hashes ) );
		if ( '' === (string) get_post_meta( $id, DurableCapture::META_ROLE, true ) ) {
			update_post_meta( $id, DurableCapture::META_ROLE, 'source' );
		}
		if ( $product->managing_stock() && '' === (string) get_post_meta( $id, DurableCapture::META_BASELINE, true ) ) {
			update_post_meta( $id, DurableCapture::META_BASELINE, (int) $product->get_stock_quantity() );
		}
		return 1;
	}

	/**
	 * Why a product is not exported, or null.
	 *
	 * @param WC_Product           $product Product.
	 * @param array<string, mixed> $filter  Job filter.
	 */
	private function skipReason( WC_Product $product, array $filter ): ?string {
		if ( ! SnapshotBuilder::supports( $product ) ) {
			return 'type';
		}
		$role = (string) get_post_meta( $product->get_id(), DurableCapture::META_ROLE, true );
		if ( in_array( $role, array( 'copy', 'detached' ), true ) ) {
			return 'excluded';
		}
		if ( 'too_large' === get_post_meta( $product->get_id(), DurableCapture::META_EXCLUDE, true ) ) {
			return 'too_large';
		}
		return self::mismatch( $product, $filter );
	}

	/**
	 * Whether a product matches a job filter (see mismatch()).
	 *
	 * @param WC_Product           $product Product.
	 * @param array<string, mixed> $filter  Filter.
	 */
	public static function matches( WC_Product $product, array $filter ): bool {
		return null === self::mismatch( $product, $filter );
	}

	/**
	 * Why a job filter leaves a product out, or null when it is included. The reasons and their
	 * order are the ones CatalogSummary counts: `type_filter`, `status`, `category`, `tag`, `brand`,
	 * `ids`, `sku`, then `filter` for the include lists (`categories`, `tags`, `ids`, `sku`).
	 *
	 * @param WC_Product           $product Product.
	 * @param array<string, mixed> $filter  `{ types, status, exclude_categories, exclude_tags,
	 *                                      exclude_brands, exclude_ids, exclude_sku, categories, tags, sku, ids }`.
	 */
	public static function mismatch( WC_Product $product, array $filter ): ?string {
		if ( ! empty( $filter['types'] ) && ! in_array( $product->get_type(), (array) $filter['types'], true ) ) {
			return 'type_filter';
		}
		if ( ! empty( $filter['status'] ) && ! in_array( $product->get_status(), (array) $filter['status'], true ) ) {
			return 'status';
		}
		foreach ( array(
			'exclude_categories' => array( 'product_cat', 'category' ),
			'exclude_tags'       => array( 'product_tag', 'tag' ),
			'exclude_brands'     => array( 'product_brand', 'brand' ),
		) as $key => $def ) {
			if ( ! empty( $filter[ $key ] ) && array() !== array_intersect( self::termKeys( $product->get_id(), $def[0] ), array_map( 'strval', (array) $filter[ $key ] ) ) ) {
				return $def[1];
			}
		}
		if ( ! empty( $filter['exclude_ids'] ) && in_array( $product->get_id(), CatalogSummary::idList( $filter['exclude_ids'] ), true ) ) {
			return 'ids';
		}
		if ( ! empty( $filter['exclude_sku'] ) && self::glob( (string) $filter['exclude_sku'], (string) $product->get_sku( 'edit' ) ) ) {
			return 'sku';
		}
		if ( ! empty( $filter['ids'] ) && ! in_array( $product->get_id(), CatalogSummary::idList( $filter['ids'] ), true ) ) {
			return 'filter';
		}
		foreach ( array(
			'categories' => 'product_cat',
			'tags'       => 'product_tag',
		) as $key => $taxonomy ) {
			if ( ! empty( $filter[ $key ] ) && array() === array_intersect( self::termKeys( $product->get_id(), $taxonomy ), array_map( 'strval', (array) $filter[ $key ] ) ) ) {
				return 'filter';
			}
		}
		if ( ! empty( $filter['sku'] ) && ! self::glob( (string) $filter['sku'], (string) $product->get_sku( 'edit' ) ) ) {
			return 'filter';
		}
		return null;
	}

	/**
	 * A product's term IDs and slugs in a taxonomy, as strings.
	 *
	 * @param int    $id       Product ID.
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>
	 */
	private static function termKeys( int $id, string $taxonomy ): array {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = wp_get_post_terms( $id, $taxonomy );
		return is_array( $terms ) ? array_merge( wp_list_pluck( $terms, 'slug' ), array_map( 'strval', wp_list_pluck( $terms, 'term_id' ) ) ) : array();
	}

	/**
	 * SKU glob with `*` and `?` only, case-insensitive.
	 *
	 * @param string $pattern Pattern.
	 * @param string $sku     SKU.
	 */
	private static function glob( string $pattern, string $sku ): bool {
		$regex = '/^' . str_replace( array( '\*', '\?' ), array( '.*', '.' ), preg_quote( $pattern, '/' ) ) . '$/i';
		return 1 === preg_match( $regex, $sku );
	}

	/**
	 * Product post IDs after a cursor (keyset on the primary key).
	 *
	 * @param int $after Last ID seen.
	 * @param int $limit Page size.
	 * @return list<int>
	 */
	private function productIds( int $after, int $limit ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE ID > %d AND post_type = 'product' AND post_status NOT IN ('trash','auto-draft') ORDER BY ID LIMIT %d",$wpdb->posts, $after, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Keyset read on the primary key.
		return array_map( 'intval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Stock of a product.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array{managed: bool|string, quantity: int|null, stock_seq: int}
	 */
	private static function stock( WC_Product $product ): array {
		$managed = $product->get_manage_stock( 'edit' );
		return array(
			'managed'   => 'parent' === $managed ? 'parent' : (bool) $managed,
			'quantity'  => true === $managed || '1' === $managed ? (int) $product->get_stock_quantity( 'edit' ) : null,
			'stock_seq' => (int) get_post_meta( $product->get_id(), DurableCapture::META_SEQ, true ),
		);
	}

	/**
	 * Decoded job filter from the query.
	 *
	 * @param array<string, string> $q Query.
	 * @return array<string, mixed>
	 */
	private function filter( array $q ): array {
		if ( ! isset( $q['filter'] ) ) {
			return array();
		}
		$json = base64_decode( strtr( (string) $q['filter'], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- base64url transport encoding.
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		return is_array( $data ) ? $data : array();
	}

	/**
	 * The cursor row of a (job, mode).
	 *
	 * @param string $job    Job.
	 * @param string $action Mode key.
	 * @return array<string, mixed>|null
	 */
	private function cursorRow( string $job, string $action ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE job_id = %s AND action = %s",$this->table(), $job, $action ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, job_action index.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Create a cursor row.
	 *
	 * @param string               $job       Job.
	 * @param string               $action    Mode key.
	 * @param int                  $parent_id    Parent for variations.
	 * @param string               $hash      Filter hash.
	 * @param int                  $cursor_in Start.
	 * @param array<string, mixed> $filter    Filter.
	 * @return array<string, mixed>
	 */
	private function openCursor( string $job, string $action, int $parent_id, string $hash, int $cursor_in, array $filter ): array {
		$now = $this->now();
		Formats::insert(
			$this->table(),
			array(
				'job_id'          => $job,
				'action'          => $action,
				'parent_local_id' => $parent_id,
				'filter_hash'     => $hash,
				'page_seq'        => 0,
				'cursor_in'       => $cursor_in,
				'cursor_out'      => $cursor_in,
				'last_page_ids'   => (string) wp_json_encode( array( 'filter' => $filter ) ),
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		return (array) $this->cursorRow( $job, $action );
	}

	/**
	 * Now.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_export_cursors';
	}
}
