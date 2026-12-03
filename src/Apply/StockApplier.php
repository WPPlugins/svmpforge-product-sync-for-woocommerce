<?php
/**
 * Applies stock events (canonical spec §5.3 rule 3, mapping §9.5).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use WC_Product;

/**
 * Deltas are applied once and in `stock_seq` order. A `stock.set` with base n becomes
 * `set + Σ deltas applied here with seq > n` (including this store's own deltas that the Hub has not
 * acknowledged yet). Runs inside the caller's transaction and ApplyContext.
 */
final class StockApplier {

	/** Deltas older than the inbox retention cannot be checked for duplicates (E3401). */
	public const RETENTION_DAYS = 30;

	/**
	 * Constructor.
	 *
	 * @param Inbox $inbox Applied deltas.
	 */
	public function __construct( private readonly Inbox $inbox ) {
	}

	/**
	 * Apply one stock event.
	 *
	 * @param WC_Product           $product Stock holder.
	 * @param array<string, mixed> $event   Event with `type`, `stock`, `occurred_at`.
	 * @return array<string, mixed> Result.
	 * @throws SyncException With E3401 for a delta older than the inbox retention.
	 */
	public function apply( WC_Product $product, array $event ): array {
		$stock   = (array) $event['stock'];
		$seq     = (int) ( $stock['stock_seq'] ?? 0 );
		$applied = (int) $product->get_meta( DurableCapture::META_SEQ );

		$occurred = strtotime( (string) ( $event['occurred_at'] ?? '' ) );
		if ( false !== $occurred && $occurred < time() - self::RETENTION_DAYS * DAY_IN_SECONDS ) {
			throw new SyncException( ErrorCode::StaleStockDelta, 'This stock change is older than the duplicate check window.' );
		}
		if ( ! $product->managing_stock() ) {
			return $this->result( 'applied', $product, $applied, array( 'stock_not_managed' ) );
		}
		if ( $seq > 0 && $seq <= $applied ) {
			// Already reflected (by a later set or the create baseline).
			return $this->result( 'skipped_stale', $product, $applied );
		}

		if ( 'stock.set' === $event['type'] ) {
			$base   = (int) ( $stock['base_stock_seq'] ?? 0 );
			$target = (int) $stock['set'] + $this->inbox->deltasAfter( (string) ( $stock['target'] ?? '' ), $base ) + $this->unsentLocalDeltas( $product->get_id() );
			wc_update_product_stock( $product, $target, 'set' );
		} else {
			$delta = (int) ( $stock['delta'] ?? 0 );
			if ( 0 !== $delta ) {
				wc_update_product_stock( $product, abs( $delta ), $delta < 0 ? 'decrease' : 'increase' );
			}
		}
		if ( $seq > 0 ) {
			update_post_meta( $product->get_id(), DurableCapture::META_SEQ, $seq );
		}
		if ( $product->is_type( 'variation' ) ) {
			\WC_Product_Variable::sync( $product->get_parent_id() );
		}
		return $this->result( 'applied', wc_get_product( $product->get_id() ) ?: $product, max( $seq, $applied ) );
	}

	/**
	 * Local stock deltas of this product that the Hub has not acknowledged yet.
	 *
	 * @param int $local_id Product ID.
	 */
	private function unsentLocalDeltas( int $local_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(stock_delta), 0) FROM %i WHERE object_id = %d AND type = 'stock.adjusted' AND status IN ('ready','sending')",$wpdb->prefix . 'svmp_outbox', $local_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Result array.
	 *
	 * @param string     $status   Status.
	 * @param WC_Product $product  Product.
	 * @param int        $seq      Applied sequence.
	 * @param string[]   $warnings Warnings.
	 * @return array<string, mixed>
	 */
	private function result( string $status, WC_Product $product, int $seq, array $warnings = array() ): array {
		return array(
			'status'            => $status,
			'local_id'          => $product->get_id(),
			'applied_stock_seq' => $seq,
			'stock'             => $product->managing_stock() ? (int) $product->get_stock_quantity() : null,
			'warnings'          => array_map(
				static fn ( $code ) => array(
					'code'  => $code,
					'field' => 'stock_quantity',
				),
				$warnings
			),
		);
	}
}
