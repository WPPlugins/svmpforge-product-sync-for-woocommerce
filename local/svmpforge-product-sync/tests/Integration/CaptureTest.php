<?php
/**
 * Change detection and the outbox on a store (canonical spec §5.3, §5.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\ApplyContext;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Detection\ProductListener;
use Svmpforge\ProductSync\Detection\StockListener;
use Svmpforge\ProductSync\Plugin;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

final class CaptureTest extends WP_UnitTestCase {

	private Plugin $plugin;

	public function set_up(): void {
		parent::set_up();
		$this->plugin = Plugin::instance();
		// The test site booted unconfigured; attach the store listeners as a Node would.
		( new ProductListener( $this->plugin->capture ) )->register();
		( new StockListener( $this->plugin->capture, $this->plugin->outbox ) )->register();
	}

	/**
	 * Outbox rows, oldest first.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function rows(): array {
		global $wpdb;
		$rows = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}svmp_outbox ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $rows as &$row ) {
			$row['envelope'] = json_decode( (string) $row['payload'], true );
		}
		return $rows;
	}

	/**
	 * Newest outbox row.
	 *
	 * @return array<string, mixed>
	 */
	private function last(): array {
		$rows = $this->rows();
		return (array) end( $rows );
	}

	/**
	 * Pretend everything queued so far reached the Hub.
	 */
	private function sendAll(): void {
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_outbox SET status = 'sent' WHERE status = 'ready'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function simple( array $props = array() ): WC_Product_Simple {
		$p = new WC_Product_Simple();
		$p->set_props(
			$props + array(
				'name'          => 'Linen shirt',
				'regular_price' => '40.00',
				'sku'           => 'LS-' . wp_generate_password( 6, false ),
				'manage_stock'  => true,
				'stock_quantity' => 10,
			)
		);
		$p->save();
		return $p;
	}

	public function test_new_product_becomes_one_full_event(): void {
		$p = $this->simple();
		$this->assertNotSame( '', get_post_meta( $p->get_id(), DurableCapture::META_DIRTY, true ), 'Dirty marker written in the change hook.' );
		$this->assertSame( 'collecting', $this->rows()[0]['status'] );

		$this->plugin->capture->flush();
		$rows = $this->rows();
		$this->assertCount( 1, $rows, 'No stock.set before the product is known to the Hub.' );
		$e = $rows[0]['envelope'];

		$this->assertSame( 'ready', $rows[0]['status'] );
		$this->assertSame( 'product.created', $e['type'] );
		$this->assertSame( 1, $e['version'] );
		$this->assertSame( $this->plugin->roles->siteId(), $e['emitting_site'] );
		$this->assertSame( '40.00', $e['fields']['regular_price'] );
		$this->assertArrayNotHasKey( 'stock_quantity', $e['fields'], 'Stock travels in stock events only.' );
		$this->assertSame( FieldHasher::hashAll( $e['fields'] ), $e['field_hashes'] );
		$this->assertSame( '', get_post_meta( $p->get_id(), DurableCapture::META_DIRTY, true ) );
		$this->assertSame( '10', get_post_meta( $p->get_id(), DurableCapture::META_BASELINE, true ) );
	}

	public function test_price_change_sends_only_that_field(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();

		$this->sendAll();
		$p->set_regular_price( '49.00' );
		$p->save();
		$this->plugin->capture->flush();

		$e = $this->last()['envelope'];
		$this->assertSame( 'product.updated', $e['type'] );
		$this->assertSame( array( 'regular_price' ), $e['changed_fields'] );
		$this->assertSame( array( 'regular_price' => '49.00' ), $e['fields'] );
		$this->assertSame( 2, $e['version'] );
		$this->assertSame( 1, $e['base_version'] );
		$this->assertGreaterThan( 20, count( $e['field_hashes'] ), 'Hashes of every field travel with each delta.' );
	}

	public function test_unsent_changes_are_kept_when_a_row_is_reopened(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();
		$this->sendAll();

		$p->set_name( 'Renamed' );
		$p->save();
		$this->plugin->capture->flush();
		// Not sent yet; a second change reopens the same row.
		$p->set_regular_price( '55.00' );
		$p->save();
		$this->plugin->capture->flush();

		$updates = array_values( array_filter( $this->rows(), static fn ( $r ) => 'product.updated' === $r['type'] ) );
		$this->assertCount( 1, $updates );
		$this->assertContains( 'name', $updates[0]['envelope']['changed_fields'], 'The first, unsent change is kept.' );
		$this->assertContains( 'regular_price', $updates[0]['envelope']['changed_fields'] );
		$this->assertSame( 'Renamed', $updates[0]['envelope']['fields']['name'] );
	}

	public function test_saving_without_changes_emits_nothing(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();
		$before = count( $this->rows() );

		wc_get_product( $p->get_id() )->save();
		$this->plugin->capture->flush();
		$this->assertCount( $before, $this->rows() );
	}

	public function test_many_saves_in_one_request_coalesce(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();
		$this->sendAll();
		for ( $i = 1; $i <= 100; $i++ ) {
			$p->set_name( 'Shirt ' . $i );
			$p->save();
		}
		$this->plugin->capture->flush();

		$updates = array_filter( $this->rows(), static fn ( $r ) => 'product.updated' === $r['type'] );
		$this->assertCount( 1, $updates );
		$this->assertSame( 'Shirt 100', array_values( $updates )[0]['envelope']['fields']['name'] );
	}

	public function test_changes_inside_apply_context_are_ignored(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();
		$before = count( $this->rows() );

		ApplyContext::run(
			static function () use ( $p ) {
				$p->set_regular_price( '1.00' );
				$p->save();
				wc_update_product_stock( $p, 3, 'decrease' );
			}
		);
		$this->plugin->capture->flush();
		$this->assertCount( $before, $this->rows() );
		$this->assertSame( '7', get_post_meta( $p->get_id(), DurableCapture::META_BASELINE, true ), 'Applies keep the stock baseline current.' );
	}

	public function test_copies_do_not_emit_product_events_but_do_emit_stock(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();
		$this->sendAll();
		update_post_meta( $p->get_id(), DurableCapture::META_ROLE, 'copy' );
		$before = count( $this->rows() );

		$p->set_regular_price( '1.00' );
		$p->save();
		$this->plugin->capture->flush();
		$this->assertCount( $before, $this->rows() );

		wc_update_product_stock( $p, 2, 'decrease' );
		$last = $this->last();
		$this->assertSame( 'stock.adjusted', $last['type'] );
		$this->assertSame( -2, $last['envelope']['stock']['delta'] );
	}

	public function test_typed_quantity_is_a_stock_set_and_api_changes_are_deltas(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();

		$p->set_stock_quantity( 25 );
		$p->save();
		$set = $this->last();
		$this->assertSame( 'stock.set', $set['type'] );
		$this->assertSame( 25, $set['envelope']['stock']['set'] );
		$this->assertSame( 'manual', $set['envelope']['stock']['reason'] );

		wc_update_product_stock( $p->get_id(), 4, 'decrease' );
		$delta = $this->last();
		$this->assertSame( 'stock.adjusted', $delta['type'] );
		$this->assertSame( -4, $delta['envelope']['stock']['delta'] );
		$this->assertSame( '21', get_post_meta( $p->get_id(), DurableCapture::META_BASELINE, true ) );
	}

	public function test_an_order_produces_exactly_one_delta_with_its_reason(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();
		$before = count( $this->rows() );

		$order = wc_create_order();
		$order->add_product( $p, 3 );
		$order->save();
		wc_reduce_stock_levels( $order->get_id() );
		$this->plugin->capture->flush();

		$stock = array_values( array_filter( array_slice( $this->rows(), $before ), static fn ( $r ) => str_starts_with( (string) $r['type'], 'stock.' ) ) );
		$this->assertCount( 1, $stock, 'One sale, one event.' );
		$this->assertSame( -3, $stock[0]['envelope']['stock']['delta'] );
		$this->assertSame( 'order', $stock[0]['envelope']['stock']['reason'] );
		$this->assertSame( $order->get_id(), $stock[0]['envelope']['actor']['order_id'] );

		// Cancelling restores stock: one +3 delta labelled as a cancellation.
		wc_increase_stock_levels( $order->get_id() );
		$last = $this->last();
		$this->assertSame( 3, $last['envelope']['stock']['delta'] );
		$this->assertSame( 'cancel', $last['envelope']['stock']['reason'] );
	}

	public function test_variations_carry_their_parent(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Tee' );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '15.00' );
		$variation->save();
		$this->plugin->capture->flush();

		$events = array_column( $this->rows(), 'envelope' );
		$v      = array_values( array_filter( $events, static fn ( $e ) => 'variation.created' === $e['type'] ) )[0];
		$this->assertSame( $parent->get_id(), $v['parent_source_id'] );
		$this->assertSame( '15.00', $v['fields']['regular_price'] );
		$this->assertSame( 'product.created', array_values( array_filter( $events, static fn ( $e ) => $e['source_id'] === $parent->get_id() ) )[0]['type'] );
	}

	public function test_trash_and_duplicate(): void {
		$p = $this->simple();
		$this->plugin->capture->flush();
		update_post_meta( $p->get_id(), DurableCapture::META_GPID, 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8F9' );

		wp_trash_post( $p->get_id() );
		$this->assertSame( 'product.trashed', $this->last()['type'] );

		$copy = ( new \WC_Admin_Duplicate_Product() )->product_duplicate( wc_get_product( $p->get_id() ) );
		$this->assertSame( '', get_post_meta( $copy->get_id(), DurableCapture::META_GPID, true ), 'A duplicate is a new product, not a copy of the GPID.' );
	}

	public function test_sweep_promotes_rows_left_by_a_fatal_error(): void {
		$p = $this->simple();
		// Simulate a request that died before shutdown: the row stays collecting.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_outbox SET updated_at = %s", gmdate( 'Y-m-d H:i:s', time() - 600 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		( new \ReflectionProperty( DurableCapture::class, 'pending' ) )->setValue( $this->plugin->capture, array() );

		$this->plugin->capture->sweep();
		$this->assertSame( 'ready', $this->rows()[0]['status'] );
		$this->assertSame( $p->get_id(), $this->rows()[0]['envelope']['source_id'] );
	}

	public function test_a_ready_change_queues_an_immediate_push_even_with_the_safety_net_pending(): void {
		as_schedule_recurring_action( time() + 60, 60, DurableCapture::PUSH_HOOK, array(), 'svmp', true );
		$this->simple();
		$this->plugin->capture->flush();
		$this->assertTrue( as_has_scheduled_action( DurableCapture::PUSH_NOW_HOOK, array(), 'svmp' ) );
		$next = as_next_scheduled_action( DurableCapture::PUSH_NOW_HOOK, array(), 'svmp' );
		$this->assertTrue( true === $next || $next <= time(), 'Due now, not in a minute.' );
	}

	public function test_csv_import_cannot_set_sync_identity(): void {
		$row = apply_filters(
			'woocommerce_product_importer_parsed_data',
			array(
				'name'      => 'Imported',
				'meta_data' => array(
					array( 'key' => '_svmp_gpid', 'value' => 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8F9' ),
					array( 'key' => 'color_code', 'value' => 'red' ),
				),
			),
			null
		);
		$this->assertSame( array( 'color_code' ), array_column( $row['meta_data'], 'key' ) );
	}

	public function test_ready_events_are_announced(): void {
		$seen = array();
		add_action(
			'svmp_event_recorded',
			static function ( $envelope ) use ( &$seen ) {
				$seen[] = $envelope['type'];
			}
		);
		$p = $this->simple();
		$this->plugin->capture->flush();
		wc_update_product_stock( $p, 1, 'decrease' );
		$this->assertSame( array( 'product.created', 'stock.adjusted' ), array_values( array_unique( $seen ) ) );
	}
}
