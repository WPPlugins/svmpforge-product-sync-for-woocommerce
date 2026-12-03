<?php
/**
 * The store applier on real catalogues: GTINs, trashed SKU holders, failing save hooks, products
 * that carry an old sync ID, a create that stopped halfway, categories under another parent.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Plugin;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

final class StoreApplyTest extends WP_UnitTestCase {

	private Plugin $plugin;

	private int $seq = 0;

	/**
	 * REQUEST_URI before a test changed it.
	 *
	 * @var string|null
	 */
	private ?string $uri = null;

	public function set_up(): void {
		parent::set_up();
		$this->plugin = Plugin::instance();
		$this->uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : null;
	}

	public function tear_down(): void {
		if ( null === $this->uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->uri;
		}
		parent::tear_down();
	}

	private function eventId(): string {
		++$this->seq;
		return 'evt_01JAB3K2N4P6R8T0V2X4ST' . str_pad( strtoupper( base_convert( (string) $this->seq, 10, 32 ) ), 4, '0', STR_PAD_LEFT );
	}

	private function gpid( int $n ): string {
		return 'gp_01JAB3J9X1Y2Z3A4B5C6D7' . str_pad( strtoupper( base_convert( (string) $n, 10, 32 ) ), 4, '0', STR_PAD_LEFT );
	}

	/**
	 * A product create as the Hub sends it.
	 *
	 * @param string               $gpid   GPID.
	 * @param array<string, mixed> $fields Field overrides.
	 * @return array<string, mixed>
	 */
	private function create( string $gpid, array $fields = array() ): array {
		return array(
			'delivery_id'     => 'dlv_' . substr( $gpid, 3 ),
			'phase'           => 'fields',
			'mode'            => 'normal',
			'event'           => array(
				'event_id'      => $this->eventId(),
				'type'          => 'product.created',
				'schema'        => 1,
				'emitting_site' => 'site_sourcest',
				'source_site'   => 'site_sourcest',
				'source_id'     => 700 + $this->seq,
				'gpid'          => $gpid,
				'gvid'          => null,
				'version'       => 1,
				'full'          => true,
				'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'fields'        => $fields + array(
					'type'          => 'simple',
					'name'          => 'Store test ' . $this->seq,
					'status'        => 'publish',
					'regular_price' => '12.00',
				),
			),
			'target_local_id' => 0,
			'refs'            => array(),
			'directives'      => array( 'create_status' => 'draft' ),
		);
	}

	public function test_a_gtin_that_is_free_is_applied_and_one_in_use_is_refused(): void {
		$first = $this->plugin->applier->apply( $this->create( $this->gpid( 1 ), array( 'sku' => 'GTIN-A', 'global_unique_id' => '4006381333931' ) ) );
		$this->assertSame( 'applied', $first['status'], 'A free GTIN is no conflict.' );
		$this->assertSame( '4006381333931', wc_get_product( $first['local_id'] )->get_global_unique_id() );

		try {
			$this->plugin->applier->apply( $this->create( $this->gpid( 2 ), array( 'sku' => 'GTIN-B', 'global_unique_id' => '4006381333931' ) ) );
			$this->fail( 'A GTIN another product holds was accepted.' );
		} catch ( SyncException $e ) {
			$this->assertSame( 'SVMP-E3003', $e->error->value );
		}
	}

	public function test_a_trashed_product_with_the_sku_does_not_stop_the_create(): void {
		$old = new WC_Product_Simple();
		$old->set_props(
			array(
				'name' => 'Binned earlier',
				'sku'  => 'TRASHED-1',
			)
		);
		wp_trash_post( $old->save() );
		// WooCommerce locks SKUs on creates over its REST API (/wp-json/), where stores are reached.
		$_SERVER['REQUEST_URI'] = '/wp-json/svmp/v1/node/apply-batch';

		$batch = $this->plugin->applier->applyBatch(
			array(
				'batch_id' => 'bat_st1',
				'phase'    => 'fields',
				'items'    => array( $this->create( $this->gpid( 3 ), array( 'sku' => 'TRASHED-1' ) ) ),
			)
		);
		$this->assertSame( 'applied', $batch['results'][0]['status'], (string) wp_json_encode( $batch['results'][0] ) );
		$this->assertSame( 'TRASHED-1', wc_get_product( $batch['results'][0]['local_id'] )->get_sku() );
	}

	public function test_an_error_in_a_save_hook_fails_that_product_only(): void {
		$hook = static function ( $product ) {
			if ( 'HOOK-BAD' === $product->get_sku( 'edit' ) ) {
				throw new \Exception( 'Another plugin broke on this product.' );
			}
		};
		add_action( 'woocommerce_before_product_object_save', $hook );
		$bad  = $this->create( $this->gpid( 4 ), array( 'sku' => 'HOOK-BAD' ) );
		$good = $this->create( $this->gpid( 5 ), array( 'sku' => 'HOOK-GOOD' ) );
		try {
			$batch = $this->plugin->applier->applyBatch(
				array(
					'batch_id' => 'bat_st2',
					'phase'    => 'fields',
					'items'    => array( $bad, $good ),
				)
			);
		} finally {
			remove_action( 'woocommerce_before_product_object_save', $hook );
		}
		$this->assertSame( array( 'failed', 'SVMP-E5002' ), array( $batch['results'][0]['status'], $batch['results'][0]['svmp_code'] ) );
		$this->assertStringContainsString( 'Another plugin broke on this product.', $batch['results'][0]['message'] );
		$this->assertSame( 'applied', $batch['results'][1]['status'], 'The rest of the batch goes on.' );

		// The claim was released: the retry applies it.
		$this->assertSame( 'applied', $this->plugin->applier->apply( $bad )['status'] );
	}

	public function test_a_product_with_an_id_the_hub_does_not_use_is_linked_again(): void {
		$attr = new WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array( 'S' ) );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$own = new WC_Product_Variable();
		$own->set_props(
			array(
				'name' => 'Captured here',
				'sku'  => 'OWN-1',
			)
		);
		$own->set_attributes( array( $attr ) );
		$id  = $own->save();
		$var = new WC_Product_Variation();
		$var->set_parent_id( $id );
		$var->set_attributes( array( 'size' => 'S' ) );
		$var->set_props( array( 'sku' => 'OWN-1-S' ) );
		$vid = $var->save();
		// This store once reported it as its own product (or kept it from before a reset).
		foreach ( array(
			DurableCapture::META_GPID    => $this->gpid( 6 ),
			DurableCapture::META_ROLE    => 'source',
			DurableCapture::META_VERSION => 3,
			CopyEdits::META_MODIFIED     => '{"name":1}',
		) as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		update_post_meta( $vid, DurableCapture::META_GPID, 'gv_01JAB3J9X1Y2Z3A4B5C6D70006' );
		global $wpdb;
		$wpdb->insert( "{$wpdb->prefix}svmp_outbox", array( 'event_id' => 'evt_01JAB3J9X1Y2Z3A4B5C6D70006', 'type' => 'product.updated', 'object_id' => $id, 'status' => 'ready', 'payload' => '{}', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$link = array(
			'local_id'    => $id,
			'gid'         => $this->gpid( 7 ),
			'source_site' => 'site_sourcest',
			'source_id'   => 99,
		);
		try {
			$this->plugin->applier->apply(
				array(
					'delivery_id' => 'lnk_0',
					'mode'        => 'link',
					'link'        => $link,
				)
			);
			$this->fail( 'Relinked without naming the ID it replaces.' );
		} catch ( SyncException $e ) {
			$this->assertSame( 'SVMP-E3002', $e->error->value );
		}

		$linked = $this->plugin->applier->apply(
			array(
				'delivery_id' => 'lnk_1',
				'mode'        => 'link',
				'link'        => $link + array( 'from_gid' => $this->gpid( 6 ) ),
			)
		);
		$this->assertSame( 'linked', $linked['status'] );
		$this->assertSame( array( $this->gpid( 7 ), 'copy', '', '' ), array( get_post_meta( $id, DurableCapture::META_GPID, true ), get_post_meta( $id, DurableCapture::META_ROLE, true ), get_post_meta( $id, DurableCapture::META_VERSION, true ), get_post_meta( $id, CopyEdits::META_MODIFIED, true ) ), 'The old identity is gone: the next delivery applies in full.' );
		$this->assertSame( '', get_post_meta( $vid, DurableCapture::META_GPID, true ), 'Its variations are adopted by SKU again.' );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE object_id = %d", $id ) ), 'Changes it was about to report are dropped.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_create_that_stopped_after_the_save_is_finished_by_the_retry(): void {
		$request = $this->create( $this->gpid( 8 ), array( 'sku' => 'HALF-1' ) );
		// The first try saved the product and then died: no map row, no version.
		$half = new WC_Product_Simple();
		$half->set_props(
			array(
				'name' => 'Half created',
				'sku'  => 'HALF-1',
			)
		);
		$half->update_meta_data( DurableCapture::META_GPID, $this->gpid( 8 ) );
		$half->update_meta_data( DurableCapture::META_ROLE, 'copy' );
		$id = $half->save();

		$result = $this->plugin->applier->apply( $request );
		$this->assertSame( array( 'applied', $id ), array( $result['status'], $result['local_id'] ), 'The same product, not a second one.' );
		$this->assertCount( 1, wc_get_products( array( 'sku' => 'HALF-1', 'return' => 'ids' ) ) );
		$this->assertSame( '1', get_post_meta( $id, DurableCapture::META_VERSION, true ) );
	}

	public function test_a_category_whose_parent_is_not_known_here_is_found_by_slug(): void {
		$clothing = wp_insert_term( 'Clothing', 'product_cat' );
		$shirts   = wp_insert_term( 'Shirts', 'product_cat', array( 'parent' => $clothing['term_id'] ) );
		$result   = $this->plugin->applier->apply(
			$this->create(
				$this->gpid( 9 ),
				array(
					'sku'        => 'CAT-1',
					'categories' => array(
						array(
							'gtid'        => 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8C9',
							'slug'        => 'shirts',
							'name'        => 'Shirts',
							'parent_gtid' => '',
						),
					),
				)
			)
		);
		$this->assertSame( array( (int) $shirts['term_id'] ), wc_get_product( $result['local_id'] )->get_category_ids(), 'No second top-level "Shirts".' );
		$this->assertFalse( (bool) term_exists( 'shirts-2', 'product_cat' ) );
	}
}
