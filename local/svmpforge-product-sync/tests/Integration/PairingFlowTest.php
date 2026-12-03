<?php
/**
 * Full pairing handshake and signed traffic over the real REST stack.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\NodeHeartbeat;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Plugin;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Security\PeerKey;
use WP_UnitTestCase;

/**
 * The install is a Hub + Node, so it can pair with itself: the Hub side creates a new site ID for the
 * "store", and the store side adopts it on confirmation.
 */
final class PairingFlowTest extends WP_UnitTestCase {

	private Loopback $loopback;

	private Plugin $plugin;

	public function set_up(): void {
		parent::set_up();
		update_option( 'home', 'https://shop.example' );
		update_option( 'siteurl', 'https://shop.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->plugin = Plugin::instance();
		$this->plugin->roles->setRole( Role::HubNode );
		$this->plugin->node_credentials->clear();
		$this->loopback = new Loopback();
		$this->loopback->start();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$this->loopback->stop();
		parent::tear_down();
	}

	/**
	 * Pair and confirm; returns the new store site ID.
	 */
	private function pair(): string {
		$code = $this->plugin->node_pairing->createCode( 'new', '', get_current_user_id() );
		$site = $this->plugin->hub_pairing->start( 'https://shop.example', $code['code'], 'new' );
		$this->assertSame( 'pending', $site['status'] );

		// The store confirms asynchronously; run that step now.
		$pending = $this->latestPairId();
		$this->plugin->confirmPairing( $pending );

		return $site['site_id'];
	}

	private function latestPairId(): string {
		global $wpdb;
		return (string) $wpdb->get_var( "SELECT pair_id FROM {$wpdb->prefix}svmp_pairing ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function siteRow( string $site_id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_sites WHERE site_id = %s", $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_the_connection_poll_finishes_a_pending_pairing(): void {
		$code = $this->plugin->node_pairing->createCode( 'new', '', get_current_user_id() );
		$site = $this->plugin->hub_pairing->start( 'https://shop.example', $code['code'], 'new' );
		$this->assertSame( 'pending', $site['status'] );

		// No scheduled action runs here: the admin's connection poll completes the handshake itself.
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/connection' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $response->get_data()['paired'], 'The poll confirmed the pending pairing.' );

		$this->assertSame( 'active', $this->siteRow( $site['site_id'] )['status'] );
	}

	public function test_pairing_activates_the_site_and_both_sides_share_a_key(): void {
		$site_id = $this->pair();

		$row = $this->siteRow( $site_id );
		global $wpdb;
		$this->assertSame( 'active', $row['status'] );
		$this->assertStringStartsWith( 'v1:', $row['secret_enc'], 'Secret stored encrypted.' );

		$this->assertTrue( $this->plugin->node_credentials->isPaired() );
		$this->assertSame( $site_id, $this->plugin->roles->siteId(), 'Store adopted the site ID chosen by the Hub.' );
		$this->assertSame( $row['key_id'], $this->plugin->node_credentials->hub()['key_id'] );

		$routes = array_column( $this->loopback->log, 'route' );
		$this->assertSame( array( '/svmp/v1/node/pair', '/svmp/v1/hub/pair/complete' ), $routes );
	}

	public function test_code_is_single_use(): void {
		$code = $this->plugin->node_pairing->createCode( 'new', '', get_current_user_id() );
		$this->plugin->hub_pairing->start( 'https://shop.example', $code['code'], 'new' );

		$this->expectException( SyncException::class );
		$this->plugin->hub_pairing->start( 'https://shop.example', $code['code'], 'new' );
	}

	public function test_wrong_code_is_rejected(): void {
		$this->plugin->node_pairing->createCode( 'new', '', get_current_user_id() );
		$other = \Svmpforge\ProductSync\Security\PairingCrypto::generateCode()['code'];

		try {
			$this->plugin->hub_pairing->start( 'https://shop.example', $other, 'new' );
			$this->fail( 'Expected rejection.' );
		} catch ( SyncException $e ) {
			$this->assertNotSame( 200, end( $this->loopback->log )['status'] );
		}
	}

	public function test_signed_round_trips_after_pairing(): void {
		$site_id = $this->pair();

		// Store → Hub heartbeat.
		$this->assertTrue( $this->plugin->node_heartbeat->send() );
		$this->assertNotNull( $this->siteRow( $site_id )['last_heartbeat_at'] );

		// Hub → Store health probe, with the response signature verified by SignedClient.
		$key      = $this->hubKeyFor( $site_id );
		$response = $this->plugin->signed_client->send( $key, $site_id, 'GET', rest_url(), '/svmp/v1/node/health', array(), null, 10 );
		$this->assertSame( 200, $response->status );
		$this->assertSame( $site_id, $response->json()['site_id'] );
		$this->assertSame( 'no-store, private', $response->header( 'cache-control' ) );
	}

	public function test_tampered_and_replayed_requests_are_rejected(): void {
		$site_id = $this->pair();
		$key     = $this->hubKeyFor( $site_id );

		$wrong = new PeerKey( $key->site_id, $key->key_id, str_repeat( "\x01", 32 ) );
		$bad   = $this->plugin->signed_client->send( $wrong, $site_id, 'GET', rest_url(), '/svmp/v1/node/health', array(), null, 10 );
		$this->assertSame( 401, $bad->status );
		$this->assertSame( ErrorCode::BadSignature->value, $bad->svmpCode() );

		// Replay: same headers twice.
		$headers = $this->plugin->signer->signRequest( $key->secret, $site_id, $key->key_id, 'GET', '/svmp/v1/node/health', array(), '' );
		$http    = $this->plugin->http;
		$first   = $http->request( 'GET', rest_url( 'svmp/v1/node/health' ), $headers, '', 10 );
		$second  = $http->request( 'GET', rest_url( 'svmp/v1/node/health' ), $headers, '', 10 );
		$this->assertSame( 200, $first->status );
		$this->assertSame( 401, $second->status );
		$this->assertSame( ErrorCode::ReplayedNonce->value, $second->svmpCode() );
	}

	public function test_secrets_never_reach_the_log(): void {
		$this->pair();
		global $wpdb;
		$rows = array_merge(
			$wpdb->get_col( "SELECT CONCAT(message, ' ', COALESCE(context, '')) FROM {$wpdb->prefix}svmp_node_log" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->get_col( "SELECT CONCAT(action, ' ', COALESCE(context, ''), ' ', COALESCE(before_value, ''), ' ', COALESCE(after_value, '')) FROM {$wpdb->prefix}svmp_audit_log" ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
		$this->assertNotEmpty( $rows );
		foreach ( $rows as $row ) {
			$this->assertDoesNotMatchRegularExpression( '/SVMP-[0-9A-Z]{4}-|v1:[A-Za-z0-9+\/]{40}/', $row );
		}
	}

	/**
	 * The Hub's view of a store's key.
	 *
	 * @param string $site_id Store.
	 */
	private function hubKeyFor( string $site_id ): PeerKey {
		$row = $this->siteRow( $site_id );
		return new PeerKey( $site_id, $row['key_id'], $this->plugin->secrets->decrypt( $row['secret_enc'] ) );
	}
}
