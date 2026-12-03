<?php
/**
 * Delivery lanes: batching, priorities, ordering, leases and adaptive capacity over the real REST stack.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\FieldHasher;
use WP_UnitTestCase;

/**
 * A fake source store (`site_sourcebb`) sends events; the paired loopback store is the destination.
 */
final class LaneTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcebb';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FA', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * A product create from the source.
	 *
	 * @param int $source_id Source product ID.
	 * @return string GPID.
	 */
	private function create( int $source_id ): string {
		$all = array(
			'type'          => 'simple',
			'name'          => 'Lane product ' . $source_id,
			'slug'          => 'lane-' . $source_id,
			'sku'           => 'LANE-' . $source_id,
			'regular_price' => '10.00',
			'categories'    => array(),
			'image'         => null,
			'gallery'       => array(),
		);
		return (string) $this->intake( array( 'type' => 'product.created', 'source_id' => $source_id, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'field_hashes' => FieldHasher::hashAll( $all ) ) )['gpid'];
	}

	/**
	 * Send an event as the source store.
	 *
	 * @param array<string, mixed> $e Envelope.
	 * @return array<string, mixed>
	 */
	private function intake( array $e ): array {
		++$this->n;
		$e += array(
			'event_id'      => 'evt_01JAB3K2N4P6R8T0V2X4Z7' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
			'schema'        => 1,
			'emitting_site' => self::SOURCE,
			'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'actor'         => array( 'type' => 'user', 'id' => 1 ),
		);
		return $this->plugin->intake->accept( array( $e ), self::SOURCE )[0];
	}

	private function delivery( string $gid ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $gid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function applyRequests(): array {
		return array_values( array_filter( array_column( $this->loopback->log, 'route' ), static fn ( $r ) => str_starts_with( (string) $r, '/svmp/v1/node/apply' ) ) );
	}

	public function test_changes_to_one_store_go_in_one_batch(): void {
		$gpids = array( $this->create( 801 ), $this->create( 802 ), $this->create( 803 ) );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );

		foreach ( $gpids as $gpid ) {
			$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'], (string) $this->delivery( $gpid )['last_error_message'] );
		}
		$this->assertSame( array( '/svmp/v1/node/apply-batch' ), $this->applyRequests() );

		global $wpdb;
		$attempt = $wpdb->get_row( "SELECT * FROM {$wpdb->prefix}svmp_attempts ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( '3', $attempt['item_count'] );
		$this->assertStringStartsWith( 'bat_', $attempt['batch_ref'] );
		$this->assertSame( 'ok', $attempt['outcome'] );
		$this->assertMatchesRegularExpression( '/^q=\d+; t=\d+; m=\d+/', $attempt['load_hint'] );
	}

	public function test_realtime_goes_before_bulk(): void {
		$this->plugin->lanes->setLimits( $this->store, null, 1, null );
		$bulk     = $this->create( 811 );
		$realtime = $this->create( 812 );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET priority = 5 WHERE gpid = %s", $bulk ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		$this->assertSame( 'succeeded', $this->delivery( $realtime )['status'] );
		$this->assertSame( 'pending', $this->delivery( $bulk )['status'], 'One slot: realtime takes it.' );

		$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		$this->assertSame( 'succeeded', $this->delivery( $bulk )['status'], 'Bulk follows once realtime is idle.' );
	}

	public function test_overload_halves_capacity_and_backs_off(): void {
		$gpid = $this->create( 821 );
		$busy = static function ( $pre, $args, $url ) {
			if ( ! str_contains( (string) $url, 'node%2Fapply' ) && ! str_contains( (string) $url, 'node/apply' ) ) {
				return $pre;
			}
			return array(
				'headers'  => array( 'retry-after' => '30' ),
				'body'     => '{"code":"svmp_slow_down","data":{"status":503,"svmp_code":"SVMP-E1007"}}',
				'response' => array( 'code' => 503, 'message' => 'Service Unavailable' ),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $busy, 1, 3 );
		try {
			$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		} finally {
			remove_filter( 'pre_http_request', $busy, 1 );
		}

		$lane = $this->plugin->lanes->get( $this->store );
		$this->assertSame( array( 1, 12 ), array( $lane['concurrency'], $lane['batch_size'] ), 'Managed preset 2 / 25 halved.' );
		$this->assertGreaterThanOrEqual( time() + 25, $lane['backoff_until'] );
		$d = $this->delivery( $gpid );
		$this->assertSame( array( 'retry_scheduled', 'SVMP-E1007' ), array( $d['status'], $d['last_error_code'] ) );

		// While backing off the lane sends nothing, even when an item is due.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET next_attempt_at = %s WHERE gpid = %s", gmdate( 'Y-m-d H:i:s', time() - 1 ), $gpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$sent = count( $this->applyRequests() );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$this->assertCount( $sent, $this->applyRequests() );
	}

	public function test_items_not_reached_go_back_without_an_attempt(): void {
		$a       = $this->create( 831 );
		$b       = $this->create( 832 );
		$no_time = static fn () => array(
			'time_ms'    => 0,
			'memory_pct' => 75,
		);
		add_filter( 'svmp_apply_batch_budget', $no_time );
		try {
			$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		} finally {
			remove_filter( 'svmp_apply_batch_budget', $no_time );
		}
		foreach ( array( $a, $b ) as $gpid ) {
			$d = $this->delivery( $gpid );
			$this->assertSame( array( 'pending', '0' ), array( $d['status'], $d['attempts'] ), 'E1008: unprocessed items keep their attempts.' );
		}
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$this->assertSame( 'succeeded', $this->delivery( $b )['status'] );
	}

	public function test_a_lane_has_one_driver(): void {
		$gpid = $this->create( 841 );
		$this->assertTrue( $this->plugin->lanes->acquire( $this->store, 'another-worker' ) );
		$this->assertSame( 0, $this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) ) );
		$this->assertSame( 'pending', $this->delivery( $gpid )['status'] );
		$this->plugin->lanes->release( $this->store, 'another-worker' );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'] );
	}

	public function test_stock_waits_for_older_sequences(): void {
		$gpid = $this->create( 851 );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$local = (int) $this->delivery( $gpid )['result_local_id'];
		$p     = wc_get_product( $local );
		$p->set_manage_stock( true );
		$p->save();
		wc_update_product_stock( $p, 10, 'set' );

		$first  = $this->intake( array( 'type' => 'stock.adjusted', 'source_id' => 851, 'gpid' => $gpid, 'stock' => array( 'target' => $gpid, 'delta' => -1, 'set' => null, 'base_stock_seq' => 0, 'reason' => 'order' ) ) );
		$second = $this->intake( array( 'type' => 'stock.adjusted', 'source_id' => 851, 'gpid' => $gpid, 'stock' => array( 'target' => $gpid, 'delta' => -2, 'set' => null, 'base_stock_seq' => 0, 'reason' => 'order' ) ) );
		global $wpdb;
		// The older delta failed and waits for its retry.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'retry_scheduled', next_attempt_at = %s WHERE event_id = %s", gmdate( 'Y-m-d H:i:s', time() + 600 ), $first['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$status = static fn ( string $event ): string => (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}svmp_deliveries WHERE event_id = %s", $event ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'pending', $status( $second['event_id'] ), 'stock_seq n+1 never goes before n.' );
		$this->assertSame( 10, wc_get_product( $local )->get_stock_quantity() );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET next_attempt_at = %s WHERE event_id = %s", gmdate( 'Y-m-d H:i:s', time() - 1 ), $first['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$this->assertSame( array( 'succeeded', 'succeeded' ), array( $status( $first['event_id'] ), $status( $second['event_id'] ) ) );
		$this->assertSame( 7, wc_get_product( $local )->get_stock_quantity(), 'Both deltas, in order, in one request.' );
	}
}
