<?php
/**
 * Reads the sync-eligible fields of a product or variation (woocommerce-product-mapping.md §3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Product;
use WC_Product_Attribute;
use WC_Product_Variation;

/**
 * Values come from WooCommerce CRUD getters in `edit` context. Payload keys follow the REST v3 names.
 *
 * References stay in the store's own terms (`source_id`, term IDs and slugs): the Hub keeps them in
 * the canonical state and translates them to global IDs and destination IDs when it builds an apply
 * request. Stock quantity is not a field: stock travels in stock events (spec §5.3 rule 3), and the
 * full snapshot carries it separately for create and initial link.
 */
final class SnapshotBuilder {

	/** Product-level sync settings on a source product (JSON, canonical spec §16). */
	public const META_PRODUCT_RULES = '_svmp_product_rules';


	/** Product types with a built-in adapter (mapping §2). */
	public const SUPPORTED_TYPES = array( 'simple', 'variable', 'grouped', 'external' );

	/**
	 * Whether a product can be synced.
	 *
	 * @param WC_Product $product Product.
	 */
	public static function supports( WC_Product $product ): bool {
		if ( $product instanceof WC_Product_Variation ) {
			return true;
		}
		/**
		 * Product types that can be synced. Types without an adapter are excluded up front (spec §5.3 rule 6).
		 *
		 * @param string[] $types Type slugs.
		 */
		$types = (array) apply_filters( 'svmp_supported_product_types', self::SUPPORTED_TYPES );
		return in_array( $product->get_type(), $types, true );
	}

	/**
	 * Fields of a product or variation.
	 *
	 * @param WC_Product $product Product.
	 * @return array<string, mixed>
	 */
	public function fields( WC_Product $product ): array {
		$fields = $product instanceof WC_Product_Variation ? $this->variation( $product ) : $this->product( $product );

		/**
		 * Modify outgoing fields before hashing. Never add customer data.
		 *
		 * @param array<string, mixed> $fields  Field values.
		 * @param WC_Product           $product Product.
		 * @param string               $context `event` or `snapshot`.
		 */
		$fields = (array) apply_filters( 'svmp_product_snapshot', $fields, $product, 'event' );
		ksort( $fields );
		return $fields;
	}

	/**
	 * Parent product fields.
	 *
	 * @param WC_Product $p Product.
	 * @return array<string, mixed>
	 */
	private function product( WC_Product $p ): array {
		$type   = $p->get_type();
		$fields = array(
			'type'               => $type,
			'name'               => $p->get_name( 'edit' ),
			'slug'               => $p->get_slug( 'edit' ),
			'status'             => $p->get_status( 'edit' ),
			'catalog_visibility' => $p->get_catalog_visibility( 'edit' ),
			'featured'           => (bool) $p->get_featured( 'edit' ),
			'menu_order'         => (int) $p->get_menu_order( 'edit' ),
			'reviews_allowed'    => (bool) $p->get_reviews_allowed( 'edit' ),
			'purchase_note'      => $p->get_purchase_note( 'edit' ),
			'description'        => $p->get_description( 'edit' ),
			'short_description'  => $p->get_short_description( 'edit' ),
			'sku'                => (string) $p->get_sku( 'edit' ),
			'global_unique_id'   => (string) $p->get_global_unique_id( 'edit' ),
			'tax_status'         => $p->get_tax_status( 'edit' ),
			'tax_class'          => $p->get_tax_class( 'edit' ),
			'upsell_ids'         => $this->ids( $p->get_upsell_ids( 'edit' ) ),
			'cross_sell_ids'     => $this->ids( $p->get_cross_sell_ids( 'edit' ) ),
			'categories'         => $this->terms( $p->get_id(), 'product_cat' ),
			'tags'               => $this->terms( $p->get_id(), 'product_tag' ),
			'image'              => $this->media( (int) $p->get_image_id( 'edit' ) ),
			'gallery'            => array_values( array_filter( array_map( fn ( $id ) => $this->media( (int) $id ), $p->get_gallery_image_ids( 'edit' ) ) ) ),
			'attributes'         => $this->attributes( $p->get_attributes( 'edit' ) ),
		);
		if ( taxonomy_exists( 'product_brand' ) ) {
			$fields['brands'] = $this->terms( $p->get_id(), 'product_brand' );
		}
		// Product-level sync settings (rule level 1, spec §16): read by the Hub, never applied to copies.
		$rules = json_decode( (string) $p->get_meta( self::META_PRODUCT_RULES, true, 'edit' ), true );
		if ( is_array( $rules ) && array() !== $rules ) {
			$fields['svmp_rules'] = self::sortDeep( $rules );
		}

		if ( ! in_array( $type, array( 'variable', 'grouped' ), true ) ) {
			$fields += $this->pricing( $p );
		}
		if ( 'external' !== $type ) {
			$fields += $this->inventory( $p ) + $this->shipping( $p ) + $this->downloads( $p );
		}

		if ( 'variable' === $type ) {
			$fields['default_attributes'] = $this->sortedMap( $p->get_default_attributes( 'edit' ) );
			$fields['variations']         = $this->ids( $p->get_children() );
		} elseif ( 'grouped' === $type ) {
			$fields['grouped_ids'] = $this->ids( $p->get_children( 'edit' ) );
		} elseif ( 'external' === $type && method_exists( $p, 'get_product_url' ) ) {
			$fields['external_url'] = $p->get_product_url( 'edit' );
			$fields['button_text']  = $p->get_button_text( 'edit' );
		}

		return $fields;
	}

	/**
	 * Variation fields (mapping §3.10).
	 *
	 * @param WC_Product_Variation $v Variation.
	 * @return array<string, mixed>
	 */
	private function variation( WC_Product_Variation $v ): array {
		return array(
			'attributes'       => $this->sortedMap( $v->get_attributes( 'edit' ) ),
			'status'           => $v->get_status( 'edit' ),
			'description'      => $v->get_description( 'edit' ),
			'sku'              => (string) $v->get_sku( 'edit' ),
			'global_unique_id' => (string) $v->get_global_unique_id( 'edit' ),
			'tax_status'       => $v->get_tax_status( 'edit' ),
			'tax_class'        => $v->get_tax_class( 'edit' ),
			'image'            => $this->media( (int) $v->get_image_id( 'edit' ) ),
			'menu_order'       => (int) $v->get_menu_order( 'edit' ),
		) + $this->pricing( $v ) + $this->inventory( $v ) + $this->shipping( $v ) + $this->downloads( $v );
	}

	/**
	 * Price fields (mapping §3.4).
	 *
	 * @param WC_Product $p Product.
	 * @return array<string, mixed>
	 */
	private function pricing( WC_Product $p ): array {
		return array(
			'regular_price'         => (string) $p->get_regular_price( 'edit' ),
			'sale_price'            => (string) $p->get_sale_price( 'edit' ),
			'date_on_sale_from_gmt' => self::date( $p->get_date_on_sale_from( 'edit' ) ),
			'date_on_sale_to_gmt'   => self::date( $p->get_date_on_sale_to( 'edit' ) ),
		);
	}

	/**
	 * Inventory fields without the quantity (mapping §3.6).
	 *
	 * When stock is managed, WooCommerce derives the stock status from the quantity, so a sale would
	 * change it; it is only a field when stock is not managed.
	 *
	 * @param WC_Product $p Product.
	 * @return array<string, mixed>
	 */
	private function inventory( WC_Product $p ): array {
		$managed = $p->get_manage_stock( 'edit' );
		return array(
			'manage_stock'      => 'parent' === $managed ? 'parent' : (bool) $managed,
			'stock_status'      => $managed ? null : $p->get_stock_status( 'edit' ),
			'backorders'        => $p->get_backorders( 'edit' ),
			'low_stock_amount'  => '' === $p->get_low_stock_amount( 'edit' ) ? null : $p->get_low_stock_amount( 'edit' ),
			'sold_individually' => (bool) $p->get_sold_individually( 'edit' ),
		);
	}

	/**
	 * Shipping fields (mapping §3.7).
	 *
	 * @param WC_Product $p Product.
	 * @return array<string, mixed>
	 */
	private function shipping( WC_Product $p ): array {
		$class_id = (int) $p->get_shipping_class_id( 'edit' );
		$term     = $class_id ? get_term( $class_id, 'product_shipping_class' ) : null;
		return array(
			'weight'         => (string) $p->get_weight( 'edit' ),
			'dimensions'     => array(
				'length' => (string) $p->get_length( 'edit' ),
				'width'  => (string) $p->get_width( 'edit' ),
				'height' => (string) $p->get_height( 'edit' ),
			),
			'shipping_class' => $term instanceof \WP_Term ? $term->slug : '',
			'virtual'        => (bool) $p->get_virtual( 'edit' ),
		);
	}

	/**
	 * Download fields (mapping §3.11). Names and URLs only; files are never copied.
	 *
	 * @param WC_Product $p Product.
	 * @return array<string, mixed>
	 */
	private function downloads( WC_Product $p ): array {
		$downloads = array();
		foreach ( $p->get_downloads( 'edit' ) as $id => $download ) {
			$downloads[] = array(
				'id'   => (string) $id,
				'name' => $download->get_name(),
				'file' => $download->get_file(),
			);
		}
		usort( $downloads, static fn ( $a, $b ) => strcmp( $a['id'], $b['id'] ) );
		return array(
			'downloadable'    => (bool) $p->get_downloadable( 'edit' ),
			'downloads'       => $downloads,
			'download_limit'  => (int) $p->get_download_limit( 'edit' ),
			'download_expiry' => (int) $p->get_download_expiry( 'edit' ),
		);
	}

	/**
	 * Attribute list (mapping §3.9).
	 *
	 * @param array<string, WC_Product_Attribute> $attributes Attributes.
	 * @return list<array<string, mixed>>
	 */
	private function attributes( array $attributes ): array {
		$out = array();
		foreach ( $attributes as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute ) {
				continue;
			}
			$is_taxonomy = $attribute->is_taxonomy();
			$options     = array();
			if ( $is_taxonomy ) {
				foreach ( $attribute->get_options() as $term_id ) {
					$term = get_term( (int) $term_id, $attribute->get_name() );
					if ( $term instanceof \WP_Term ) {
						$options[] = array(
							'term_id' => (int) $term->term_id,
							'slug'    => $term->slug,
							'name'    => $term->name,
						);
					}
				}
			} else {
				$options = array_values( array_map( 'strval', $attribute->get_options() ) );
			}
			$out[] = array(
				'is_taxonomy' => $is_taxonomy,
				'name'        => $attribute->get_name(),
				'label'       => $is_taxonomy ? wc_attribute_label( $attribute->get_name() ) : $attribute->get_name(),
				'options'     => $options,
				'position'    => (int) $attribute->get_position(),
				'visible'     => (bool) $attribute->get_visible(),
				'variation'   => (bool) $attribute->get_variation(),
			);
		}
		usort( $out, static fn ( $a, $b ) => array( $a['position'], $a['name'] ) <=> array( $b['position'], $b['name'] ) );
		return $out;
	}

	/**
	 * Terms of a taxonomy, sorted by term ID.
	 *
	 * @param int    $product_id Product ID.
	 * @param string $taxonomy   Taxonomy.
	 * @return list<array{term_id: int, slug: string, name: string, parent: int}>
	 */
	private function terms( int $product_id, string $taxonomy ): array {
		$terms = wp_get_object_terms( $product_id, $taxonomy, array( 'orderby' => 'term_id' ) );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $term ) {
			$out[] = array(
				'term_id' => (int) $term->term_id,
				'slug'    => $term->slug,
				'name'    => $term->name,
				'parent'  => (int) $term->parent,
			);
		}
		usort( $out, static fn ( $a, $b ) => $a['term_id'] <=> $b['term_id'] );
		return $out;
	}

	/**
	 * Media object (mapping §3.13), or null.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array<string, mixed>|null
	 */
	private function media( int $attachment_id ): ?array {
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return null;
		}
		$file = (string) get_attached_file( $attachment_id );
		$post = get_post( $attachment_id );
		return array(
			'source_id'   => $attachment_id,
			'sha256'      => self::fileHash( $attachment_id, $file ),
			'src'         => (string) wp_get_attachment_url( $attachment_id ),
			'filename'    => '' === $file ? '' : wp_basename( $file ),
			'mime'        => (string) get_post_mime_type( $attachment_id ),
			'bytes'       => '' !== $file && is_readable( $file ) ? (int) filesize( $file ) : 0,
			'alt'         => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'title'       => $post ? $post->post_title : '',
			'caption'     => $post ? $post->post_excerpt : '',
			'description' => $post ? $post->post_content : '',
		);
	}

	/**
	 * SHA-256 of an attachment's file, cached in `_svmp_sha256` (spec §4).
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $file          Path.
	 */
	private static function fileHash( int $attachment_id, string $file ): string {
		$cached = (string) get_post_meta( $attachment_id, '_svmp_sha256', true );
		if ( '' !== $cached ) {
			return $cached;
		}
		if ( '' === $file || ! is_readable( $file ) ) {
			return '';
		}
		$hash = (string) hash_file( 'sha256', $file );
		update_post_meta( $attachment_id, '_svmp_sha256', $hash );
		return $hash;
	}

	/**
	 * Integer IDs in their stored order.
	 *
	 * @param array<int|string> $ids IDs.
	 * @return list<int>
	 */
	private function ids( array $ids ): array {
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Nested array with sorted keys (lists keep their order), for stable hashes.
	 *
	 * @param array<int|string, mixed> $value Value.
	 * @return array<int|string, mixed>
	 */
	private static function sortDeep( array $value ): array {
		foreach ( $value as $k => $v ) {
			if ( is_array( $v ) ) {
				$value[ $k ] = self::sortDeep( $v );
			}
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}

	/**
	 * String map sorted by key.
	 *
	 * @param array<string, mixed> $map Map.
	 * @return array<string, string>
	 */
	private function sortedMap( array $map ): array {
		$map = array_map( 'strval', $map );
		ksort( $map );
		return $map;
	}

	/**
	 * ISO-8601 UTC or null.
	 *
	 * @param \WC_DateTime|null $date Date.
	 */
	private static function date( ?\WC_DateTime $date ): ?string {
		return null === $date ? null : gmdate( 'Y-m-d\TH:i:s\Z', $date->getTimestamp() );
	}
}
