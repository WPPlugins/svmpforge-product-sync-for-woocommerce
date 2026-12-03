<?php
/**
 * "Sync products": the Hub's own shop joining, one-call start, and console-driven progress.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Plugin;
use Svmpforge\ProductSync\Roles\Role;
use WC_Product_Simple;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * A pure Hub with its own catalogue and one connected store. The Loopback routes every HTTP call
 * back into this install without overriding the site ID — exactly a real Hub + its own shop.
 */
final class SyncFlowTest extends WP_UnitTestCase {

	/** A connected store that only exists in the registry (deliveries to it are not answered). */
	private const STORE = 'site_destcc22';

	private Loopback $loopback;

	private Plugin $plugin;

	public function set_up(): void {
		parent::set_up();
		update_option( 'home', 'https://shop.example' );
		update_option( 'siteurl', 'https://shop.example' );
		update_option( 'permalink_structure', '/%postname%/' );
		$this->plugin = Plugin::instance();
		$this->plugin->roles->setRole( Role::Hub );
		$this->plugin->node_credentials->clear();
		$GLOBALS['wp_rest_server'] = null; // Routes depend on the role: register them for a Hub.
		delete_option( 'svmp_console_run_lock' );
		$this->loopback = new Loopback();
		$this->loopback->start();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_sites", array( 'site_id' => self::STORE, 'name' => 'Other shop', 'url' => 'https://dest.example', 'host' => 'dest.example', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( array( 'ONE', 'TWO' ) as $sku ) {
			$p = new WC_Product_Simple();
			$p->set_props( array( 'name' => 'Hub product ' . $sku, 'regular_price' => '12.00', 'sku' => 'HUBSELF-' . $sku, 'status' => 'publish' ) );
			$p->save();
		}
	}

	public function tear_down(): void {
		$this->loopback->stop();
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Dispatch a REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $params Parameters.
	 */
	private function req( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return rest_do_request( $request );
	}

	public function test_sites_lists_this_website_first_and_connected_stores(): void {
		$data = $this->req( 'GET', '/svmp/v1/admin/sync/sites' )->get_data();
		$this->assertTrue( $data['websites'][0]['this_site'] );
		$this->assertSame( $this->plugin->roles->siteId(), $data['websites'][0]['site_id'] );
		$this->assertFalse( $data['websites'][0]['joined'], 'A pure Hub has not joined as a store yet.' );
		$this->assertSame( self::STORE, $data['websites'][1]['site_id'] );
		$this->assertSame( 'Other shop', $data['websites'][1]['name'] );
	}

	public function test_starting_a_sync_from_this_website_sets_everything_up(): void {
		$own      = $this->plugin->roles->siteId();
		$response = $this->req(
			'POST',
			'/svmp/v1/admin/sync/start',
			array(
				'source_site'      => $own,
				'destination_site' => self::STORE,
			)
		);
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$job_id = (string) $response->get_data()['job_id'];

		// The Hub's own shop joined with the Hub's site ID, flagged as itself.
		$this->assertSame( Role::HubNode, $this->plugin->roles->role() );
		$this->assertSame( $own, $this->plugin->roles->siteId(), 'Joining never changes the Hub\'s identity.' );
		$row = $this->plugin->sites->get( $own );
		$this->assertSame( 'active', $row['status'] );
		global $wpdb;
		$this->assertSame( '1', (string) $wpdb->get_var( $wpdb->prepare( "SELECT is_self FROM {$wpdb->prefix}svmp_sites WHERE site_id = %s", $own ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertTrue( $this->plugin->selfStore()->joined() );

		// The relationship exists and is active; the job is queued.
		$rel = $this->plugin->relationships->between( $own, self::STORE );
		$this->assertSame( 'active', $rel['status'] );
		$this->assertSame( 'initial_sync', $this->plugin->jobs->find( $job_id )['type'] );

		// The admin console drives the job: the Hub's own catalogue is discovered through its
		// own signed export route.
		for ( $i = 0; $i < 4; $i++ ) {
			$this->assertTrue( $this->req( 'POST', '/svmp/v1/admin/run' )->get_data()['ran'] );
		}
		$job = $this->plugin->jobs->find( $job_id );
		$this->assertNotSame( 'queued', $job['state'] );
		$this->assertNotSame( 'discover', $job['phase'], 'Discovery finished.' );
		$target = $this->plugin->jobs->targets( $job_id )[ self::STORE ];
		$this->assertGreaterThanOrEqual( 2, (int) $target['eligible'], 'Both Hub products were found.' );

		// Starting the same sync again goes to the running job instead of a second one.
		$again = $this->req(
			'POST',
			'/svmp/v1/admin/sync/start',
			array(
				'source_site'      => $own,
				'destination_site' => self::STORE,
			)
		)->get_data();
		$this->assertSame( $job_id, $again['job_id'] );
		$this->assertTrue( $again['already'] );

		// The Hub's own shop never shows up as a connected website.
		$this->assertSame( 1, count( $this->req( 'GET', '/svmp/v1/admin/sync/sites' )->get_data()['websites'] ) - 1 );
		$this->assertSame( 1, (int) $this->req( 'GET', '/svmp/v1/admin/dashboard/metrics' )->get_data()['kpis']['sites_total'] );
	}

	/**
	 * JSON request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body.
	 */
	private function json( string $method, string $route, array $body ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );
		return rest_do_request( $request );
	}

	public function test_the_own_shop_joins_after_a_lock_left_by_a_request_that_died(): void {
		update_option( 'svmp_self_join_lock', (string) ( time() - 600 ), false );
		$this->plugin->selfStore()->ensure();
		$this->assertTrue( $this->plugin->selfStore()->joined() );
		$this->assertFalse( get_option( 'svmp_self_join_lock' ), 'The lock is released after joining.' );
		$this->assertSame( $this->plugin->roles->siteId(), $this->plugin->selfStore()->ensure(), 'Joining again is a no-op.' );
	}

	public function test_wizard_counts_this_websites_products_live(): void {
		$own  = $this->plugin->roles->siteId();
		$data = $this->req(
			'GET',
			'/svmp/v1/admin/sync/catalog',
			array(
				'site'     => $own,
				'terms'    => '1',
				'products' => (string) wp_json_encode( array( 'exclude_sku' => 'HUBSELF-TWO' ) ),
			)
		)->get_data();
		$this->assertSame( array( 2, 1 ), array( $data['products'], $data['eligible'] ) );
		$this->assertSame( 1, ( (array) $data['skipped'] )['sku'] );
		$this->assertSame( Role::Hub, $this->plugin->roles->role(), 'Counting joins nothing.' );
	}

	public function test_wizard_prepares_a_draft_and_a_dry_run_then_launch_applies_the_choices(): void {
		$own     = $this->plugin->roles->siteId();
		$network = $this->plugin->rules->save( 'network', '', array( 'exclude' => array( 'sale_price' ) ), 0, '', get_current_user_id() );
		$this->assertSame( 1, $network['version'] );

		// The destination's field rows show what the network rules give it.
		$rows = $this->req(
			'GET',
			'/svmp/v1/admin/sync/destinations',
			array(
				'source' => $own,
				'sites'  => self::STORE,
			)
		)->get_data()['destinations'][0]['fields'];
		$sale = array_values( array_filter( $rows, static fn ( $r ) => 'sale' === $r['key'] ) )[0];
		$this->assertSame( array( false, false ), array( $sale['inherited'], $sale['overridden'] ) );

		$prepared = $this->json(
			'POST',
			'/svmp/v1/admin/sync/prepare',
			array(
				'source_site'  => $own,
				'destinations' => array(
					array(
						'site_id'           => self::STORE,
						'mode'              => 'one_way',
						'local_edit_policy' => 'allow_and_keep',
						'fields'            => array(
							'description' => false,
							'sale'        => true,
						),
					),
				),
				'products'     => array(
					'types'          => array( 'simple' ),
					'published_only' => true,
					'exclude_sku'    => 'NOPE-*',
				),
			)
		);
		$this->assertSame( 201, $prepared->get_status(), (string) wp_json_encode( $prepared->get_data() ) );
		$dry = (string) $prepared->get_data()['dry_job_id'];

		// Nothing is switched on yet: the relationship is a draft, the job only a dry run.
		$rel = $this->plugin->relationships->between( $own, self::STORE );
		$this->assertSame( array( 'draft', 'allow_and_keep' ), array( $rel['status'], $rel['local_edit_policy'] ) );
		$job = $this->plugin->jobs->find( $dry );
		$this->assertTrue( (bool) $job['options']['dry_run'] );
		$this->assertSame( array( 'simple' ), $job['filter']['types'] );
		$this->assertSame( array( 'publish' ), $job['filter']['status'] );
		$this->assertTrue( $this->plugin->selfStore()->joined(), 'The Hub\'s own shop joined to be read.' );

		// Launching an unfinished dry run is refused.
		$this->assertSame( 409, $this->json( 'POST', '/svmp/v1/admin/sync/launch', array( 'dry_job_id' => $dry ) )->get_status() );

		$this->plugin->jobs->update( $dry, array( 'state' => 'completed' ) );
		$launched = $this->json(
			'POST',
			'/svmp/v1/admin/sync/launch',
			array(
				'dry_job_id' => $dry,
				'start'      => 'now',
			)
		);
		$this->assertSame( 201, $launched->get_status(), (string) wp_json_encode( $launched->get_data() ) );
		$out = $launched->get_data();
		$this->assertGreaterThan( 0, $out['number'] );

		$this->assertSame( 'active', $this->plugin->relationships->between( $own, self::STORE )['status'] );
		$doc = $this->plugin->rule_repo->active( 'relationship', (string) $rel['relationship_id'] )['definition'];
		$this->assertFalse( $doc['fields']['description']['sync'], 'Excluded on this store only.' );
		$this->assertTrue( $doc['fields']['sale_price']['sync'], 'Synced here although the network excludes it.' );
		$this->assertArrayNotHasKey( 'short_description', $doc['fields'], 'Rows equal to the inherited rules are not overridden.' );
		$this->assertSame( array( 'simple' ), $doc['product_types']['include'] );
		$this->assertSame(
			array(
				array(
					'attr'  => 'status',
					'op'    => 'in',
					'value' => array( 'publish' ),
				),
				array(
					'attr'  => 'sku',
					'op'    => 'not_matches',
					'value' => 'NOPE-*',
				),
			),
			$doc['product_filter']['all']
		);

		$real = $this->plugin->jobs->find( (string) $out['job_id'] );
		$this->assertFalse( (bool) $real['options']['dry_run'] );
		$this->assertTrue( (bool) $real['options']['verify'], 'The real job verifies even though the dry run did not.' );
		$this->assertSame( $dry, $real['options']['preview_job_id'] );

		// The same sync again, while the job only waits for the quiet hours: "Start now" starts it
		// now instead of answering with a job that would sit there until tomorrow.
		$tomorrow = gmdate( 'Y-m-d\TH:i:s\Z', time() + DAY_IN_SECONDS );
		$this->plugin->jobs->update( (string) $out['job_id'], array( 'options_json' => array( 'start_after' => $tomorrow ) + $real['options'] ) );
		$kept = $this->json(
			'POST',
			'/svmp/v1/admin/sync/launch',
			array(
				'dry_job_id' => $dry,
				'start'      => 'quiet',
			)
		);
		$this->assertSame( 200, $kept->get_status() );
		$this->assertSame( array( $out['job_id'], true, false, $tomorrow ), array( $kept->get_data()['job_id'], $kept->get_data()['already'], $kept->get_data()['started_now'], $kept->get_data()['start_after'] ), 'Asked for the quiet hours: the scheduled job stays scheduled.' );
		$now = $this->json(
			'POST',
			'/svmp/v1/admin/sync/launch',
			array(
				'dry_job_id' => $dry,
				'start'      => 'now',
			)
		);
		$this->assertSame( 200, $now->get_status() );
		$this->assertSame( array( $out['job_id'], true, true, null ), array( $now->get_data()['job_id'], $now->get_data()['already'], $now->get_data()['started_now'], $now->get_data()['start_after'] ) );
		$this->assertArrayNotHasKey( 'start_after', $this->plugin->jobs->find( (string) $out['job_id'] )['options'], 'The waiting job starts now.' );
		$again = $this->json(
			'POST',
			'/svmp/v1/admin/sync/launch',
			array(
				'dry_job_id' => $dry,
				'start'      => 'now',
			)
		)->get_data();
		$this->assertSame( array( true, false ), array( $again['already'], $again['started_now'] ), 'A job that already runs is simply reported.' );
	}

	public function test_wizard_keeps_a_draft_per_admin(): void {
		$saved = $this->json( 'PUT', '/svmp/v1/admin/sync/draft', array( 'draft' => array( 'step' => 3 ) ) )->get_data();
		$this->assertNotEmpty( $saved['saved_at'] );
		$this->assertSame( 3, $this->req( 'GET', '/svmp/v1/admin/sync/draft' )->get_data()['draft']['step'] );
		$this->json( 'PUT', '/svmp/v1/admin/sync/draft', array( 'draft' => null ) );
		$this->assertNull( $this->req( 'GET', '/svmp/v1/admin/sync/draft' )->get_data()['draft'] );
	}

	public function test_jobs_overview_reports_the_runner_and_queue(): void {
		$this->req( 'POST', '/svmp/v1/admin/run' );
		$data = $this->req( 'GET', '/svmp/v1/admin/jobs/overview' )->get_data();
		$this->assertSame( array( 'running', 'console' ), array( $data['runner']['state'], $data['runner']['kind'] ), 'This console moved work a moment ago.' );
		$this->assertSame( 0, $data['jobs']['active'] );
		$this->assertSame( 0, $data['queue']['total'] );
	}

	public function test_overview_feed_names_websites_and_reports_their_events(): void {
		$this->plugin->logger->warning(
			'A store is offline.',
			array(
				'site_id'    => self::STORE,
				'site_event' => 'offline',
			),
			'sync'
		);
		$feed = $this->req( 'GET', '/svmp/v1/admin/dashboard/feed', array( 'limit' => 5 ) )->get_data();
		$this->assertSame( array( 'site', 'offline', 'Other shop' ), array( $feed['items'][0]['kind'], $feed['items'][0]['event'], $feed['items'][0]['site_name'] ) );

		$metrics = $this->req( 'GET', '/svmp/v1/admin/dashboard/metrics', array( 'range' => '7d' ) )->get_data();
		foreach ( array( 'latency', 'volume', 'failing', 'errors', 'retries' ) as $key ) {
			$this->assertArrayHasKey( $key, $metrics );
		}
		$this->assertCount( 7, $metrics['series'], 'One bucket per day.' );
		$this->assertSame( 'Other shop', $metrics['volume'][0]['name'] );
		$this->assertArrayHasKey( 'held_top', $metrics['kpis'] );
	}

	public function test_invalid_choices_are_refused_plainly(): void {
		$same = $this->req(
			'POST',
			'/svmp/v1/admin/sync/start',
			array(
				'source_site'      => self::STORE,
				'destination_site' => self::STORE,
			)
		);
		$this->assertSame( 400, $same->get_status() );
		$unknown = $this->req(
			'POST',
			'/svmp/v1/admin/sync/start',
			array(
				'source_site'      => self::STORE,
				'destination_site' => 'site_nothere2',
			)
		);
		$this->assertSame( 400, $unknown->get_status() );
		$this->assertStringContainsString( 'not connected', $unknown->get_data()['message'] );
	}

	public function test_shop_managers_cannot_start_syncs(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'shop_manager' ) ) );
		$response = $this->req(
			'POST',
			'/svmp/v1/admin/sync/start',
			array(
				'source_site'      => $this->plugin->roles->siteId(),
				'destination_site' => self::STORE,
			)
		);
		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( Role::Hub, $this->plugin->roles->role(), 'Nothing changed.' );
	}

	public function test_run_skips_while_another_slice_holds_the_lock_and_takes_over_a_stale_one(): void {
		add_option( 'svmp_console_run_lock', (string) time(), '', false );
		$this->assertFalse( $this->req( 'POST', '/svmp/v1/admin/run' )->get_data()['ran'] );

		update_option( 'svmp_console_run_lock', (string) ( time() - 120 ) );
		$this->assertFalse( $this->req( 'POST', '/svmp/v1/admin/run' )->get_data()['ran'], 'A slice may wait 60 s for a store: two minutes is not stale yet.' );

		update_option( 'svmp_console_run_lock', ( time() - 200 ) . ':othertoken' );
		$this->assertTrue( $this->req( 'POST', '/svmp/v1/admin/run' )->get_data()['ran'] );
		$this->assertFalse( get_option( 'svmp_console_run_lock' ), 'The lock is released afterwards.' );
	}

	public function test_disconnected_websites_are_not_counted_on_the_overview(): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_sites", array( 'site_id' => 'site_gonegone', 'url' => 'https://gone.example', 'host' => 'gone.example', 'status' => 'revoked', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$data = $this->req( 'GET', '/svmp/v1/admin/dashboard/metrics' )->get_data();
		$this->assertSame( 1, (int) $data['kpis']['sites_total'] );
		$this->assertCount( 1, $data['by_site'] );
	}
}
