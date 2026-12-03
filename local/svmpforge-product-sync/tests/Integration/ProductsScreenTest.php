<?php
/**
 * Products screens on the Hub: the list and its views, one product's page, the live comparison,
 * and the actions (resync, keep local changes, exclude from a store).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Rest\Admin\ProductsController;
use WP_UnitTestCase;

final class ProductsScreenTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcepp';

	private const REL = 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8PP';

	private string $store;

	private int $n = 0;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => self::REL, 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( "{$wpdb->prefix}svmp_sites", array( 'site_id' => self::SOURCE, 'name' => 'Source shop', 'url' => 'https://source.example', 'host' => 'source.example', 'status' => 'active', 'currency' => 'USD', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->plugin->rule_repo->flush();
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * A product from the source store; returns its GPID.
	 *
	 * @param int                  $id   Source product ID.
	 * @param array<string, mixed> $over Field overrides.
	 * @param string               $type Event type.
	 * @param int                  $version Version.
	 */
	private function event( int $id, array $over = array(), string $type = 'product.created', int $version = 1 ): string {
		++$this->n;
		$all = $over + array(
			'type'          => 'simple',
			'name'          => 'Screen product ' . $id,
			'sku'           => 'PSC-' . $id,
			'status'        => 'publish',
			'regular_price' => '20.00',
			'description'   => 'Source text ' . $id,
		);
		return (string) $this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4PP' . str_pad( strtoupper( base_convert( (string) $this->n, 10, 32 ) ), 4, '0', STR_PAD_LEFT ),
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
	 * Rules of the relationship.
	 *
	 * @param array<string, mixed> $definition Document.
	 */
	private function rules( array $definition ): void {
		$current = $this->plugin->rule_repo->active( 'relationship', self::REL );
		$this->plugin->rules->save( 'relationship', self::REL, $definition, (int) ( $current['version'] ?? 0 ), '', 1 );
		$this->plugin->rule_repo->flush();
	}

	public function test_list_views_product_page_and_actions(): void {
		$this->rules(
			array(
				'exclusions' => array(
					array(
						'id'     => 'exc_screentest',
						'name'   => 'Skip outlet SKUs',
						'when'   => array(
							'attr'  => 'sku',
							'op'    => 'matches',
							'value' => 'OUT-*',
						),
						'action' => 'skip',
					),
				),
			)
		);
		$failing  = $this->event( 801 );
		$drifted  = $this->event( 802 );
		$excluded = $this->event( 803, array( 'sku' => 'OUT-803' ) );
		$this->dispatch();

		// A later version of the first product cannot be applied.
		$this->event( 801, array( 'regular_price' => '25.00' ), 'product.updated', 2 );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin', last_error_code = 'SVMP-E3204', last_error_message = 'Term missing.', last_http_status = 422, attempts = 1, max_attempts = 8 WHERE gpid = %s AND version = 2", $failing ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->plugin->identity->touch(
			$drifted,
			$this->store,
			array(
				'drift'        => 1,
				'drift_fields' => '["name"]',
				'copy_state'   => 'drift',
			)
		);
		$wpdb->insert( "{$wpdb->prefix}svmp_conflicts", array( 'conflict_id' => 'cfl_01JAB3K2N4P6R8T0V2X4PPCFL1', 'gpid' => $failing, 'field' => 'regular_price', 'relationship_id' => self::REL, 'policy' => 'source_wins', 'status' => 'open', 'event_id_a' => 'evt_01JAB3K2N4P6R8T0V2X4PPCFLA', 'site_a' => self::SOURCE, 'version_a' => 2, 'value_a' => '"25.00"', 'event_id_b' => 'evt_01JAB3K2N4P6R8T0V2X4PPCFLB', 'site_b' => $this->store, 'base_version_b' => 1, 'value_b' => '"19.00"', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$list = $this->call( 'GET', '/admin/products' )->get_data();
		$this->assertSame(
			array(
				'all'       => 3,
				'conflicts' => 1,
				'modified'  => 1,
				'attention' => 2,
			),
			$list['counts']
		);
		$this->assertSame( array( $drifted ), array_column( $this->call( 'GET', '/admin/products?view=modified' )->get_data()['items'], 'gid' ) );
		$this->assertSame( array( $failing ), array_column( $this->call( 'GET', '/admin/products?view=conflicts' )->get_data()['items'], 'gid' ) );
		$this->assertSame( array( $excluded ), array_column( $this->call( 'GET', '/admin/products?q=OUT-' )->get_data()['items'], 'gid' ) );
		$row = array_column( $list['items'], null, 'gid' )[ $failing ];
		$this->assertSame( array( 'Source shop', 1, array( $this->store ), 1 ), array( $row['source_name'], $row['copies'], $row['failing'], $row['conflicts'] ) );

		// The failing product's page.
		$page = $this->call( 'GET', '/admin/products/' . $failing )->get_data();
		$dest = $page['destinations'][0];
		$this->assertSame( array( 'needs_admin', 'dead', 'SVMP-E3204', 422 ), array( $dest['key'], $dest['cls'], $dest['failure']['code'], $dest['failure']['http_status'] ) );
		$this->assertSame( array( 'Source shop', 801 ), array( $page['source']['name'], $page['source']['local_id'] ) );
		$this->assertSame( array( 25.0, 25.0 ), $page['price'], 'The Hub merged version 2 although no store has it yet.' );
		$kinds = array_column( $page['timeline'], 'kind' );
		$this->assertContains( 'created', $kinds );
		$this->assertContains( 'delivery', $kinds );
		$this->assertSame( 'regular_price', $page['conflicts'][0]['field'] );
		$this->assertSame( array( '25.00', '19.00' ), array( $page['conflicts'][0]['source']['value'], $page['conflicts'][0]['copy']['value'] ) );

		// The excluded product names the rule.
		$this->assertSame( array( 'excluded', 'rule “Skip outlet SKUs”' ), array( $this->call( 'GET', '/admin/products/' . $excluded )->get_data()['destinations'][0]['key'], $this->call( 'GET', '/admin/products/' . $excluded )->get_data()['destinations'][0]['excluded_by'] ) );

		// Keep the store's values of the drifted copy.
		$this->assertSame( 'drift', $this->call( 'GET', '/admin/products/' . $drifted )->get_data()['destinations'][0]['key'] );
		$this->assertTrue( $this->call( 'POST', '/admin/products/' . $drifted . '/keep', array( 'site' => $this->store ) )->get_data()['kept'] );
		$this->assertSame( 'in_sync', $this->call( 'GET', '/admin/products/' . $drifted )->get_data()['destinations'][0]['key'] );

		// Resync: the failed delivery is retried and the current version sent again.
		$resync = $this->call( 'POST', '/admin/products/' . $failing . '/resync', array() );
		$this->assertSame( 202, $resync->get_status() );
		$this->assertSame( array( 1, 1 ), array( $resync->get_data()['retried'], $resync->get_data()['queued'] ) );
		$this->assertSame( array( 'pending', '2' ), array_values( (array) $wpdb->get_row( $wpdb->prepare( "SELECT status, version FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $failing ), ARRAY_A ) ), 'The retried delivery carries the newest version, so no second one is queued.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->dispatch();
		$again = $this->call( 'POST', '/admin/products/' . $drifted . '/resync', array( 'site' => $this->store ) )->get_data();
		$this->assertSame( array( 0, 1 ), array( $again['retried'], $again['queued'] ) );
		$this->assertSame( 'resync', $wpdb->get_var( $wpdb->prepare( "SELECT reason FROM {$wpdb->prefix}svmp_deliveries WHERE gpid = %s ORDER BY id DESC LIMIT 1", $drifted ) ), 'Nothing on its way: the current version is sent again.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// Exclude one product from the store, twice: one exclusion collects both IDs.
		$this->assertTrue( $this->call( 'POST', '/admin/products/' . $drifted . '/exclude', array( 'site' => $this->store ) )->get_data()['excluded'] );
		$this->assertTrue( $this->call( 'POST', '/admin/products/' . $failing . '/exclude', array( 'site' => $this->store ) )->get_data()['excluded'] );
		$this->plugin->rule_repo->flush();
		$doc = $this->plugin->rule_repo->active( 'relationship', self::REL )['definition'];
		$one = array_column( $doc['exclusions'], null, 'id' )[ ProductsController::EXCLUDED_ID ];
		$this->assertSame( array( '802', '801' ), $one['when']['value'] );
		$this->assertCount( 2, $doc['exclusions'], 'The named exclusion is kept.' );
		$this->assertSame( 'excluded', $this->call( 'GET', '/admin/products/' . $drifted )->get_data()['destinations'][0]['key'] );

		$this->assertSame( 404, $this->call( 'GET', '/admin/products/gp_01JAB3K2N4P6R8T0V2X4PPNONE' )->get_status() );
		$this->assertSame( 404, $this->call( 'POST', '/admin/products/' . $drifted . '/exclude', array( 'site' => 'site_aaaaaaaa' ) )->get_status() );
	}

	public function test_comparison_reads_the_copy_and_explains_differences(): void {
		$this->rules( array( 'exclude' => array( 'short_description' ) ) );
		$gpid = $this->event( 811, array( 'short_description' => 'Source short' ) );
		$this->dispatch();
		$copy = wc_get_product( (int) $this->plugin->identity->row( $gpid, $this->store )['local_id'] );
		$copy->set_short_description( 'Store short' );
		$copy->set_status( 'draft' );
		$copy->save();
		// The copy really holds these values when the comparison reads it.
		$this->assertSame( 'Store short', wc_get_product( $copy->get_id() )->get_short_description() );

		$out = $this->call( 'POST', '/admin/products/' . $gpid . '/compare', array( 'fresh' => true ) )->get_data();
		$this->assertSame( array( 'unreachable', 'ok' ), array( $out['stores'][ self::SOURCE ], $out['stores'][ $this->store ] ), 'The fake source has no key; the store answers.' );
		$this->assertFalse( $out['source_live'] );
		$rows = array_column( $out['rows'], null, 'key' );
		$this->assertSame( array( 'Screen product 811', false ), array( $rows['name']['cells'][ $this->store ]['v'], $rows['name']['cells'][ $this->store ]['diff'] ) );
		$this->assertSame( array( true, 'local_only' ), array( $rows['short_description']['cells'][ $this->store ]['diff'], $rows['short_description']['cells'][ $this->store ]['why'] ), 'Not synced to this store.' );
		$this->assertSame( 'not_synced', $rows['short_description']['owner'] );
		$this->assertSame( array( 'draft', true ), array( $rows['status']['cells'][ $this->store ]['v'], $rows['status']['cells'][ $this->store ]['diff'] ) );
		$this->assertSame( 'source_locked', $rows['sku']['owner'] );
		$this->assertGreaterThanOrEqual( 2, $out['differences'] );

		// Reused for a minute unless asked to read again.
		$this->assertSame( $out['compared_at'], $this->call( 'POST', '/admin/products/' . $gpid . '/compare', array() )->get_data()['compared_at'] );
	}
}
