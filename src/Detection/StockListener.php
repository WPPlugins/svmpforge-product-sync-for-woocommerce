<?php
/**
 * Stock changes become `stock.adjusted` or `stock.set` events (canonical spec §5.3 rule 3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\ApplyContext;
use Svmpforge\ProductSync\Outbox\OutboxRepository;
use WC_Product;
use WC_Product_Variation;

/**
 * One listener on `woocommerce_product_set_stock` / `woocommerce_variation_set_stock`, which fire for
 * every stock change made through WooCommerce.
 *
 * - A product **saved** with a new quantity (edit screen, Quick Edit, REST, CSV import) is a
 *   `stock.set`: the quantity is among the object's changes before the save.
 * - Every other change (`wc_update_product_stock()` from orders, refunds, POS or ERP plugins) is a
 *   `stock.adjusted` with delta = new quantity − `_svmp_stock_baseline`.
 *
 * WooCommerce fires the set-stock hook *before* the order-item hooks (verified in WooCommerce 10.8
 * `wc_reduce_stock_levels()`), so one sale produces exactly one event: the delta is written at once,
 * and the order hook that follows only adds the reason and order ID to that event.
 */
final class StockListener {

	/**
	 * Objects whose current save carries a typed stock quantity.
	 *
	 * @var array<int, true>
	 */
	private array $set_by_save = array();

	/**
	 * Last stock event written per object in this request: outbox row ID and envelope.
	 *
	 * @var array<int, array{id: int, envelope: array<string, mixed>}>
	 */
	private array $last = array();

	/**
	 * Constructor.
	 *
	 * @param DurableCapture   $capture Envelope helper.
	 * @param OutboxRepository $outbox  Queue.
	 */
	public function __construct( private readonly DurableCapture $capture, private readonly OutboxRepository $outbox ) {
	}

	/**
	 * Hook into WooCommerce.
	 */
	public function register(): void {
		add_action( 'woocommerce_before_product_object_save', array( $this, 'beforeSave' ), 10, 1 );
		add_action( 'woocommerce_before_product_variation_object_save', array( $this, 'beforeSave' ), 10, 1 );
		add_action( 'woocommerce_product_set_stock', array( $this, 'stockChanged' ), 10, 1 );
		add_action( 'woocommerce_variation_set_stock', array( $this, 'stockChanged' ), 10, 1 );
		add_action( 'woocommerce_reduce_order_item_stock', array( $this, 'orderReduced' ), 10, 3 );
		add_action( 'woocommerce_restore_order_item_stock', array( $this, 'orderRestored' ), 10, 4 );
		add_action( 'woocommerce_restock_refunded_item', array( $this, 'refundRestocked' ), 10, 5 );
	}

	/**
	 * Remember objects saved with a new stock quantity in their changes.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public function beforeSave( $product ): void {
		if ( $product instanceof WC_Product && array_key_exists( 'stock_quantity', $product->get_changes() ) ) {
			$this->set_by_save[ $product->get_id() ] = true;
		}
	}

	/**
	 * `woocommerce_product_set_stock` / `woocommerce_variation_set_stock`.
	 *
	 * @param WC_Product $product The object that holds the stock (a parent for parent-managed variations).
	 */
	public function stockChanged( $product ): void {
		if ( ! $product instanceof WC_Product || ! $product->managing_stock() ) {
			return;
		}
		$id       = $product->get_id();
		$new      = (int) $product->get_stock_quantity();
		$raw      = get_post_meta( $id, DurableCapture::META_BASELINE, true );
		$baseline = '' === $raw ? null : (int) $raw;
		$typed    = isset( $this->set_by_save[ $id ] );
		unset( $this->set_by_save[ $id ] );

		// Inbound applies keep the baseline current but never emit (spec §5.3 rule 4a).
		update_post_meta( $id, DurableCapture::META_BASELINE, $new );
		if ( ApplyContext::active() || ! SnapshotBuilder::supports( $product ) ) {
			return;
		}
		// Not yet known to the Hub: its first product event carries the starting quantity instead.
		if ( '' === (string) get_post_meta( $id, DurableCapture::META_VERSION, true ) ) {
			return;
		}

		if ( $typed ) {
			$stock = array(
				'delta'  => null,
				'set'    => $new,
				'reason' => 'manual',
			);
			$type  = 'stock.set';
		} else {
			if ( null === $baseline ) {
				// No known starting point: nothing reliable to report as a delta.
				return;
			}
			$delta = $new - $baseline;
			if ( 0 === $delta ) {
				return;
			}
			$stock = array(
				'delta'  => $delta,
				'set'    => null,
				'reason' => 'unknown',
			);
			$type  = 'stock.adjusted';
		}

		$target   = DurableCapture::gid( $id );
		$envelope = $this->capture->envelope( $type, $product, 0 );
		unset( $envelope['version'], $envelope['base_version'] );
		$envelope['gpid']  = $target;
		$envelope['gvid']  = null;
		$envelope['stock'] = $stock + array(
			'target'         => $target,
			'base_stock_seq' => (int) get_post_meta( $id, DurableCapture::META_SEQ, true ),
		);

		$row                  = $this->outbox->insertReady( $envelope, $id, $product instanceof WC_Product_Variation ? $product->get_parent_id() : 0 );
		$envelope['event_id'] = $row['event_id'];
		$this->last[ $id ]    = array(
			'id'       => $row['id'],
			'envelope' => $envelope,
		);
		DurableCapture::schedulePush();
	}

	/**
	 * `woocommerce_reduce_order_item_stock`: the delta was just written; record why.
	 *
	 * @param \WC_Order_Item_Product $item   Line item.
	 * @param array<string, mixed>   $change `product`, `from`, `to`.
	 * @param \WC_Order              $order  Order.
	 */
	public function orderReduced( $item, $change, $order ): void {
		$product = is_array( $change ) ? ( $change['product'] ?? null ) : null;
		$this->label( $product instanceof WC_Product ? $product : null, 'order', $order );
	}

	/**
	 * `woocommerce_restore_order_item_stock` (cancelled, pending, failed orders).
	 *
	 * @param \WC_Order_Item_Product $item      Line item.
	 * @param int                    $new_stock New stock.
	 * @param int                    $old_stock Old stock.
	 * @param \WC_Order              $order     Order.
	 */
	public function orderRestored( $item, $new_stock, $old_stock, $order ): void {
		$this->label( $item instanceof \WC_Order_Item_Product ? $item->get_product() : null, 'cancel', $order );
	}

	/**
	 * `woocommerce_restock_refunded_item`.
	 *
	 * @param int             $product_id Product ID.
	 * @param int             $old_stock  Old stock.
	 * @param int             $new_stock  New stock.
	 * @param \WC_Order       $order      Order.
	 * @param WC_Product|null $product    Product.
	 */
	public function refundRestocked( $product_id, $old_stock, $new_stock, $order, $product = null ): void {
		$this->label( $product instanceof WC_Product ? $product : wc_get_product( (int) $product_id ), 'refund', $order );
	}

	/**
	 * Add the reason and order to the stock event written for a product in this request.
	 *
	 * @param WC_Product|null $product Product (or variation) whose stock changed.
	 * @param string          $reason  `order`, `cancel` or `refund`.
	 * @param mixed           $order   Order.
	 */
	private function label( ?WC_Product $product, string $reason, $order ): void {
		if ( null === $product ) {
			return;
		}
		$id = $product->get_stock_managed_by_id();
		if ( ! isset( $this->last[ $id ] ) ) {
			return;
		}
		$entry                                = $this->last[ $id ];
		$entry['envelope']['stock']['reason'] = $reason;
		$entry['envelope']['actor']           = DurableCapture::actor( $order instanceof \WC_Order ? $order->get_id() : null );
		$this->outbox->replacePayload( $entry['id'], $entry['envelope'] );
		unset( $this->last[ $id ] );
	}
}
