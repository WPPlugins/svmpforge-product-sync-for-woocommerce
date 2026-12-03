<?php
/**
 * Hub → store: payloads from canonical state, dispatch over the signed REST stack, acknowledgements.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\FieldHasher;
use WP_UnitTestCase;

/**
 * A fake source store (`site_sourceaa`) sends events to the Hub; the paired loopback store is the
 * destination, so every dispatch really goes through `/node/apply`.
 */
final class DispatchTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourceaa';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8F9', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		$this->tearDownSites();
		unregister_taxonomy( 'pa_size' );
		delete_transient( 'wc_attribute_taxonomies' );
		parent::tear_down();
	}

	/**
	 * Send an event as the source store.
	 *
	 * @param array<string, mixed> $e Envelope overrides.
	 * @return array<string, mixed> Intake result.
	 */
	private function intake( array $e ): array {
		++$this->n;
		$fields = (array) ( $e['all'] ?? array() );
		unset( $e['all'] );
		$e += array(
			'event_id'      => 'evt_01JAB3K2N4P6R8T0V2X4Z6' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
			'schema'        => 1,
			'emitting_site' => self::SOURCE,
			'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'actor'         => array( 'type' => 'user', 'id' => 1 ),
		);
		if ( array() !== $fields ) {
			$e['field_hashes'] = FieldHasher::hashAll( $fields );
		}
		return $this->plugin->intake->accept( array( $e ), self::SOURCE )[0];
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	private function delivery( string $gid ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $gid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Source fields (source shape: term IDs, source IDs).
	 *
	 * @return array<string, mixed>
	 */
	private static function source( array $over = array() ): array {
		return $over + array(
			'type'          => 'simple',
			'name'          => 'Canvas tote',
			'slug'          => 'canvas-tote',
			'status'        => 'publish',
			'sku'           => 'TOTE-1',
			'regular_price' => '25.00',
			'tax_class'     => '',
			'categories'    => array(
				array( 'term_id' => 31, 'slug' => 'bags', 'name' => 'Bags', 'parent' => 0 ),
				array( 'term_id' => 32, 'slug' => 'totes', 'name' => 'Totes', 'parent' => 31 ),
			),
			'tags'          => array(),
			'image'         => null,
			'gallery'       => array(),
			'upsell_ids'    => array(),
		);
	}

	public function test_create_then_delta_reach_the_store(): void {
		$all = self::source();
		$r   = $this->intake( array( 'type' => 'product.created', 'source_id' => 900, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'all' => $all ) );
		$gpid = $r['gpid'];
		$this->dispatch();

		$d = $this->delivery( $gpid );
		$this->assertSame( 'succeeded', $d['status'], (string) $d['last_error_message'] );
		$local = (int) $d['result_local_id'];
		$p     = wc_get_product( $local );
		$this->assertSame( 'Canvas tote', $p->get_name() );
		$this->assertSame( 'draft', $p->get_status() );
		$this->assertSame( $gpid, $p->get_meta( DurableCapture::META_GPID ) );
		$this->assertSame( 'totes', get_term( get_term_by( 'slug', 'totes', 'product_cat' )->term_id )->slug );
		$this->assertSame( get_term_by( 'slug', 'bags', 'product_cat' )->term_id, get_term_by( 'slug', 'totes', 'product_cat' )->parent );

		$copy = $this->plugin->identity->row( $gpid, $this->store );
		$this->assertSame( 'copy', $copy['role'] );
		$this->assertSame( '1', $copy['applied_version'] );

		global $wpdb;
		$this->assertSame( '2', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_term_map WHERE site_id = %s AND role = 'copy'", $this->store ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// A price change: only that field travels, and the local name edit survives.
		$p->set_short_description( 'Store text' );
		$p->save();
		$v2 = self::source( array( 'regular_price' => '29.00' ) );
		$this->intake( array( 'type' => 'product.updated', 'source_id' => 900, 'product_type' => 'simple', 'version' => 2, 'changed_fields' => array( 'regular_price' ), 'fields' => array( 'regular_price' => '29.00' ), 'all' => $v2 ) );
		$this->dispatch();
		$p = wc_get_product( $local );
		$this->assertSame( '29.00', $p->get_regular_price() );
		$this->assertSame( 'Store text', $p->get_short_description() );
		$this->assertSame( '2', $this->plugin->identity->row( $gpid, $this->store )['applied_version'] );
	}

	public function test_stock_managed_create_waits_for_its_baseline(): void {
		// The fake source cannot serve a snapshot, so the copy's starting stock is unknown.
		$all = self::source( array( 'sku' => 'TOTE-S', 'slug' => 'stock-tote', 'manage_stock' => true ) );
		$r   = $this->intake( array( 'type' => 'product.created', 'source_id' => 905, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'all' => $all ) );
		$this->dispatch();

		$d = $this->delivery( $r['gpid'] );
		$this->assertSame( 'retry_scheduled', $d['status'] );
		$this->assertSame( 'SVMP-E5005', $d['last_error_code'] );
		$this->assertNull( $this->plugin->identity->row( $r['gpid'], $this->store ), 'No copy without a stock baseline.' );
	}

	public function test_snapshot_of_a_sent_product_before_its_gpid_is_recorded(): void {
		$p = new \WC_Product_Simple();
		$p->set_props( array( 'name' => 'Racing', 'regular_price' => '5.00', 'manage_stock' => true, 'stock_quantity' => 4 ) );
		$id    = $p->save();
		$claim = 'gp_01JAB3K2N4P6R8T0V2X4Z6Q8S0';
		$this->assertSame( 'SVMP-E3101', $this->snapshotError( $id, $claim ), 'Unsent products stay private.' );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_outbox SET status = 'sent' WHERE coalesce_key = %s", 'p:' . $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( 0 === $wpdb->rows_affected ) {
			$this->plugin->outbox->collect( 'product.created', $id );
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_outbox SET status = 'sent' WHERE coalesce_key = %s", 'p:' . $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		delete_post_meta( $id, DurableCapture::META_GPID );
		$snap = $this->plugin->snapshots->get( $id, $claim );
		$this->assertSame( $claim, $snap['gpid'] );
		$this->assertSame( 4, $snap['stock']['quantity'] );
	}

	private function snapshotError( int $id, string $claim ): string {
		try {
			$this->plugin->snapshots->get( $id, $claim );
			return '';
		} catch ( \Svmpforge\ProductSync\Errors\SyncException $e ) {
			return $e->error->value;
		}
	}

	public function test_newer_delivery_supersedes_an_older_pending_one(): void {
		$all = self::source();
		$r   = $this->intake( array( 'type' => 'product.created', 'source_id' => 901, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'all' => $all ) );
		$v2  = self::source( array( 'name' => 'Renamed tote' ) );
		$this->intake( array( 'type' => 'product.updated', 'source_id' => 901, 'product_type' => 'simple', 'version' => 2, 'changed_fields' => array( 'name' ), 'fields' => array( 'name' => 'Renamed tote' ), 'all' => $v2 ) );
		$this->dispatch();

		global $wpdb;
		$statuses = $wpdb->get_col( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id", $r['gpid'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( 'skipped_stale', 'succeeded' ), $statuses, 'One request carried both changes.' );
		$this->assertSame( 'Renamed tote', wc_get_product( (int) $this->delivery( $r['gpid'] )['result_local_id'] )->get_name() );
	}

	public function test_variations_and_stock(): void {
		$parent = array(
			'type'       => 'variable',
			'name'       => 'Tee',
			'categories' => array(),
			'attributes' => array( array( 'is_taxonomy' => true, 'name' => 'pa_size', 'label' => 'Size', 'options' => array( array( 'term_id' => 41, 'slug' => 'm', 'name' => 'M' ) ), 'position' => 0, 'visible' => true, 'variation' => true ) ),
			'variations' => array( 950 ),
		);
		$p = $this->intake( array( 'type' => 'product.created', 'source_id' => 949, 'product_type' => 'variable', 'version' => 1, 'changed_fields' => array_keys( $parent ), 'fields' => $parent, 'all' => $parent ) );
		// Unmanaged at create: this fake source cannot serve the snapshot a stock baseline comes from.
		$variation = array( 'attributes' => array( 'pa_size' => 'm' ), 'regular_price' => '15.00', 'status' => 'publish', 'manage_stock' => false );
		$v = $this->intake( array( 'type' => 'variation.created', 'source_id' => 950, 'parent_source_id' => 949, 'version' => 1, 'changed_fields' => array_keys( $variation ), 'fields' => $variation, 'all' => $variation ) );
		$this->dispatch();

		$this->assertSame( 'succeeded', $this->delivery( $p['gpid'] )['status'], (string) $this->delivery( $p['gpid'] )['last_error_message'] );
		$vd = $this->delivery( $v['gvid'] );
		$this->assertSame( 'succeeded', $vd['status'], (string) $vd['last_error_message'] );
		$local_variation = wc_get_product( (int) $vd['result_local_id'] );
		$this->assertSame( (int) $this->delivery( $p['gpid'] )['result_local_id'], $local_variation->get_parent_id() );

		// A sale on the source: the copy's stock follows by delta.
		$local_variation->set_manage_stock( true );
		$local_variation->save();
		wc_update_product_stock( $local_variation, 10, 'set' );
		$s = $this->intake( array( 'type' => 'stock.adjusted', 'source_id' => 950, 'gpid' => $v['gvid'], 'stock' => array( 'target' => $v['gvid'], 'delta' => -3, 'set' => null, 'base_stock_seq' => 0, 'reason' => 'order' ) ) );
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $v['gvid'] )['status'], (string) $this->delivery( $v['gvid'] )['last_error_message'] );
		$this->assertSame( 7, wc_get_product( $local_variation->get_id() )->get_stock_quantity() );
		$this->assertSame( (string) $s['stock_seq'], $this->plugin->identity->row( $v['gvid'], $this->store )['applied_stock_seq'] );
	}

	public function test_permanent_failures_need_an_admin(): void {
		$all = self::source( array( 'sku' => 'TOTE-9', 'tax_class' => 'missing-class' ) );
		$r   = $this->intake( array( 'type' => 'product.created', 'source_id' => 902, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'all' => $all ) );
		$this->dispatch();
		$d = $this->delivery( $r['gpid'] );
		$this->assertSame( 'needs_admin', $d['status'] );
		$this->assertSame( 'SVMP-E3104', $d['last_error_code'] );
	}
}
