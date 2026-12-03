<?php
/**
 * Field comparison of one product across its source and every copy, read live from the stores.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Dispatcher\PayloadBuilder;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Hub\Rules\EffectiveRules;
use Svmpforge\ProductSync\Hub\Rules\RuleService;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Asks the source and each store with a copy for the product's current snapshot (signed, in
 * parallel), then compares what an admin sees in WooCommerce, field group by field group. A
 * difference gets a reason: the field is not synced to that store, it was edited there, it is
 * mapped, a price rule applies, the copy is behind, or it simply differs.
 */
final class ProductCompare {

	/** Field groups compared: key => canonical fields. */
	public const ROWS = array(
		'name'              => array( 'name' ),
		'sku'               => array( 'sku' ),
		'global_unique_id'  => array( 'global_unique_id' ),
		'status'            => array( 'status' ),
		'regular_price'     => array( 'regular_price' ),
		'sale_price'        => array( 'sale_price' ),
		'tax'               => array( 'tax_status', 'tax_class' ),
		'stock'             => array( 'manage_stock' ),
		'backorders'        => array( 'backorders' ),
		'shipping_class'    => array( 'shipping_class' ),
		'dimensions'        => array( 'weight', 'dimensions' ),
		'description'       => array( 'description' ),
		'short_description' => array( 'short_description' ),
		'images'            => array( 'image', 'gallery' ),
		'categories'        => array( 'categories' ),
		'tags'              => array( 'tags' ),
		'brands'            => array( 'brands' ),
		'attributes'        => array( 'attributes' ),
	);

	/** Seconds a comparison is reused. */
	private const CACHE = 60;

	/**
	 * Constructor.
	 *
	 * @param ProductStateRepository $states        Canonical state.
	 * @param IdentityMap            $map           Copies.
	 * @param SiteRegistry           $sites         Stores and keys.
	 * @param RelationshipRepository $relationships Who sends to whom.
	 * @param RuleService            $rules         Effective rules.
	 * @param SignedClient           $client        Transport.
	 */
	public function __construct(
		private readonly ProductStateRepository $states,
		private readonly IdentityMap $map,
		private readonly SiteRegistry $sites,
		private readonly RelationshipRepository $relationships,
		private readonly RuleService $rules,
		private readonly SignedClient $client
	) {
	}

	/**
	 * Compare a product everywhere it is.
	 *
	 * @param string $gpid  Product.
	 * @param bool   $fresh Read the stores again instead of reusing a comparison under a minute old.
	 * @return array<string, mixed>|null Null when the Hub does not know the product.
	 */
	public function compare( string $gpid, bool $fresh = false ): ?array {
		$state  = $this->states->get( $gpid );
		$source = $this->map->source( $gpid );
		if ( null === $state || null === $source || '' !== $state['parent_gpid'] ) {
			return null;
		}
		$key = 'svmp_compare_' . md5( $gpid );
		$hit = $fresh ? false : get_transient( $key );
		if ( is_array( $hit ) && (int) ( $hit['version'] ?? -1 ) === (int) $state['version'] ) {
			return $hit;
		}

		$src_site = (string) $source['site_id'];
		$stores   = array( $src_site => (int) $source['local_id'] );
		$rels     = array();
		foreach ( $this->relationships->all() as $rel ) {
			if ( (string) $rel['source_site'] !== $src_site ) {
				continue;
			}
			$site          = (string) $rel['destination_site'];
			$rels[ $site ] = $rel;
			$row           = $this->map->row( $gpid, $site );
			if ( null !== $row && 'copy' === $row['role'] && (int) $row['local_id'] > 0 && ! in_array( (string) $row['copy_state'], array( 'missing', 'detached' ), true ) ) {
				$stores[ $site ] = (int) $row['local_id'];
			}
		}
		$snaps = $this->snapshots( $gpid, $stores );

		// The source column: the live product, or the Hub's canonical copy when the source is unreachable.
		$live = is_array( $snaps[ $src_site ] ?? null );
		$base = $live ? $snaps[ $src_site ] : array(
			'fields'     => $state['fields'],
			'stock'      => array(),
			'variations' => array(),
		);

		$currencies = array();
		foreach ( $this->sites->all() as $s ) {
			$currencies[ (string) $s['site_id'] ] = strtoupper( (string) ( $s['currency'] ?? '' ) );
		}
		$prod    = is_array( $state['fields']['svmp_rules'] ?? null ) ? $state['fields']['svmp_rules'] : null;
		$effects = array();
		foreach ( $rels as $site => $rel ) {
			$effects[ $site ] = $this->rules->effective( $rel, $site, $prod );
		}

		$rows = array();
		foreach ( self::ROWS as $row_key => $keys ) {
			$source_value = self::value( $row_key, $base, $currencies[ $src_site ] ?? '' );
			$cells        = array();
			$synced       = 0;
			$mapped       = false;
			foreach ( $rels as $site => $rel ) {
				$rules   = $effects[ $site ];
				$sends   = 'stock' === $row_key
					? 'independent' !== (string) $rules->setting( 'inventory_model', 'shared' )
					: (bool) array_filter( $keys, static fn ( string $k ): bool => $rules->sends( $k, false ) );
				$synced += $sends ? 1 : 0;
				if ( in_array( $row_key, array( 'categories', 'tags', 'brands' ), true ) && 'map' === $rules->group( $row_key )['mode'] ) {
					$mapped = true;
				}
				$snap = $snaps[ $site ] ?? null;
				if ( ! isset( $stores[ $site ] ) ) {
					$cells[ $site ] = array(
						'v'    => null,
						'diff' => false,
						'why'  => 'no_copy',
					);
					continue;
				}
				if ( ! is_array( $snap ) ) {
					$cells[ $site ] = array(
						'v'    => null,
						'diff' => false,
						'why'  => 'unreachable',
					);
					continue;
				}
				$copy_value     = self::value( $row_key, $snap, $currencies[ $site ] ?? '' );
				$cells[ $site ] = array( 'v' => $copy_value['text'] ) + $this->why( $row_key, $keys, $source_value, $copy_value, $sends, $rules, $gpid, $site, (int) $state['version'], ( $currencies[ $src_site ] ?? '' ) !== ( $currencies[ $site ] ?? '' ) );
			}
			$rows[] = array(
				'key'    => $row_key,
				'fields' => $keys,
				'owner'  => self::owner( $row_key, $synced, count( $rels ), $mapped, $effects ),
				'source' => $source_value['text'],
				'cells'  => $cells,
			);
		}

		$out = array(
			'gid'             => $gpid,
			'version'         => (int) $state['version'],
			'source_site'     => $src_site,
			'source_live'     => $live,
			'stores'          => array_map(
				static fn ( $snap ): string => is_array( $snap ) ? 'ok' : (string) $snap,
				$snaps
			),
			'rows'            => $rows,
			'differences'     => count(
				array_filter(
					$rows,
					static fn ( array $r ): bool => (bool) array_filter( $r['cells'], static fn ( array $c ): bool => $c['diff'] )
				)
			),
			'source_stock'    => self::stockText( $base ),
			'variation_stock' => (object) array_column(
				array_map(
					static fn ( $v ): array => array(
						'gvid'     => (string) ( $v['gvid'] ?? '' ),
						'quantity' => $v['stock']['quantity'] ?? null,
					),
					(array) ( $base['variations'] ?? array() )
				),
				'quantity',
				'gvid'
			),
			'compared_at'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		set_transient( $key, $out, self::CACHE );
		return $out;
	}

	/**
	 * Snapshots by store, in parallel; a store that cannot answer gets a reason string.
	 *
	 * @param string             $gpid   Product.
	 * @param array<string, int> $stores Site => local product ID.
	 * @return array<string, array<string, mixed>|string>
	 */
	private function snapshots( string $gpid, array $stores ): array {
		$prepared = array();
		$order    = array();
		$out      = array();
		foreach ( $stores as $site => $local ) {
			try {
				$base = $this->sites->restBase( (string) $site );
				if ( '' === $base ) {
					$out[ $site ] = 'unreachable';
					continue;
				}
				$prepared[] = $this->client->prepare( $this->sites->currentKey( $site ), $site, 'GET', $base, '/svmp/v1/node/product/' . $local . '/snapshot', array( 'gpid' => $gpid ), null, 15 );
				$order[]    = $site;
			} catch ( SyncException $e ) {
				$out[ $site ] = 'unreachable';
			}
		}
		foreach ( array() === $prepared ? array() : $this->client->sendMany( $prepared ) as $i => $response ) {
			$site         = $order[ $i ];
			$json         = $response->ok() ? $response->json() : array();
			$out[ $site ] = is_array( $json['fields'] ?? null ) ? $json : ( 404 === $response->status ? 'not_found' : 'unreachable' );
		}
		return $out;
	}

	/**
	 * Display text and comparable form of one field group in a snapshot.
	 *
	 * @param string               $row      Row key.
	 * @param array<string, mixed> $snap     Snapshot (`fields`, `stock`, `variations`).
	 * @param string               $currency Store currency.
	 * @return array{text: string, cmp: string}
	 */
	private static function value( string $row, array $snap, string $currency ): array {
		$f = (array) ( $snap['fields'] ?? array() );
		switch ( $row ) {
			case 'regular_price':
			case 'sale_price':
				$v = (string) ( $f[ $row ] ?? '' );
				if ( '' === $v ) {
					$prices = array();
					foreach ( (array) ( $snap['variations'] ?? array() ) as $var ) {
						$p = (string) ( $var['fields'][ $row ] ?? '' );
						if ( '' !== $p ) {
							$prices[] = (float) $p;
						}
					}
					if ( array() === $prices ) {
						return array(
							'text' => '',
							'cmp'  => '',
						);
					}
					$range = number_format( min( $prices ), 2, '.', '' ) . ( min( $prices ) === max( $prices ) ? '' : ' – ' . number_format( max( $prices ), 2, '.', '' ) );
					return array(
						'text' => trim( $range . ' ' . $currency ),
						'cmp'  => $range,
					);
				}
				return array(
					'text' => trim( number_format( (float) $v, 2, '.', '' ) . ' ' . $currency ),
					'cmp'  => number_format( (float) $v, 2, '.', '' ),
				);
			case 'tax':
				$text = ucfirst( (string) ( $f['tax_status'] ?? '' ) ) . ' · ' . ( '' === (string) ( $f['tax_class'] ?? '' ) ? 'standard' : (string) $f['tax_class'] );
				return array(
					'text' => $text,
					'cmp'  => strtolower( $text ),
				);
			case 'stock':
				$text = self::stockText( $snap );
				return array(
					'text' => $text,
					'cmp'  => $text,
				);
			case 'dimensions':
				$d    = (array) ( $f['dimensions'] ?? array() );
				$size = implode( '×', array_filter( array( (string) ( $d['length'] ?? '' ), (string) ( $d['width'] ?? '' ), (string) ( $d['height'] ?? '' ) ), static fn ( string $x ): bool => '' !== $x ) );
				$text = trim( (string) ( $f['weight'] ?? '' ) . ( '' !== $size ? ' · ' . $size : '' ), ' ·' );
				return array(
					'text' => $text,
					'cmp'  => $text,
				);
			case 'description':
			case 'short_description':
				$plain = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( (string) ( $f[ $row ] ?? '' ) ) ) );
				return array(
					'text' => mb_strlen( $plain ) > 80 ? mb_substr( $plain, 0, 78 ) . '…' : $plain,
					'cmp'  => md5( $plain ),
				);
			case 'images':
				$main    = is_array( $f['image'] ?? null ) ? 1 : 0;
				$gallery = count( (array) ( $f['gallery'] ?? array() ) );
				return array(
					'text' => $main . ( $gallery > 0 ? ' + ' . $gallery : '' ),
					'cmp'  => $main . '+' . $gallery,
				);
			case 'categories':
			case 'tags':
			case 'brands':
				$terms = array_values( array_filter( (array) ( $f[ $row ] ?? array() ), 'is_array' ) );
				$slugs = array_map( static fn ( array $t ): string => (string) ( $t['slug'] ?? '' ), $terms );
				sort( $slugs );
				return array(
					'text' => implode( ', ', array_map( static fn ( array $t ): string => (string) ( $t['name'] ?? $t['slug'] ?? '' ), $terms ) ),
					'cmp'  => implode( ',', $slugs ),
				);
			case 'attributes':
				$names = array();
				$cmp   = array();
				foreach ( (array) ( $f['attributes'] ?? array() ) as $a ) {
					$a       = (array) $a;
					$label   = (string) ( $a['label'] ?? $a['name'] ?? '' );
					$names[] = '' === $label ? (string) ( $a['taxonomy'] ?? '' ) : $label;
					$options = array_map( static fn ( $o ): string => is_array( $o ) ? (string) ( $o['slug'] ?? '' ) : (string) $o, (array) ( $a['options'] ?? array() ) );
					sort( $options );
					$cmp[] = (string) ( $a['taxonomy'] ?? $a['name'] ?? '' ) . ':' . implode( '|', $options );
				}
				sort( $cmp );
				return array(
					'text' => implode( ', ', $names ),
					'cmp'  => implode( ';', $cmp ),
				);
			default:
				$v = $f[ self::ROWS[ $row ][0] ] ?? '';
				$v = is_scalar( $v ) ? (string) $v : (string) wp_json_encode( $v );
				return array(
					'text' => $v,
					'cmp'  => $v,
				);
		}
	}

	/**
	 * Stock as shown in the comparison: the quantity (summed over variations), or that stock is
	 * not managed.
	 *
	 * @param array<string, mixed> $snap Snapshot.
	 */
	private static function stockText( array $snap ): string {
		$stock = (array) ( $snap['stock'] ?? array() );
		$vars  = (array) ( $snap['variations'] ?? array() );
		if ( array() !== $vars ) {
			$sum     = 0;
			$managed = 0;
			foreach ( $vars as $v ) {
				$q = $v['stock']['quantity'] ?? null;
				if ( null !== $q ) {
					$sum += (int) $q;
					++$managed;
				}
			}
			if ( $managed > 0 ) {
				return $sum . ' (' . count( $vars ) . ' variations)';
			}
		}
		if ( null !== ( $stock['quantity'] ?? null ) ) {
			return (string) (int) $stock['quantity'];
		}
		return array() === $stock ? '' : 'not managed';
	}

	/**
	 * Whether a copy's value differs from the source, and why.
	 *
	 * @param string                           $row      Row key.
	 * @param string[]                         $keys     Canonical fields of the row.
	 * @param array{text: string, cmp: string} $source   Source value.
	 * @param array{text: string, cmp: string} $copy     Copy value.
	 * @param bool                             $sends    Whether the row is synced to this store.
	 * @param EffectiveRules                   $rules    Rules for this store.
	 * @param string                           $gpid     Product.
	 * @param string                           $site     Store.
	 * @param int                              $version  Source version.
	 * @param bool                             $currency Whether the store uses another currency.
	 * @return array{diff: bool, why: string}
	 */
	private function why( string $row, array $keys, array $source, array $copy, bool $sends, EffectiveRules $rules, string $gpid, string $site, int $version, bool $currency ): array {
		if ( $source['cmp'] === $copy['cmp'] ) {
			return array(
				'diff' => false,
				'why'  => '',
			);
		}
		if ( ! $sends ) {
			return array(
				'diff' => true,
				'why'  => 'local_only',
			);
		}
		if ( in_array( $row, array( 'regular_price', 'sale_price' ), true ) ) {
			$rule = $rules->priceRule();
			if ( null !== $rule && is_numeric( $source['cmp'] ) && PayloadBuilder::price( (float) $source['cmp'], $rule ) === $copy['cmp'] ) {
				return array(
					'diff' => false,
					'why'  => 'price_rule',
				);
			}
			if ( null === $rule && $currency ) {
				return array(
					'diff' => true,
					'why'  => 'currency',
				);
			}
		}
		$row_map  = $this->map->row( $gpid, $site );
		$modified = json_decode( (string) ( $row_map['modified_fields'] ?? '' ), true );
		$drift    = json_decode( (string) ( $row_map['drift_fields'] ?? '' ), true );
		if ( array() !== array_intersect( $keys, is_array( $modified ) ? $modified : array() ) ) {
			return array(
				'diff' => true,
				'why'  => 'modified',
			);
		}
		if ( array() !== array_intersect( $keys, is_array( $drift ) ? $drift : array() ) ) {
			return array(
				'diff' => true,
				'why'  => 'drift',
			);
		}
		if ( in_array( $row, array( 'categories', 'tags', 'brands' ), true ) && 'map' === $rules->group( $row )['mode'] ) {
			return array(
				'diff' => false,
				'why'  => 'mapped',
			);
		}
		if ( in_array( $row, array( 'tax', 'shipping_class' ), true ) && array() !== (array) $rules->setting( 'tax' === $row ? 'tax_class_map' : 'shipping_class_map', array() ) ) {
			return array(
				'diff' => false,
				'why'  => 'mapped',
			);
		}
		if ( null !== $row_map && (int) $row_map['applied_version'] < $version ) {
			return array(
				'diff' => true,
				'why'  => 'behind',
			);
		}
		return array(
			'diff' => true,
			'why'  => 'different',
		);
	}

	/**
	 * Who controls a field group across the stores.
	 *
	 * @param string                        $row     Row key.
	 * @param int                           $synced  Stores it is synced to.
	 * @param int                           $stores  Stores the source sends to.
	 * @param bool                          $mapped  Whether a store maps its terms.
	 * @param array<string, EffectiveRules> $effects Rules per store.
	 */
	private static function owner( string $row, int $synced, int $stores, bool $mapped, array $effects ): string {
		if ( 'stock' === $row ) {
			$models = array_unique( array_map( static fn ( EffectiveRules $r ): string => (string) $r->setting( 'inventory_model', 'shared' ), $effects ) );
			return 1 === count( $models ) ? 'stock_' . reset( $models ) : 'stock_mixed';
		}
		if ( in_array( $row, array( 'sku', 'global_unique_id' ), true ) && $synced > 0 ) {
			return 'source_locked';
		}
		if ( 0 === $synced ) {
			return 'not_synced';
		}
		if ( $mapped ) {
			return 'mapped';
		}
		return $synced < $stores ? 'some_stores' : 'source';
	}
}
