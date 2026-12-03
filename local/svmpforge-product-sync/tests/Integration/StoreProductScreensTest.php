<?php
/**
 * Product Sync on a store's own WooCommerce screens: the Products list (column, filter, bulk
 * actions, attention notice) and the product edit screen (tab, sidebar box, notice, locks), with
 * the store routes that ask the Hub.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Admin\AdminBarStatus;
use Svmpforge\ProductSync\Admin\FieldLabels;
use Svmpforge\ProductSync\Admin\ProductListScreen;
use Svmpforge\ProductSync\Admin\ProductScreen;
use Svmpforge\ProductSync\Core\NodeHeartbeat;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Detection\ProductListener;
use Svmpforge\ProductSync\Node\NetworkStatus;
use WC_Product_Simple;
use WP_UnitTestCase;

final class StoreProductScreensTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcesp';

	private const DEST = 'site_destspsp';

	private const REL = 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8SP';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		$now = gmdate( 'Y-m-d H:i:s' );
		$this->relationship( self::REL, self::SOURCE, $this->store );
		foreach ( array(
			self::SOURCE => 'Source shop',
			self::DEST   => 'Dest shop',
		) as $site => $name ) {
			$host = strtolower( str_replace( ' ', '-', $name ) ) . '.example';
			$GLOBALS['wpdb']->insert( "{$GLOBALS['wpdb']->prefix}svmp_sites", array( 'site_id' => $site, 'name' => $name, 'url' => 'https://' . $host, 'host' => $host, 'status' => 'active', 'currency' => 'USD', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->plugin->rule_repo->flush();
	}

	public function tear_down(): void {
		$_POST = array();
		$this->tearDownSites();
		parent::tear_down();
	}

	private function relationship( string $id, string $source, string $destination ): void {
		$now = gmdate( 'Y-m-d H:i:s' );
		$GLOBALS['wpdb']->insert( "{$GLOBALS['wpdb']->prefix}svmp_relationships", array( 'relationship_id' => $id, 'source_site' => $source, 'destination_site' => $destination, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * A product from the source store; returns its GPID.
	 *
	 * @param int                  $id      Source product ID.
	 * @param array<string, mixed> $over    Field overrides.
	 * @param string               $type    Event type.
	 * @param int                  $version Version.
	 */
	private function event( int $id, array $over = array(), string $type = 'product.created', int $version = 1 ): string {
		++$this->n;
		$all = $over + array(
			'type'          => 'simple',
			'name'          => 'Store screen product ' . $id,
			'sku'           => 'SSP-' . $id,
			'status'        => 'publish',
			'regular_price' => '20.00',
			'description'   => 'Source text ' . $id,
		);
		return (string) $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4SP' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
					'schema'         => 1,
					'emitting_site'  => self::SOURCE,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array(
						'type' => 'user',
						'id'   => 1,
					),
					'type'           => $type,
					'source_id'      => $id,
					'product_type'   => 'simple',
					'version'        => $version,
					'changed_fields' => array_keys( $all ),
					'fields'         => $all,
					'field_hashes'   => FieldHasher::hashAll( $all ),
				),
			),
			self::SOURCE
		)[0]['gpid'];
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	/**
	 * A store route, called on the store.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body.
	 */
	private function store( string $method, string $route, array $body = array() ): \WP_REST_Response {
		return $this->as( 'node', fn () => $this->call( $method, $route, $body ) );
	}

	/**
	 * One product of a `GET admin/store/products` answer.
	 *
	 * @param \WP_REST_Response $r  Answer.
	 * @param int               $id Product.
	 * @return array<string, mixed>
	 */
	private static function product( \WP_REST_Response $r, int $id ): array {
		return ( (array) $r->get_data()['products'] )[ $id ];
	}

	public function test_a_received_copy_shows_its_source_and_can_be_resynced_and_unlinked(): void {
		$gpid = $this->event( 901 );
		$this->dispatch();
		$local = (int) $this->plugin->identity->row( $gpid, $this->store )['local_id'];
		$this->assertSame( 'copy', get_post_meta( $local, '_svmp_role', true ) );

		$r = $this->store( 'GET', '/admin/store/products?detail=1&ids=' . $local );
		$this->assertSame( 200, $r->get_status() );
		$p = self::product( $r, $local );
		$n = $p['network'];
		$this->assertSame( array( 'copy', 'Received · in sync' ), array( $p['role'], $p['label'] ), 'This store’s own view.' );
		$this->assertSame( array( 'copy', 'Source shop', 901, 'shared' ), array( $n['role'], $n['source']['name'], $n['source']['local_id'], $n['stock'] ) );
		$this->assertSame( 'https://source-shop.example/wp-admin/post.php?post=901&action=edit', $n['source']['edit_url'] );
		$this->assertSame( array( 1, 1, null ), array( $n['version'], $n['applied_version'], $n['failing'] ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $n['last_synced_at'] );
		$this->assertSame( 'https://shop.example/wp-admin/admin.php?page=svmp-product-sync#/products/' . $gpid, $p['hub_url'] );
		$this->assertSame( 'Source shop', NetworkStatus::directory()['names'][ self::SOURCE ], 'Names are kept for the next page load.' );

		// The next version cannot be applied.
		$this->event( 901, array( 'regular_price' => '25.00' ), 'product.updated', 2 );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin', last_error_code = 'SVMP-E3204', attempts = 1, max_attempts = 8 WHERE gpid = %s AND version = 2", $gpid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$n = self::product( $this->store( 'GET', '/admin/store/products?detail=1&fresh=1&ids=' . $local ), $local )['network'];
		$this->assertSame( array( 2, 1, 'needs_admin', 'SVMP-E3204' ), array( $n['version'], $n['applied_version'], $n['failing']['status'], $n['failing']['code'] ) );

		$a = $this->store( 'GET', '/admin/store/attention' )->get_data();
		$this->assertSame( array( 1, array( $local ), true, false ), array( $a['count'], $a['ids'], $a['reachable'], $a['dismissed'] ) );
		$this->assertSame( admin_url( 'admin.php?page=svmp-product-sync#/products/attention' ), $a['hub_url'] );
		$this->assertSame( 200, $this->store( 'POST', '/admin/store/attention/dismiss' )->get_status() );
		$this->assertTrue( $this->store( 'GET', '/admin/store/attention' )->get_data()['dismissed'], 'Dismissed for a day.' );

		// "Resync now" retries the failed update; it then applies.
		$r = $this->store( 'POST', '/admin/store/products/resync', array( 'ids' => array( $local ) ) );
		$this->assertSame( array( 202, 1, 1 ), array( $r->get_status(), $r->get_data()['products'], $r->get_data()['queued'] ) );
		$this->dispatch();
		$n = self::product( $this->store( 'GET', '/admin/store/products?detail=1&fresh=1&ids=' . $local ), $local )['network'];
		$this->assertSame( array( 2, null ), array( $n['applied_version'], $n['failing'] ) );
		$this->assertSame( '25.00', wc_get_product( $local )->get_regular_price() );

		// Product Sync rights are enough: WooCommerce's own product capabilities are not needed.
		$strip = static fn ( array $all ): array => array_filter( $all, static fn ( $cap ): bool => ! str_contains( (string) $cap, 'product' ), ARRAY_FILTER_USE_KEY );
		add_filter( 'user_has_cap', $strip );
		$this->assertArrayHasKey( $local, (array) $this->store( 'GET', '/admin/store/products?ids=' . $local )->get_data()['products'] );
		remove_filter( 'user_has_cap', $strip );

		// Unlinking keeps the product as a normal one and tells the Hub.
		$r = $this->store( 'POST', '/admin/store/products/unlink', array( 'id' => $local ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( 'detached', get_post_meta( $local, '_svmp_role', true ) );
		$this->assertSame( 'detached', $this->plugin->identity->row( $gpid, $this->store )['copy_state'] );
		$this->assertSame( 'Unlinked', ProductListScreen::state( $local )['label'] );
		$this->assertSame( 400, $this->store( 'POST', '/admin/store/products/unlink', array( 'id' => $local ) )->get_status(), 'Only a linked copy can be unlinked.' );

		// People without Product Sync rights see nothing and change nothing.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->store( 'GET', '/admin/store/products?ids=' . $local )->get_status() );
		$this->assertSame( 403, $this->store( 'POST', '/admin/store/products/resync', array( 'ids' => array( $local ) ) )->get_status() );
		$this->assertSame( 403, $this->store( 'POST', '/admin/store/products/unlink', array( 'id' => $local ) )->get_status() );
		wp_set_current_user( $this->admin );
	}

	public function test_a_primary_product_shows_its_copies_and_saves_where_it_syncs(): void {
		( new ProductListener( $this->plugin->capture ) )->register();
		$product = new WC_Product_Simple();
		$product->set_props(
			array(
				'name'          => 'Store primary',
				'sku'           => 'SSP-PRIMARY',
				'regular_price' => '15.00',
				'status'        => 'publish',
			)
		);
		$id = $product->save();
		$this->plugin->capture->flush();
		$this->as( 'node', fn () => $this->plugin->pusher->push() );
		$gpid = (string) get_post_meta( $id, '_svmp_gpid', true );
		$this->assertSame( 'source', get_post_meta( $id, '_svmp_role', true ) );

		// Not sent anywhere yet.
		$r = $this->store( 'GET', '/admin/store/products?detail=1&ids=' . $id );
		$n = self::product( $r, $id )['network'];
		$this->assertSame( array( 'source', 0, array() ), array( $n['role'], $n['summary']['copies'], $r->get_data()['stores'] ) );

		// A store receives it and has the current version.
		$this->relationship( 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8SQ', $this->store, self::DEST );
		$this->plugin->identity->upsertCopy(
			$gpid,
			self::DEST,
			'product',
			77,
			array(
				'applied_version' => (int) $this->plugin->states->get( $gpid )['version'],
				'last_synced_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
		$r = $this->store( 'GET', '/admin/store/products?detail=1&fresh=1&ids=' . $id );
		$n = self::product( $r, $id )['network'];
		$this->assertSame( array( 1, 1, array(), array() ), array( $n['summary']['copies'], $n['summary']['in_sync'], $n['summary']['failing'], $n['summary']['pending'] ) );
		$this->assertSame( array( self::DEST, 'Dest shop', 'in_sync', 'ok' ), array( $n['stores'][0]['site_id'], $n['stores'][0]['name'], $n['stores'][0]['key'], $n['stores'][0]['cls'] ) );
		$this->assertSame( 'shared', $n['stock'] );
		$this->assertSame(
			array(
				array(
					'site_id' => self::DEST,
					'name'    => 'Dest shop',
				),
			),
			$r->get_data()['stores']
		);

		// The product data tab offers those stores.
		set_current_screen( 'product' );
		$screen          = new ProductScreen( $this->plugin->networkStatus() );
		$GLOBALS['post'] = get_post( $id );
		ob_start();
		$screen->panel();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Primary product', $html );
		$this->assertStringContainsString( 'value="all" checked=\'checked\'', $html );
		$this->assertStringContainsString( 'name="svmp_sync_to[]" value="' . self::DEST . '" checked=\'checked\'', $html );
		$this->assertArrayHasKey( 'svmp_sync', $screen->tab( array() ) );
		ob_start();
		$screen->renderMetaBox( $GLOBALS['post'] );
		$this->assertStringContainsString( 'data-svmp-resync', (string) ob_get_clean() );

		// "Only to selected stores" with none ticked, then all of them, then none at all.
		$save = function ( array $post ) use ( $screen, $id ): ?array {
			$_POST   = $post;
			$product = wc_get_product( $id );
			$screen->save( $product );
			$product->save();
			$rules = json_decode( (string) get_post_meta( $id, '_svmp_product_rules', true ), true );
			return is_array( $rules ) ? $rules : null;
		};
		$this->assertSame(
			array( 'destinations' => array( self::DEST => array( 'excluded' => true ) ) ),
			$save(
				array(
					'svmp_sync_mode'  => 'some',
					'svmp_sync_known' => array( self::DEST ),
				)
			)
		);
		$this->assertNull(
			$save(
				array(
					'svmp_sync_mode'  => 'some',
					'svmp_sync_known' => array( self::DEST ),
					'svmp_sync_to'    => array( self::DEST ),
				)
			),
			'Every store ticked: nothing to keep.'
		);
		$this->assertSame( array( 'excluded' => true ), $save( array( 'svmp_sync_mode' => 'none' ) ) );
		$this->assertSame( 'Not synced', ProductListScreen::state( $id )['label'] );
		$this->assertNull( $save( array( 'svmp_sync_mode' => 'all' ) ) );
		$this->assertNull( $save( array( 'svmp_sync_mode' => 'sideways' ) ), 'Unknown choices are ignored.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertNull( $save( array( 'svmp_sync_mode' => 'none' ) ), 'Changing it needs the operate capability.' );
		wp_set_current_user( $this->admin );

		// The Products list: column, bulk actions, and "Resync" through the Hub.
		$copy = new WC_Product_Simple();
		$copy->set_props( array( 'name' => 'Some copy' ) );
		$copy_id = $copy->save();
		update_post_meta( $copy_id, '_svmp_role', 'copy' );
		$list = new ProductListScreen( $this->plugin->roles, $this->plugin->networkStatus() );
		$this->assertSame( array( 'cb', 'name', 'svmp_sync', 'date' ), array_keys( $list->column( array( 'cb' => '', 'name' => 'Name', 'date' => 'Date' ) ) ) );
		$this->assertArrayHasKey( 'svmp_exclude', $list->bulkActions( array() ) );
		$query = static function ( string $url ): array {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
			return array_intersect_key( $args, array_flip( array( 'svmp_done', 'svmp_n', 'svmp_skipped' ) ) );
		};
		$this->assertSame(
			array(
				'svmp_done'    => 'exclude',
				'svmp_n'       => '1',
				'svmp_skipped' => '1',
			),
			$query( $list->handleBulk( 'edit.php?post_type=product', 'svmp_exclude', array( $id, $copy_id ) ) ),
			'A received copy follows its source.'
		);
		$this->assertTrue( ProductListScreen::state( $id )['excluded'] );
		$query( $list->handleBulk( 'edit.php?post_type=product', 'svmp_include', array( $id ) ) );
		$this->assertFalse( ProductListScreen::state( $id )['excluded'] );
		$this->assertSame( 'Primary · sending', ProductListScreen::state( $id )['label'], 'The change is on its way to the Hub.' );
		$this->assertSame(
			array(
				'svmp_done'    => 'resync',
				'svmp_n'       => '1',
				'svmp_skipped' => '0',
			),
			$query( $this->as( 'node', fn () => $list->handleBulk( 'edit.php?post_type=product', 'svmp_resync', array( $id ) ) ) )
		);
		ob_start();
		$list->renderColumn( 'svmp_sync', $id );
		$this->assertStringContainsString( 'data-svmp-sync="' . $id . '"', (string) ob_get_clean() );
	}

	public function test_copy_notice_locks_field_names_and_toolbar(): void {
		$product = new WC_Product_Simple();
		$product->set_props(
			array(
				'name' => 'Locked copy',
				'sku'  => 'SSP-LOCK',
			)
		);
		$id = $product->save();
		update_post_meta( $id, '_svmp_role', 'copy' );
		update_post_meta( $id, '_svmp_gpid', 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8SP' );
		update_post_meta( $id, '_svmp_source_site', self::SOURCE );
		update_post_meta( $id, '_svmp_field_hashes', (string) wp_json_encode( array_fill_keys( array( 'name', 'sku', 'regular_price', 'description', 'upsell_gpids' ), 'x' ) ) );
		update_post_meta( $id, '_svmp_incoming_fields', '["regular_price"]' );
		update_post_meta( $id, '_svmp_excluded_fields', '["description"]' );
		$this->assertSame( array( 'name', 'sku', 'upsell_ids' ), ProductScreen::lockedFields( $id ), 'Sent fields minus incoming and excluded, as the editor names them.' );

		set_current_screen( 'product' );
		$GLOBALS['post'] = get_post( $id );
		$screen          = new ProductScreen( $this->plugin->networkStatus() );
		ob_start();
		$screen->notice();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'This product is received from <span data-svmp-source-name>the source store</span>.', $html, 'No name until the Hub has told one.' );
		$this->assertStringContainsString( 'On this store you can edit every field without a lock.', $html );
		update_option(
			NetworkStatus::DIRECTORY,
			array(
				'names'  => array( self::SOURCE => 'Source shop' ),
				'stores' => array(),
			)
		);
		update_post_meta( $id, '_svmp_field_hashes', (string) wp_json_encode( array_fill_keys( array( 'name', 'slug', 'status', 'featured', 'sku', 'global_unique_id', 'regular_price', 'sale_price', 'tax_status', 'manage_stock', 'backorders', 'weight', 'shipping_class', 'image', 'brands', 'attributes', 'upsell_gpids', 'downloads', 'purchase_note' ), 'x' ) ) );
		update_post_meta( $id, '_svmp_incoming_fields', '[]' );
		update_post_meta( $id, '_svmp_excluded_fields', '[]' );
		ob_start();
		$screen->notice();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'received from <span data-svmp-source-name>Source shop</span>', $html );
		$this->assertStringContainsString( 'On this store you can edit: description, short description, categories, and tags.', $html );

		update_post_meta( $id, '_svmp_edit_policy', 'allow_and_keep' );
		$this->assertSame( array(), ProductScreen::lockedFields( $id ), 'Allow policies tell instead of locking.' );
		update_post_meta( $id, '_svmp_modified_fields', '{"description":"2026-10-19T00:00:00Z"}' );
		$state = ProductListScreen::state( $id );
		$this->assertSame( array( 'Received · modified here', 'Description edited locally' ), array( $state['label'], $state['detail'] ) );

		// Field names by product type: a variable product's prices live on its variations.
		$this->assertSame( array( 'description', 'sale price' ), FieldLabels::labels( array( 'sale_price', 'description', 'date_on_sale_from_gmt' ) ) );
		$this->assertContains( 'regular price', FieldLabels::editable( array( 'name' ), 'simple' ) );
		$this->assertNotContains( 'regular price', FieldLabels::editable( array( 'name' ), 'variable' ) );

		// The box stays below Publish in an order saved before it existed.
		$this->assertSame( 'submitdiv,svmp-product-sync,postimagediv', $screen->boxOrder( array( 'side' => 'submitdiv,postimagediv' ) )['side'] );
		$this->assertSame( 'postimagediv,svmp-product-sync', $screen->boxOrder( array( 'side' => 'postimagediv,svmp-product-sync' ) )['side'], 'A moved box stays where it was put.' );
		$this->assertSame( '', $screen->boxOrder( '' ) );

		// The toolbar tells whether the store reaches its Hub.
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		set_current_screen( 'edit-product' );
		$bar = new \WP_Admin_Bar();
		( new AdminBarStatus( $this->plugin->node_credentials ) )->node( $bar );
		$this->assertStringContainsString( 'Product Sync: connected', $bar->get_node( 'svmp-status' )->title );
		update_option(
			NodeHeartbeat::CONTACT,
			array(
				'ok' => false,
				'at' => time(),
			)
		);
		$bar = new \WP_Admin_Bar();
		( new AdminBarStatus( $this->plugin->node_credentials ) )->node( $bar );
		$this->assertStringContainsString( 'Product Sync: Hub not reachable', $bar->get_node( 'svmp-status' )->title );
	}
}
