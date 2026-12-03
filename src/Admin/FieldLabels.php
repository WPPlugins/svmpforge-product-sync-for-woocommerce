<?php
/**
 * Names of product fields for people, grouped the way the product editor shows them.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Used on the store's Products list and product edit screen.
 */
final class FieldLabels {

	/**
	 * Field groups in editor order: label and the fields each covers.
	 *
	 * @return array<string, array{0: string, 1: list<string>}>
	 */
	private static function groups(): array {
		return array(
			'name'        => array( __( 'name', 'svmpforge-product-sync-for-woocommerce' ), array( 'name' ) ),
			'slug'        => array( __( 'slug', 'svmpforge-product-sync-for-woocommerce' ), array( 'slug' ) ),
			'status'      => array( __( 'status and visibility', 'svmpforge-product-sync-for-woocommerce' ), array( 'status', 'catalog_visibility', 'featured' ) ),
			'description' => array( __( 'description', 'svmpforge-product-sync-for-woocommerce' ), array( 'description' ) ),
			'short'       => array( __( 'short description', 'svmpforge-product-sync-for-woocommerce' ), array( 'short_description' ) ),
			'sku'         => array( __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ), array( 'sku' ) ),
			'gtin'        => array( __( 'GTIN, UPC, EAN or ISBN', 'svmpforge-product-sync-for-woocommerce' ), array( 'global_unique_id' ) ),
			'price'       => array( __( 'regular price', 'svmpforge-product-sync-for-woocommerce' ), array( 'regular_price' ) ),
			'sale'        => array( __( 'sale price', 'svmpforge-product-sync-for-woocommerce' ), array( 'sale_price', 'date_on_sale_from_gmt', 'date_on_sale_to_gmt' ) ),
			'tax'         => array( __( 'tax status and class', 'svmpforge-product-sync-for-woocommerce' ), array( 'tax_status', 'tax_class' ) ),
			'stock'       => array( __( 'stock status', 'svmpforge-product-sync-for-woocommerce' ), array( 'manage_stock', 'stock_status', 'low_stock_amount' ) ),
			'backorders'  => array( __( 'backorders', 'svmpforge-product-sync-for-woocommerce' ), array( 'backorders', 'sold_individually' ) ),
			'dimensions'  => array( __( 'weight and dimensions', 'svmpforge-product-sync-for-woocommerce' ), array( 'weight', 'dimensions' ) ),
			'shipping'    => array( __( 'shipping class', 'svmpforge-product-sync-for-woocommerce' ), array( 'shipping_class' ) ),
			'images'      => array( __( 'images', 'svmpforge-product-sync-for-woocommerce' ), array( 'image', 'gallery' ) ),
			'categories'  => array( __( 'categories', 'svmpforge-product-sync-for-woocommerce' ), array( 'categories' ) ),
			'tags'        => array( __( 'tags', 'svmpforge-product-sync-for-woocommerce' ), array( 'tags' ) ),
			'brands'      => array( __( 'brands', 'svmpforge-product-sync-for-woocommerce' ), array( 'brands' ) ),
			'attributes'  => array( __( 'attributes', 'svmpforge-product-sync-for-woocommerce' ), array( 'attributes', 'default_attributes' ) ),
			'linked'      => array( __( 'upsells and cross-sells', 'svmpforge-product-sync-for-woocommerce' ), array( 'upsell_ids', 'cross_sell_ids' ) ),
			'downloads'   => array( __( 'downloadable files', 'svmpforge-product-sync-for-woocommerce' ), array( 'downloads' ) ),
			'purchase'    => array( __( 'purchase note', 'svmpforge-product-sync-for-woocommerce' ), array( 'purchase_note' ) ),
		);
	}

	/**
	 * A field's name, for example "regular price" for `regular_price`.
	 *
	 * @param string $field Field key.
	 */
	public static function label( string $field ): string {
		foreach ( self::groups() as $group ) {
			if ( in_array( $field, $group[1], true ) ) {
				return $group[0];
			}
		}
		return str_replace( '_', ' ', $field );
	}

	/**
	 * Names of fields, each once, in editor order.
	 *
	 * @param string[] $fields Field keys.
	 * @return list<string>
	 */
	public static function labels( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$out[] = self::label( (string) $field );
		}
		$order = array_column( self::groups(), 0 );
		$out   = array_values( array_unique( $out ) );
		usort(
			$out,
			static function ( string $a, string $b ) use ( $order ): int {
				$x = array_search( $a, $order, true );
				$y = array_search( $b, $order, true );
				return ( false === $x ? PHP_INT_MAX : $x ) <=> ( false === $y ? PHP_INT_MAX : $y );
			}
		);
		return $out;
	}

	/**
	 * The field groups a received copy can still edit: those without a locked field, among the
	 * ones its product type has (a variable product's prices are on its variations).
	 *
	 * @param string[] $locked Locked field keys.
	 * @param string   $type   Product type.
	 * @return list<string>
	 */
	public static function editable( array $locked, string $type = 'simple' ): array {
		$none = array(
			'variable' => array( 'price', 'sale', 'downloads' ),
			'grouped'  => array( 'price', 'sale', 'tax', 'stock', 'backorders', 'dimensions', 'shipping', 'downloads' ),
			'external' => array( 'stock', 'backorders', 'dimensions', 'shipping', 'downloads' ),
		)[ $type ] ?? array();
		$out  = array();
		foreach ( self::groups() as $key => $group ) {
			if ( ! in_array( $key, $none, true ) && array() === array_intersect( $group[1], $locked ) ) {
				$out[] = $group[0];
			}
		}
		return $out;
	}
}
