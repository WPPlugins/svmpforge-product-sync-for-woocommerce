<?php
/**
 * Deletion policies on a copy (woocommerce-product-mapping §8, D-23).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Outbox\LocalMap;
use WC_Product;

/**
 * - `mirror_trash` (default): trashed and restored with the source; when the source deletes
 *   permanently, the copy is trashed and permanently deleted 30 days later.
 * - `draft`: unpublished (the previous status is kept for a restore).
 * - `trash`: trashed; never permanently deleted.
 * - `delete`: trashed with the source, permanently deleted with it.
 * - `ask`: the Hub holds the delivery until an admin approves it; then like `delete`.
 * - `keep`: nothing happens on the copy.
 *
 * Attachments and terms are never deleted.
 */
final class CopyRemoval {

	public const PURGE_HOOK = 'svmp_purge_copy';

	public const PURGE_AFTER = 30 * DAY_IN_SECONDS;

	public const META_STATUS_BEFORE = '_svmp_status_before';

	public const META_DELETE_AFTER = '_svmp_delete_after';

	/**
	 * Source moved the product to the trash.
	 *
	 * @param WC_Product $product Copy.
	 * @param string     $policy  Deletion policy.
	 * @return array<string, mixed>
	 */
	public function trashed( WC_Product $product, string $policy ): array {
		$action = match ( $policy ) {
			'keep'  => 'kept',
			'draft' => $this->draft( $product ),
			default => $this->trash( $product ),
		};
		return $this->result( $product, $policy, $action );
	}

	/**
	 * Source deleted the product permanently.
	 *
	 * @param WC_Product $product Copy.
	 * @param string     $policy  Deletion policy.
	 * @return array<string, mixed>
	 */
	public function deleted( WC_Product $product, string $policy ): array {
		switch ( $policy ) {
			case 'keep':
				return $this->result( $product, $policy, 'kept' );
			case 'draft':
				return $this->result( $product, $policy, $this->draft( $product ) );
			case 'trash':
				return $this->result( $product, $policy, $this->trash( $product ) );
			case 'delete':
			case 'ask':
				$id = $product->get_id();
				$this->purgeNow( $product );
				return array(
					'status'   => 'applied',
					'local_id' => $id,
					'policy'   => $policy,
					'action'   => 'deleted',
					'deleted'  => true,
				);
			default:
				// mirror_trash: reversible for 30 days.
				$action = $this->trash( $product );
				update_post_meta( $product->get_id(), self::META_DELETE_AFTER, time() + self::PURGE_AFTER );
				if ( function_exists( 'as_schedule_single_action' ) ) {
					as_schedule_single_action( time() + self::PURGE_AFTER, self::PURGE_HOOK, array( $product->get_id() ), Deactivator::GROUP, true );
				}
				return $this->result( $product, $policy, $action ) + array( 'delete_after' => gmdate( 'Y-m-d\TH:i:s\Z', time() + self::PURGE_AFTER ) );
		}
	}

	/**
	 * Source restored the product from the trash.
	 *
	 * @param WC_Product  $product Copy.
	 * @param string|null $status  Source status, when status is synced to this store.
	 * @return array<string, mixed>
	 */
	public function restored( WC_Product $product, ?string $status ): array {
		$id     = $product->get_id();
		$action = 'none';
		if ( 'trash' === get_post_status( $id ) ) {
			wp_untrash_post( $id );
			$action = 'untrashed';
		}
		$before = (string) get_post_meta( $id, self::META_STATUS_BEFORE, true );
		$target = null !== $status && in_array( $status, array( 'publish', 'draft', 'pending', 'private' ), true ) ? $status : ( '' === $before ? null : $before );
		if ( null !== $target && get_post_status( $id ) !== $target ) {
			$fresh = wc_get_product( $id );
			if ( $fresh instanceof WC_Product ) {
				$fresh->set_status( $target );
				$fresh->save();
				$action = 'status:' . $target;
			}
		}
		delete_post_meta( $id, self::META_STATUS_BEFORE );
		delete_post_meta( $id, self::META_DELETE_AFTER );
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::PURGE_HOOK, array( $id ), Deactivator::GROUP );
		}
		return array(
			'status'   => 'applied',
			'local_id' => $id,
			'action'   => $action,
		);
	}

	/**
	 * A variation deleted on the source is always deleted (variations have no trash).
	 *
	 * @param WC_Product $variation Copy of the variation.
	 * @return array<string, mixed>
	 */
	public function variationDeleted( WC_Product $variation ): array {
		$id     = $variation->get_id();
		$parent = $variation->get_parent_id();
		$variation->delete( true );
		LocalMap::forget( $id );
		if ( $parent > 0 ) {
			\WC_Product_Variable::sync( $parent );
		}
		return array(
			'status'   => 'applied',
			'local_id' => $id,
			'action'   => 'deleted',
			'deleted'  => true,
		);
	}

	/**
	 * Scheduled purge of a `mirror_trash` copy (`svmp_purge_copy`).
	 *
	 * @param int $id Copy.
	 */
	public function purge( int $id ): void {
		$product = wc_get_product( $id );
		$after   = (int) get_post_meta( $id, self::META_DELETE_AFTER, true );
		if ( ! $product instanceof WC_Product || 0 === $after || $after > time() || 'trash' !== get_post_status( $id ) ) {
			return; // Restored, deleted already, or not due.
		}
		$this->purgeNow( $product );
	}

	/**
	 * Delete permanently, with its variations and local map rows.
	 *
	 * @param WC_Product $product Copy.
	 */
	private function purgeNow( WC_Product $product ): void {
		$id = $product->get_id();
		$product->delete( true );
		LocalMap::forget( $id );
	}

	/**
	 * Move to the trash.
	 *
	 * @param WC_Product $product Copy.
	 */
	private function trash( WC_Product $product ): string {
		if ( 'trash' === get_post_status( $product->get_id() ) ) {
			return 'none';
		}
		wp_trash_post( $product->get_id() );
		return 'trashed';
	}

	/**
	 * Unpublish, remembering the status for a restore.
	 *
	 * @param WC_Product $product Copy.
	 */
	private function draft( WC_Product $product ): string {
		$status = $product->get_status();
		if ( 'draft' === $status ) {
			return 'none';
		}
		update_post_meta( $product->get_id(), self::META_STATUS_BEFORE, $status );
		$product->set_status( 'draft' );
		$product->save();
		return 'drafted';
	}

	/**
	 * Result body.
	 *
	 * @param WC_Product $product Copy.
	 * @param string     $policy  Policy.
	 * @param string     $action  What happened.
	 * @return array<string, mixed>
	 */
	private function result( WC_Product $product, string $policy, string $action ): array {
		return array(
			'status'   => 'applied',
			'local_id' => $product->get_id(),
			'policy'   => $policy,
			'action'   => $action,
		);
	}
}
