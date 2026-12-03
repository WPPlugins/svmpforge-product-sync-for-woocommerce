<?php
/**
 * Circuit breaker, authentication holds, probes, offline detection and the watchdog (spec §7, §18.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use WP_UnitTestCase;

final class LaneHealthTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcecc';

	private string $store;

	private int $n = 0;

	/** @var callable|null */
	private $outage = null;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FB', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_option( 'svmp_watchdog_at' );
	}

	public function tear_down(): void {
		$this->restore();
		$this->tearDownSites();
		parent::tear_down();
	}

	private function create( int $source_id ): string {
		++$this->n;
		$all = array(
			'type'          => 'simple',
			'name'          => 'Health ' . $source_id,
			'sku'           => 'HEALTH-' . $source_id,
			'regular_price' => '10.00',
		);
		return (string) $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4Z8' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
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

	private function delivery( string $gid ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $gid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Every request to the store fails (or answers with a status and body).
	 *
	 * @param int    $status 0 for a connection error.
	 * @param string $body   Response body.
	 */
	private function storeAnswers( int $status, string $body = '' ): void {
		$this->restore();
		$this->outage = static function ( $pre, $args, $url ) use ( $status, $body ) {
			if ( ! str_contains( (string) $url, 'node' ) ) {
				return $pre;
			}
			if ( 0 === $status ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
			}
			return array(
				'headers'  => array(),
				'body'     => $body,
				'response' => array( 'code' => $status, 'message' => '' ),
				'cookies'  => array(),
				'filename' => null,
			);
		};
		add_filter( 'pre_http_request', $this->outage, 1, 3 );
	}

	private function restore(): void {
		if ( null !== $this->outage ) {
			remove_filter( 'pre_http_request', $this->outage, 1 );
			$this->outage = null;
		}
	}

	private function tickDue(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET next_attempt_at = %s WHERE status = 'retry_scheduled'", gmdate( 'Y-m-d H:i:s', time() - 1 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_lanes SET backoff_until = NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
	}

	private function probeNow(): bool {
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_lanes SET latency_window = NULL" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $this->as( 'hub', fn () => $this->plugin->health->probe( $this->store ) );
	}

	public function test_circuit_opens_after_five_failures_and_a_probe_drains_it(): void {
		$gpid = $this->create( 901 );
		$this->storeAnswers( 0 );
		for ( $i = 0; $i < 5; $i++ ) {
			$this->tickDue();
		}
		$lane = $this->plugin->lanes->get( $this->store );
		$this->assertSame( array( 'held', 'circuit_open' ), array( $lane['state'], $lane['hold_reason'] ) );
		$this->assertSame( 'open', $this->plugin->sites->get( $this->store )['circuit_state'] );

		// Held: nothing is sent, even when the item is due.
		$this->tickDue();
		$this->assertSame( '5', $this->delivery( $gpid )['attempts'] );

		$this->assertFalse( $this->probeNow(), 'The store is still down.' );
		$this->assertSame( 'held', $this->plugin->lanes->get( $this->store )['state'] );

		$this->restore();
		$this->assertTrue( $this->probeNow() );
		$this->assertSame( 'open', $this->plugin->lanes->get( $this->store )['state'] );
		$this->assertSame( 'closed', $this->plugin->sites->get( $this->store )['circuit_state'] );
		$this->tickDue();
		$this->assertSame( 'succeeded', $this->delivery( $gpid )['status'] );

		global $wpdb;
		$this->assertSame( '2', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_attempts WHERE is_probe = 1" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_auth_error_holds_the_whole_lane(): void {
		$a = $this->create( 911 );
		$this->storeAnswers( 401, '{"code":"svmp_key_revoked","message":"Key revoked.","data":{"status":401,"svmp_code":"SVMP-E2003"}}' );
		$this->tickDue();
		$this->assertSame( 'held', $this->delivery( $a )['status'] );
		$lane = $this->plugin->lanes->get( $this->store );
		$this->assertSame( array( 'held', 'auth' ), array( $lane['state'], $lane['hold_reason'] ) );

		// A new change waits too; it is not dead-lettered.
		$b = $this->create( 912 );
		$this->tickDue();
		$this->assertSame( 'pending', $this->delivery( $b )['status'] );

		$this->restore();
		$this->assertTrue( $this->probeNow(), 'Connection fixed.' );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
		$this->assertSame( array( 'succeeded', 'succeeded' ), array( $this->delivery( $a )['status'], $this->delivery( $b )['status'] ) );
	}

	public function test_watchdog_reaps_stuck_deliveries_once_a_minute(): void {
		$gpid = $this->create( 921 );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'processing', attempts = 1, locked_until = %s WHERE gpid = %s", gmdate( 'Y-m-d H:i:s', time() - 10 ), $gpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( $this->plugin->watchdog->runIfDue( false ) );
		$this->assertSame( 'pending', $this->delivery( $gpid )['status'] );
		$this->assertFalse( $this->plugin->watchdog->runIfDue( false ), 'At most once a minute.' );

		// A lock that has not expired is left alone.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'processing', locked_until = %s WHERE gpid = %s", gmdate( 'Y-m-d H:i:s', time() + 200 ), $gpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->plugin->watchdog->run( false );
		$this->assertSame( 'processing', $this->delivery( $gpid )['status'] );
	}

	public function test_quiet_site_that_fails_a_probe_is_offline(): void {
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_sites SET last_contact_at = %s, last_success_at = NULL, last_probe_ok_at = NULL WHERE site_id = %s", $old, $this->store ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$changes = array();
		$watch   = static function ( $site, $from, $to ) use ( &$changes ) {
			$changes[] = "$from>$to";
		};
		add_action( 'svmp_site_status_changed', $watch, 10, 3 );

		$this->storeAnswers( 0 );
		$this->assertSame( 1, $this->as( 'hub', fn () => $this->plugin->health->probeDue() ) );
		$this->assertSame( 'active', $this->plugin->sites->get( $this->store )['status'], 'One slow answer is no outage.' );
		$this->assertFalse( $this->as( 'hub', fn () => $this->plugin->health->probe( $this->store ) ) );
		$this->assertSame( 'offline', $this->plugin->sites->get( $this->store )['status'], 'Offline after a second failed probe.' );

		$this->restore();
		$this->assertTrue( $this->probeNow() );
		$this->assertSame( 'active', $this->plugin->sites->get( $this->store )['status'] );
		remove_action( 'svmp_site_status_changed', $watch, 10 );
		$this->assertSame( array( 'active>offline', 'offline>active' ), $changes );
	}

	public function test_the_hubs_own_shop_is_probed_only_to_reopen_its_lane(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_sites SET is_self = 1, last_contact_at = %s, last_success_at = NULL, last_probe_ok_at = NULL WHERE site_id = %s", gmdate( 'Y-m-d H:i:s', time() - 600 ), $this->store ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 0, $this->as( 'hub', fn () => $this->plugin->health->probeDue() ), 'Being quiet is no reason: this website is up while it runs.' );

		// Its requests to itself failed (a loopback blocked for a while): the lane is held.
		$this->plugin->lanes->setState( $this->store, 'held', 'circuit_open' );
		$this->storeAnswers( 0 );
		$this->assertSame( 1, $this->as( 'hub', fn () => $this->plugin->health->probeDue() ) );
		$this->assertFalse( $this->probeNow() );
		$this->assertSame( 'active', $this->plugin->sites->get( $this->store )['status'], 'Never offline.' );

		$this->restore();
		$this->assertTrue( $this->probeNow() );
		$this->assertSame( 'open', $this->plugin->lanes->get( $this->store )['state'], 'Reopened once it answers.' );
	}

	public function test_an_offline_store_whose_heartbeats_came_back_is_probed_back_online(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_sites SET status = 'offline', last_contact_at = %s WHERE site_id = %s", gmdate( 'Y-m-d H:i:s' ), $this->store ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, $this->as( 'hub', fn () => $this->plugin->health->probeDue() ), 'A heartbeat does not prove the Hub reaches the store: it is probed.' );
		$this->assertSame( 'active', $this->plugin->sites->get( $this->store )['status'] );
	}

	public function test_down_since_is_kept_while_heartbeats_arrive_during_an_outage(): void {
		$opened = time() - 3600;
		$this->assertSame(
			$opened,
			LaneHealth::downSince(
				array(
					'status'            => 'active',
					'circuit_state'     => 'open',
					'circuit_opened_at' => gmdate( 'Y-m-d H:i:s', $opened ),
					'last_contact_at'   => gmdate( 'Y-m-d H:i:s' ),
				)
			)
		);
		$this->assertSame(
			$opened,
			LaneHealth::downSince(
				array(
					'status'          => 'offline',
					'circuit_state'   => 'closed',
					'last_contact_at' => gmdate( 'Y-m-d H:i:s', $opened ),
				)
			),
			'A store that went quiet: its last sign of life.'
		);
		$this->assertNull(
			LaneHealth::downSince(
				array(
					'status'        => 'active',
					'circuit_state' => 'closed',
				)
			)
		);
	}
}
