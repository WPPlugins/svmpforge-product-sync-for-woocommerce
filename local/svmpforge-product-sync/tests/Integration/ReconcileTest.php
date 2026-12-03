<?php
/**
 * Digest and reconciliation (spec §7, api-specification §5.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\ApplyContext;
use Svmpforge\ProductSync\Detection\FieldHasher;
use WP_UnitTestCase;

final class ReconcileTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourceee';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FD', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	private function event( array $e ): array {
		++$this->n;
		$all = (array) $e['all'];
		unset( $e['all'] );
		return $this->plugin->intake->accept(
			array(
				$e + array(
					'event_id'      => 'evt_01JAB3K2N4P6R8T0V2X4ZA' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
					'schema'        => 1,
					'emitting_site' => self::SOURCE,
					'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'         => array( 'type' => 'user', 'id' => 1 ),
					'field_hashes'  => FieldHasher::hashAll( $all ),
				),
			),
			self::SOURCE
		)[0];
	}

	private function product( int $source_id, string $price = '10.00' ): array {
		return array(
			'type'          => 'simple',
			'name'          => 'Recon ' . $source_id,
			'sku'           => 'RECON-' . $source_id,
			'regular_price' => $price,
		);
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	private function reconcile( array $opts = array() ): array {
		return $this->as( 'hub', fn () => $this->plugin->reconciler->reconcile( $this->store, $opts ) );
	}

	private function copyId( string $gpid ): int {
		return (int) $this->plugin->identity->row( $gpid, $this->store )['local_id'];
	}

	public function test_digest_lists_linked_products(): void {
		$all  = $this->product( 601 );
		$gpid = $this->event( array( 'type' => 'product.created', 'source_id' => 601, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'all' => $all ) )['gpid'];
		$this->dispatch();

		$r = $this->as( 'node', fn () => $this->plugin->signed_client->send( $this->plugin->sites->currentKey( $this->store ), $this->store, 'GET', rest_url(), '/svmp/v1/node/digest', array( 'per_page' => '50' ), null, 10 ) );
		$this->assertSame( 200, $r->status );
		$item = $r->json()['items'][0];
		$this->assertSame( array( $gpid, 'copy', 1, false ), array( $item['gpid'], $item['role'], $item['version'], $item['stock_pending'] ) );
		$this->assertNull( $r->json()['next_cursor'] );
	}

	public function test_reconcile_requeues_a_copy_that_fell_behind(): void {
		$all  = $this->product( 611 );
		$gpid = $this->event( array( 'type' => 'product.created', 'source_id' => 611, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'all' => $all ) )['gpid'];
		$this->dispatch();

		// v2 reaches the Hub but its delivery is lost (cancelled), so the copy stays at v1.
		$v2 = $this->product( 611, '15.00' );
		$e  = $this->event( array( 'type' => 'product.updated', 'source_id' => 611, 'product_type' => 'simple', 'version' => 2, 'changed_fields' => array( 'regular_price' ), 'fields' => array( 'regular_price' => '15.00' ), 'all' => $v2 ) );
		$this->plugin->delivery_ops->cancel( $this->plugin->delivery_ops->find( array(), array( 'event_id' => $e['event_id'] ) ) );

		$report = $this->reconcile( array( 'report_only' => true ) );
		$this->assertSame( array( 1, 0 ), array( $report['behind'], $report['queued'] ), 'Report only: nothing queued.' );

		$report = $this->reconcile();
		$this->assertSame( array( 1, 1 ), array( $report['behind'], $report['queued'] ) );
		global $wpdb;
		$this->assertSame( '9', $wpdb->get_var( $wpdb->prepare( "SELECT priority FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s AND reason = 'reconcile'", $gpid ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->dispatch();
		$this->assertSame( '15.00', wc_get_product( $this->copyId( $gpid ) )->get_regular_price() );
		$this->assertSame( 0, $this->reconcile()['behind'], 'Nothing left to repair.' );
	}

	public function test_reconcile_records_drift_and_missing_copies(): void {
		$a   = $this->product( 621 );
		$b   = $this->product( 622 );
		$ga  = $this->event( array( 'type' => 'product.created', 'source_id' => 621, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $a ), 'fields' => $a, 'all' => $a ) )['gpid'];
		$gb  = $this->event( array( 'type' => 'product.created', 'source_id' => 622, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $b ), 'fields' => $b, 'all' => $b ) )['gpid'];
		$this->dispatch();

		// Someone edits a synced field on the copy without the plugin noticing.
		ApplyContext::run(
			function () use ( $ga ): void {
				$p = wc_get_product( $this->copyId( $ga ) );
				$p->set_regular_price( '99.00' );
				$p->save();
			}
		);
		// And the other copy disappears from the store's map.
		global $wpdb;
		$wpdb->delete( "{$wpdb->prefix}svmp_local_map", array( 'gid' => $gb ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$report = $this->reconcile();
		$this->assertSame( array( 1, 1 ), array( $report['drift'], $report['missing'] ) );
		$row = $this->plugin->identity->row( $ga, $this->store );
		$this->assertSame( array( 'drift', '1', array( 'regular_price' ) ), array( $row['copy_state'], $row['drift'], json_decode( (string) $row['drift_fields'], true ) ) );
		$this->assertSame( 'missing', $this->plugin->identity->row( $gb, $this->store )['copy_state'] );
		$this->assertSame( 0, $this->reconcile()['missing'], 'A missing copy is reported once.' );
	}
}
