<?php
/**
 * Activation, schema and capabilities on a real WordPress + WooCommerce install.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Db\Schema;
use Svmpforge\ProductSync\Plugin;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_UnitTestCase;

final class ActivationTest extends WP_UnitTestCase {

	public function test_plugin_booted(): void {
		$this->assertInstanceOf( Plugin::class, Plugin::instance() );
	}

	public function test_all_tables_exist(): void {
		$this->assertSame( array(), ( new Migrator() )->missingTables( Role::HubNode ) );
		$this->assertSame( Schema::VERSION, (int) get_option( Migrator::OPTION_VERSION ) );
	}

	public function test_dbdelta_is_idempotent(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( Schema::statements( $wpdb->prefix, $wpdb->get_charset_collate(), Role::HubNode ) as $sql ) {
			// dbDelta reports what it would change; a second run on the installed tables must change nothing.
			$this->assertSame( array(), dbDelta( $sql, false ), $sql );
		}
	}

	public function test_administrator_gets_every_capability(): void {
		$admin = self::factory()->user->create_and_get( array( 'role' => 'administrator' ) );
		foreach ( Capabilities::all() as $cap ) {
			$this->assertTrue( user_can( $admin, $cap ), $cap );
		}
		$this->assertFalse( user_can( self::factory()->user->create( array( 'role' => 'customer' ) ), Capabilities::VIEW ) );
	}

	public function test_identity_is_created(): void {
		$roles = Plugin::instance()->roles;
		$this->assertMatchesRegularExpression( '/^site_[a-z2-7]{8}$/', $roles->siteId() );
		$this->assertMatchesRegularExpression( '/^inst_[0-9a-f]{26}$/', $roles->installId() );
	}

	public function test_hpos_compatibility_is_declared(): void {
		$compat = wc_get_container()->get( \Automattic\WooCommerce\Utilities\FeaturesUtil::class );
		$this->assertNotNull( $compat );
		$plugins = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( 'custom_order_tables' );
		$this->assertContains( plugin_basename( SVMP_PLUGIN_FILE ), $plugins['compatible'] );
	}

	public function test_admin_status_route(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$response = rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/status' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( Plugin::instance()->roles->siteId(), $response->get_data()['site_id'] );

		wp_set_current_user( 0 );
		$this->assertSame( 401, rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/status' ) )->get_status() );
	}
}
