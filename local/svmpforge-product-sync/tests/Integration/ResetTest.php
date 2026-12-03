<?php
/**
 * Reset: start over on a website, its stores told, products kept.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\Reset;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Db\Schema;
use Svmpforge\ProductSync\Roles\Role;
use WC_Product_Simple;
use WP_UnitTestCase;

final class ResetTest extends WP_UnitTestCase {

	use PairedSites;

	private string $store;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/** A delivery waiting for the store. */
	private function pendingDelivery(): void {
		global $wpdb;
		Formats::insert(
			"{$wpdb->prefix}svmp_deliveries",
			array(
				'delivery_id' => 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8R1',
				'event_id'    => 'evt_01JAB3J9X1Y2Z3A4B5C6D7E8R1',
				'site_id'     => $this->store,
				'type'        => 'product.updated',
				'gpid'        => 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8R1',
				'status'      => 'pending',
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);
	}

	/** Rows left in the plugin's tables. */
	private function rows(): int {
		global $wpdb;
		$n = 0;
		foreach ( Schema::tablesFor( Role::HubNode ) as $table ) {
			$n += (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}{$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
		return $n;
	}

	public function test_only_an_administrator_who_types_reset_can_reset(): void {
		$preview = $this->call( 'GET', '/admin/reset' );
		$this->assertSame( 200, $preview->get_status() );
		$this->assertSame( 'hub_node', $preview->get_data()['role'] );
		$this->assertCount( 1, $preview->get_data()['websites'], 'The connected store is listed.' );
		$this->assertTrue( $preview->get_data()['has_data'] );

		$this->assertSame( 400, $this->call( 'POST', '/admin/reset', array( 'confirm' => 'reset' ) )->get_status(), 'The exact word is required.' );
		$this->assertSame( Role::HubNode, $this->plugin->roles->role(), 'Nothing happened.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->call( 'POST', '/admin/reset', array( 'confirm' => 'RESET' ) )->get_status() );
		$this->assertSame( 403, $this->call( 'GET', '/admin/reset' )->get_status() );
	}

	public function test_reset_tells_the_stores_and_deletes_everything_but_products(): void {
		$product = new WC_Product_Simple();
		$product->set_props(
			array(
				'name'          => 'Kept',
				'sku'           => 'KEEP-1',
				'regular_price' => '9.00',
			)
		);
		$id = $product->save();
		update_post_meta( $id, '_svmp_gpid', 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8R2' );
		$term = wp_insert_term( 'Kept category', 'product_cat' );
		update_term_meta( (int) $term['term_id'], '_svmp_gtid', 'gt_01JAB3J9X1Y2Z3A4B5C6D7E8R3' );
		update_user_meta( $this->admin, 'svmp_sync_draft', array( 'step' => 2 ) );
		$this->pendingDelivery();
		$this->plugin->logger->audit( 'job.create', array(), 'job', 'job_01JAB3J9X1Y2Z3A4B5C6D7E8R4', 'job' );
		update_option( 'svmp_delete_data_on_uninstall', true );
		$this->assertGreaterThan( 0, $this->rows() );

		$reset = $this->call( 'POST', '/admin/reset', array( 'confirm' => 'RESET' ) );
		$this->assertSame( 200, $reset->get_status(), (string) wp_json_encode( $reset->get_data() ) );
		$this->assertCount( 1, $reset->get_data()['websites'] );
		$this->assertTrue( $reset->get_data()['websites'][0]['reset'], 'The store answered /node/reset.' );

		// Everything of Product Sync is gone…
		$this->assertSame( 0, $this->rows(), 'Every plugin table is empty: logs, jobs, queue, keys.' );
		$this->assertSame( Role::Unconfigured, $this->plugin->roles->role() );
		$this->assertFalse( $this->plugin->node_credentials->isPaired() );
		$this->assertSame( '', (string) get_post_meta( $id, '_svmp_gpid', true ) );
		$this->assertSame( '', (string) get_term_meta( (int) $term['term_id'], '_svmp_gtid', true ) );
		$this->assertSame( '', get_user_meta( $this->admin, 'svmp_sync_draft', true ) );
		$this->assertFalse( get_option( 'svmp_delete_data_on_uninstall' ) );
		$this->assertSame(
			0,
			count(
				(array) as_get_scheduled_actions(
					array(
						'group'  => 'svmp',
						'status' => \ActionScheduler_Store::STATUS_PENDING,
					),
					'ids'
				)
			)
		);
		global $wpdb;
		$left = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'svmp\\_%' ORDER BY option_name" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertEqualsCanonicalizing( array( Migrator::OPTION_VERSION, 'svmp_activated_at', Reset::OPTION_LAST ), array_values( array_intersect( $left, array( Migrator::OPTION_VERSION, 'svmp_activated_at', Reset::OPTION_LAST, 'svmp_role', 'svmp_site_id', 'svmp_node_credentials' ) ) ) );
		$this->assertSame( array( 'at', 'by' ), array_keys( (array) Reset::last() ) );

		// …and the products stay, ready to be linked again by SKU.
		$this->assertSame( 'KEEP-1', wc_get_product( $id )->get_sku() );
		$this->assertFalse( Reset::hasData() );
		$this->assertNull( $this->call( 'GET', '/admin/reset' )->get_data()['hub'] );
	}

	public function test_a_store_told_by_its_hub_resets_itself_unless_it_is_a_hub_too(): void {
		// A Hub that is also a store only drops the connection: its own network stays.
		$this->plugin->reset()->fromHub();
		$this->assertSame( Role::Hub, $this->plugin->roles->role() );
		$this->assertFalse( $this->plugin->node_credentials->isPaired() );
		$this->assertGreaterThan( 0, $this->rows(), 'The Hub data stays.' );

		// A store resets itself, and the setup screen says the Hub did it.
		$this->plugin->roles->setRole( Role::Node );
		$this->plugin->reset()->fromHub();
		$this->assertSame( Role::Unconfigured, $this->plugin->roles->role() );
		$this->assertSame( 0, $this->rows() );
		$this->assertSame( 'hub', Reset::last()['by'] );
	}

	public function test_a_store_that_resets_is_removed_by_its_hub(): void {
		$this->pendingDelivery();
		$response = $this->plugin->signed_client->send( $this->plugin->node_credentials->currentKey(), $this->store, 'POST', rest_url(), '/svmp/v1/hub/disconnect', array(), array(), 10 );
		$this->assertSame( 200, $response->status, $response->body );
		$this->assertSame( 'revoked', $this->plugin->sites->get( $this->store )['status'] );
		global $wpdb;
		$this->assertSame( 'cancelled', $wpdb->get_var( "SELECT status FROM {$wpdb->prefix}svmp_deliveries WHERE delivery_id = 'dlv_01JAB3J9X1Y2Z3A4B5C6D7E8R1'" ), 'What waited for the store is cancelled.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
