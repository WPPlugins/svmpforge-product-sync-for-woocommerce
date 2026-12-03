<?php
/**
 * Settings screen rules: named exclusions, what a store does with missing categories, tags, brands
 * and shipping classes, match counts, terms, and the network settings outside rule documents.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\Conflicts\ConflictService;
use Svmpforge\ProductSync\Rest\Admin\RulesController;
use WP_UnitTestCase;

final class SettingsRulesTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcess';

	private const REL = 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8SS';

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
		foreach ( array( RulesController::DEFAULT_CONFLICT_OPTION, ConflictService::WINDOW_OPTION, ConflictService::MASTER_OPTION ) as $option ) {
			delete_option( $option );
		}
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * Save a scope's rules.
	 *
	 * @param string               $scope      Scope.
	 * @param string               $id         Scope ID.
	 * @param array<string, mixed> $definition Document.
	 */
	private function rules( string $scope, string $id, array $definition ): void {
		$current = $this->plugin->rule_repo->active( $scope, $id );
		$this->plugin->rules->save( $scope, $id, $definition, (int) ( $current['version'] ?? 0 ), '', 1 );
	}

	/**
	 * Source product fields.
	 *
	 * @param int                  $id   Source ID.
	 * @param array<string, mixed> $over Overrides.
	 * @return array<string, mixed>
	 */
	private static function product( int $id, array $over = array() ): array {
		return $over + array(
			'type'          => 'simple',
			'name'          => 'Settings ' . $id,
			'slug'          => 'settings-' . $id,
			'status'        => 'publish',
			'sku'           => 'SET-' . $id,
			'regular_price' => '25.00',
			'description'   => 'Source description',
			'categories'    => array(
				array(
					'term_id' => 71,
					'slug'    => 'outlet',
					'name'    => 'Outlet',
					'parent'  => 0,
				),
			),
		);
	}

	/**
	 * A product created on the source; returns its GPID.
	 *
	 * @param int                  $id   Source ID.
	 * @param array<string, mixed> $over Overrides.
	 */
	private function create( int $id, array $over = array() ): string {
		++$this->n;
		$all = self::product( $id, $over );
		return (string) $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4SS' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
					'schema'         => 1,
					'emitting_site'  => self::SOURCE,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array(
						'type' => 'user',
						'id'   => 1,
					),
					'type'           => 'product.created',
					'source_id'      => $id,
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

	private function dispatch(): void {
		$this->as( 'hub', fn () => $this->plugin->dispatcher->run() );
	}

	/**
	 * Latest delivery of a product.
	 *
	 * @param string $gpid Product.
	 * @return array<string, mixed>
	 */
	private function delivery( string $gpid ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $gpid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The copy on the store.
	 *
	 * @param string $gpid Product.
	 */
	private function copy( string $gpid ): \WC_Product {
		return wc_get_product( (int) $this->plugin->identity->row( $gpid, $this->store )['local_id'] );
	}

	public function test_named_exclusions_skip_keep_fields_and_keep_drafts(): void {
		$this->rules(
			'network',
			'',
			array(
				'create_status' => 'publish',
				'fields'        => array( 'status' => array( 'sync' => true ) ),
				'exclusions'    => array(
					array(
						'id'     => 'exc_skiptest',
						'name'   => 'Skip test SKUs',
						'when'   => array(
							'attr'  => 'sku',
							'op'    => 'matches',
							'value' => 'TEST-*',
						),
						'action' => 'skip',
					),
					array(
						'id'     => 'exc_localdesc',
						'name'   => 'Local descriptions for the outlet',
						'when'   => array(
							'attr'  => 'category',
							'op'    => 'in',
							'value' => array( 'outlet' ),
						),
						'action' => 'fields',
						'fields' => array( 'description' ),
					),
					array(
						'id'     => 'exc_giftcard',
						'name'   => 'Gift cards as drafts',
						'when'   => array(
							'attr'  => 'tag',
							'op'    => 'in',
							'value' => array( 'gift-card' ),
						),
						'action' => 'draft',
					),
					array(
						'id'      => 'exc_disabled',
						'name'    => 'Switched off',
						'enabled' => false,
						'when'    => array(
							'attr'  => 'sku',
							'op'    => 'matches',
							'value' => '*',
						),
						'action'  => 'skip',
					),
				),
			)
		);
		$new     = array(
			array(
				'term_id' => 72,
				'slug'    => 'new',
				'name'    => 'New',
				'parent'  => 0,
			),
		);
		$skipped = $this->create( 501, array( 'sku' => 'TEST-501' ) );
		$outlet  = $this->create( 502 );
		$gift    = $this->create(
			503,
			array(
				'categories' => $new,
				'tags'       => array(
					array(
						'term_id' => 81,
						'slug'    => 'gift-card',
						'name'    => 'Gift card',
						'parent'  => 0,
					),
				),
			)
		);
		$plain   = $this->create( 504, array( 'categories' => $new ) );
		$this->dispatch();

		$this->assertSame( 'excluded', $this->delivery( $skipped )['status'] );
		$this->assertStringContainsString( 'rule “Skip test SKUs”', (string) $this->delivery( $skipped )['last_error_message'] );
		$this->assertNull( $this->plugin->identity->row( $skipped, $this->store ) );

		$this->assertSame( 'succeeded', $this->delivery( $outlet )['status'] );
		$this->assertSame( '', $this->copy( $outlet )->get_description(), 'The fields exclusion keeps the description off this product.' );
		$this->assertSame( '25.00', $this->copy( $outlet )->get_regular_price() );

		$this->assertSame( 'draft', $this->copy( $gift )->get_status(), 'Kept as a draft although status syncs.' );
		$this->assertSame( 'publish', $this->copy( $plain )->get_status() );
		$this->assertSame( 'Source description', $this->copy( $plain )->get_description() );

		$eff = $this->call( 'GET', '/admin/rules/effective?relationship_id=' . self::REL . '&gpid=' . $skipped )->get_data();
		$this->assertSame( array( false, 'rule “Skip test SKUs”' ), array( $eff['eligible'], $eff['excluded_by'] ) );
	}

	public function test_rule_documents_refuse_bad_exclusions_and_options(): void {
		$x = array(
			'id'     => 'exc_abcd',
			'name'   => 'One',
			'when'   => array(
				'attr'  => 'shipping_class',
				'op'    => 'in',
				'value' => array( 'bulky' ),
			),
			'action' => 'skip',
		);
		foreach ( array(
			'duplicate id'          => array( 'exclusions' => array( $x, $x ) ),
			'bad id'                => array( 'exclusions' => array( array( 'id' => 'x1' ) + $x ) ),
			'no name'               => array( 'exclusions' => array( array( 'name' => '' ) + $x ) ),
			'unknown action'        => array( 'exclusions' => array( array( 'action' => 'delete' ) + $x ) ),
			'fields without fields' => array( 'exclusions' => array( array( 'action' => 'fields' ) + $x ) ),
			'unknown condition'     => array( 'exclusions' => array( array( 'when' => array( 'attr' => 'colour', 'op' => 'in', 'value' => array( 'red' ) ) ) + $x ) ),
			'missing for tags'      => array( 'fields' => array( 'tags' => array( 'missing' => 'maybe' ) ) ),
			'missing for images'    => array( 'fields' => array( 'images' => array( 'missing' => 'skip' ) ) ),
			'shipping class option' => array( 'shipping_class_missing' => 'drop' ),
		) as $case => $definition ) {
			$this->assertSame( 422, $this->call( 'POST', '/admin/rules/preview', array( 'scope' => 'network', 'definition' => $definition ) )->get_status(), $case );
		}

		$ok = $this->call(
			'POST',
			'/admin/rules/preview',
			array(
				'scope'      => 'network',
				'definition' => array(
					'exclusions'             => array( $x ),
					'fields'                 => array(
						'categories' => array( 'missing' => 'fail' ),
						'tags'       => array(
							'mode'    => 'sync',
							'missing' => 'skip',
						),
					),
					'shipping_class_missing' => 'empty',
				),
			)
		);
		$this->assertSame( 200, $ok->get_status(), wp_json_encode( $ok->get_data() ) );
	}

	public function test_missing_categories_tags_and_shipping_classes(): void {
		// Default: missing terms are created, a missing shipping class is left empty (the store still gets the product).
		$created = $this->create( 511 );
		$freight = $this->create( 512, array( 'shipping_class' => 'freight' ) );
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $created )['status'] );
		$this->assertSame( array( 'outlet' ), wp_get_post_terms( $this->copy( $created )->get_id(), 'product_cat', array( 'fields' => 'slugs' ) ) );
		$this->assertSame( array( 'succeeded', 0 ), array( $this->delivery( $freight )['status'], $this->copy( $freight )->get_shipping_class_id() ) );

		// Missing categories fail; missing tags and shipping classes are left out.
		$this->rules(
			'site',
			$this->store,
			array(
				'fields'                 => array(
					'categories' => array( 'missing' => 'fail' ),
					'tags'       => array( 'missing' => 'skip' ),
				),
				'shipping_class_missing' => 'empty',
			)
		);
		$this->plugin->rule_repo->flush();
		$tag_skipped = array(
			array(
				'term_id' => 91,
				'slug'    => 'never-here',
				'name'    => 'Never here',
				'parent'  => 0,
			),
		);
		$fails  = $this->create(
			513,
			array(
				'categories' => array(
					array(
						'term_id' => 73,
						'slug'    => 'not-on-the-store',
						'name'    => 'Not on the store',
						'parent'  => 0,
					),
				),
			)
		);
		$leaves = $this->create(
			514,
			array(
				'tags'           => $tag_skipped,
				'shipping_class' => 'freight',
			)
		);
		$this->dispatch();
		$this->assertSame( 'SVMP-E3204', $this->delivery( $fails )['last_error_code'] );
		$this->assertSame( 'succeeded', $this->delivery( $leaves )['status'] );
		$copy = $this->copy( $leaves );
		$this->assertSame( array(), wp_get_post_terms( $copy->get_id(), 'product_tag', array( 'fields' => 'slugs' ) ) );
		$this->assertSame( 0, $copy->get_shipping_class_id() );
		$this->assertStringContainsString( 'terms_left_out', (string) $this->delivery( $leaves )['warnings'] );
		$this->assertStringContainsString( 'shipping_class_left_out', (string) $this->delivery( $leaves )['warnings'] );
		$this->assertEmpty( term_exists( 'never-here', 'product_tag' ) );

		// A category left out entirely: WooCommerce gives the product its default category.
		$fallback = wp_insert_term( 'Store default', 'product_cat' );
		update_option( 'default_product_cat', $fallback['term_id'] );
		$this->rules( 'site', $this->store, array( 'fields' => array( 'categories' => array( 'missing' => 'skip' ) ) ) );
		$this->plugin->rule_repo->flush();
		$default = $this->create(
			515,
			array(
				'categories' => array(
					array(
						'term_id' => 74,
						'slug'    => 'also-missing',
						'name'    => 'Also missing',
						'parent'  => 0,
					),
				),
			)
		);
		$this->dispatch();
		$this->assertSame( 'succeeded', $this->delivery( $default )['status'] );
		$this->assertSame( array( 'store-default' ), wp_get_post_terms( $this->copy( $default )->get_id(), 'product_cat', array( 'fields' => 'slugs' ) ) );
		$this->assertEmpty( term_exists( 'also-missing', 'product_cat' ) );

		// Asked to fail instead, it does.
		$this->rules( 'site', $this->store, array( 'shipping_class_missing' => 'fail' ) );
		$this->plugin->rule_repo->flush();
		$strict = $this->create( 519, array( 'shipping_class' => 'freight' ) );
		$this->dispatch();
		$this->assertSame( 'SVMP-E3105', $this->delivery( $strict )['last_error_code'] );
	}

	public function test_relationship_screen_counts_and_details(): void {
		$this->create( 601 );
		$this->create(
			602,
			array(
				'categories' => array(
					array(
						'term_id' => 72,
						'slug'    => 'new',
						'name'    => 'New',
						'parent'  => 0,
					),
				),
			)
		);
		$this->create( 603, array( 'sku' => 'TEST-603' ) );
		$route = '/admin/relationships/' . self::REL . '/eligible';
		$this->assertSame(
			array(
				'eligible' => 3,
				'total'    => 3,
				'scanned'  => 3,
				'complete' => true,
			),
			$this->call( 'POST', $route )->get_data()
		);
		$draft = array(
			'exclusions'     => array(
				array(
					'id'     => 'exc_testskus',
					'name'   => 'Skip test SKUs',
					'when'   => array(
						'attr'  => 'sku',
						'op'    => 'matches',
						'value' => 'TEST-*',
					),
					'action' => 'skip',
				),
			),
			'product_filter' => array(
				'attr'  => 'category',
				'op'    => 'in',
				'value' => array( 'outlet' ),
			),
		);
		$this->assertSame( 1, $this->call( 'POST', $route, array( 'definition' => $draft ) )->get_data()['eligible'], 'Only SET-601: SET-602 fails the filter, TEST-603 is excluded.' );
		$this->assertSame( 422, $this->call( 'POST', $route, array( 'definition' => array( 'colour' => 'red' ) ) )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/admin/relationships/rel_01JAB3J9X1Y2Z3A4B5C6D7E8ZZ/eligible' )->get_status() );

		$rel = $this->call( 'GET', '/admin/relationships/' . self::REL )->get_data();
		$this->assertSame( array( 0, '', null ), array( $rel['updated_by'], $rel['updated_by_name'], $rel['price_rule'] ) );
		$this->rules(
			'relationship',
			self::REL,
			array(
				'fields' => array(
					'regular_price' => array(
						'sync'       => true,
						'price_rule' => array(
							'multiplier' => '1.08',
							'rounding'   => '0.99',
						),
					),
				),
			)
		);
		$this->plugin->rule_repo->flush();
		$patched = $this->call(
			'PATCH',
			'/admin/relationships/' . self::REL,
			array(
				'local_edit_policy' => 'allow_and_keep',
				'revision'          => $rel['revision'],
			)
		)->get_data();
		$this->assertSame( array( get_current_user_id(), wp_get_current_user()->display_name ), array( $patched['updated_by'], $patched['updated_by_name'] ) );
		$this->assertSame( '1.08', $this->call( 'GET', '/admin/relationships' )->get_data()['relationships'][0]['price_rule']['multiplier'] );
	}

	public function test_counts_terms_and_network_settings(): void {
		$outlet = $this->create( 521 );
		$this->create(
			522,
			array(
				'categories' => array(
					array(
						'term_id' => 72,
						'slug'    => 'new',
						'name'    => 'New',
						'parent'  => 0,
					),
				),
			)
		);
		$this->dispatch();

		$conditions = array(
			'cat' => array(
				'attr'  => 'category',
				'op'    => 'in',
				'value' => array( 'outlet' ),
			),
			'sku' => array(
				'attr'  => 'sku',
				'op'    => 'matches',
				'value' => 'SET-52*',
			),
		);
		$count      = $this->call( 'POST', '/admin/rules/exclusions/count', array( 'conditions' => $conditions ) )->get_data();
		$this->assertSame( array( 1, 1, 2, 2 ), array( $count['counts']['cat']['products'], $count['counts']['cat']['copies'], $count['counts']['sku']['products'], $count['counts']['sku']['copies'] ) );
		$this->assertSame( array( $outlet, 'Settings 521', 'SET-521', self::SOURCE ), array_values( $count['counts']['cat']['samples'][0] ) );
		$this->assertTrue( $count['complete'] );
		$other = $this->call(
			'POST',
			'/admin/rules/exclusions/count',
			array(
				'conditions' => $conditions,
				'sites'      => array( 'site_aaaaaaaa' ),
			)
		)->get_data();
		$this->assertSame( array( 1, 0 ), array( $other['counts']['cat']['products'], $other['counts']['cat']['copies'] ), 'Copies count only on the chosen stores.' );
		$this->assertSame( 422, $this->call( 'POST', '/admin/rules/exclusions/count', array( 'conditions' => array( 'x' => array( 'attr' => 'sku' ) ) ) )->get_status() );

		$terms = $this->call( 'GET', '/admin/terms?taxonomy=product_cat&q=outl' )->get_data()['terms'];
		$this->assertSame( array( 'outlet' ), array_column( $terms, 'slug' ) );
		$this->assertSame( 'Outlet', $terms[0]['name'] );
		$this->assertSame( 2, $terms[0]['sites'], 'Source and store.' );
		$this->assertSame( array( $terms[0]['gtid'] ), array_column( $this->call( 'GET', '/admin/terms?taxonomy=product_cat&include=' . $terms[0]['gtid'] . ',bogus' )->get_data()['terms'], 'gtid' ) );

		$this->assertSame(
			array(
				'conflict_window'         => 30,
				'master_site'             => '',
				'default_conflict_policy' => 'source_wins',
			),
			$this->call( 'GET', '/admin/settings' )->get_data()
		);
		$this->assertSame( 400, $this->call( 'PATCH', '/admin/settings', array( 'default_conflict_policy' => 'loudest_wins' ) )->get_status() );
		$this->assertSame( 400, $this->call( 'PATCH', '/admin/settings', array( 'master_site' => 'site_aaaaaaaa' ) )->get_status() );
		$saved = $this->call(
			'PATCH',
			'/admin/settings',
			array(
				'conflict_window'         => 120,
				'default_conflict_policy' => 'latest_wins',
				'master_site'             => $this->store,
			)
		)->get_data();
		$this->assertSame( array( 120, 'latest_wins', $this->store ), array( $saved['conflict_window'], $saved['default_conflict_policy'], $saved['master_site'] ) );
		$this->assertSame( 120, ConflictService::window() );
		$rel = $this->call(
			'POST',
			'/admin/relationships',
			array(
				'source_site'      => $this->store,
				'destination_site' => self::SOURCE,
			)
		)->get_data();
		$this->assertSame( 'latest_wins', $rel['conflict_policy'], 'New relationships start with the default conflict rule.' );
		$this->assertNull( $rel['price_rule'] );

		$this->rules( 'network', '', array( 'exclude' => array( 'description' ) ) );
		$versions = $this->call( 'GET', '/admin/rules/versions?scope=network&scope_id=' )->get_data();
		$this->assertSame( get_userdata( 1 )->display_name, $versions['versions'][0]['author'] );
		$this->assertSame( $versions['versions'][0]['version'], $versions['latest'] );
	}
}
