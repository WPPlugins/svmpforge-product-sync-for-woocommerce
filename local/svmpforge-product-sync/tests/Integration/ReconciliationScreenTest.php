<?php
/**
 * Reconciliation screen routes: findings per kind and store, repairs, ignoring, and runs that only
 * check or also repair.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\Reconciler;
use WP_UnitTestCase;

final class ReconciliationScreenTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcerr';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8RR', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		foreach ( array( Reconciler::RUNS_OPTION, Reconciler::STOCK_OPTION, Reconciler::IGNORED_OPTION ) as $option ) {
			delete_option( $option );
		}
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * A product from the source store; returns its GPID.
	 *
	 * @param int $source_id Source product.
	 */
	private function create( int $source_id ): string {
		++$this->n;
		$all = array(
			'type'          => 'simple',
			'name'          => 'Screen ' . $source_id,
			'sku'           => 'SCR-' . $source_id,
			'regular_price' => '10.00',
		);
		return (string) $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4RS' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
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
		)[0]['gpid'];
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	/**
	 * Change a copy's map row.
	 *
	 * @param string               $gpid    Product.
	 * @param array<string, mixed> $columns Columns.
	 */
	private function mark( string $gpid, array $columns ): void {
		$this->plugin->identity->touch( $gpid, $this->store, $columns );
	}

	public function test_findings_per_kind_with_repairs_and_ignoring(): void {
		$outdated = $this->create( 701 );
		$missing  = $this->create( 702 );
		$drift    = $this->create( 703 );
		$this->dispatch();
		$look = $this->create( 704 );

		$this->mark( $outdated, array( 'applied_version' => 0 ) );
		$this->mark( $missing, array( 'copy_state' => 'missing' ) );
		$this->mark(
			$drift,
			array(
				'drift'        => 1,
				'drift_fields' => '["name"]',
				'copy_state'   => 'drift',
			)
		);
		update_option(
			Reconciler::STOCK_OPTION,
			array(
				$this->store => array(
					$drift => array(
						'expected' => 5,
						'actual'   => 3,
						'queued'   => false,
						'at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
					),
				),
			)
		);
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin', last_error_code = 'SVMP-E3001', last_error_message = %s WHERE gpid = %s", 'A product with this SKU exists already (product #77).', $look ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$data = $this->call( 'GET', '/admin/reconcile' )->get_data();
		$this->assertSame(
			array(
				'missing'   => 1,
				'outdated'  => 1,
				'drift'     => 1,
				'stock'     => 1,
				'lookalike' => 1,
				'all'       => 5,
			),
			$data['counts']
		);
		$store = $data['stores'][0];
		$this->assertSame( array( $this->store, 3, 0 ), array( $store['site_id'], $store['expected'], $store['current'] ), 'Three copies, each with a finding.' );
		$this->assertSame( 0, $data['summary']['match'] );
		$byKind = array_column( $data['items'], null, 'kind' );
		$this->assertSame( array( 'version' => 1 ), $byKind['outdated']['expected'] );
		$this->assertSame( 'send', $byKind['outdated']['fix'] );
		$this->assertSame( array( 'name' ), $byKind['drift']['actual']['fields'] );
		$this->assertSame( array( 5, 3 ), array( $byKind['stock']['expected']['stock'], $byKind['stock']['actual']['stock'] ) );
		$this->assertSame( array( 77, 'link' ), array( $byKind['lookalike']['actual']['holder_id'], $byKind['lookalike']['fix'] ) );
		$this->assertSame( array( 'missing' ), array_column( $this->call( 'GET', '/admin/reconcile?view=missing' )->get_data()['items'], 'kind' ) );

		// Repair the missing copy: every synced field is sent again, which recreates it.
		$fix = $this->call(
			'POST',
			'/admin/reconcile/fix',
			array(
				'action' => 'send',
				'items'  => array(
					array(
						'kind'    => 'missing',
						'gid'     => $missing,
						'site_id' => $this->store,
					),
				),
			)
		)->get_data();
		$this->assertSame( 1, $fix['done'] );
		$this->assertSame( 'reset', $wpdb->get_var( $wpdb->prepare( "SELECT reason FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $missing ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Ignore the lookalike, accept the drifted value.
		foreach ( array( array( 'lookalike', $look ), array( 'drift', $drift ) ) as $pair ) {
			$this->call(
				'POST',
				'/admin/reconcile/fix',
				array(
					'action' => 'ignore',
					'items'  => array(
						array(
							'kind'    => $pair[0],
							'gid'     => $pair[1],
							'site_id' => $this->store,
						),
					),
				)
			);
		}
		$after = $this->call( 'GET', '/admin/reconcile' )->get_data();
		$this->assertSame( array( 0, 0 ), array( $after['counts']['lookalike'], $after['counts']['drift'] ) );
		$this->assertSame( 0, $after['stores'][0]['lookalike'], 'Ignored findings leave the counts too.' );
		$this->assertSame( '0', $this->plugin->identity->row( $drift, $this->store )['drift'] );

		$this->assertSame( 400, $this->call( 'POST', '/admin/reconcile/fix', array( 'action' => 'delete' ) )->get_status() );
	}

	public function test_a_check_only_run_records_what_it_finds_and_repairs_nothing(): void {
		$gpid = $this->create( 711 );
		$this->dispatch();
		// Version 2 reaches the Hub but its delivery is lost, so the store stays at version 1.
		$all = array(
			'type'          => 'simple',
			'name'          => 'Screen 711',
			'sku'           => 'SCR-711',
			'regular_price' => '15.00',
		);
		$e   = $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4RSZZZZ',
					'schema'         => 1,
					'emitting_site'  => self::SOURCE,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array( 'type' => 'user', 'id' => 1 ),
					'type'           => 'product.updated',
					'source_id'      => 711,
					'product_type'   => 'simple',
					'version'        => 2,
					'changed_fields' => array( 'regular_price' ),
					'fields'         => array( 'regular_price' => '15.00' ),
					'field_hashes'   => FieldHasher::hashAll( $all ),
				),
			),
			self::SOURCE
		)[0];
		$this->plugin->delivery_ops->cancel( $this->plugin->delivery_ops->find( array(), array( 'event_id' => $e['event_id'] ) ) );
		$this->mark( $gpid, array( 'applied_version' => 2 ) );

		$run = $this->call( 'POST', '/admin/reconcile/run', array( 'repair' => false ) );
		$this->assertSame( 202, $run->get_status() );
		$this->assertCount( 1, $run->get_data()['jobs'] );
		$this->assertSame( 409, $this->call( 'POST', '/admin/reconcile/run', array() )->get_status(), 'One reconciliation per store at a time.' );
		$this->assertCount( 1, $this->call( 'GET', '/admin/reconcile' )->get_data()['jobs'] );
		$this->drive();

		$runs = Reconciler::runs();
		$this->assertSame( array( 'done', false ), array( $runs[ $this->store ]['state'] ?? null, $runs[ $this->store ]['repair'] ?? null ) );
		$this->assertSame( 1, $runs[ $this->store ]['behind'] );
		$this->assertSame( 0, $this->reconcileDeliveries( $gpid ), 'Nothing queued.' );
		$this->assertSame( '1', $this->plugin->identity->row( $gpid, $this->store )['applied_version'], 'The version really on the store is recorded.' );
		$this->assertSame( 1, $this->call( 'GET', '/admin/reconcile' )->get_data()['counts']['outdated'] );
		$this->assertSame( array(), $this->call( 'GET', '/admin/reconcile' )->get_data()['jobs'] );

		$this->assertSame( 202, $this->call( 'POST', '/admin/reconcile/run', array( 'repair' => true ) )->get_status() );
		$this->drive();
		$this->assertSame( 1, $this->reconcileDeliveries( $gpid ), 'A repair run queues the update.' );
	}

	/**
	 * Run the job runner until the queued jobs are done.
	 */
	private function drive(): void {
		for ( $i = 0; $i < 8; $i++ ) {
			$this->as( 'hub', fn () => $this->plugin->job_runner->run( 5 ) );
		}
	}

	/**
	 * Reconcile deliveries of a product.
	 *
	 * @param string $gpid Product.
	 */
	private function reconcileDeliveries( string $gpid ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s AND reason IN ('reconcile','resync')", $gpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
