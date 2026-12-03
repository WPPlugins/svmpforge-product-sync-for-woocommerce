<?php
/**
 * Unpublish the products a store received from the network (disconnect option "Set received
 * products to Draft").
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\ApplyContext;
use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Core\Runtime;
use Svmpforge\ProductSync\Detection\DurableCapture;

/**
 * Runs on the store in the background, a batch at a time, so a catalogue of any size is handled
 * without a long request. Each product keeps its previous status (as a deletion policy "draft"
 * does), and nothing is sent back to the Hub while it runs.
 */
final class CopyUnpublisher {

	public const HOOK = 'svmp_unpublish_copies';

	/** Products drafted per run. */
	private const BATCH = 200;

	/**
	 * Count the published copies and queue the work.
	 *
	 * @return int Published copies that will be set to draft.
	 */
	public function schedule(): int {
		$count = count( $this->published( 100000 ) );
		if ( $count > 0 && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), Deactivator::GROUP, true );
		} elseif ( $count > 0 ) {
			$this->run();
		}
		return $count;
	}

	/**
	 * Draft one batch; queue the next while any are left.
	 *
	 * @return int Products drafted.
	 */
	public function run(): int {
		Runtime::forWork();
		try {
			$ids  = $this->published( self::BATCH );
			$done = 0;
			ApplyContext::run(
				function () use ( $ids, &$done ): void {
					foreach ( $ids as $id ) {
						$product = wc_get_product( $id );
						if ( ! $product instanceof \WC_Product ) {
							continue;
						}
						update_post_meta( $id, CopyRemoval::META_STATUS_BEFORE, $product->get_status() );
						$product->set_status( 'draft' );
						$product->save();
						++$done;
					}
				}
			);
			if ( count( $ids ) === self::BATCH && function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::HOOK, array(), Deactivator::GROUP, true );
			}
			return $done;
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * IDs of published products that are copies of another store's products.
	 *
	 * @param int $limit Most IDs.
	 * @return list<int>
	 */
	private function published( int $limit ): array {
		global $wpdb;
		return array_map(
			'intval',
			(array) $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s AND m.meta_value = 'copy' WHERE p.post_type = 'product' AND p.post_status = 'publish' ORDER BY p.ID LIMIT %d",$wpdb->posts,$wpdb->postmeta, DurableCapture::META_ROLE, $limit ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Core tables; meta key index.
		);
	}
}
