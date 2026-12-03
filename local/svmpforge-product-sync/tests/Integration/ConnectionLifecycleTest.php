<?php
/**
 * Admin routes, key rotation, disconnect, identity, audit and privacy on a paired install.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\DbClock;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Security\PeerKey;
use WP_UnitTestCase;

final class ConnectionLifecycleTest extends WP_UnitTestCase {

	use PairedSites;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	private function pairViaRoutes(): string {
		return $this->pairSites();
	}

	public function test_spec_routes_pair_list_and_test_a_store(): void {
		$site_id = $this->pairViaRoutes();

		$list = $this->call( 'GET', '/admin/sites' );
		$this->assertSame( 200, $list->get_status() );
		$this->assertSame( $site_id, $list->get_data()['sites'][0]['site_id'] );
		$this->assertArrayNotHasKey( 'secret_enc', $list->get_data()['sites'][0] );

		$probe = $this->as( 'hub', fn () => $this->call( 'POST', "/admin/sites/{$site_id}/test" ) );
		$this->assertTrue( $probe->get_data()['ok'], wp_json_encode( $probe->get_data() ) );

		$connection = $this->call( 'GET', '/admin/connection' );
		$this->assertTrue( $connection->get_data()['paired'] );
		$this->assertTrue( $this->call( 'POST', '/admin/connection/test' )->get_data()['ok'] );
	}

	public function test_old_route_names_are_gone(): void {
		$this->assertSame( 404, $this->call( 'POST', '/admin/pairing-code' )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/admin/sites/connect' )->get_status() );
	}

	public function test_rotation_from_hub_switches_keys_with_grace(): void {
		$site_id = $this->pairViaRoutes();
		$old     = $this->plugin->sites->currentKey( $site_id );

		$rotated = $this->as( 'hub', fn () => $this->call( 'POST', "/admin/sites/{$site_id}/rotate-key" ) );
		$this->assertSame( 200, $rotated->get_status(), wp_json_encode( $rotated->get_data() ) );
		$new = $this->plugin->sites->currentKey( $site_id );

		$this->assertNotSame( $old->key_id, $new->key_id );
		$this->assertSame( $new->key_id, $this->plugin->node_credentials->hub()['key_id'] );
		$this->assertSame( $new->secret, $this->plugin->node_credentials->currentKey()->secret, 'Both sides derived the same new secret.' );

		// New key works both ways; the old key is still accepted during the grace period.
		$this->assertTrue( $this->plugin->node_heartbeat->send() );
		$probe = $this->as( 'hub', fn () => $this->plugin->signed_client->send( $old, $site_id, 'GET', rest_url(), '/svmp/v1/node/health', array(), null, 10 ) );
		$this->assertSame( 200, $probe->status );

		// A second rotation inside 10 minutes is refused.
		$again = $this->as( 'hub', fn () => $this->call( 'POST', "/admin/sites/{$site_id}/rotate-key" ) );
		$this->assertSame( 409, $again->get_status() );
		$this->assertSame( 'svmp_rotation_in_progress', $again->as_error()->get_error_code() );
	}

	public function test_rotation_from_node(): void {
		$site_id = $this->pairViaRoutes();
		$old     = $this->plugin->node_credentials->hub()['key_id'];

		$rotated = $this->as( 'node', fn () => $this->call( 'POST', '/admin/connection/rotate-key' ) );
		$this->assertSame( 200, $rotated->get_status(), wp_json_encode( $rotated->get_data() ) );

		$this->assertNotSame( $old, $rotated->get_data()['key_id'] );
		$this->assertSame( $this->plugin->sites->currentKey( $site_id )->secret, $this->plugin->node_credentials->currentKey()->secret );
		$this->assertTrue( $this->plugin->node_heartbeat->send() );
	}

	public function test_a_store_that_was_updated_gets_its_waiting_retries_at_once(): void {
		$site_id = $this->pairViaRoutes();
		$this->assertTrue( $this->plugin->node_heartbeat->send() );
		global $wpdb;
		$later = gmdate( 'Y-m-d H:i:s', time() + 3600 );
		Formats::insert( "{$wpdb->prefix}svmp_deliveries", array( 'delivery_id' => 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8U1', 'event_id' => 'evt_01JAB3J9X1Y2Z3A4B5C6D7E8U1', 'site_id' => $site_id, 'type' => 'product.updated', 'gpid' => 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8U1', 'phase' => 'media', 'status' => 'retry_scheduled', 'attempts' => 3, 'next_attempt_at' => $later, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$row = static fn (): array => (array) $wpdb->get_row( "SELECT next_attempt_at, attempts FROM {$wpdb->prefix}svmp_deliveries WHERE delivery_id = 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8U1'", ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// The same version again: the back-off stands.
		$this->assertTrue( $this->plugin->node_heartbeat->send() );
		$this->assertSame( $later, $row()['next_attempt_at'] );

		// The store runs another version now: its waiting retry goes at once, attempts kept.
		Formats::update( "{$wpdb->prefix}svmp_sites", array( 'plugin_version' => '0.14.0-beta.2' ), array( 'site_id' => $site_id ) );
		$this->assertTrue( $this->plugin->node_heartbeat->send() );
		$this->assertLessThanOrEqual( time() + 5, strtotime( $row()['next_attempt_at'] . ' UTC' ) );
		$this->assertSame( '3', (string) $row()['attempts'] );
	}

	public function test_hub_disconnect_revokes_keys_at_once(): void {
		$site_id = $this->pairViaRoutes();
		$key     = $this->plugin->sites->currentKey( $site_id );
		$fired   = array();
		add_action(
			'svmp_site_disconnected',
			static function ( $id, $side ) use ( &$fired ) {
				$fired[] = array( $id, $side );
			},
			10,
			2
		);

		$wrong = $this->call( 'POST', "/admin/sites/{$site_id}/disconnect", array( 'confirm_name' => 'nope' ) );
		$this->assertSame( 400, $wrong->get_status() );

		$name = $this->plugin->sites->get( $site_id )['name'];
		$done = $this->as( 'hub', fn () => $this->call( 'POST', "/admin/sites/{$site_id}/disconnect", array( 'confirm_name' => $name ) ) );
		$this->assertSame( 200, $done->get_status() );
		$this->assertSame( 'revoked', $done->get_data()['status'] );
		$this->assertSame( array( array( $site_id, 'hub' ) ), $fired );

		// The store's next signed call is refused.
		$this->assertFalse( $this->plugin->node_heartbeat->send() );
		$probe = $this->plugin->signed_client->send( new PeerKey( $site_id, $key->key_id, $key->secret ), $site_id, 'POST', rest_url(), '/svmp/v1/hub/heartbeat', array(), array(), 10 );
		$this->assertSame( 401, $probe->status );
		$this->assertSame( 'SVMP-E2003', $probe->svmpCode() );
	}

	public function test_node_disconnect_forgets_the_hub(): void {
		$this->pairViaRoutes();
		$done = $this->call( 'POST', '/admin/connection/disconnect' );
		$this->assertSame( 200, $done->get_status() );
		$this->assertFalse( $done->get_data()['paired'] );
		$this->assertSame( Role::Hub, $this->plugin->roles->role(), 'A Hub + Node keeps its Hub role.' );
	}

	public function test_suspected_copy_is_reported_and_confirmed(): void {
		$site_id = $this->pairViaRoutes();
		update_option( 'home', 'https://staging.shop.example' );

		$this->assertSame( 'suspect', $this->plugin->roles->identityState() );
		$this->plugin->node_heartbeat->send();
		$this->assertSame( 'suspect', $this->plugin->sites->get( $site_id )['identity_state'] );

		$this->assertSame( 'ok', $this->call( 'POST', '/admin/connection/identity', array( 'action' => 'confirm_move' ) )->get_data()['identity_state'] );
		$this->assertSame( 'ok', $this->call( 'POST', "/admin/sites/{$site_id}/confirm-identity" )->get_data()['identity_state'] );
	}

	public function test_hub_audit_log_and_privacy_tools(): void {
		$site_id = $this->pairViaRoutes();

		global $wpdb;
		$actions = $wpdb->get_col( $wpdb->prepare( "SELECT action FROM {$wpdb->prefix}svmp_audit_log WHERE user_id = %d", $this->admin ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertContains( 'site.connect', $actions );
		$this->assertContains( 'pairing.code_created', $actions );

		$email  = get_userdata( $this->admin )->user_email;
		$export = apply_filters( 'wp_privacy_personal_data_exporters', array() )['svmpforge-product-sync'];
		$data   = call_user_func( $export['callback'], $email, 1 );
		$this->assertNotEmpty( $data['data'] );
		$this->assertTrue( $data['done'] );

		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['svmpforge-product-sync'];
		$result = call_user_func( $eraser['callback'], $email, 1 );
		$this->assertTrue( $result['items_removed'] );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_audit_log WHERE user_id = %d", $this->admin ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertNotSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_audit_log WHERE object_id = %s", $site_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_db_clock_reads_database_time(): void {
		$db  = ( new DbClock() )->now();
		$php = new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) );
		$this->assertLessThan( 5, abs( $db->getTimestamp() - $php->getTimestamp() ) );
		$this->assertSame( 'UTC', $db->getTimezone()->getName() );
	}
}
