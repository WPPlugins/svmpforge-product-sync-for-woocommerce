<?php
/**
 * The connection wizard: public discovery, checks, and a full connect through the approval flow.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\ConfigWriter;
use Svmpforge\ProductSync\Plugin;
use Svmpforge\ProductSync\Roles\Role;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * One install plays both sides through the Loopback, exactly like PairingFlowTest.
 */
final class ConnectWizardTest extends WP_UnitTestCase {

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
	 * Dispatch a REST request with body parameters.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body parameters.
	 */
	private function req( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $body as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	public function test_info_is_public_and_minimal(): void {
		wp_set_current_user( 0 );
		$response = $this->req( 'GET', '/svmp/v1/info' );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'hub_node', $data['role'] );
		$this->assertSame( 'https://shop.example', $data['url'] );
		$this->assertIsBool( $data['app_passwords'] );
		foreach ( array( 'dedicated_key', 'site_id', 'key_id', 'secret' ) as $never ) {
			$this->assertArrayNotHasKey( $never, $data );
		}
	}

	public function test_check_rejects_this_sites_own_address(): void {
		$response = $this->req( 'POST', '/svmp/v1/admin/connect/check', array( 'url' => 'https://shop.example' ) );
		$this->assertSame( 400, $response->get_status() );
	}

	public function test_check_describes_the_other_site_and_builds_the_approval_link(): void {
		// This side is a fresh site; the loopback's answer (this install, a Hub) is the other side.
		$this->plugin->roles->setRole( Role::Unconfigured );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$response = $this->req( 'POST', '/svmp/v1/admin/connect/check', array( 'url' => 'other.example' ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['ok'] );
		$this->assertSame( 'https://other.example', $data['url'], 'https is assumed when no scheme is typed.' );
		$this->assertSame( 'unconfigured', $data['site']['role'], 'The loopback mirrors this install, so both sides are fresh.' );
		$this->assertSame( 'choose', $data['plan'], 'Two fresh sites: the admin picks the main one.' );
		$this->assertStringContainsString( 'page=svmp-connect-grant', (string) $data['authorize'] );
		$this->assertStringContainsString( 'success_url', (string) $data['authorize'] );
	}

	public function test_check_reports_a_site_without_remote_approval(): void {
		$this->plugin->roles->setRole( Role::Unconfigured );
		add_filter( 'wp_is_application_passwords_available', '__return_false' );
		$response = $this->req( 'POST', '/svmp/v1/admin/connect/check', array( 'url' => 'other.example' ) );
		$data     = $response->get_data();
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'no_remote_approval', $data['problem'] );
		$this->assertNull( $data['authorize'] );
	}

	public function test_check_reports_a_missing_plugin(): void {
		// Any /svmp/v1/info answer that is not 200 means no plugin; serve a 404 for it.
		add_filter(
			'pre_http_request',
			static function ( $pre, $args, $url ) {
				if ( str_contains( (string) $url, 'svmp/v1/info' ) ) {
					return array(
						'headers'  => array(),
						'body'     => 'Not Found',
						'response' => array(
							'code'    => 404,
							'message' => 'Not Found',
						),
						'cookies'  => array(),
						'filename' => null,
					);
				}
				return $pre;
			},
			5,
			3
		);
		$data = $this->req( 'POST', '/svmp/v1/admin/connect/check', array( 'url' => 'https://other.example' ) )->get_data();
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'no_plugin', $data['problem'] );
	}

	public function test_finish_connects_a_store_end_to_end(): void {
		// Direction this_hub: this Hub adopts the store. The loopback plays the store, whose
		// remote calls (code creation, the confirmation nudge) run as this logged-in admin.
		$response = $this->req(
			'POST',
			'/svmp/v1/admin/connect/finish',
			array(
				'url'        => 'https://shop.example',
				'user_login' => 'admin',
				'password'   => 'xxxx xxxx xxxx xxxx xxxx xxxx',
				'make'       => 'this_hub',
			)
		);
		$this->assertSame( 200, $response->get_status() );
		$data = $response->get_data();
		$this->assertTrue( $data['ok'], (string) wp_json_encode( $data ) );
		$this->assertTrue( $data['connected'], 'The wizard finishes with the site active.' );

		global $wpdb;
		$status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}svmp_sites WHERE site_id = %s", (string) $data['site_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'active', $status );
	}

	public function test_reconnecting_a_reset_store_retires_the_old_row(): void {
		$finish = static function (): \WP_REST_Response {
			$request = new WP_REST_Request( 'POST', '/svmp/v1/admin/connect/finish' );
			$request->set_param( 'url', 'https://shop.example' );
			$request->set_param( 'user_login', 'admin' );
			$request->set_param( 'password', 'xxxx' );
			$request->set_param( 'make', 'this_hub' );
			return rest_do_request( $request );
		};

		$first = $finish()->get_data();
		$this->assertTrue( $first['connected'] );

		// The store is wiped and reinstalled: new identity, the Hub's row goes silent.
		$this->plugin->node_credentials->clear();
		delete_option( 'svmp_site_id' );

		$second = $finish()->get_data();
		$this->assertTrue( $second['connected'], (string) wp_json_encode( $second ) );
		$this->assertNotSame( $first['site_id'], $second['site_id'] );

		global $wpdb;
		$old = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}svmp_sites WHERE site_id = %s", (string) $first['site_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$new = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}svmp_sites WHERE site_id = %s", (string) $second['site_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 'revoked', $old, 'The dead duplicate is retired automatically.' );
		$this->assertSame( 'active', $new );
	}

	public function test_a_store_this_hub_disconnected_reconnects_with_its_site_id(): void {
		$finish = function ( string $make ): array {
			return $this->req(
				'POST',
				'/svmp/v1/admin/connect/finish',
				array(
					'url'        => 'https://shop.example',
					'user_login' => 'admin',
					'password'   => 'xxxx',
					'make'       => $make,
				)
			)->get_data();
		};
		$hub   = $this->plugin->roles->siteId();
		$first = $finish( 'this_hub' );
		$this->assertTrue( $first['connected'] );
		// From here on each side keeps its own identity, as two separate sites do.
		$this->loopback->hub_site  = $hub;
		$this->loopback->node_site = (string) $first['site_id'];
		$this->loopback->actAs( 'hub' );
		$name = (string) $this->plugin->sites->get( (string) $first['site_id'] )['name'];
		$this->assertSame( 200, $this->req( 'POST', '/svmp/v1/admin/sites/' . $first['site_id'] . '/disconnect', array( 'confirm_name' => $name ) )->get_status() );
		$this->assertTrue( $this->plugin->node_credentials->isPaired(), 'The store still believes it is connected.' );

		// The other side is a store that is still paired (the loopback mirrors this Hub+store install).
		$as_store = static function ( $response, $server, $request ) {
			if ( '/svmp/v1/info' === $request->get_route() ) {
				$data           = $response->get_data();
				$data['role']   = 'node';
				$data['paired'] = true;
				$response->set_data( $data );
			}
			return $response;
		};
		add_filter( 'rest_post_dispatch', $as_store, 10, 3 );
		add_filter( 'wp_is_application_passwords_available', '__return_true' );

		// The check refuses this install's own address, so the known row moves to another one for it.
		global $wpdb;
		$wpdb->update( "{$wpdb->prefix}svmp_sites", array( 'url' => 'https://other.example' ), array( 'site_id' => (string) $first['site_id'] ), array( '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$check = $this->req( 'POST', '/svmp/v1/admin/connect/check', array( 'url' => 'https://other.example' ) )->get_data();
		$wpdb->update( "{$wpdb->prefix}svmp_sites", array( 'url' => 'https://shop.example' ), array( 'site_id' => (string) $first['site_id'] ), array( '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( $check['ok'], (string) wp_json_encode( $check ) );
		$this->assertSame( 'reconnect', $check['plan'], 'A store this Hub knows is reconnected, not refused as "already connected".' );

		$again = $finish( 'reconnect' );
		remove_filter( 'rest_post_dispatch', $as_store, 10 );
		$this->loopback->actAs( null );
		$this->assertTrue( $again['connected'], (string) wp_json_encode( $again ) );
		$this->assertSame( $first['site_id'], $again['site_id'], 'Re-adopted: same site ID, so its products stay linked.' );
		$this->assertSame( 'active', $this->plugin->sites->get( (string) $first['site_id'] )['status'] );
	}

	public function test_finish_joins_a_hub_end_to_end(): void {
		$response = $this->req(
			'POST',
			'/svmp/v1/admin/connect/finish',
			array(
				'url'        => 'https://shop.example',
				'user_login' => 'admin',
				'password'   => 'xxxx xxxx xxxx xxxx xxxx xxxx',
				'make'       => 'other_hub',
			)
		);
		$data = $response->get_data();
		$this->assertTrue( $data['ok'], (string) wp_json_encode( $data ) );
		$this->assertTrue( $data['connected'] );
		$this->assertTrue( $this->plugin->node_credentials->isPaired() );
	}

	public function test_finish_without_enough_access_fails_with_a_clear_message(): void {
		// A shop manager approved on the other site: code creation there answers 403.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$manager = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		add_filter(
			'rest_request_before_callbacks',
			static function ( $response, $handler, $request ) use ( $manager ) {
				if ( str_contains( (string) $request->get_route(), 'admin/connection/code' ) ) {
					wp_set_current_user( $manager );
				}
				return $response;
			},
			10,
			3
		);
		$data = $this->req(
			'POST',
			'/svmp/v1/admin/connect/finish',
			array(
				'url'        => 'https://shop.example',
				'user_login' => 'someone',
				'password'   => 'xxxx',
				'make'       => 'this_hub',
			)
		)->get_data();
		$this->assertFalse( $data['ok'] );
		$this->assertSame( 'approve', $data['step'] );
		$this->assertStringContainsString( 'administrator', $data['message'] );
	}

	public function test_config_writer_adds_the_key_line_once(): void {
		$file = get_temp_dir() . 'svmp-wpconfig-' . wp_generate_password( 6, false ) . '.php';
		file_put_contents( $file, "<?php\ndefine( 'DB_NAME', 'x' );\n\n/* That's all, stop editing! Happy publishing. */\nrequire_once ABSPATH . 'wp-settings.php';\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$filter = static fn (): string => $file;
		add_filter( 'svmp_wp_config_path', $filter );

		$this->assertTrue( ConfigWriter::defineConstant( 'SVMP_TEST_KEY_CONST', 'abc123' ) );
		$contents = (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertStringContainsString( "define( 'SVMP_TEST_KEY_CONST', 'abc123' );", $contents );
		$this->assertLessThan( strpos( $contents, "/* That's all" ), strpos( $contents, 'SVMP_TEST_KEY_CONST' ), 'Inserted above the stop-editing line.' );

		$this->assertFalse( ConfigWriter::defineConstant( 'SVMP_TEST_KEY_CONST', 'other' ), 'Never doubled.' );
		$this->assertSame( 1, substr_count( (string) file_get_contents( $file ), 'SVMP_TEST_KEY_CONST' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		remove_filter( 'svmp_wp_config_path', $filter );
		unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	public function test_setup_key_endpoint_reports_the_test_environments_key(): void {
		$data = $this->req( 'POST', '/svmp/v1/admin/setup/key' )->get_data();
		$this->assertTrue( $data['dedicated_key'] );
		$this->assertFalse( $data['wrote'] );
		$this->assertSame( 'already_set', $data['reason'] );
	}
}
