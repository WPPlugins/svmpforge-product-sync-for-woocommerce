<?php
/**
 * Websites, Health and Performance admin routes: the network read model, the connection test,
 * disconnecting with the received products set to draft, priorities, quiet hours and the limit on
 * incoming events.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Apply\CopyRemoval;
use Svmpforge\ProductSync\Apply\CopyUnpublisher;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\Intake\IntakeLimiter;
use Svmpforge\ProductSync\Hub\Lanes\Priorities;
use WP_UnitTestCase;

final class NetworkTest extends WP_UnitTestCase {

	use PairedSites;

	private const SOURCE = 'site_sourcenn';

	private string $store;

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
	}

	public function tear_down(): void {
		delete_option( IntakeLimiter::OPTION );
		delete_option( Priorities::OPTION );
		$this->tearDownSites();
		parent::tear_down();
	}

	/**
	 * One recorded request to the store.
	 *
	 * @param int    $http    HTTP status (0: no answer).
	 * @param int    $ms      Duration.
	 * @param string $outcome Outcome.
	 */
	private function attempt( int $http, int $ms, string $outcome ): void {
		global $wpdb;
		Formats::insert(
			"{$wpdb->prefix}svmp_attempts",
			array(
				'site_id'     => $this->store,
				'item_count'  => 5,
				'started_at'  => gmdate( 'Y-m-d H:i:s', time() - 120 ),
				'duration_ms' => $ms,
				'http_status' => $http,
				'outcome'     => $outcome,
			)
		);
	}

	/**
	 * A change from another store waiting for this one.
	 *
	 * @param int $source_id Source product.
	 */
	private function pending( int $source_id ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->replace( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8NN', 'source_site' => self::SOURCE, 'destination_site' => $this->store, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$all = array(
			'type'          => 'simple',
			'name'          => 'Network jacket',
			'sku'           => 'NET-' . $source_id,
			'regular_price' => '12.00',
		);
		$this->plugin->intake->accept(
			array(
				array(
					'event_id'       => 'evt_01JAB3K2N4P6R8T0V2X4Q9N' . $source_id,
					'schema'         => 1,
					'emitting_site'  => self::SOURCE,
					'occurred_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
					'actor'          => array( 'type' => 'user', 'id' => 1 ),
					'type'           => 'product.created',
					'source_id'      => $source_id,
					'product_type'   => 'simple',
					'version'        => 1,
					'changed_fields' => array_keys( $all ),
					'fields'         => $all,
					'field_hashes'   => FieldHasher::hashAll( $all ),
				),
			),
			self::SOURCE
		);
	}

	public function test_websites_lists_each_store_with_its_figures(): void {
		$this->plugin->metrics->count( 'deliveries_succeeded', $this->store );
		$this->plugin->metrics->count( 'deliveries_succeeded', $this->store );
		$this->plugin->metrics->count( 'deliveries_needs_admin', $this->store );
		$this->plugin->metrics->flush();
		$this->pending( 701 );

		$r = $this->call( 'GET', '/admin/websites' );
		$this->assertSame( 200, $r->get_status() );
		$data = $r->get_data();
		$this->assertSame( home_url( '/' ), $data['hub']['url'] );
		$this->assertArrayHasKey( 'runner', $data['hub'] );
		$this->assertCount( 1, $data['sites'] );
		$site = $data['sites'][0];
		$this->assertSame( array( $this->store, 'active', 'open' ), array( $site['site_id'], $site['status'], $site['lane_state'] ) );
		$this->assertSame( 1, $site['pending'], 'The waiting change counts as pending.' );
		$this->assertSame( 66.7, $site['success'], 'Two succeeded, one needed an admin.' );
		$this->assertSame( 'receives', $site['direction'] );
		$this->assertCount( 24, $site['buckets'] );
		$this->assertSame( 'degraded', end( $site['buckets'] )['health'], 'This hour had a failure next to successes.' );
		$this->assertFalse( $site['outdated'] );
		$this->assertNull( $site['down_since'] );
		foreach ( array( 'secret_enc', 'key_id', 'rest_base' ) as $never ) {
			$this->assertArrayNotHasKey( $never, $site );
		}
	}

	public function test_health_counts_only_answered_requests_for_response_times(): void {
		$this->attempt( 200, 300, 'ok' );
		$this->attempt( 200, 600, 'ok' );
		$this->attempt( 200, 900, 'ok' );
		$this->attempt( 0, 0, 'network_error' );

		$data = $this->call( 'GET', '/admin/health?window=1h' )->get_data();
		$this->assertSame( '1h', $data['window'] );
		$site = array_values( array_filter( $data['sites'], fn ( $s ) => $s['site_id'] === $this->store ) )[0];
		$this->assertSame( 4, $site['requests'] );
		$this->assertSame( 1, $site['errors'] );
		$this->assertSame( 600, $site['p50_ms'], 'The unanswered request has no response time.' );
		$this->assertSame(
			array(
				array(
					'http' => 0,
					'n'    => 1,
				),
			),
			$site['codes']
		);
		$this->assertCount( 15, $site['spark'] );
		$this->assertSame( array( 'batch', 'concurrency', 'max_batch', 'max_concurrency', 'rpm' ), array_keys( $site['capacity'] ) );
		$this->assertSame( array( 'live', 'bulk', 'reconcile', 'running' ), array_keys( $site['backlog'] ) );
		$this->assertSame( 'closed', $site['circuit']['state'] );

		$this->assertSame( '15m', $this->call( 'GET', '/admin/health?window=bogus' )->get_data()['window'] );
	}

	public function test_connection_test_reports_each_check(): void {
		$data = $this->call( 'POST', '/admin/sites/' . $this->store . '/test' )->get_data();
		$this->assertTrue( $data['ok'] );
		$checks = array_column( $data['checks'], null, 'key' );
		$this->assertSame( array( 'reach', 'signature', 'clock', 'wc', 'runner' ), array_keys( $checks ) );
		$this->assertSame( 'ok', $checks['reach']['state'], 'HTTPS and answered.' );
		$this->assertSame( array( 'ok', 'Valid' ), array( $checks['signature']['state'], $checks['signature']['value'] ) );
		$this->assertSame( 'ok', $checks['clock']['state'] );
		$this->assertSame( 'ok', $checks['wc']['state'] );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+/', $checks['wc']['value'] );
		$this->assertNotEmpty( $this->plugin->sites->env( $this->store )['php'] ?? '', 'The test records the store’s environment.' );
	}

	public function test_disconnect_can_set_received_products_to_draft_and_cancels_waiting_changes(): void {
		$copy = new \WC_Product_Simple();
		$copy->set_props(
			array(
				'name'   => 'Received tee',
				'status' => 'publish',
			)
		);
		$copy->save();
		update_post_meta( $copy->get_id(), DurableCapture::META_ROLE, 'copy' );
		$this->pending( 702 );
		$name = (string) $this->plugin->sites->get( $this->store )['name'];

		$wrong = $this->call(
			'POST',
			'/admin/sites/' . $this->store . '/disconnect',
			array(
				'confirm_name' => 'Not the name',
				'products'     => 'draft',
			)
		);
		$this->assertSame( 400, $wrong->get_status() );
		$this->assertSame( 'active', $this->plugin->sites->get( $this->store )['status'], 'Nothing happens without the exact name.' );

		$r = $this->call(
			'POST',
			'/admin/sites/' . $this->store . '/disconnect',
			array(
				'confirm_name' => $name,
				'products'     => 'draft',
			)
		);
		$this->assertSame( 200, $r->get_status() );
		$data = $r->get_data();
		$this->assertSame( 'revoked', $data['status'] );
		$this->assertSame( 1, $data['cancelled'] );
		$this->assertSame(
			array(
				'ok'    => true,
				'count' => 1,
			),
			$data['unpublish']
		);

		( new CopyUnpublisher() )->run();
		$this->assertSame( 'draft', get_post_status( $copy->get_id() ) );
		$this->assertSame( 'publish', get_post_meta( $copy->get_id(), CopyRemoval::META_STATUS_BEFORE, true ), 'Its previous status is kept.' );
	}

	public function test_intake_limit_answers_429_with_retry_after(): void {
		update_option(
			IntakeLimiter::OPTION,
			array(
				'rate'  => 5,
				'burst' => 20,
			)
		);
		$key  = $this->plugin->node_credentials->currentKey();
		$send = function ( string $tag ) use ( $key ) {
			$events = array();
			for ( $i = 0; $i < 20; $i++ ) {
				$events[] = array( 'event_id' => 'evt_' . str_repeat( $tag, 25 ) . chr( 65 + $i ) );
			}
			return $this->as( 'node', fn () => $this->plugin->signed_client->send( $key, $this->store, 'POST', rest_url(), '/svmp/v1/hub/events', array(), array( 'events' => $events ), 10 ) );
		};

		$this->assertSame( 200, $send( 'B' )->status, 'A full burst is accepted.' );
		$busy = $send( 'C' );
		$this->assertSame( 429, $busy->status );
		$this->assertGreaterThanOrEqual( 1, (int) $busy->header( 'retry-after' ) );
		$this->assertSame( 'SVMP-E1004', $busy->svmpCode() );

		update_option(
			IntakeLimiter::OPTION,
			array(
				'rate'  => 0,
				'burst' => 0,
			)
		);
		$this->assertSame( 200, $send( 'D' )->status, 'No limit.' );
	}

	public function test_performance_settings_priorities_quiet_hours_and_presets(): void {
		$get = $this->call( 'GET', '/admin/performance' )->get_data();
		$this->assertSame( Priorities::DEFAULTS, $get['priorities'] );
		$this->assertSame( 20, $get['intake']['rate'] );
		$this->assertArrayHasKey( 'path', $get['runner'] );
		$this->assertSame( array( 'id', 'batch', 'concurrency', 'rpm', 'max_batch', 'max_concurrency' ), array_keys( $get['presets'][0] ) );

		$this->assertSame( 400, $this->call( 'PATCH', '/admin/performance', array( 'intake_rate' => 7 ) )->get_status(), 'Only the offered limits.' );
		$saved = $this->call(
			'PATCH',
			'/admin/performance',
			array(
				'priorities'  => array(
					'reserve'   => 'half',
					'reconcile' => 'quiet',
				),
				'intake_rate' => 50,
			)
		)->get_data();
		$this->assertSame(
			array(
				'reserve'   => 'half',
				'media'     => 'separate',
				'reconcile' => 'quiet',
			),
			$saved['priorities']
		);
		$this->assertSame( array( 50, 150 ), array( $saved['intake']['rate'], $saved['intake']['burst'] ) );

		$lane = $this->call( 'PATCH', '/admin/lanes/' . $this->store, array( 'windows' => array( '18:00-21:00', '9:5-10:00', '23:00-01:30' ) ) )->get_data();
		$this->assertSame(
			array(
				array(
					'from' => '18:00',
					'to'   => '21:00',
				),
				array(
					'from' => '23:00',
					'to'   => '01:30',
				),
			),
			$lane['windows'],
			'Invalid windows are dropped; a window may cross midnight.'
		);
		$store = array_values( array_filter( $this->call( 'GET', '/admin/performance' )->get_data()['stores'], fn ( $s ) => $s['site_id'] === $this->store ) )[0];
		$this->assertCount( 2, $store['windows'] );

		$custom = $this->call(
			'PATCH',
			'/admin/lanes/' . $this->store,
			array(
				'max_batch'       => 40,
				'max_concurrency' => 5,
				'rpm_limit'       => 200,
			)
		)->get_data();
		$this->assertSame( array( 'custom', 40, 5, 200 ), array( $custom['preset'], $custom['max_batch'], $custom['max_concurrency'], $custom['rpm_limit'] ) );
	}
}
