<?php
/**
 * Per-destination rules applied at dispatch (canonical spec §16, TC-FX-*).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\FieldHasher;
use WP_UnitTestCase;

final class RulesTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcegg';

	private const REL = 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FG';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => self::REL, 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( "{$wpdb->prefix}svmp_sites", array( 'site_id' => self::SOURCE, 'url' => 'https://source.example', 'host' => 'source.example', 'status' => 'active', 'currency' => 'USD', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->plugin->rule_repo->flush();
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	private function rules( string $scope, string $id, array $definition ): void {
		$current = $this->plugin->rule_repo->active( $scope, $id );
		$this->plugin->rules->save( $scope, $id, $definition, (int) ( $current['version'] ?? 0 ), '', 1 );
	}

	private function event( string $type, int $source_id, int $version, array $changed, array $all ): array {
		++$this->n;
		return $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4ZC' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
					'schema'         => 1,
					'emitting_site'  => self::SOURCE,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array( 'type' => 'user', 'id' => 1 ),
					'type'           => $type,
					'source_id'      => $source_id,
					'product_type'   => 'simple',
					'version'        => $version,
					'changed_fields' => $changed,
					'fields'         => array_intersect_key( $all, array_flip( $changed ) ),
					'field_hashes'   => FieldHasher::hashAll( $all ),
				),
			),
			self::SOURCE
		)[0];
	}

	private static function product( int $id, array $over = array() ): array {
		return $over + array(
			'type'          => 'simple',
			'name'          => 'Rules ' . $id,
			'slug'          => 'rules-' . $id,
			'status'        => 'publish',
			'sku'           => 'RULES-' . $id,
			'regular_price' => '25.00',
			'description'   => 'Source description',
			'categories'    => array( array( 'term_id' => 71, 'slug' => 'outlet', 'name' => 'Outlet', 'parent' => 0 ) ),
		);
	}

	private function create( int $id, array $over = array() ): string {
		$all = self::product( $id, $over );
		return (string) $this->event( 'product.created', $id, 1, array_keys( $all ), $all )['gpid'];
	}

	private function get( string $route, array $query ): array {
		$request = new \WP_REST_Request( 'GET', '/svmp/v1' . $route );
		$request->set_query_params( $query );
		return (array) rest_do_request( $request )->get_data();
	}

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	private function delivery( string $gpid ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $gpid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function copy( string $gpid ): \WC_Product {
		return wc_get_product( (int) $this->plugin->identity->row( $gpid, $this->store )['local_id'] );
	}

	public function test_excluded_field_keeps_the_local_value(): void {
		// TC-FX-02: a destination writes its own descriptions.
		$this->rules( 'site', $this->store, array( 'exclude' => array( 'description' ) ) );
		$gpid = $this->create( 301 );
		$this->dispatch();
		$copy = $this->copy( $gpid );
		$this->assertSame( '', $copy->get_description(), 'Never written on create either.' );
		$copy->set_description( 'Store text' );
		$copy->save();

		$v2 = self::product( 301, array( 'description' => 'New source text', 'regular_price' => '30.00' ) );
		$this->event( 'product.updated', 301, 2, array( 'description', 'regular_price' ), $v2 );
		$this->dispatch();
		$copy = $this->copy( $gpid );
		$this->assertSame( 'Store text', $copy->get_description() );
		$this->assertSame( '30.00', $copy->get_regular_price() );
	}

	public function test_images_none_and_price_rule_and_status_opt_in(): void {
		$this->rules(
			'relationship',
			self::REL,
			array(
				'fields' => array(
					'images'        => array( 'mode' => 'none' ),
					'regular_price' => array( 'sync' => true, 'price_rule' => array( 'multiplier' => '1.10', 'rounding' => '0.99', 'currency_guard' => false ) ),
					'status'        => array( 'sync' => true ),
				),
			)
		);
		$gpid = $this->create( 311, array( 'image' => array( 'source_id' => 9, 'sha256' => str_repeat( 'a', 64 ), 'src' => 'https://source.example/a.png', 'filename' => 'a.png', 'mime' => 'image/png' ) ) );
		$this->dispatch();
		$d    = $this->delivery( $gpid );
		$copy = $this->copy( $gpid );
		$this->assertSame( array( 'succeeded', 'fields' ), array( $d['status'], $d['phase'] ), 'No media phase.' );
		$this->assertSame( 0, (int) $copy->get_image_id() );
		$this->assertSame( '27.99', $copy->get_regular_price(), '25.00 × 1.10 = 27.50, ending .99.' );
		$this->assertSame( 'publish', $copy->get_status(), 'Status is synced when a rule opts in.' );
		$this->assertGreaterThan( 0, (int) $d['rule_set_version'] );
	}

	public function test_currency_guard_omits_prices(): void {
		global $wpdb;
		$wpdb->update( "{$wpdb->prefix}svmp_sites", array( 'currency' => 'EUR' ), array( 'site_id' => $this->store ), array( '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$gpid = $this->create( 315 );
		$this->dispatch();
		$this->assertSame( '', $this->copy( $gpid )->get_regular_price(), 'USD source, EUR store, no price rule: no price.' );
		$this->assertStringContainsString( 'currency_mismatch', (string) $this->delivery( $gpid )['warnings'] );
	}

	public function test_product_filter_and_product_level_exclusion(): void {
		$this->rules( 'site', $this->store, array( 'product_filter' => array( 'attr' => 'category', 'op' => 'in', 'value' => array( 'outlet' ) ) ) );
		$in  = $this->create( 321 );
		$out = $this->create( 322, array( 'categories' => array( array( 'term_id' => 72, 'slug' => 'new', 'name' => 'New', 'parent' => 0 ) ) ) );
		$all = self::product( 323, array( 'svmp_rules' => array( 'destinations' => array( $this->store => array( 'excluded' => true ) ) ) ) );
		$own = (string) $this->event( 'product.created', 323, 1, array_keys( $all ), $all )['gpid'];
		$this->dispatch();

		$this->assertSame( 'succeeded', $this->delivery( $in )['status'] );
		$this->assertSame( array( 'excluded', '1' ), array( $this->delivery( $out )['status'], $this->delivery( $out )['is_final'] ) );
		$this->assertStringContainsString( 'site:product_filter', (string) $this->delivery( $out )['last_error_message'] );
		$this->assertSame( 'excluded', $this->delivery( $own )['status'] );
		$this->assertNull( $this->plugin->identity->row( $own, $this->store ) );
	}

	public function test_independent_inventory_ignores_stock(): void {
		$gpid = $this->create( 331 );
		$this->dispatch();
		$copy = $this->copy( $gpid );
		$copy->set_manage_stock( true );
		$copy->save();
		wc_update_product_stock( $copy, 10, 'set' );

		$this->rules( 'relationship', self::REL, array( 'inventory_model' => 'independent' ) );
		++$this->n;
		$this->plugin->intake->accept( array( array( 'event_id' => 'evt_01JAB3K2N4P6R8T0V2X4ZC' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ), 'schema' => 1, 'emitting_site' => self::SOURCE, 'occurred_at' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'actor' => array( 'type' => 'user', 'id' => 1 ), 'type' => 'stock.adjusted', 'source_id' => 331, 'gpid' => $gpid, 'stock' => array( 'target' => $gpid, 'delta' => -4, 'set' => null, 'base_stock_seq' => 0, 'reason' => 'order' ) ) ), self::SOURCE );
		$this->dispatch();
		$this->assertSame( 'excluded', $this->delivery( $gpid )['status'] );
		$this->assertSame( 10, $this->copy( $gpid )->get_stock_quantity() );
	}

	public function test_reincluded_field_never_backfills(): void {
		$this->rules( 'site', $this->store, array( 'exclude' => array( 'description' ) ) );
		$gpid = $this->create( 341 );
		$this->dispatch();

		// v2 changes the description while it is excluded, and the copy falls behind (lost delivery).
		$v2 = self::product( 341, array( 'description' => 'Changed while excluded' ) );
		$e  = $this->event( 'product.updated', 341, 2, array( 'description' ), $v2 );
		$this->plugin->delivery_ops->cancel( $this->plugin->delivery_ops->find( array(), array( 'event_id' => $e['event_id'] ) ) );

		sleep( 1 );
		$this->rules( 'site', $this->store, array() );
		$since = json_decode( (string) $this->plugin->relationships->find( self::REL )['included_since'], true );
		$this->assertArrayHasKey( 'description', $since );

		$v3 = self::product( 341, array( 'description' => 'Changed while excluded', 'regular_price' => '40.00' ) );
		$this->event( 'product.updated', 341, 3, array( 'regular_price' ), $v3 );
		$this->dispatch();
		$copy = $this->copy( $gpid );
		$this->assertSame( '40.00', $copy->get_regular_price() );
		$this->assertSame( '', $copy->get_description(), 'The older description change is not back-filled.' );
	}

	public function test_admin_routes(): void {
		$r = $this->call( 'GET', '/admin/relationships' );
		$this->assertSame( self::REL, $r->get_data()['relationships'][0]['relationship_id'] );
		$rel = $r->get_data()['relationships'][0];

		// Two-way with an incoming field needs a preview.
		$patch = array( 'mode' => 'two_way', 'incoming_fields' => array( 'menu_order' ) );
		$this->assertSame( 428, $this->call( 'PATCH', '/admin/relationships/' . self::REL, $patch + array( 'revision' => $rel['revision'] ) )->get_status() );
		$token = $this->call( 'POST', '/admin/relationships/' . self::REL . '/preview', $patch )->get_data()['confirm_token'];
		$r     = $this->call( 'PATCH', '/admin/relationships/' . self::REL, $patch + array( 'revision' => $rel['revision'], 'confirm_token' => $token ) );
		$this->assertSame( 200, $r->get_status(), wp_json_encode( $r->get_data() ) );
		$this->assertSame( array( 'two_way', array( 'menu_order' ) ), array( $r->get_data()['mode'], $r->get_data()['incoming_fields'] ) );
		$this->assertSame( 409, $this->call( 'PATCH', '/admin/relationships/' . self::REL, array( 'local_edit_policy' => 'allow_and_keep', 'revision' => $rel['revision'] ) )->get_status(), 'Stale revision.' );

		// Rules: invalid, stale and effective view.
		$this->assertSame( 422, $this->call( 'PUT', '/admin/sites/' . $this->store . '/rules', array( 'definition' => array( 'fields' => array( 'descripton' => false ) ) ) )->get_status() );
		$this->assertSame( 201, $this->call( 'PUT', '/admin/sites/' . $this->store . '/rules', array( 'definition' => array( 'exclude' => array( 'description' ) ), 'base_version' => 0 ) )->get_status() );
		$this->assertSame( 409, $this->call( 'PUT', '/admin/sites/' . $this->store . '/rules', array( 'definition' => array(), 'base_version' => 0 ) )->get_status(), 'Stale base_version.' );
		$eff = $this->get( '/admin/rules/effective', array( 'relationship_id' => self::REL, 'product_type' => 'simple' ) );
		$row = array_values( array_filter( $eff['fields'], static fn ( $f ) => 'description' === $f['field'] ) )[0];
		$this->assertSame( array( false, 'overridden', 'site' ), array( $row['synced'], $row['state'], $row['origin']['scope'] ) );
		$this->assertContains( 'external_url', array_column( $this->get( '/admin/fields', array( 'product_types' => 'external' ) )['fields'], 'field' ) );
		$this->assertNotContains( 'external_url', array_column( $this->get( '/admin/fields', array( 'product_types' => 'simple' ) )['fields'], 'field' ) );
		$this->assertCount( 1, $this->get( '/admin/rules/versions', array( 'scope' => 'site', 'scope_id' => $this->store ) )['versions'] );

		// Deleting needs the destination's name or ID.
		$this->assertSame( 428, $this->call( 'DELETE', '/admin/relationships/' . self::REL )->get_status() );
		$this->assertTrue( $this->call( 'DELETE', '/admin/relationships/' . self::REL, array( 'confirm_name' => $this->store ) )->get_data()['deleted'] );
	}
}
