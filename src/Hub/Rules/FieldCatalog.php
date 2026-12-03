<?php
/**
 * Rule fields and where they apply (sync-modes-and-field-rules §5.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Field keys are the canonical-state keys (the store snapshot's keys). Each lists the product
 * types it applies to and how it behaves: `required` fields are needed to create a copy and
 * cannot be excluded on a relationship that creates products; `create_only` fields are written
 * when a copy is created and never afterwards; `default_off` fields are opt-in.
 */
final class FieldCatalog {

	public const TYPES = array( 'simple', 'variable', 'variation', 'grouped', 'external' );

	/** Field => [types it applies to, flags]. */
	public const FIELDS = array(
		'type'                  => array( array( 'simple', 'variable', 'grouped', 'external' ), array( 'required' ) ),
		'name'                  => array( array( 'simple', 'variable', 'grouped', 'external' ), array( 'required' ) ),
		'slug'                  => array( array( 'simple', 'variable', 'grouped', 'external' ), array( 'create_only' ) ),
		'status'                => array( array( 'simple', 'variable', 'variation', 'grouped', 'external' ), array() ),
		'catalog_visibility'    => array( array( 'simple', 'variable', 'grouped', 'external' ), array() ),
		'featured'              => array( array( 'simple', 'variable', 'grouped', 'external' ), array() ),
		'menu_order'            => array( array( 'simple', 'variable', 'variation', 'grouped', 'external' ), array() ),
		'reviews_allowed'       => array( array( 'simple', 'variable', 'grouped', 'external' ), array() ),
		'purchase_note'         => array( array( 'simple', 'variable', 'grouped', 'external' ), array() ),
		'description'           => array( array( 'simple', 'variable', 'variation', 'grouped', 'external' ), array() ),
		'short_description'     => array( array( 'simple', 'variable', 'grouped', 'external' ), array() ),
		'sku'                   => array( array( 'simple', 'variable', 'variation', 'grouped', 'external' ), array() ),
		'global_unique_id'      => array( array( 'simple', 'variable', 'variation', 'grouped', 'external' ), array() ),
		'regular_price'         => array( array( 'simple', 'variation', 'external' ), array( 'price' ) ),
		'sale_price'            => array( array( 'simple', 'variation', 'external' ), array( 'price' ) ),
		'date_on_sale_from_gmt' => array( array( 'simple', 'variation', 'external' ), array( 'price' ) ),
		'date_on_sale_to_gmt'   => array( array( 'simple', 'variation', 'external' ), array( 'price' ) ),
		'tax_status'            => array( array( 'simple', 'variable', 'variation', 'external' ), array() ),
		'tax_class'             => array( array( 'simple', 'variable', 'variation', 'external' ), array() ),
		'manage_stock'          => array( array( 'simple', 'variable', 'variation' ), array() ),
		'stock_status'          => array( array( 'simple', 'variation' ), array() ),
		'backorders'            => array( array( 'simple', 'variable', 'variation' ), array() ),
		'low_stock_amount'      => array( array( 'simple', 'variable', 'variation' ), array() ),
		'sold_individually'     => array( array( 'simple', 'variable' ), array() ),
		'weight'                => array( array( 'simple', 'variable', 'variation' ), array() ),
		'dimensions'            => array( array( 'simple', 'variable', 'variation' ), array() ),
		'shipping_class'        => array( array( 'simple', 'variable', 'variation' ), array() ),
		'virtual'               => array( array( 'simple', 'variation' ), array() ),
		'downloadable'          => array( array( 'simple', 'variation' ), array() ),
		'downloads'             => array( array( 'simple', 'variation' ), array( 'default_off' ) ),
		'download_limit'        => array( array( 'simple', 'variation' ), array() ),
		'download_expiry'       => array( array( 'simple', 'variation' ), array() ),
		'upsell_ids'            => array( array( 'simple', 'variable', 'grouped', 'external' ), array() ),
		'cross_sell_ids'        => array( array( 'simple', 'variable' ), array() ),
		'grouped_ids'           => array( array( 'grouped' ), array() ),
		'categories'            => array( array( 'simple', 'variable', 'grouped', 'external' ), array( 'terms' ) ),
		'tags'                  => array( array( 'simple', 'variable', 'grouped', 'external' ), array( 'terms' ) ),
		'brands'                => array( array( 'simple', 'variable', 'grouped', 'external' ), array( 'terms' ) ),
		'image'                 => array( array( 'simple', 'variable', 'variation', 'grouped', 'external' ), array( 'media' ) ),
		'gallery'               => array( array( 'simple', 'variable', 'grouped', 'external' ), array( 'media' ) ),
		'attributes'            => array( array( 'simple', 'variable', 'variation', 'grouped', 'external' ), array() ),
		'default_attributes'    => array( array( 'variable' ), array() ),
		'variations'            => array( array( 'variable' ), array() ),
		'external_url'          => array( array( 'external' ), array() ),
		'button_text'           => array( array( 'external' ), array() ),
	);

	/** Canonical-state keys that are never sent to a destination. */
	public const NEVER_SENT = array( 'svmp_rules' );

	/**
	 * Fields that can never come back from a two-way copy: identity and structure, references
	 * whose IDs are local to each store (terms, images, linked products, attributes), and fields
	 * WooCommerce derives (sync-modes-and-field-rules §3.4).
	 */
	private const NEVER_INCOMING = array( 'type', 'slug', 'variations', 'attributes', 'default_attributes', 'upsell_ids', 'cross_sell_ids', 'grouped_ids', 'downloads', 'stock_status', 'manage_stock' );

	/**
	 * Whether a destination may send this field back to the source (two-way `incoming_fields`).
	 *
	 * @param string $field Field.
	 */
	public static function canComeBack( string $field ): bool {
		return self::known( $field )
			&& ! self::is( $field, 'required' )
			&& ! self::is( $field, 'terms' )
			&& ! self::is( $field, 'media' )
			&& ! in_array( $field, self::NEVER_INCOMING, true );
	}

	/**
	 * Every rule field.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array_keys( self::FIELDS );
	}

	/**
	 * Whether a field is known.
	 *
	 * @param string $field Field.
	 */
	public static function known( string $field ): bool {
		return isset( self::FIELDS[ $field ] );
	}

	/**
	 * Whether a field applies to a product type.
	 *
	 * @param string $field Field.
	 * @param string $type  Product type ('' for any).
	 */
	public static function appliesTo( string $field, string $type ): bool {
		if ( ! isset( self::FIELDS[ $field ] ) ) {
			return false;
		}
		return '' === $type || ! in_array( $type, self::TYPES, true ) || in_array( $type, self::FIELDS[ $field ][0], true );
	}

	/**
	 * Whether a field carries a flag.
	 *
	 * @param string $field Field.
	 * @param string $flag  `required`, `create_only`, `default_off`, `price`, `terms`, `media`.
	 */
	public static function is( string $field, string $flag ): bool {
		return in_array( $flag, self::FIELDS[ $field ][1] ?? array(), true );
	}

	/**
	 * Fields for the given product types (the `admin/fields` list).
	 *
	 * @param string[] $types Product types (empty for all).
	 * @return list<array<string, mixed>>
	 */
	public static function describe( array $types ): array {
		$out = array();
		foreach ( self::FIELDS as $field => $def ) {
			$applies = array() === $types ? $def[0] : array_values( array_intersect( $def[0], $types ) );
			if ( array() === $applies ) {
				continue;
			}
			$out[] = array(
				'field'           => $field,
				'applies_to'      => $applies,
				'adapter'         => true,
				'list'            => in_array( $field, array( 'categories', 'tags', 'brands', 'gallery', 'upsell_ids', 'cross_sell_ids', 'grouped_ids', 'attributes', 'variations' ), true ),
				'required'        => self::is( $field, 'required' ),
				'create_only'     => self::is( $field, 'create_only' ),
				'default_synced'  => ! self::is( $field, 'default_off' ),
				'two_way_allowed' => self::canComeBack( $field ),
			);
		}
		return $out;
	}
}
