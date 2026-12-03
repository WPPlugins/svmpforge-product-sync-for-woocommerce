<?php
/**
 * Guided setup over REST: role choice, its gates, and the connection-code state.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Plugin;
use Svmpforge\ProductSync\Rest\Admin\SetupController;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Security\Secrets;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The browser-only setup flow (ui-specification S29/S30).
 */
final class SetupRestTest extends WP_UnitTestCase {

	private Plugin $plugin;

	public function set_up(): void {
		parent::set_up();
		$this->plugin = Plugin::instance();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body parameters.
	 */
	private function req( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( array() !== $body ) {
			$request->set_body_params( $body );
		}
		return rest_do_request( $request );
	}

	public function test_setup_state_describes_a_fresh_site(): void {
		$response = $this->req( 'GET', '/svmp/v1/admin/setup' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'unconfigured', $data['role'] );
		$this->assertFalse( $data['paired'] );
		$this->assertTrue( $data['dedicated_key'], 'The test config defines SVMP_ENCRYPTION_KEY.' );
		$this->assertTrue( $data['action_scheduler'] );
		$this->assertIsBool( $data['https'] );
		$this->assertSame( SVMP_VERSION, $data['versions']['plugin'] );
		$this->assertNotEmpty( $data['versions']['wc'] );
	}

	public function test_choosing_store_sets_the_role_and_is_idempotent(): void {
		$response = $this->req( 'POST', '/svmp/v1/admin/setup/role', array( 'role' => 'node' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'node', $response->get_data()['role'] );
		$this->assertSame( Role::Node, $this->plugin->roles->role() );

		global $wpdb;
		// Stores keep their audit trail in the node log (the audit table is the Hub's).
		$this->assertSame( '1', (string) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_node_log WHERE category = 'audit' AND message = 'site.role_set'" ) );

		$again = $this->req( 'POST', '/svmp/v1/admin/setup/role', array( 'role' => 'node' ) );
		$this->assertSame( 200, $again->get_status() );
		$this->assertSame( Role::Node, $this->plugin->roles->role() );
	}

	public function test_choosing_hub_works_with_the_dedicated_key(): void {
		$response = $this->req( 'POST', '/svmp/v1/admin/setup/role', array( 'role' => 'hub' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Role::Hub, $this->plugin->roles->role() );
	}

	public function test_a_configured_site_keeps_its_role(): void {
		$this->plugin->roles->setRole( Role::Hub );
		$response = $this->req( 'POST', '/svmp/v1/admin/setup/role', array( 'role' => 'node' ) );
		$this->assertSame( 409, $response->get_status() );
		$this->assertSame( Role::Hub, $this->plugin->roles->role() );
	}

	public function test_hub_without_a_dedicated_key_is_refused(): void {
		$controller = new SetupController(
			$this->plugin->roles,
			new Secrets( '0123456789abcdef', 'salts' ),
			$this->plugin->migrator,
			$this->plugin->node_credentials,
			$this->plugin->logger
		);
		$request = new WP_REST_Request( 'POST', '/svmp/v1/admin/setup/role' );
		$request->set_param( 'role', 'hub' );

		$result = $controller->setRole( $request );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 401, $result->get_error_data()['status'] );
		$this->assertStringContainsString( 'SVMP_ENCRYPTION_KEY', $result->get_error_message() );
		$this->assertSame( Role::Unconfigured, $this->plugin->roles->role() );

		// A store needs no dedicated key.
		$request->set_param( 'role', 'node' );
		$this->assertInstanceOf( \WP_REST_Response::class, $controller->setRole( $request ) );
		$this->assertSame( Role::Node, $this->plugin->roles->role() );
	}

	public function test_changing_the_role_needs_manage_connections(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$this->assertSame( 200, $this->req( 'GET', '/svmp/v1/admin/setup' )->get_status(), 'Viewers can read the state.' );
		$this->assertSame( 403, $this->req( 'POST', '/svmp/v1/admin/setup/role', array( 'role' => 'node' ) )->get_status() );
		$this->assertSame( Role::Unconfigured, $this->plugin->roles->role() );
	}

	public function test_the_connection_screen_reports_the_code_state(): void {
		$this->plugin->roles->setRole( Role::Node );
		$this->plugin->node_credentials->clear();

		$before = $this->req( 'GET', '/svmp/v1/admin/connection' )->get_data();
		$this->assertFalse( $before['paired'] );
		$this->assertSame( 'node', $before['role'] );
		$this->assertNull( $before['code'] );

		$created = $this->req( 'POST', '/svmp/v1/admin/connection/code', array() );
		$this->assertSame( 201, $created->get_status() );
		$this->assertStringStartsWith( 'SVMP-', $created->get_data()['code'] );

		$state = $this->req( 'GET', '/svmp/v1/admin/connection' )->get_data();
		$this->assertSame( 'active', $state['code']['status'] );
		$this->assertSame( 'new', $state['code']['mode'] );
		$this->assertNotFalse( strtotime( $state['code']['expires_at'] ) );
		$this->assertArrayNotHasKey( 'code_hash', $state['code'], 'Never the code material itself.' );

		$this->assertSame( 204, $this->req( 'DELETE', '/svmp/v1/admin/connection/code' )->get_status() );
		$this->assertNull( $this->req( 'GET', '/svmp/v1/admin/connection' )->get_data()['code'] );
	}
}
