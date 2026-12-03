<?php
/**
 * The Hub's queue on shared hosting: firewall pages, a parent that waits, fields next to images.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\SystemClock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Detection\ExportService;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Detection\SnapshotBuilder;
use Svmpforge\ProductSync\Hub\Jobs\JobRunner;
use WC_Product_Simple;
use WP_UnitTestCase;

/**
 * A fake source store sends events; the paired loopback store is the destination.
 */
final class HostingQueueTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcehq';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8HQ', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * A product create from the source; returns its GPID.
	 *
	 * @param int                  $source_id Source product ID.
	 * @param array<string, mixed> $fields    Field overrides.
	 */
	private function create( int $source_id, array $fields = array() ): string {
		$all = $fields + array(
			'type'          => 'simple',
			'name'          => 'Hosting product ' . $source_id,
			'slug'          => 'hosting-' . $source_id,
			'sku'           => 'HQ-' . $source_id,
			'regular_price' => '10.00',
			'categories'    => array(),
			'image'         => null,
			'gallery'       => array(),
		);
		++$this->n;
		$e = array(
			'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4Z8' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
			'schema'         => 1,
			'emitting_site'  => self::SOURCE,
			'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'actor'          => array( 'type' => 'user', 'id' => 1 ),
			'type'           => 'product.created',
			'source_id'      => $source_id,
			'product_type'   => (string) $all['type'],
			'version'        => 1,
			'changed_fields' => array_keys( $all ),
			'fields'         => $all,
			'field_hashes'   => FieldHasher::hashAll( $all ),
		);
		return (string) $this->plugin->intake->accept( array( $e ), self::SOURCE )[0]['gpid'];
	}

	private function delivery( string $gid ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $gid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Answer apply requests with a firewall's page.
	 */
	private static function firewall(): \Closure {
		return static function ( $pre, $args, $url ) {
			if ( ! str_contains( (string) $url, 'node%2Fapply' ) && ! str_contains( (string) $url, 'node/apply' ) ) {
				return $pre;
			}
			return array(
				'headers'  => array(
					'content-type' => 'text/html',
					'server'       => 'LiteSpeed',
				),
				'body'     => '<!DOCTYPE html><html><head><title>403 Forbidden</title></head><body>Request blocked by the web application firewall.</body></html>',
				'response' => array(
					'code'    => 403,
					'message' => 'Forbidden',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		};
	}

	public function test_a_firewall_page_never_fails_products_for_good(): void {
		$gpids = array( $this->create( 901 ), $this->create( 902 ), $this->create( 903 ) );
		$block = self::firewall();
		add_filter( 'pre_http_request', $block, 1, 3 );
		try {
			$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
			foreach ( $gpids as $gpid ) {
				$d = $this->delivery( $gpid );
				$this->assertSame( array( 'pending', '0' ), array( $d['status'], $d['attempts'] ), 'The page says nothing about one product: no attempt used.' );
			}
			$this->assertSame( 1, $this->plugin->lanes->get( $this->store )['batch_size'], 'Smaller batches isolate a product that a rule blocks.' );

			// Alone, a product is retried with the reason, never failed for good on the first try.
			$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
			$d = $this->delivery( $gpids[0] );
			$this->assertSame( array( 'retry_scheduled', 'SVMP-E1001' ), array( $d['status'], $d['last_error_code'] ) );
			$this->assertStringContainsString( 'HTTP 403, "403 Forbidden", server: LiteSpeed', (string) $d['last_error_message'] );
			$this->assertStringContainsString( 'firewall', (string) $d['last_error_message'] );
		} finally {
			remove_filter( 'pre_http_request', $block, 1 );
		}

		// Once the store lets it through, everything goes.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET next_attempt_at = %s WHERE status = 'retry_scheduled'", gmdate( 'Y-m-d H:i:s', time() - 1 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Formats::update( "{$wpdb->prefix}svmp_lanes", array( 'backoff_until' => null ), array( 'site_id' => $this->store ) );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		foreach ( $gpids as $gpid ) {
			$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'], (string) $this->delivery( $gpid )['last_error_message'] );
		}
	}

	public function test_a_store_that_is_down_keeps_its_batch_size(): void {
		$gpids  = array( $this->create( 931 ), $this->create( 932 ), $this->create( 933 ) );
		$before = $this->plugin->lanes->get( $this->store )['batch_size'];
		$down   = static function ( $pre, $args, $url ) {
			if ( ! str_contains( (string) $url, 'node%2Fapply' ) && ! str_contains( (string) $url, 'node/apply' ) ) {
				return $pre;
			}
			return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to store.test port 443: Connection refused' );
		};
		add_filter( 'pre_http_request', $down, 1, 3 );
		try {
			$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		} finally {
			remove_filter( 'pre_http_request', $down, 1 );
		}
		foreach ( $gpids as $gpid ) {
			$d = $this->delivery( $gpid );
			$this->assertSame( array( 'retry_scheduled', '1', 'SVMP-E1003' ), array( $d['status'], $d['attempts'], $d['last_error_code'] ), 'Everything waits for its retry.' );
		}
		$this->assertSame( $before, $this->plugin->lanes->get( $this->store )['batch_size'], 'A store that is down says nothing about the products: batches keep their size.' );
	}

	public function test_variations_of_a_waiting_parent_do_not_stop_the_lane(): void {
		global $wpdb;
		$parent = $this->create( 911 );
		$other  = $this->create( 912 );
		// The parent waits for its retry; its variations were queued before the other product.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'retry_scheduled', next_attempt_at = %s WHERE gpid = %s", gmdate( 'Y-m-d H:i:s', time() + 3600 ), $parent ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$old = gmdate( 'Y-m-d H:i:s', time() - 600 );
		for ( $i = 1; $i <= 30; $i++ ) {
			Formats::insert(
				"{$wpdb->prefix}svmp_deliveries",
				array(
					'delivery_id'   => 'dlv_01JAB3J9X1Y2Z3A4B5C6D7' . str_pad( strtoupper( base_convert( (string) $i, 10, 32 ) ), 4, 'V', STR_PAD_LEFT ),
					'event_id'      => 'evt_01JAB3J9X1Y2Z3A4B5C6D7' . str_pad( strtoupper( base_convert( (string) $i, 10, 32 ) ), 4, 'V', STR_PAD_LEFT ),
					'site_id'       => $this->store,
					'type'          => 'variation.created',
					'gpid'          => 'gv_01JAB3J9X1Y2Z3A4B5C6D7' . str_pad( strtoupper( base_convert( (string) $i, 10, 32 ) ), 4, 'V', STR_PAD_LEFT ),
					'ordering_gpid' => $parent,
					'priority'      => 0,
					'status'        => 'pending',
					'created_at'    => $old,
					'updated_at'    => $old,
				)
			);
		}
		$candidates = ( new \Svmpforge\ProductSync\Hub\Lanes\LaneScheduler() )->candidates( $this->store, 5, gmdate( 'Y-m-d H:i:s' ) );
		$this->assertSame( array( $other ), array_column( $candidates['realtime'], 'gpid' ), 'Only what can go now fills the window.' );

		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$this->assertSame( 'succeeded', $this->delivery( $other )['status'] );
	}

	public function test_a_restarted_export_walk_starts_over_instead_of_stopping(): void {
		for ( $i = 1; $i <= 26; $i++ ) {
			$p = new WC_Product_Simple();
			$p->set_props(
				array(
					'name'   => 'Walk ' . $i,
					'sku'    => 'WALK-' . $i,
					'status' => 'publish',
				)
			);
			$p->save();
		}
		$export = new ExportService( new SnapshotBuilder(), new SystemClock(), new Ulid( new SystemClock() ) );
		$filter = rtrim( strtr( base64_encode( '[]' ), '+/', '-_' ), '=' );
		$job    = 'job_01JAB3J9X1Y2Z3A4B5C6D7E8HW';
		$first  = $export->page( array( 'job_id' => $job, 'mode' => 'snapshots', 'page_seq' => '1', 'filter' => $filter ) );
		$second = $export->page( array( 'job_id' => $job, 'mode' => 'snapshots', 'page_seq' => '2', 'filter_hash' => hash( 'sha256', '[]' ), 'cursor' => (string) $first['next_cursor'] ) );
		$this->assertFalse( $first['done'] );
		$this->assertNotEmpty( $second['items'] );

		// A retried job walks the catalogue again from page 1.
		$again = $export->page( array( 'job_id' => $job, 'mode' => 'snapshots', 'page_seq' => '1', 'filter' => $filter ) );
		$this->assertSame( array_column( $first['items'], 'local_id' ), array_column( $again['items'], 'local_id' ) );
	}

	public function test_which_products_with_a_sync_id_may_be_linked_again(): void {
		$relinkable = new \ReflectionMethod( JobRunner::class, 'relinkable' );
		$relinkable->setAccessible( true );
		$ask = fn ( string $gid ): bool => (bool) $relinkable->invoke( $this->plugin->job_runner, $this->store, $gid );

		$this->assertTrue( $ask( 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8U0' ), 'An ID the Hub does not know here (from before a reset, or another Hub).' );

		$own = $this->plugin->identity->assign( $this->store, 'product', 4242 )['gid'];
		$this->assertTrue( $ask( $own ), 'The store\'s own product, and the store is the source of nothing.' );

		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8HR', 'source_site' => $this->store, 'destination_site' => self::SOURCE, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertFalse( $ask( $own ), 'A store that sends its products elsewhere keeps them.' );

		$copy = $this->create( 921 );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$this->assertFalse( $ask( $copy ), 'A copy the Hub knows stays as it is.' );
	}
}
