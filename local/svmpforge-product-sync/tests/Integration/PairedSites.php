<?php
/**
 * Test helper: this install acts as a Hub and a store paired through the real REST stack.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Plugin;
use Svmpforge\ProductSync\Roles\Role;
use WP_REST_Request;

/**
 * After `pairSites()`, the loopback answers `svmp_site_id` per side, so the Hub and the store have
 * different identities as on two real sites.
 */
trait PairedSites {

	protected Loopback $loopback;

	protected Plugin $plugin;

	protected int $admin;

	/**
	 * Common set-up: HTTPS home, Hub + Node role, loopback, admin user.
	 */
	protected function setUpSites(): void {
		update_option( 'home', 'https://shop.example' );
		update_option( 'siteurl', 'https://shop.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->plugin = Plugin::instance();
		$this->plugin->roles->setRole( Role::HubNode );
		$this->plugin->node_credentials->clear();
		$this->plugin->roles->recordFingerprint();
		$this->loopback = new Loopback();
		$this->loopback->start();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Common tear-down.
	 */
	protected function tearDownSites(): void {
		$this->loopback->stop();
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Dispatch an admin REST request as the current user.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route under /svmp/v1.
	 * @param array<string, mixed> $body   JSON body.
	 */
	protected function call( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$query = array();
		if ( str_contains( $route, '?' ) ) {
			[ $route, $string ] = explode( '?', $route, 2 );
			parse_str( $string, $query );
		}
		$request = new WP_REST_Request( $method, '/svmp/v1' . $route );
		$request->set_query_params( $query );
		if ( array() !== $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Pair through the admin routes as the UI does; returns the store's site ID.
	 */
	protected function pairSites(): string {
		$hub_site = $this->plugin->roles->siteId();
		$code     = $this->call( 'POST', '/admin/connection/code', array( 'expected_hub_url' => 'https://shop.example' ) );
		$site     = $this->call(
			'POST',
			'/admin/sites',
			array(
				'url'  => 'https://shop.example',
				'code' => $code->get_data()['code'],
			)
		);
		global $wpdb;
		$pair_id = (string) $wpdb->get_var( "SELECT pair_id FROM {$wpdb->prefix}svmp_pairing ORDER BY id DESC LIMIT 1" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->plugin->confirmPairing( $pair_id );
		$GLOBALS['wp_rest_server'] = null;

		$this->loopback->hub_site  = $hub_site;
		$this->loopback->node_site = (string) $site->get_data()['site_id'];
		return $this->loopback->node_site;
	}

	/**
	 * Run a callback as one side.
	 *
	 * @param string   $side `hub` or `node`.
	 * @param callable $fn   Callback.
	 * @return mixed
	 */
	protected function as( string $side, callable $fn ) {
		$this->loopback->actAs( $side );
		try {
			return $fn();
		} finally {
			$this->loopback->actAs( null );
		}
	}
}
