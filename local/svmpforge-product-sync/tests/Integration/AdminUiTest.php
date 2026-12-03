<?php
/**
 * Admin console: menu, bubble and the dashboard endpoints (ui-specification §2, S01).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Admin\AdminUi;
use Svmpforge\ProductSync\Detection\FieldHasher;
use WP_UnitTestCase;

final class AdminUiTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcegg';

	private const REL = 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FG';

	private string $store;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => self::REL, 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( "{$wpdb->prefix}svmp_sites", array( 'site_id' => self::SOURCE, 'url' => 'https://source.example', 'host' => 'source.example', 'status' => 'active', 'currency' => 'USD', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/** One accepted event so the dashboard has something to count. */
	private function event( int $version, array $all ): void {
		$this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4ZADM' . sprintf( '%02d', $version ),
					'schema'         => 1,
					'emitting_site'  => self::SOURCE,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array( 'type' => 'user', 'id' => 1 ),
					'type'           => 1 === $version ? 'product.created' : 'product.updated',
					'source_id'      => 901,
					'product_type'   => 'simple',
					'version'        => $version,
					'changed_fields' => array_keys( $all ),
					'fields'         => $all,
					'field_hashes'   => FieldHasher::hashAll( $all ),
				),
			),
			self::SOURCE
		);
		$this->plugin->metrics->flush();
	}

	public function test_menu_is_registered_with_the_needs_attention_bubble(): void {
		global $submenu, $wpdb;
		$wpdb->update( "{$wpdb->prefix}svmp_deliveries", array( 'status' => 'needs_admin' ), array( 'status' => 'pending' ), array( '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->event( 1, array( 'type' => 'simple', 'name' => 'Admin UI', 'sku' => 'ADMIN-1' ) );
		$wpdb->query( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		delete_transient( 'svmp_admin_bubble' );

		global $menu;
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Test isolation.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Test isolation.
		( new AdminUi( $this->plugin->roles ) )->menu();
		$items = array_values( array_filter( (array) $menu, static fn ( array $item ): bool => AdminUi::SLUG === $item[2] ) );
		$this->assertCount( 1, $items, 'A dedicated top-level Product Sync menu.' );
		$this->assertStringContainsString( 'awaiting-mod', $items[0][0], 'The bubble shows work for a human.' );
		$this->assertStringContainsString( 'svmp_view', $items[0][1] );
		$subs = array_column( (array) ( $submenu[ AdminUi::SLUG ] ?? array() ), 2 );
		$this->assertContains( AdminUi::SLUG_CONNECTIONS, $subs, 'Website Connections lives under it on the Hub.' );

		// A store has one screen, so its menu is a single item without submenu duplicates.
		$this->plugin->roles->setRole( \Svmpforge\ProductSync\Roles\Role::Node );
		$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Test isolation.
		$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Test isolation.
		( new AdminUi( $this->plugin->roles ) )->menu();
		$this->assertCount( 1, array_filter( (array) $menu, static fn ( array $item ): bool => AdminUi::SLUG === $item[2] ) );
		$this->assertArrayNotHasKey( AdminUi::SLUG, $submenu, 'No submenu entries on a store.' );
		$this->plugin->roles->setRole( \Svmpforge\ProductSync\Roles\Role::Hub );

		ob_start();
		( new AdminUi( $this->plugin->roles ) )->render();
		$this->assertStringContainsString( 'svmp-admin-root', (string) ob_get_clean() );
	}

	public function test_dashboard_metrics_counts_match_the_queue(): void {
		$this->event( 1, array( 'type' => 'simple', 'name' => 'Admin UI', 'sku' => 'ADMIN-1', 'regular_price' => '10.00' ) );
		$r = rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/dashboard/metrics' ) );
		$this->assertSame( 200, $r->get_status() );
		$k = $r->get_data()['kpis'];
		$this->assertSame( 2, $k['sites_total'], 'The paired store and the source.' );
		$this->assertSame( 1, $k['pending'], 'One delivery waiting for the store.' );
		$this->assertSame( 0, $k['failed'] );
		$this->assertSame( 1, $k['products_source'] );
		$this->assertSame( 1, $k['events_received'] );
		$this->assertCount( 2, $r->get_data()['by_site'] );
		$store = array_values( array_filter( $r->get_data()['by_site'], fn ( array $s ): bool => $s['site_id'] === $this->store ) )[0];
		$this->assertSame( 1, $store['pending'] );
		$this->assertCount( 24, $store['buckets_24h'] );

		// The copy applies: the hour's bucket turns healthy and pending drops.
		$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		$this->plugin->metrics->flush();
		$r     = rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/dashboard/metrics' ) );
		$k     = $r->get_data()['kpis'];
		$store = array_values( array_filter( $r->get_data()['by_site'], fn ( array $s ): bool => $s['site_id'] === $this->store ) )[0];
		$this->assertSame( array( 0, 1, 100.0 ), array( $k['pending'], $k['deliveries_succeeded'], $k['success_rate'] ) );
		$this->assertSame( 'ok', end( $store['buckets_24h'] )['health'] );
		$this->assertSame( 1, $store['succeeded_24h'] );
	}

	public function test_dashboard_feed_lists_the_latest_deliveries(): void {
		$this->event( 1, array( 'type' => 'simple', 'name' => 'Admin UI', 'sku' => 'ADMIN-1' ) );
		$this->as( 'hub', fn () => $this->plugin->dispatcher->tick( $this->store ) );
		$r = rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/dashboard/feed' ) );
		$this->assertSame( 200, $r->get_status() );
		$items = $r->get_data()['items'];
		$this->assertNotEmpty( $items );
		$this->assertSame( array( 'succeeded', 'ADMIN-1', $this->store ), array( $items[0]['status'], $items[0]['sku'], $items[0]['to'] ) );

		// A viewer without the capability is refused.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/dashboard/feed' ) )->get_status() );
	}
}
