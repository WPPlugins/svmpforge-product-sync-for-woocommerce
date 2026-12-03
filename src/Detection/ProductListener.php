<?php
/**
 * Product, variation and lifecycle hooks (canonical spec §5.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Product;
use WC_Product_Variation;

/**
 * Turns WooCommerce CRUD hooks into captured changes. Changes made inside ApplyContext are ignored
 * by DurableCapture.
 */
final class ProductListener {

	/**
	 * Objects already reported as deleted in this request (two hooks fire for one deletion).
	 *
	 * @var array<int, true>
	 */
	private array $deleted = array();

	/**
	 * Constructor.
	 *
	 * @param DurableCapture $capture Capture.
	 */
	public function __construct( private readonly DurableCapture $capture ) {
	}

	/**
	 * Hook into WooCommerce and WordPress.
	 */
	public function register(): void {
		add_action( 'woocommerce_new_product', array( $this, 'created' ), 20, 2 );
		add_action( 'woocommerce_update_product', array( $this, 'updated' ), 20, 2 );
		add_action( 'woocommerce_new_product_variation', array( $this, 'variationCreated' ), 20, 2 );
		add_action( 'woocommerce_update_product_variation', array( $this, 'variationUpdated' ), 20, 2 );
		add_action( 'woocommerce_before_delete_product_variation', array( $this, 'variationDeleted' ), 10, 1 );
		add_action( 'wp_trash_post', array( $this, 'trashed' ), 10, 1 );
		add_action( 'untrashed_post', array( $this, 'restored' ), 10, 1 );
		add_action( 'before_delete_post', array( $this, 'deleted' ), 10, 1 );
		add_action( 'woocommerce_product_duplicate_before_save', array( $this, 'stripDuplicate' ), 10, 1 );
		add_filter( 'woocommerce_product_importer_parsed_data', array( $this, 'stripImported' ), 10, 1 );
	}

	/**
	 * `woocommerce_new_product`.
	 *
	 * @param int $id Product ID.
	 */
	public function created( $id ): void {
		$this->capture->touch( 'product.created', (int) $id );
	}

	/**
	 * `woocommerce_update_product`.
	 *
	 * @param int $id Product ID.
	 */
	public function updated( $id ): void {
		$this->capture->touch( 'product.updated', (int) $id );
	}

	/**
	 * `woocommerce_new_product_variation`.
	 *
	 * @param int                       $id        Variation ID.
	 * @param WC_Product_Variation|null $variation Variation.
	 */
	public function variationCreated( $id, $variation = null ): void {
		$this->capture->touch( 'variation.created', (int) $id, $variation instanceof WC_Product ? $variation->get_parent_id() : (int) wp_get_post_parent_id( (int) $id ) );
	}

	/**
	 * `woocommerce_update_product_variation`.
	 *
	 * @param int                       $id        Variation ID.
	 * @param WC_Product_Variation|null $variation Variation.
	 */
	public function variationUpdated( $id, $variation = null ): void {
		$this->capture->touch( 'variation.updated', (int) $id, $variation instanceof WC_Product ? $variation->get_parent_id() : (int) wp_get_post_parent_id( (int) $id ) );
	}

	/**
	 * `woocommerce_before_delete_product_variation`.
	 *
	 * @param int $id Variation ID.
	 */
	public function variationDeleted( $id ): void {
		$this->lifecycleOnce( 'variation.deleted', (int) $id );
	}

	/**
	 * `wp_trash_post`.
	 *
	 * @param int $post_id Post ID.
	 */
	public function trashed( $post_id ): void {
		if ( 'product' === get_post_type( (int) $post_id ) ) {
			$product = wc_get_product( (int) $post_id );
			if ( $product instanceof WC_Product ) {
				$this->capture->lifecycle( 'product.trashed', $product );
			}
		}
	}

	/**
	 * `untrashed_post`.
	 *
	 * @param int $post_id Post ID.
	 */
	public function restored( $post_id ): void {
		if ( 'product' === get_post_type( (int) $post_id ) ) {
			$product = wc_get_product( (int) $post_id );
			if ( $product instanceof WC_Product ) {
				$this->capture->lifecycle( 'product.restored', $product );
			}
		}
	}

	/**
	 * `before_delete_post` (permanent deletion; also covers deletions outside WooCommerce CRUD).
	 *
	 * @param int $post_id Post ID.
	 */
	public function deleted( $post_id ): void {
		$type = get_post_type( (int) $post_id );
		if ( 'product' === $type ) {
			$this->lifecycleOnce( 'product.deleted', (int) $post_id );
		} elseif ( 'product_variation' === $type ) {
			$this->lifecycleOnce( 'variation.deleted', (int) $post_id );
		}
	}

	/**
	 * A duplicated product is a new local product: it must not inherit sync identity (spec §4).
	 *
	 * @param WC_Product $duplicate The duplicate, before its first save.
	 */
	public function stripDuplicate( $duplicate ): void {
		if ( ! $duplicate instanceof WC_Product ) {
			return;
		}
		foreach ( $duplicate->get_meta_data() as $meta ) {
			if ( str_starts_with( (string) $meta->key, '_svmp_' ) ) {
				$duplicate->delete_meta_data( $meta->key );
			}
		}
	}

	/**
	 * CSV import: `_svmp_*` columns are ignored, so an import never forges sync identity (spec §4).
	 *
	 * @param array<string, mixed> $data Parsed row.
	 * @return array<string, mixed>
	 */
	public function stripImported( $data ): array {
		$data = (array) $data;
		if ( isset( $data['meta_data'] ) && is_array( $data['meta_data'] ) ) {
			$data['meta_data'] = array_values(
				array_filter(
					$data['meta_data'],
					static fn ( $meta ) => ! str_starts_with( (string) ( $meta['key'] ?? '' ), '_svmp_' )
				)
			);
		}
		return $data;
	}

	/**
	 * Report a deletion once per object and request.
	 *
	 * @param string $type    Event type.
	 * @param int    $post_id Post ID.
	 */
	private function lifecycleOnce( string $type, int $post_id ): void {
		if ( isset( $this->deleted[ $post_id ] ) ) {
			return;
		}
		$this->deleted[ $post_id ] = true;
		$product                   = wc_get_product( $post_id );
		if ( $product instanceof WC_Product ) {
			$this->capture->lifecycle( $type, $product );
		}
	}
}
