<?php
/**
 * Modes and local edits (sync-modes-and-field-rules §3, TC-MODE-*).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Detection\DigestProvider;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Detection\ProductListener;
use Svmpforge\ProductSync\Detection\SnapshotBuilder;
use Svmpforge\ProductSync\Detection\StockListener;
use WC_Product_Simple;
use WP_UnitTestCase;

final class ModesTest extends WP_UnitTestCase {

	use PairedSites;

	/** A source store that only exists on the Hub (its events are sent directly). */
	private const SOURCE = 'site_sourcegg';

	/** A copy store that only exists on the Hub. */
	private const OTHER = 'site_othercc2';

	private const REL = 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FG';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		( new ProductListener( $this->plugin->capture ) )->register();
		( new StockListener( $this->plugin->capture, $this->plugin->outbox ) )->register();
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->relationship( self::REL, self::SOURCE, $this->store );
		global $wpdb;
		foreach ( array( self::SOURCE, self::OTHER ) as $site ) {
			$wpdb->insert( "{$wpdb->prefix}svmp_sites", array( 'site_id' => $site, 'url' => 'https://' . $site . '.example', 'host' => $site . '.example', 'status' => 'active', 'currency' => 'USD', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	private function relationship( string $id, string $source, string $destination ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => $id, 'source_site' => $source, 'destination_site' => $destination, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function configure( string $id, array $changes ): void {
		global $wpdb;
		$wpdb->update( "{$wpdb->prefix}svmp_relationships", $changes, array( 'relationship_id' => $id ), array_fill( 0, count( $changes ), '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function event( string $sender, string $type, int $source_id, int $version, array $changed, array $all, array $extra = array() ): array {
		++$this->n;
		return $this->plugin->intake->accept(
			array(
				$extra + array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4ZD' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
					'schema'         => 1,
					'emitting_site'  => $sender,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array( 'type' => 'user', 'id' => 1 ),
					'type'           => $type,
					'source_id'      => $source_id,
					'product_type'   => 'simple',
					'version'        => $version,
					'base_version'   => max( 0, $version - 1 ),
					'changed_fields' => $changed,
					'fields'         => array_intersect_key( $all, array_flip( $changed ) ),
					'field_hashes'   => FieldHasher::hashAll( $all ),
				),
			),
			$sender
		)[0];
	}

	private static function product( int $id, array $over = array() ): array {
		return $over + array(
			'type'          => 'simple',
			'name'          => 'Mode ' . $id,
			'slug'          => 'mode-' . $id,
			'sku'           => 'MODE-' . $id,
			'regular_price' => '25.00',
			'description'   => 'Source description',
		);
	}

	/** A product of SOURCE, delivered to the store. */
	private function sourceProduct( int $id ): string {
		$all  = self::product( $id );
		$gpid = (string) $this->event( self::SOURCE, 'product.created', $id, 1, array_keys( $all ), $all )['gpid'];
		$this->dispatch();
		return $gpid;
	}

	private function sourceChange( int $id, int $version, array $changes ): void {
		$this->event( self::SOURCE, 'product.updated', $id, $version, array_keys( $changes ), self::product( $id, $changes ) );
		$this->dispatch();
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
	}

	private function push(): int {
		$this->plugin->capture->flush();
		return (int) $this->as( 'node', fn () => $this->plugin->pusher->push() );
	}

	private function copy( string $gpid ): \WC_Product {
		return wc_get_product( (int) $this->plugin->identity->row( $gpid, $this->store )['local_id'] );
	}

	private function outbox( string $where = '1=1' ): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function deliveries( string $where ): array {
		global $wpdb;
		return (array) $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE {$where} ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	public function test_one_way_local_edit_is_drift_until_the_source_changes_it(): void {
		$gpid = $this->sourceProduct( 401 );
		$copy = $this->copy( $gpid );
		$this->assertSame( 'protect_excluded_only', CopyEdits::policy( $copy->get_id() ) );

		// TC-MODE-02: an edit on the copy is recorded, never sent.
		$copy->set_name( 'Edited on the copy' );
		$copy->save();
		$this->assertSame( 0, $this->push() );
		$this->assertSame( 0, $this->outbox(), 'No product event leaves the copy.' );
		$this->assertSame( array( 'name' ), array_keys( CopyEdits::modified( $copy->get_id() ) ) );

		// An edit of a field the source does not send is the store's own data.
		$copy = $this->copy( $gpid );
		$copy->set_menu_order( 7 );
		$copy->save();
		$this->plugin->capture->flush();
		$this->assertSame( array( 'name' ), array_keys( CopyEdits::modified( $copy->get_id() ) ) );

		// A change of another field keeps the local name; the copy still shows the edit.
		$this->sourceChange( 401, 2, array( 'description' => 'Second' ) );
		$copy = $this->copy( $gpid );
		$this->assertSame( 'Edited on the copy', $copy->get_name() );
		$this->assertSame( array( 'name' ), array_keys( CopyEdits::modified( $copy->get_id() ) ) );
		$this->assertSame( 'drift', $this->plugin->identity->row( $gpid, $this->store )['copy_state'] );

		// TC-MODE-03: the source changes the name: overwritten, drift cleared.
		$this->sourceChange( 401, 3, array( 'name' => 'Source name' ) );
		$copy = $this->copy( $gpid );
		$this->assertSame( 'Source name', $copy->get_name() );
		$this->assertSame( array(), CopyEdits::modified( $copy->get_id() ) );
		$this->assertSame( 'in_sync', $this->plugin->identity->row( $gpid, $this->store )['copy_state'] );
	}

	public function test_allow_and_keep_then_reset_to_source(): void {
		$this->configure( self::REL, array( 'local_edit_policy' => 'allow_and_keep' ) );
		$gpid = $this->sourceProduct( 411 );

		// TC-MODE-05: the copy keeps its description through two source changes.
		$copy = $this->copy( $gpid );
		$copy->set_description( 'Marketplace copy' );
		$copy->save();
		$this->push();
		$this->sourceChange( 411, 2, array( 'description' => 'Source v2' ) );
		$this->sourceChange( 411, 3, array( 'description' => 'Source v3', 'regular_price' => '27.00' ) );
		$copy = $this->copy( $gpid );
		$this->assertSame( 'Marketplace copy', $copy->get_description() );
		$this->assertSame( '27.00', $copy->get_regular_price(), 'Other fields still follow the source.' );
		$row = $this->plugin->identity->row( $gpid, $this->store );
		$this->assertSame( array( 'modified', array( 'description' ) ), array( $row['copy_state'], json_decode( (string) $row['modified_fields'], true ) ) );

		// The digest reports the kept field.
		$page = ( new DigestProvider( new SnapshotBuilder() ) )->page( '', 100, 'copy', true );
		$this->assertSame( array( 'description' ), $page['items'][0]['modified_fields'] );

		// TC-MODE-06: reset to source restores the source text and forgets the edit.
		$this->assertTrue( $this->plugin->reconciler->reset( $gpid, $this->store ) );
		$this->dispatch();
		$copy = $this->copy( $gpid );
		$this->assertSame( 'Source v3', $copy->get_description() );
		$this->assertSame( array(), CopyEdits::modified( $copy->get_id() ) );
		$this->assertSame( 'in_sync', $this->plugin->identity->row( $gpid, $this->store )['copy_state'] );
		$this->assertSame( 'succeeded', $this->deliveries( "reason = 'reset'" )[0]['status'] );
	}

	public function test_allow_until_next_change(): void {
		// TC-MODE-07.
		$this->configure( self::REL, array( 'local_edit_policy' => 'allow_until_next_change' ) );
		$gpid = $this->sourceProduct( 421 );
		$copy = $this->copy( $gpid );
		$copy->set_regular_price( '19.00' );
		$copy->save();
		$this->push();
		$this->sourceChange( 421, 2, array( 'name' => 'Renamed' ) );
		$this->assertSame( '19.00', $this->copy( $gpid )->get_regular_price() );
		$this->assertSame( 'modified', $this->plugin->identity->row( $gpid, $this->store )['copy_state'] );
		$this->sourceChange( 421, 3, array( 'regular_price' => '26.00' ) );
		$this->assertSame( '26.00', $this->copy( $gpid )->get_regular_price() );
		$this->assertSame( 'in_sync', $this->plugin->identity->row( $gpid, $this->store )['copy_state'] );
	}

	public function test_two_way_copy_proposes_and_the_returning_version_is_a_no_op(): void {
		$this->configure(
			self::REL,
			array(
				'mode'            => 'two_way',
				'incoming_fields' => '["regular_price"]',
			)
		);
		$gpid = $this->sourceProduct( 431 );
		$copy = $this->copy( $gpid );
		$this->assertSame( array( 'regular_price' ), CopyEdits::incoming( $copy->get_id() ) );

		// TC-MODE-08 (copy side): the edit leaves as a proposal based on the applied version.
		$copy->set_regular_price( '22.00' );
		$copy->set_description( 'Local blurb' );
		$copy->save();
		$this->assertSame( 1, $this->push() );
		$proposal = $this->deliveries( "reason = 'proposal'" );
		$this->assertCount( 1, $proposal );
		$this->assertSame( array( self::SOURCE, 'pending' ), array( $proposal[0]['site_id'], $proposal[0]['status'] ) );
		global $wpdb;
		$event = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_events WHERE event_id = %s", $proposal[0]['event_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array( 'proposal', $this->store, self::SOURCE, '1', '1', '["regular_price"]' ), array( $event['origin'], $event['emitting_site'], $event['source_site'], $event['version'], $event['base_version'], $event['changed_fields'] ) );
		$this->assertSame( array( 'description' ), array_keys( CopyEdits::modified( $copy->get_id() ) ), 'Not incoming: a local edit.' );
		$this->assertSame( 1, (int) $this->plugin->states->get( $gpid )['version'], 'Canonical state waits for the source.' );

		// The source applies it and emits v2 with the same price: on the copy that is a no-op.
		$saves = did_action( 'woocommerce_update_product' );
		$this->sourceChange( 431, 2, array( 'regular_price' => '22.00' ) );
		$this->assertSame( $saves, did_action( 'woocommerce_update_product' ), 'No save hooks on the copy.' );
		$this->assertSame( '22.00', $this->copy( $gpid )->get_regular_price() );
		$this->assertSame( 0, $this->push(), 'No further events (no loop).' );
	}

	public function test_stale_cache_and_non_incoming_fields_are_rejected_as_drift(): void {
		$gpid = $this->sourceProduct( 441 );
		$copy = $this->copy( $gpid );

		// TC-MODE-04: the copy believes name is incoming, the relationship is one-way.
		update_post_meta( $copy->get_id(), CopyEdits::META_INCOMING, '["name"]' );
		$copy->set_name( 'Stale cache edit' );
		$copy->save();
		$this->push();
		global $wpdb;
		$this->assertSame( 'SVMP-E2010', $wpdb->get_var( "SELECT reject_code FROM {$wpdb->prefix}svmp_events WHERE state = 'rejected'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), $this->deliveries( "reason = 'proposal'" ) );
		$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_deliveries WHERE status = 'needs_admin'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$row = $this->plugin->identity->row( $gpid, $this->store );
		$this->assertSame( array( '1', 'drift', array( 'name' ) ), array( $row['drift'], $row['copy_state'], json_decode( (string) $row['drift_fields'], true ) ) );
		$this->assertSame( 'Mode 441', $this->plugin->states->get( $gpid )['fields']['name'], 'The source is unchanged.' );
	}

	public function test_source_applies_a_proposal_and_emits_the_next_version(): void {
		// The store is the source; OTHER holds a two-way copy with prices incoming.
		$this->relationship( 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FH', $this->store, self::OTHER );
		$this->configure(
			'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FH',
			array(
				'mode'            => 'two_way',
				'incoming_fields' => '["regular_price","sale_price"]',
			)
		);
		$p = new WC_Product_Simple();
		$p->set_props(
			array(
				'name'          => 'Outlet jacket',
				'regular_price' => '80.00',
				'sku'           => 'OJ-1',
				'status'        => 'publish',
			)
		);
		$p->save();
		$this->push();
		$gpid = (string) get_post_meta( $p->get_id(), '_svmp_gpid', true );
		$this->assertStringStartsWith( 'gp_', $gpid );
		$this->plugin->identity->upsertCopy( $gpid, self::OTHER, 'product', 9001, array( 'applied_version' => 1 ) );
		$wpdb_before = count( $this->deliveries( "site_id = '" . self::OTHER . "'" ) );

		// TC-MODE-09: a field that is not incoming is refused.
		$name = $this->event( self::OTHER, 'product.updated', 9001, 1, array( 'name' ), array( 'name' => 'Outlet name' ), array( 'gpid' => $gpid ) );
		$this->assertSame( array( 'rejected', 'SVMP-E2010' ), array( $name['result'], $name['svmp_code'] ) );

		// TC-MODE-08 (source side): the price is a proposal; the name in the same event is dropped.
		$r = $this->event(
			self::OTHER,
			'product.updated',
			9001,
			1,
			array( 'regular_price', 'name' ),
			array(
				'regular_price' => '70.00',
				'name'          => 'Outlet name',
			),
			array(
				'gpid'         => $gpid,
				'base_version' => 1,
			)
		);
		$this->assertSame( array( 'accepted', true, array( 'name' ) ), array( $r['result'], $r['proposal'], $r['dropped_fields'] ) );
		$this->dispatch();
		$proposal = $this->deliveries( "reason = 'proposal'" )[0];
		$this->assertSame( 'succeeded', $proposal['status'], (string) $proposal['last_error_message'] );
		$p = wc_get_product( $p->get_id() );
		$this->assertSame( array( '70.00', 'Outlet jacket' ), array( $p->get_regular_price(), $p->get_name() ) );
		$this->assertSame( 'source', get_post_meta( $p->get_id(), '_svmp_role', true ) );

		// The source emits v2 as a normal change: canonical state moves, every copy gets it.
		$this->assertSame( 1, $this->push() );
		$state = $this->plugin->states->get( $gpid );
		$this->assertSame( array( 2, '70.00' ), array( (int) $state['version'], $state['fields']['regular_price'] ) );
		$this->assertCount( $wpdb_before + 1, $this->deliveries( "site_id = '" . self::OTHER . "'" ) );
		global $wpdb;
		$this->assertSame( $this->store, $wpdb->get_var( "SELECT emitting_site FROM {$wpdb->prefix}svmp_events WHERE version = 2 AND origin = 'event'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_edits_to_excluded_fields_are_the_stores_own_data(): void {
		$gpid = $this->sourceProduct( 451 );
		$copy = $this->copy( $gpid );
		// Edited while still synced, then the rules exclude it: the next delivery forgets the edit.
		$copy->set_description( 'Store text' );
		$copy->save();
		$this->plugin->capture->flush();
		$this->assertSame( array( 'description' ), array_keys( CopyEdits::modified( $copy->get_id() ) ) );
		$this->plugin->rules->save( 'site', $this->store, array( 'exclude' => array( 'description' ) ), 0, '', 1 );
		$this->sourceChange( 451, 2, array( 'name' => 'Renamed' ) );
		$copy = $this->copy( $gpid );
		$this->assertSame( array(), CopyEdits::modified( $copy->get_id() ) );

		// Later edits of the excluded field are not recorded at all.
		$copy->set_description( 'More store text' );
		$copy->save();
		$this->plugin->capture->flush();
		$this->assertSame( array(), CopyEdits::modified( $copy->get_id() ) );
		$this->assertSame( 'in_sync', $this->plugin->identity->row( $gpid, $this->store )['copy_state'] );
	}

	private function twoWay( string $policy ): string {
		$this->configure(
			self::REL,
			array(
				'mode'            => 'two_way',
				'incoming_fields' => '["regular_price","menu_order"]',
				'conflict_policy' => $policy,
			)
		);
		return $this->sourceProduct( 461 );
	}

	/** A change made on the store's copy, sent as the store would. */
	private function copyChange( string $gpid, array $fields, int $base, string $at ): array {
		$local = (int) $this->plugin->identity->row( $gpid, $this->store )['local_id'];
		return $this->event( $this->store, 'product.updated', $local, $base, array_keys( $fields ), $fields, array( 'gpid' => $gpid, 'base_version' => $base, 'occurred_at' => $at ) );
	}

	private static function when( int $offset ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', time() + $offset );
	}

	public function test_copy_edit_after_an_unseen_source_edit_is_held_for_review(): void {
		// TC-MODE-12: A changes the price at t, C (the store) at t+5 without having seen it.
		$gpid = $this->twoWay( 'source_wins' );
		$this->event( self::SOURCE, 'product.updated', 461, 2, array( 'regular_price' ), self::product( 461, array( 'regular_price' => '30.00' ) ), array( 'occurred_at' => self::when( -5 ) ) );
		$r = $this->copyChange( $gpid, array( 'regular_price' => '22.00', 'menu_order' => 3 ), 1, self::when( 0 ) );
		$this->assertSame( 'accepted', $r['result'] );
		$this->assertArrayHasKey( 'regular_price', $r['conflicts']['held'] );
		$conflict = $this->plugin->conflicts->find( $r['conflicts']['held']['regular_price'] );
		$this->assertSame( array( 'open', '30.00', '22.00' ), array( $conflict['status'], $conflict['value_a'], $conflict['value_b'] ) );
		// The field not in conflict goes on to the source.
		$proposal = $this->deliveries( "reason = 'proposal'" );
		$this->assertCount( 1, $proposal );
		global $wpdb;
		$this->assertSame( '["menu_order"]', $wpdb->get_var( $wpdb->prepare( "SELECT changed_fields FROM {$wpdb->prefix}svmp_events WHERE event_id = %s", $proposal[0]['event_id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// The admin keeps the copy's price: it is applied on the source as a resolve.
		$out = $this->plugin->conflicts->resolve( $conflict['conflict_id'], 'copy', null, 1 );
		$this->assertNotNull( $out['resolve_delivery_id'] );
		$resolve = $this->deliveries( "delivery_id = '" . $out['resolve_delivery_id'] . "'" )[0];
		$this->assertSame( array( self::SOURCE, 'proposal', 'pending' ), array( $resolve['site_id'], $resolve['reason'], $resolve['status'] ) );
		$this->assertSame( 'resolved', $this->plugin->conflicts->find( $conflict['conflict_id'] )['status'] );
		$this->expectException( \RuntimeException::class );
		$this->plugin->conflicts->resolve( $conflict['conflict_id'], 'source', null, 1 );
	}

	public function test_later_source_edit_wins_over_a_waiting_proposal(): void {
		// TC-MODE-11: C changes the price at t, A at t+5 while the proposal still waits for A.
		$gpid = $this->twoWay( 'source_wins' );
		$r    = $this->copyChange( $gpid, array( 'regular_price' => '22.00' ), 1, self::when( -5 ) );
		$this->assertTrue( $r['proposal'] );
		$this->assertSame( 'pending', $this->deliveries( "reason = 'proposal'" )[0]['status'] );

		$this->sourceChange( 461, 2, array( 'regular_price' => '35.00' ) );
		$this->assertSame( 'cancelled', $this->deliveries( "reason = 'proposal'" )[0]['status'], 'Applying it now would overwrite the newer source price.' );
		$conflict = $this->plugin->conflicts->all( array( 'gpid' => $gpid ) )[0];
		$this->assertSame( array( 'resolved', 'source', '22.00' ), array( $conflict['status'], $conflict['resolution'], $conflict['value_b'] ) );
		$this->assertSame( '35.00', $this->copy( $gpid )->get_regular_price(), 'Every store ends with the source price.' );
	}

	public function test_latest_wins_and_manual(): void {
		$gpid = $this->twoWay( 'latest_wins' );
		$this->event( self::SOURCE, 'product.updated', 461, 2, array( 'regular_price' ), self::product( 461, array( 'regular_price' => '30.00' ) ), array( 'occurred_at' => self::when( -5 ) ) );
		$r = $this->copyChange( $gpid, array( 'regular_price' => '22.00' ), 1, self::when( 0 ) );
		$this->assertTrue( $r['proposal'] );
		$this->assertArrayNotHasKey( 'conflicts', $r, 'The copy is later: it wins, recorded as resolved.' );
		$this->assertCount( 1, $this->deliveries( "reason = 'proposal'" ) );
		$this->assertSame( 'copy', $this->plugin->conflicts->all( array( 'gpid' => $gpid ) )[0]['resolution'] );

		$this->configure( self::REL, array( 'conflict_policy' => 'manual' ) );
		$this->event( self::SOURCE, 'product.updated', 461, 3, array( 'menu_order' ), self::product( 461, array( 'menu_order' => 9 ) ), array( 'occurred_at' => self::when( 0 ) ) );
		$r = $this->copyChange( $gpid, array( 'menu_order' => 4 ), 2, self::when( 0 ) );
		$this->assertArrayHasKey( 'menu_order', $r['conflicts']['held'] );
		$this->assertTrue( $this->plugin->conflicts->dismiss( $r['conflicts']['held']['menu_order'], 1 ) );
		$this->assertSame( 'dismissed', $this->plugin->conflicts->find( $r['conflicts']['held']['menu_order'] )['status'] );
	}

	public function test_a_lagging_copy_edit_outside_the_window_is_not_a_conflict(): void {
		$gpid = $this->twoWay( 'source_wins' );
		$this->event( self::SOURCE, 'product.updated', 461, 2, array( 'regular_price' ), self::product( 461, array( 'regular_price' => '30.00' ) ), array( 'occurred_at' => self::when( -120 ) ) );
		$r = $this->copyChange( $gpid, array( 'regular_price' => '22.00' ), 1, self::when( 0 ) );
		$this->assertArrayNotHasKey( 'conflicts', $r );
		$this->assertSame( array(), $this->plugin->conflicts->all( array( 'gpid' => $gpid ) ) );
	}

	public function test_incoming_prices_are_dropped_under_a_price_rule(): void {
		$this->plugin->rules->save( 'relationship', self::REL, array( 'fields' => array( 'regular_price' => array( 'price_rule' => array( 'multiplier' => '1.10', 'currency_guard' => false ) ) ) ), 0, '', 1 );
		$gpid = $this->twoWay( 'source_wins' );
		$r    = $this->copyChange( $gpid, array( 'regular_price' => '22.00' ), 1, self::when( 0 ) );
		$this->assertSame( array( 'rejected', 'SVMP-E2010' ), array( $r['result'], $r['svmp_code'] ) );
	}

	public function test_deletions_wait_for_approval_under_ask(): void {
		$this->plugin->rules->save( 'site', $this->store, array( 'deletion_policy' => 'ask' ), 0, '', 1 );
		$gpid  = $this->sourceProduct( 471 );
		$local = $this->copy( $gpid )->get_id();
		$this->event( self::SOURCE, 'product.deleted', 471, 2, array(), array(), array( 'gpid' => $gpid ) );
		$this->dispatch();
		$d = $this->deliveries( "type = 'product.deleted'" )[0];
		$this->assertSame( 'awaiting_approval', $d['status'] );
		$this->assertNotFalse( get_post_status( $local ), 'Nothing deleted yet.' );

		$out = $this->plugin->delivery_ops->approve( $this->plugin->delivery_ops->find( array( $d['delivery_id'] ) ) );
		$this->assertSame( array( $d['delivery_id'] ), $out['approved'] );
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->deliveries( "type = 'product.deleted'" )[0]['status'] );
		$this->assertFalse( get_post_status( $local ) );
		$this->assertNull( $this->plugin->identity->row( $gpid, $this->store ), 'The Hub forgets the deleted copy.' );
	}

	public function test_relationship_preview_counts(): void {
		$this->configure( self::REL, array( 'local_edit_policy' => 'allow_and_keep' ) );
		$gpid = $this->sourceProduct( 481 );
		$copy = $this->copy( $gpid );
		$copy->set_description( 'Kept here' );
		$copy->save();
		$this->push();
		$this->sourceChange( 481, 2, array( 'name' => 'Renamed' ) );
		$rel     = $this->plugin->relationships->find( self::REL );
		$preview = new \Svmpforge\ProductSync\Hub\Relationships\ImpactPreview();
		$patch   = array( 'local_edit_policy' => 'protect_excluded_only' );
		// TC-MODE-19: the confirmation names the copies with locally kept values.
		$this->assertTrue( $preview->risky( $rel, $patch ) );
		$effects = $preview->relationship( $rel, $patch );
		$this->assertSame( array( 1, 1, 1 ), array( $effects['linked_copies'], $effects['copies_with_local_edits'], $effects['local_values_released'] ) );
		$this->assertFalse( $preview->risky( $rel, array( 'conflict_policy' => 'manual' ) ) );
	}

	public function test_relationships_refuse_fields_that_cannot_come_back(): void {
		foreach ( array( 'categories', 'image', 'attributes', 'stock_status', 'upsell_ids' ) as $field ) {
			try {
				$this->plugin->relationships->update( self::REL, array( 'mode' => 'two_way', 'incoming_fields' => array( $field ) ), 1, 1 );
				$this->fail( $field . ' accepted.' );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertStringContainsString( $field, $e->getMessage() );
			}
		}
		$rel = $this->plugin->relationships->update( self::REL, array( 'mode' => 'two_way', 'incoming_fields' => array( 'regular_price' ) ), 1, 1 );
		$this->assertSame( '["regular_price"]', $rel['incoming_fields'] );
	}
}
