<?php
/**
 * Fault injection (test-strategy §6): lost acknowledgements, timeouts, retries exhausted.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\Lanes\Aimd;
use WP_UnitTestCase;

final class FaultTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourceff';

	private string $store;

	private int $n = 0;

	/** @var callable|null */
	private $fault = null;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FE', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function tear_down(): void {
		$this->clear();
		$this->tearDownSites();
		parent::tear_down();
	}

	private function intake( array $e ): array {
		++$this->n;
		$e += array(
			'event_id'      => 'evt_01JAB3K2N4P6R8T0V2X4ZB' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
			'schema'        => 1,
			'emitting_site' => self::SOURCE,
			'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'actor'         => array( 'type' => 'user', 'id' => 1 ),
		);
		return $this->plugin->intake->accept( array( $e ), self::SOURCE )[0];
	}

	private function create( int $source_id ): string {
		$all = array(
			'type'          => 'simple',
			'name'          => 'Fault ' . $source_id,
			'sku'           => 'FAULT-' . $source_id,
			'regular_price' => '10.00',
		);
		return (string) $this->intake( array( 'type' => 'product.created', 'source_id' => $source_id, 'product_type' => 'simple', 'version' => 1, 'changed_fields' => array_keys( $all ), 'fields' => $all, 'field_hashes' => FieldHasher::hashAll( $all ) ) )['gpid'];
	}

	private function delivery( string $event_or_gpid ): array {
		global $wpdb;
		$col = str_starts_with( $event_or_gpid, 'evt_' ) ? 'event_id' : 'gpid';
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE {$col} = %s ORDER BY id DESC LIMIT 1", $event_or_gpid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Apply requests reach the store (the loopback runs them), but the answer is replaced.
	 *
	 * @param \WP_Error|null $error   Replacement (null: drop nothing).
	 * @param int            $times   How many answers to replace.
	 */
	private function loseAnswers( \WP_Error $error, int $times ): void {
		$this->clear();
		$left        = $times;
		$this->fault = static function ( $pre, $args, $url ) use ( $error, &$left ) {
			if ( $left > 0 && str_contains( (string) $url, 'node' ) && str_contains( (string) $url, 'apply' ) && false !== $pre ) {
				--$left;
				return $error;
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $this->fault, 11, 3 );
	}

	private function clear(): void {
		if ( null !== $this->fault ) {
			remove_filter( 'pre_http_request', $this->fault, 11 );
			$this->fault = null;
		}
	}

	private function dueNow(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET next_attempt_at = %s WHERE status = 'retry_scheduled'", gmdate( 'Y-m-d H:i:s', time() - 1 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_lanes SET backoff_until = NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_sites SET consecutive_failures = 0, first_failure_at = NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	public function test_lost_ack_never_applies_a_stock_delta_twice(): void {
		$gpid = $this->create( 501 );
		$this->dispatch();
		$local = (int) $this->delivery( $gpid )['result_local_id'];
		$p     = wc_get_product( $local );
		$p->set_manage_stock( true );
		$p->save();
		wc_update_product_stock( $p, 10, 'set' );

		$e = $this->intake( array( 'type' => 'stock.adjusted', 'source_id' => 501, 'gpid' => $gpid, 'stock' => array( 'target' => $gpid, 'delta' => -3, 'set' => null, 'base_stock_seq' => 0, 'reason' => 'order' ) ) );
		// The store applies the delta, but the answer never reaches the Hub.
		$this->loseAnswers( new \WP_Error( 'http_request_failed', 'cURL error 56: Connection reset by peer' ), 1 );
		$this->dispatch();
		$this->clear();
		$this->assertSame( 'retry_scheduled', $this->delivery( $e['event_id'] )['status'] );
		$this->assertSame( 7, wc_get_product( $local )->get_stock_quantity(), 'Applied once on the store.' );

		$this->dueNow();
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $e['event_id'] )['status'] );
		$this->assertSame( 7, wc_get_product( $local )->get_stock_quantity(), 'The retry is answered from the inbox, not applied again.' );
	}

	public function test_lost_ack_on_create_does_not_duplicate_the_product(): void {
		$this->loseAnswers( new \WP_Error( 'http_request_failed', 'cURL error 56: Connection reset by peer' ), 1 );
		$gpid = $this->create( 511 );
		$this->dispatch();
		$this->clear();
		$this->dueNow();
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'] );
		$this->assertCount( 1, wc_get_products( array( 'sku' => 'FAULT-511', 'status' => 'any', 'limit' => -1 ) ), 'One copy.' );
	}

	public function test_timeout_cuts_capacity_and_retries(): void {
		$gpid = $this->create( 521 );
		$this->loseAnswers( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds' ), 1 );
		$this->dispatch();
		$this->clear();
		$d    = $this->delivery( $gpid );
		$lane = $this->plugin->lanes->get( $this->store );
		$this->assertSame( array( 'retry_scheduled', 'SVMP-E1002' ), array( $d['status'], $d['last_error_code'] ) );
		$this->assertSame( array( 1, 12 ), array( $lane['concurrency'], $lane['batch_size'] ), 'A timeout is a hard congestion signal.' );
	}

	public function test_temporary_failures_end_in_needs_admin_after_max_attempts(): void {
		$gpid = $this->create( 531 );
		$this->loseAnswers( new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ), 100 );
		$fired = 0;
		$watch = static function () use ( &$fired ): void {
			++$fired;
		};
		add_action( 'svmp_delivery_needs_admin', $watch );
		for ( $i = 0; $i < 8; $i++ ) {
			$this->dueNow();
			$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		}
		remove_action( 'svmp_delivery_needs_admin', $watch );
		$d = $this->delivery( $gpid );
		$this->assertSame( array( 'needs_admin', '8', 'SVMP-E1003' ), array( $d['status'], $d['attempts'], $d['last_error_code'] ) );
		$this->assertSame( 1, $fired );
		$this->assertSame( Aimd::NEUTRAL, Aimd::classify( array( 'status' => 0 ), 0, 0 ), 'Connection refused is not congestion.' );
	}
}
