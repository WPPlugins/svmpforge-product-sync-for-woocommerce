<?php
/**
 * Retry, cancel, replay, lane and performance admin routes, metrics and retention cleanup.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\Cleanup;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\MetricsSampler;
use WP_UnitTestCase;

final class OperationsTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcedd';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FC', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	private function create( int $source_id ): array {
		++$this->n;
		$all = array(
			'type'          => 'simple',
			'name'          => 'Ops ' . $source_id,
			'sku'           => 'OPS-' . $source_id,
			'regular_price' => '10.00',
		);
		return $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4Z9' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
					'schema'         => 1,
					'emitting_site'  => self::SOURCE,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array( 'type' => 'user', 'id' => 1 ),
					'type'           => 'product.created',
					'source_id'      => $source_id,
					'product_type'   => 'simple',
					'version'        => 1,
					'changed_fields' => array_keys( $all ),
					'fields'         => $all,
					'field_hashes'   => FieldHasher::hashAll( $all ),
				),
			),
			self::SOURCE
		)[0];
	}

	private function delivery( string $gid ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $gid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	public function test_retry_resets_attempts_and_is_blocked_for_stale_stock(): void {
		$gpid = $this->create( 701 )['gpid'];
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin', attempts = 8, last_error_code = 'SVMP-E1001' WHERE gpid = %s", $gpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$d = $this->delivery( $gpid );

		$r = $this->call( 'POST', '/admin/deliveries/' . $d['delivery_id'] . '/retry' );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( array( 'pending', 0 ), array( $r->get_data()['status'], $r->get_data()['attempts'] ) );
		$this->dispatch();
		$this->assertSame( array( 'succeeded', $d['delivery_id'] ), array( $this->delivery( $gpid )['status'], $this->delivery( $gpid )['delivery_id'] ), 'Same delivery ID.' );

		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin', is_final = 0, last_error_code = 'SVMP-E3401' WHERE gpid = %s", $gpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$r = $this->call( 'POST', '/admin/deliveries/' . $d['delivery_id'] . '/retry' );
		$this->assertSame( array( 409, 'svmp_retry_blocked_stale_stock' ), array( $r->get_status(), $r->get_data()['code'] ) );
	}

	public function test_cancel_closes_the_event_and_replay_reopens_it(): void {
		$e    = $this->create( 711 );
		$gpid = $e['gpid'];
		$d    = $this->delivery( $gpid );
		$r    = $this->call( 'POST', '/admin/deliveries/' . $d['delivery_id'] . '/cancel' );
		$this->assertSame( 'cancelled', $r->get_data()['status'] );
		global $wpdb;
		$event = static fn () => $wpdb->get_row( $wpdb->prepare( "SELECT state, deliveries_open FROM {$wpdb->prefix}svmp_events WHERE event_id = %s", $e['event_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( 'final', '0' ), array_values( $event() ) );

		$this->assertSame( 409, $this->call( 'POST', '/admin/deliveries/' . $d['delivery_id'] . '/cancel' )->get_status(), 'Already final.' );

		$this->assertSame( array( $d['delivery_id'] ), $this->plugin->delivery_ops->replay( $e['event_id'] ) );
		$this->assertSame( array( 'routed', '1' ), array_values( $event() ) );
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'] );
		$this->assertSame( array( 'final', '0' ), array_values( $event() ) );
	}

	public function test_pause_and_resume_a_delivery(): void {
		$gpid = $this->create( 715 )['gpid'];
		$id   = $this->delivery( $gpid )['delivery_id'];
		$this->assertSame( 'paused', $this->call( 'POST', "/admin/deliveries/$id/pause" )->get_data()['status'] );
		$this->dispatch();
		$this->assertSame( 'paused', $this->delivery( $gpid )['status'], 'A paused delivery is not sent.' );
		$this->assertSame( 'pending', $this->call( 'POST', "/admin/deliveries/$id/resume" )->get_data()['status'] );
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'] );
	}

	public function test_lane_routes(): void {
		$r = $this->call( 'GET', '/admin/lanes' );
		$this->assertSame( 200, $r->get_status() );
		$lane = $r->get_data()['lanes'][0];
		$this->assertSame( array( $this->store, 'open', 'managed', 2, 25 ), array( $lane['site_id'], $lane['state'], $lane['preset'], $lane['current']['concurrency'], $lane['current']['batch_size'] ) );

		$r = $this->call( 'PATCH', '/admin/lanes/' . $this->store, array( 'preset' => 'shared' ) );
		$this->assertSame( array( 'shared', 1, 10, 30 ), array( $r->get_data()['preset'], $r->get_data()['current']['concurrency'], $r->get_data()['current']['batch_size'], $r->get_data()['rpm_limit'] ) );
		$r = $this->call( 'PATCH', '/admin/lanes/' . $this->store, array( 'max_batch' => 500 ) );
		$this->assertSame( array( 'custom', 50 ), array( $r->get_data()['preset'], $r->get_data()['max_batch'] ), 'Clamped to the hard cap.' );

		$gpid = $this->create( 721 )['gpid'];
		$this->assertSame( 'paused', $this->call( 'POST', '/admin/lanes/' . $this->store . '/pause' )->get_data()['state'] );
		$this->dispatch();
		$this->assertSame( 'pending', $this->delivery( $gpid )['status'], 'A paused lane sends nothing.' );
		$this->assertSame( 'open', $this->call( 'POST', '/admin/lanes/' . $this->store . '/resume' )->get_data()['state'] );
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'] );

		$this->assertSame( 1, $this->call( 'POST', '/admin/queue/pause-all' )->get_data()['lanes_changed'] );
		$this->assertSame( 1, $this->call( 'POST', '/admin/queue/resume-all' )->get_data()['lanes_changed'] );

		$health = $this->call( 'GET', '/admin/sites/' . $this->store . '/health' )->get_data();
		$this->assertSame( 'apply', $health['recent_requests'][0]['kind'] );
		$this->assertSame( array( 'active', 'custom' ), array( $health['status'], $health['lane']['preset'] ) );

		// Viewers may read but not change lanes.
		$viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $viewer )->add_cap( 'svmp_view' );
		wp_set_current_user( $viewer );
		$this->assertSame( 200, $this->call( 'GET', '/admin/lanes' )->get_status() );
		$this->assertSame( 403, $this->call( 'PATCH', '/admin/lanes/' . $this->store, array( 'preset' => 'vps' ) )->get_status() );
	}

	public function test_performance_settings(): void {
		$r = $this->call(
			'PATCH',
			'/admin/performance',
			array(
				'hub_concurrency'    => 99,
				'apply_batch_budget' => array( 'time_ms' => 60000 ),
				'adaptive'           => false,
			)
		);
		$this->assertSame( array( 32, 25000, false ), array( $r->get_data()['hub_concurrency'], $r->get_data()['apply_batch_budget']['time_ms'], $r->get_data()['adaptive'] ) );
		$this->assertSame( 400, $this->call( 'PATCH', '/admin/performance', array( 'default_preset' => 'nope' ) )->get_status() );
		$this->assertSame( array( 'shared', 'managed', 'vps' ), array_column( $this->call( 'GET', '/admin/performance/presets' )->get_data()['presets'], 'id' ) );

		// Adaptive off: the lane stays at its ceilings.
		$this->create( 731 );
		$this->dispatch();
		$lane = $this->plugin->lanes->get( $this->store );
		$this->assertSame( array( 3, 25 ), array( $lane['concurrency'], $lane['batch_size'] ) );
	}

	public function test_metrics_are_counted_and_sampled(): void {
		$this->create( 741 );
		$this->dispatch();
		$this->plugin->metrics->flush();
		global $wpdb;
		$value = static fn ( string $metric, string $site ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(count_value) FROM {$wpdb->prefix}svmp_metrics_hourly WHERE metric = %s AND site_id = %s", $metric, $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, $value( 'events_received', self::SOURCE ) );
		$this->assertSame( 1, $value( 'deliveries_created', $this->store ) );
		$this->assertSame( 1, $value( 'deliveries_succeeded', $this->store ) );
		$this->assertSame( 1, $value( 'apply_latency_ms', $this->store ) );

		$this->create( 742 );
		$this->assertGreaterThan( 0, ( new MetricsSampler( $this->plugin->metrics ) )->sample() );
		$this->assertSame( 1, $value( 'backlog_open_realtime', $this->store ) );
		$this->assertSame( 1, $value( 'copies_in_sync', $this->store ) );
	}

	public function test_cleanup_follows_retention(): void {
		$old  = $this->create( 751 );
		$new  = $this->create( 752 );
		$this->dispatch();
		global $wpdb;
		$long = gmdate( 'Y-m-d H:i:s', time() - 40 * DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET updated_at = %s WHERE event_id = %s", $long, $old['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_events SET final_at = %s WHERE event_id = %s", $long, $old['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_inbox SET received_at = %s WHERE event_id = %s", gmdate( 'Y-m-d H:i:s', time() - 20 * DAY_IN_SECONDS ), $old['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'svmp_inbox_retention_days', 7 );

		$done = ( new Cleanup( $this->plugin->roles, $this->plugin->clock ) )->run();
		$this->assertSame( 1, $done['svmp_deliveries'] ?? 0 );
		$this->assertSame( 1, $done['svmp_events'] ?? 0 );
		$count = static fn ( string $table, string $event ) => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table} WHERE event_id = %s", $event ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( array( 0, 1 ), array( $count( 'svmp_deliveries', $old['event_id'] ), $count( 'svmp_deliveries', $new['event_id'] ) ) );
		$this->assertSame( 1, $count( 'svmp_inbox', $old['event_id'] ), 'The inbox is kept 30 days whatever the setting.' );
		delete_option( 'svmp_inbox_retention_days' );
	}
}
