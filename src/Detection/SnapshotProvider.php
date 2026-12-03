<?php
/**
 * Full snapshot of a product and its variations (api-specification §5.5, canonical spec §5.3 rule 1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use WC_Product;
use WC_Product_Variation;

/**
 * Answers `GET /node/product/{id}/snapshot`: every eligible field with hashes, the version, the
 * stock (used only on create and initial link) and the variations.
 */
final class SnapshotProvider {

	/**
	 * Constructor.
	 *
	 * @param SnapshotBuilder $builder Field reader.
	 */
	public function __construct( private readonly SnapshotBuilder $builder ) {
	}

	/**
	 * Snapshot of a linked local product.
	 *
	 * A product this store has already sent to the Hub but whose GPID it has not recorded yet (the
	 * Hub can ask before the push response is processed) is served under the GPID the Hub names.
	 *
	 * @param int    $local_id Product ID (not a variation).
	 * @param string $claimed  GPID the Hub assigned, used only while the product has none.
	 * @return array<string, mixed>
	 * @throws SyncException `404 svmp_product_not_linked` when the product is unknown or not linked.
	 */
	public function get( int $local_id, string $claimed = '' ): array {
		$product = wc_get_product( $local_id );
		$gpid    = DurableCapture::gid( $local_id );
		if ( null === $gpid && str_starts_with( $claimed, 'gp_' ) && self::sent( $local_id ) ) {
			$gpid = $claimed;
		}
		if ( ! $product instanceof WC_Product || $product instanceof WC_Product_Variation || null === $gpid ) {
			throw new SyncException( ErrorCode::InvalidField, 'This product is not linked.', array( 'reason' => 'product_not_linked' ) );
		}
		if ( ! SnapshotBuilder::supports( $product ) ) {
			throw new SyncException( ErrorCode::UnsupportedType, 'This product type is not synced.' );
		}

		$variations = array();
		if ( 'variable' === $product->get_type() ) {
			foreach ( $product->get_children() as $child_id ) {
				$variation = wc_get_product( (int) $child_id );
				if ( ! $variation instanceof WC_Product_Variation ) {
					continue;
				}
				$fields       = $this->builder->fields( $variation );
				$variations[] = array(
					'gvid'         => DurableCapture::gid( $variation->get_id() ),
					'local_id'     => $variation->get_id(),
					'version'      => (int) get_post_meta( $variation->get_id(), DurableCapture::META_VERSION, true ),
					'fields'       => $fields,
					'field_hashes' => FieldHasher::hashAll( $fields ),
					'stock'        => self::stock( $variation ),
				);
			}
		}

		$fields = $this->builder->fields( $product );
		return array(
			'gpid'                   => $gpid,
			'local_id'               => $product->get_id(),
			'role'                   => (string) get_post_meta( $product->get_id(), DurableCapture::META_ROLE, true ),
			'type'                   => $product->get_type(),
			'version'                => (int) get_post_meta( $product->get_id(), DurableCapture::META_VERSION, true ),
			'fields'                 => $fields,
			'field_hashes'           => FieldHasher::hashAll( $fields ),
			'stock'                  => self::stock( $product ),
			'variations'             => $variations,
			'variations_next_cursor' => null,
			'media'                  => array(),
		);
	}

	/**
	 * Whether a product event for this product has been sent (the product is synced).
	 *
	 * @param int $local_id Product ID.
	 */
	private static function sent( int $local_id ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE coalesce_key = %s AND status IN ('sending','sent') AND type IN ('product.created','product.updated') LIMIT 1",$wpdb->prefix . 'svmp_outbox', 'p:' . $local_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Indexed plugin table lookup.
	}

	/**
	 * Stock object.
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
}
