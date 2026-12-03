<?php
/**
 * Store → Hub: outbox push, intake, identity, canonical state, routing and self-healing over the
 * real REST stack (roadmap Phase 5 acceptance).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\ProductListener;
use Svmpforge\ProductSync\Detection\StockListener;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

final class IntakeFlowTest extends WP_UnitTestCase {

	use PairedSites;

	private string $store;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		( new ProductListener( $this->plugin->capture ) )->register();
		( new StockListener( $this->plugin->capture, $this->plugin->outbox ) )->register();
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * Build pending events and push them as the store.
	 */
	private function push(): int {
		$this->plugin->capture->flush();
		return (int) $this->as( 'node', fn () => $this->plugin->pusher->push() );
	}

	private function product( string $price = '40.00' ): WC_Product_Simple {
		$p = new WC_Product_Simple();
		$p->set_props(
			array(
				'name'           => 'Linen shirt',
				'regular_price'  => $price,
				'sku'            => 'LS-' . wp_generate_password( 6, false ),
				'manage_stock'   => true,
				'stock_quantity' => 10,
				'status'         => 'publish',
			)
		);
		$p->save();
		return $p;
	}

	private function rowsIn( string $table, string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_{$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function addRelationship( string $destination ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prefix . 'svmp_relationships',
			array(
				'relationship_id'  => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8F9',
				'source_site'      => $this->store,
				'destination_site' => $destination,
				'status'           => 'active',
				'created_at'       => $now,
				'updated_at'       => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	public function test_new_product_gets_a_gpid_and_canonical_state(): void {
		$p = $this->product();
		$this->assertSame( 1, $this->push() );

		$gpid = (string) get_post_meta( $p->get_id(), DurableCapture::META_GPID, true );
		$this->assertMatchesRegularExpression( '/^gp_[0-9A-Z]{26}$/', $gpid, 'The store stored the GPID the Hub assigned.' );
		$this->assertSame( 1, $this->rowsIn( 'local_map', "gid = '{$gpid}' AND role = 'source'" ) );

		$map = $this->plugin->identity->source( $gpid );
		$this->assertSame( $this->store, $map['site_id'] );
		$this->assertSame( $p->get_id(), (int) $map['local_id'] );

		$state = $this->plugin->states->get( $gpid );
		$this->assertSame( 1, $state['version'] );
		$this->assertSame( '40.00', $state['fields']['regular_price'] );
		$this->assertFalse( $state['needs_snapshot'], 'The merged state matches the store hashes.' );
		$this->assertSame( 0, $this->rowsIn( 'deliveries' ), 'No relationship, no delivery (routing = active relationships).' );
		$this->assertSame( 1, $this->rowsIn( 'events', "state = 'final' AND gpid = '{$gpid}'" ) );
		$this->assertSame( 1, $this->rowsIn( 'outbox', "status = 'sent'" ) );
	}

	public function test_delta_updates_state_and_creates_deliveries_along_relationships(): void {
		$p = $this->product();
		$this->push();
		$this->addRelationship( 'site_destaaaa' );

		$p->set_regular_price( '49.00' );
		$p->save();
		$this->push();

		$gpid  = (string) get_post_meta( $p->get_id(), DurableCapture::META_GPID, true );
		$state = $this->plugin->states->get( $gpid );
		$this->assertSame( 2, $state['version'] );
		$this->assertSame( '49.00', $state['fields']['regular_price'] );
		$this->assertSame( 2, $state['field_versions']['regular_price'] );
		$this->assertSame( 1, $state['field_versions']['name'] );
		$this->assertFalse( $state['needs_snapshot'] );

		$this->assertSame( 1, $this->rowsIn( 'deliveries', "site_id = 'site_destaaaa' AND status = 'pending' AND gpid = '{$gpid}' AND version = 2" ) );
		$this->assertSame( 0, $this->rowsIn( 'deliveries', "site_id = '{$this->store}'" ), 'Never routed back to the sender.' );
	}

	public function test_variations_get_gvids_under_their_parent(): void {
		$parent = new WC_Product_Variable();
		$parent->set_name( 'Tee' );
		$parent->save();
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '15.00' );
		$variation->save();
		$this->push();

		$gpid = (string) get_post_meta( $parent->get_id(), DurableCapture::META_GPID, true );
		$gvid = (string) get_post_meta( $variation->get_id(), DurableCapture::META_GPID, true );
		$this->assertStringStartsWith( 'gp_', $gpid );
		$this->assertStringStartsWith( 'gv_', $gvid );
		$this->assertSame( $gpid, $this->plugin->identity->source( $gvid )['parent_gpid'] );
		$this->assertSame( '15.00', $this->plugin->states->get( $gvid )['fields']['regular_price'] );
	}

	public function test_stock_deltas_get_a_sequence_and_reach_the_destinations(): void {
		$p = $this->product();
		$this->push();
		$this->addRelationship( 'site_destaaaa' );

		wc_update_product_stock( $p, 2, 'decrease' );
		wc_update_product_stock( $p, 1, 'decrease' );
		$this->push();

		global $wpdb;
		$gpid = (string) get_post_meta( $p->get_id(), DurableCapture::META_GPID, true );
		$seqs = array_map( 'intval', $wpdb->get_col( "SELECT stock_seq FROM {$wpdb->prefix}svmp_events WHERE stock_target = '{$gpid}' ORDER BY stock_seq" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$this->assertSame( array( 1, 2 ), $seqs );
		$this->assertSame( '2', get_post_meta( $p->get_id(), DurableCapture::META_SEQ, true ), 'The store knows its last sequence.' );
		$this->assertSame( 2, $this->rowsIn( 'deliveries', "site_id = 'site_destaaaa' AND stock_target = '{$gpid}'" ) );
	}

	public function test_resending_an_event_is_a_duplicate(): void {
		$p = $this->product();
		$this->push();
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_outbox SET status = 'ready'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$this->assertSame( 1, $this->push() );
		$this->assertSame( 1, $this->rowsIn( 'events' ), 'Stored once.' );
		$this->assertSame( (string) get_post_meta( $p->get_id(), DurableCapture::META_GPID, true ), $this->plugin->identity->find( $this->store, 'product', $p->get_id() ) );
	}

	public function test_self_healing_after_lost_history(): void {
		$p = $this->product();
		$this->push();
		$gpid = (string) get_post_meta( $p->get_id(), DurableCapture::META_GPID, true );

		// The Hub's copy goes wrong (lost event, manual DB edit): the next delta exposes it.
		$state = $this->plugin->states->get( $gpid );
		$state['fields']['description'] = 'Corrupted';
		$this->plugin->states->save( $gpid, '', $this->store, 'simple', 1, $state['fields'], $state['field_versions'], $state['field_changed'], $state['field_hashes'], false );

		$p->set_regular_price( '45.00' );
		$p->save();
		$this->push();
		$this->assertTrue( $this->plugin->states->get( $gpid )['needs_snapshot'] );

		$this->assertTrue( $this->as( 'hub', fn () => $this->plugin->healer->heal( $gpid ) ) );
		$healed = $this->plugin->states->get( $gpid );
		$this->assertFalse( $healed['needs_snapshot'] );
		$this->assertSame( '', $healed['fields']['description'] );
		$this->assertSame( '45.00', $healed['fields']['regular_price'] );
	}

	public function test_sender_must_match_and_copies_cannot_write_back(): void {
		$intake = $this->plugin->intake;
		$event  = array(
			'event_id'      => 'evt_01JAB3K2N4P6R8T0V2X4Z6B8CD',
			'type'          => 'product.updated',
			'schema'        => 1,
			'emitting_site' => 'site_otheraaa',
			'source_id'     => 5,
			'version'       => 1,
			'fields'        => array( 'name' => 'x' ),
		);
		$this->assertSame( 'SVMP-E2006', $intake->accept( array( $event ), $this->store )[0]['svmp_code'] );

		// The store holds product 5 as a copy of another store's product.
		$source = $this->plugin->identity->assign( 'site_sourceaa', 'product', 900, '', 'simple' )['gid'];
		global $wpdb;
		$wpdb->insert( "{$wpdb->prefix}svmp_map", array( 'gpid' => $source, 'kind' => 'product', 'site_id' => $this->store, 'local_id' => 5, 'role' => 'copy', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( '%s', '%s', '%s', '%d', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$event['emitting_site'] = $this->store;
		$event['event_id']      = 'evt_01JAB3K2N4P6R8T0V2X4Z6B8CE';
		$result                 = $intake->accept( array( $event ), $this->store )[0];
		$this->assertSame( 'rejected', $result['result'] );
		$this->assertSame( 'SVMP-E2010', $result['svmp_code'] );
		$this->assertSame( array(), $result['dropped_fields'] );
	}

	public function test_batches_over_twenty_events_are_refused(): void {
		$events = array();
		for ( $i = 0; $i < 21; $i++ ) {
			$events[] = array( 'event_id' => 'evt_' . str_repeat( 'A', 25 ) . chr( 65 + $i ) );
		}
		$key      = $this->plugin->node_credentials->currentKey();
		$response = $this->as( 'node', fn () => $this->plugin->signed_client->send( $key, $this->store, 'POST', rest_url(), '/svmp/v1/hub/events', array(), array( 'events' => $events ), 10 ) );
		$this->assertSame( 413, $response->status );
	}

	public function test_nothing_is_lost_while_the_hub_is_down(): void {
		$p = $this->product();
		$this->plugin->capture->flush();

		// Hub unreachable: every request fails at the transport level.
		$down = static fn () => new \WP_Error( 'http_request_failed', 'Connection refused' );
		add_filter( 'pre_http_request', $down, 1 );
		$this->assertSame( 0, $this->as( 'node', fn () => $this->plugin->pusher->push() ) );
		remove_filter( 'pre_http_request', $down, 1 );

		global $wpdb;
		$row = $wpdb->get_row( "SELECT status, attempts, next_attempt_at, result_code FROM {$wpdb->prefix}svmp_outbox", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'ready', $row['status'] );
		$this->assertSame( '1', $row['attempts'] );
		$this->assertSame( 'SVMP-E1003', $row['result_code'] );
		$this->assertGreaterThan( gmdate( 'Y-m-d H:i:s' ), $row['next_attempt_at'], 'Backed off, not hammering the Hub.' );

		// More changes pile up while the Hub is away; none are lost.
		wc_update_product_stock( $p, 1, 'decrease' );

		// Hub back; the backoff has elapsed.
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_outbox SET next_attempt_at = NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 2, $this->push() );
		$this->assertSame( 2, $this->rowsIn( 'outbox', "status = 'sent'" ) );
		$this->assertSame( 2, $this->rowsIn( 'events' ) );
	}

	public function test_the_hub_rechecks_event_size(): void {
		$event  = array(
			'event_id'      => 'evt_01JAB3K2N4P6R8T0V2X4Z6B8CF',
			'type'          => 'product.updated',
			'schema'        => 1,
			'emitting_site' => $this->store,
			'source_id'     => 77,
			'version'       => 1,
			'fields'        => array( 'description' => base64_encode( random_bytes( 1100000 ) ) ),
		);
		$result = $this->plugin->intake->accept( array( $event ), $this->store )[0];
		$this->assertSame( 'SVMP-E3106', $result['svmp_code'] );
	}
}
