<?php
/**
 * Sync queue and Failures admin routes: list, tabs, search, bulk actions, failure advice, retry
 * all, pausing every website, and linking an unlinked SKU holder.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use WP_UnitTestCase;

final class QueueTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourceqq';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8QQ', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		delete_option( LaneRepository::PAUSE_ALL );
		$this->tearDownSites();
		parent::tear_down();
	}

	private function create( int $source_id, string $name, string $sku ): array {
		++$this->n;
		$all = array(
			'type'          => 'simple',
			'name'          => $name,
			'sku'           => $sku,
			'regular_price' => '12.00',
		);
		return $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4Q9' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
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

	public function test_queue_lists_changes_with_tabs_search_and_lanes(): void {
		$a = $this->create( 801, 'Queue alpha jacket', 'QUE-A1' );
		$b = $this->create( 802, 'Queue beta boots', 'QUE-B1' );

		$r = $this->call( 'GET', '/admin/queue' );
		$this->assertSame( 200, $r->get_status() );
		$data = $r->get_data();
		$this->assertSame( 2, $data['counts']['pend'] );
		$this->assertSame( 2, $data['counts']['all'] );
		$names = array_column( $data['items'], 'name' );
		sort( $names );
		$this->assertSame( array( 'Queue alpha jacket', 'Queue beta boots' ), $names );
		$item = $data['items'][0];
		$this->assertSame( array( 'pending', 'product.created', $this->store, 'simple' ), array( $item['status'], $item['event_type'], $item['dest_site'], $item['product_type'] ) );
		$this->assertContains( $item['source_id'], array( 801, 802 ) );
		$this->assertGreaterThanOrEqual( 1, (int) $item['position'], 'A pending change knows its place in the lane.' );
		$lane = array_values( array_filter( $data['lanes'], fn ( $l ) => $l['site_id'] === $this->store ) )[0];
		$this->assertSame( array( 'open', 2, 0 ), array( $lane['state'], $lane['queued'], $lane['running'] ) );
		$this->assertSame( 2, $data['open'] );

		$this->assertSame( array( 'Queue alpha jacket' ), array_column( $this->call( 'GET', '/admin/queue?q=alpha' )->get_data()['items'], 'name' ), 'By name.' );
		$this->assertSame( array( 'Queue beta boots' ), array_column( $this->call( 'GET', '/admin/queue?q=QUE-B' )->get_data()['items'], 'name' ), 'By SKU prefix.' );
		$this->assertSame( array( $a['gpid'] ), array_column( $this->call( 'GET', '/admin/queue?q=' . strtolower( $a['event_id'] ) )->get_data()['items'], 'gpid' ), 'By event ID, in any case.' );
		$this->assertSame( array( $b['gpid'] ), array_column( $this->call( 'GET', '/admin/queue?q=802' )->get_data()['items'], 'gpid' ), 'By source product ID.' );
		$this->assertSame( 0, $this->call( 'GET', '/admin/queue?q=nothing-like-this' )->get_data()['total'] );

		$this->dispatch();
		$ok = $this->call( 'GET', '/admin/queue?tab=ok&orderby=product&order=asc' )->get_data();
		$this->assertSame( 2, $ok['total'] );
		$this->assertSame( array( 'Queue alpha jacket', 'Queue beta boots' ), array_column( $ok['items'], 'name' ) );
		$this->assertGreaterThan( 0, $ok['items'][0]['local_id'] );
		$this->assertSame( 0, $this->call( 'GET', '/admin/queue?tab=pend' )->get_data()['total'] );
	}

	public function test_bulk_actions(): void {
		$a  = $this->create( 811, 'Bulk one', 'BLK-1' );
		$b  = $this->create( 812, 'Bulk two', 'BLK-2' );
		$ia = $this->delivery( $a['gpid'] )['delivery_id'];
		$ib = $this->delivery( $b['gpid'] )['delivery_id'];

		$out = $this->call( 'POST', '/admin/queue/bulk', array( 'action' => 'pause', 'delivery_ids' => array( $ia, $ib ) ) )->get_data();
		$this->assertSame( array( 2, 0 ), array( $out['done'], $out['skipped'] ) );
		$this->assertSame( 2, $this->call( 'GET', '/admin/queue?tab=paus' )->get_data()['total'] );
		$this->dispatch();
		$this->assertSame( 'paused', $this->delivery( $a['gpid'] )['status'] );

		$this->call( 'POST', '/admin/queue/bulk', array( 'action' => 'resume', 'delivery_ids' => array( $ia ) ) );
		$out = $this->call( 'POST', '/admin/queue/bulk', array( 'action' => 'cancel', 'delivery_ids' => array( $ib ) ) )->get_data();
		$this->assertSame( 1, $out['done'] );
		$this->dispatch();
		$this->assertSame( array( 'succeeded', 'cancelled' ), array( $this->delivery( $a['gpid'] )['status'], $this->delivery( $b['gpid'] )['status'] ) );

		$out = $this->call( 'POST', '/admin/queue/bulk', array( 'action' => 'retry', 'delivery_ids' => array( $ia, $ib ) ) )->get_data();
		$this->assertSame( array( 1, 1 ), array( $out['done'], $out['skipped'] ), 'A succeeded change is not retried; a cancelled one is.' );

		$out = $this->call( 'POST', '/admin/queue/bulk', array( 'action' => 'resync', 'delivery_ids' => array( $ia ) ) )->get_data();
		$this->assertSame( 1, $out['done'] );
		$reset = $this->delivery( $a['gpid'] );
		$this->assertSame( array( 'pending', 'reset' ), array( $reset['status'], $reset['reason'] ) );

		$this->assertSame( 400, $this->call( 'POST', '/admin/queue/bulk', array( 'action' => 'explode', 'delivery_ids' => array( $ia ) ) )->get_status() );
		$viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $viewer )->add_cap( 'svmp_view' );
		wp_set_current_user( $viewer );
		$this->assertSame( 200, $this->call( 'GET', '/admin/queue' )->get_status() );
		$this->assertSame( 403, $this->call( 'POST', '/admin/queue/bulk', array( 'action' => 'retry', 'delivery_ids' => array( $ia ) ) )->get_status() );
	}

	public function test_failures_summary_advice_and_retry_all(): void {
		$temp  = $this->create( 821, 'Failing tent', 'FAIL-T' );
		$admin = $this->create( 822, 'Taxed lamp', 'FAIL-L' );
		global $wpdb;
		$later = gmdate( 'Y-m-d H:i:s', time() + 600 );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'retry_scheduled', attempts = 3, next_attempt_at = %s, last_error_code = 'SVMP-E1001', last_http_status = 503, last_error_message = 'Service Unavailable' WHERE gpid = %s", $later, $temp['gpid'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin', attempts = 1, last_error_code = 'SVMP-E3104', last_http_status = 422, last_error_message = 'Tax class reduced-rate does not exist here.' WHERE gpid = %s", $admin['gpid'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$f = $this->call( 'GET', '/admin/failures' )->get_data();
		$this->assertSame( array( 2, 1, 1, 0 ), array( $f['counts']['all'], $f['counts']['temp'], $f['counts']['admin'], $f['counts']['part'] ) );
		$this->assertSame( array( 1, 1, 1 ), array( $f['summary']['retrying'], $f['summary']['needs_admin'], $f['websites'] ) );
		$this->assertEqualsCanonicalizing( array( 'unavail', 'invalid' ), array_column( $f['categories'], 'id' ) );
		$this->assertSame( 1, $f['eligible']['total'] );
		$this->assertSame( 15300, $f['summary']['horizon_s'], '8 attempts back off over about 4 h 15 min.' );

		$only = $this->call( 'GET', '/admin/failures?kind=admin' )->get_data();
		$this->assertSame( array( 'Taxed lamp' ), array_column( $only['items'], 'name' ) );
		$this->assertSame( 'invalid', $only['items'][0]['category'] );
		$this->assertSame( array( 'Failing tent' ), array_column( $this->call( 'GET', '/admin/failures?category=unavail' )->get_data()['items'], 'name' ) );
		$this->assertSame( 2, $this->call( 'GET', '/admin/failures?job=live' )->get_data()['matching'] );

		$id     = $this->delivery( $admin['gpid'] )['delivery_id'];
		$detail = $this->call( 'GET', '/admin/queue/' . $id )->get_data();
		$this->assertSame( array( 'admin', 'invalid', 'relationships' ), array( $detail['kind'], $detail['category'], $detail['advice']['fix']['route'] ) );
		$this->assertStringContainsString( 'tax class', $detail['advice']['text'] );
		$this->assertSame( 404, $this->call( 'GET', '/admin/queue/dlv_01JAB3K2N4P6R8T0V2X4Z9ZZZZ' )->get_status() );

		$done = $this->call( 'POST', '/admin/failures/retry-all' )->get_data();
		$this->assertSame( 1, $done['retried'] );
		$this->assertSame( array( 'pending', 'needs_admin' ), array( $this->delivery( $temp['gpid'] )['status'], $this->delivery( $admin['gpid'] )['status'] ), 'Only temporary failures are retried.' );
	}

	public function test_pausing_everything_keeps_recovered_lanes_paused_until_resumed(): void {
		$this->create( 831, 'Paused hat', 'PAU-1' );
		$r = $this->call( 'POST', '/admin/queue/pause-all', array( 'reason' => 'Maintenance window' ) );
		$this->assertSame( 1, $r->get_data()['lanes_changed'] );
		$q = $this->call( 'GET', '/admin/queue' )->get_data();
		$this->assertSame( 'Maintenance window', $q['paused_all']['reason'] );
		$this->assertSame( 'paused', $q['items'][0]['lane']['state'] );
		$this->dispatch();
		$this->assertSame( 0, $this->call( 'GET', '/admin/queue?tab=ok' )->get_data()['total'], 'Nothing is sent while paused.' );

		// A lane that recovers from a hold while everything is paused waits for the resume.
		$this->plugin->lanes->setState( $this->store, 'held', 'circuit_open' );
		$this->plugin->health->reopen( $this->store );
		$this->assertSame( array( 'paused', 'pause_all' ), array( $this->plugin->lanes->get( $this->store )['state'], $this->plugin->lanes->get( $this->store )['hold_reason'] ) );

		$this->assertSame( 1, $this->call( 'POST', '/admin/queue/resume-all' )->get_data()['lanes_changed'] );
		$this->assertNull( $this->call( 'GET', '/admin/queue' )->get_data()['paused_all'] );
		$this->dispatch();
		$this->assertSame( 1, $this->call( 'GET', '/admin/queue?tab=ok' )->get_data()['total'] );

		// A website paused on its own stays paused after "resume all".
		$this->call( 'POST', '/admin/lanes/' . $this->store . '/pause' );
		$this->call( 'POST', '/admin/queue/pause-all' );
		$this->call( 'POST', '/admin/queue/resume-all' );
		$this->assertSame( 'paused', $this->plugin->lanes->get( $this->store )['state'] );
		global $wpdb;
		$this->assertSame( 'Maintenance window', json_decode( (string) $wpdb->get_var( "SELECT context FROM {$wpdb->prefix}svmp_audit_log WHERE action = 'queue.pause_all' ORDER BY id LIMIT 1" ), true )['reason'] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_sku_held_by_an_unlinked_product_is_named_and_can_be_linked(): void {
		$local = new \WC_Product_Simple();
		$local->set_props(
			array(
				'name'          => 'Local lantern',
				'sku'           => 'LINK-ME',
				'regular_price' => '3.00',
			)
		);
		$holder = $local->save();
		delete_post_meta( $holder, DurableCapture::META_GPID );
		delete_post_meta( $holder, DurableCapture::META_ROLE );

		$e = $this->create( 841, 'Network lantern', 'LINK-ME' );
		$f = $this->create( 842, 'Network candle', 'LINK-OK' );
		$this->dispatch();
		$d = $this->delivery( $e['gpid'] );
		$this->assertSame( array( 'needs_admin', 'SVMP-E3001' ), array( $d['status'], $d['last_error_code'] ) );
		$this->assertStringContainsString( '(product #' . $holder . ')', $d['last_error_message'] );
		$this->assertSame( 'succeeded', $this->delivery( $f['gpid'] )['status'] );

		$detail = $this->call( 'GET', '/admin/queue/' . $d['delivery_id'] )->get_data();
		$this->assertSame( array( 'sku', 'link', $holder ), array( $detail['category'], $detail['advice']['fix']['action'], $detail['holder_id'] ) );
		$failed = array_values( array_filter( $detail['history'], static fn ( $h ) => 'SVMP-E3001' === $h['code'] ) );
		$this->assertCount( 1, $failed, 'The item failure is in its own history, batched or not.' );

		$linked = $this->as( 'hub', fn () => $this->call( 'POST', '/admin/failures/' . $d['delivery_id'] . '/link' ) );
		$this->assertSame( 200, $linked->get_status(), (string) wp_json_encode( $linked->get_data() ) );
		$this->assertSame( array( true, $holder, true ), array( $linked->get_data()['linked'], $linked->get_data()['local_id'], $linked->get_data()['retried'] ) );
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $e['gpid'] )['status'] );
		$this->assertSame( 'Network lantern', wc_get_product( $holder )->get_name(), 'The existing product became the copy and was updated.' );
		$this->assertSame( $e['gpid'], get_post_meta( $holder, DurableCapture::META_GPID, true ) );

		$this->assertSame( 409, $this->call( 'POST', '/admin/failures/' . $this->delivery( $f['gpid'] )['delivery_id'] . '/link' )->get_status(), 'Only a SKU conflict can be linked.' );
	}
}
