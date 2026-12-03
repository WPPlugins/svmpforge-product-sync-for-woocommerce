<?php
/**
 * Jobs: discover, transfer, counters and controls (canonical spec §17, TC-JOB-*).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Core\SystemClock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\ExportService;
use Svmpforge\ProductSync\Detection\SnapshotBuilder;
use Svmpforge\ProductSync\Hub\Jobs\JobView;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_UnitTestCase;

final class JobsTest extends WP_UnitTestCase {

	use PairedSites;

	/** A destination that only exists on the Hub (deliveries to it are not sent in these tests). */
	private const DEST = 'site_destcc22';

	private const REL = 'rel_01JAB3J9X1Y2Z3A4B5C6D7E8FJ';

	private string $store;

	/**
	 * Local product IDs created for the test.
	 *
	 * @var array<string, int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( "{$wpdb->prefix}svmp_relationships", array( 'relationship_id' => self::REL, 'source_site' => $this->store, 'destination_site' => self::DEST, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert( "{$wpdb->prefix}svmp_sites", array( 'site_id' => self::DEST, 'url' => 'https://dest.example', 'host' => 'dest.example', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now ), array( '%s', '%s', '%s', '%s', '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->catalogue();
	}

	public function tear_down(): void {
		$this->tearDownSites();
		parent::tear_down();
	}

	/** Products that existed before any relationship: nothing was ever sent for them. */
	private function catalogue(): void {
		foreach ( array( 'a' => 'publish', 'b' => 'publish', 'draft' => 'draft' ) as $key => $status ) {
			$p = new WC_Product_Simple();
			$p->set_props( array( 'name' => 'Job ' . $key, 'regular_price' => '10.00', 'sku' => 'JOB-' . strtoupper( $key ), 'status' => $status, 'manage_stock' => true, 'stock_quantity' => 7 ) );
			$this->ids[ $key ] = $p->save();
		}
		$attr = new WC_Product_Attribute();
		$attr->set_name( 'Size' );
		$attr->set_options( array( 'S', 'M' ) );
		$attr->set_visible( true );
		$attr->set_variation( true );
		$v = new WC_Product_Variable();
		$v->set_props( array( 'name' => 'Job hoodie', 'sku' => 'JOB-HOOD', 'status' => 'publish' ) );
		$v->set_attributes( array( $attr ) );
		$this->ids['variable'] = $v->save();
		foreach ( array( 'S', 'M' ) as $size ) {
			$var = new WC_Product_Variation();
			$var->set_parent_id( $this->ids['variable'] );
			$var->set_attributes( array( 'size' => $size ) );
			$var->set_props( array( 'regular_price' => '30.00', 'sku' => 'JOB-HOOD-' . $size ) );
			$var->save();
		}
		// A copy of another store's product is never exported.
		$c = new WC_Product_Simple();
		$c->set_props( array( 'name' => 'Someone else\'s', 'sku' => 'JOB-COPY', 'status' => 'publish' ) );
		$this->ids['copy'] = $c->save();
		update_post_meta( $this->ids['copy'], DurableCapture::META_ROLE, 'copy' );
	}

	private function start( array $filter = array() ): string {
		return $this->plugin->job_service->create( 'initial_sync', $this->store, array( self::DEST ), $filter, array( 'link_existing' => false ), 1 );
	}

	private function work( int $rounds = 5 ): void {
		for ( $i = 0; $i < $rounds; $i++ ) {
			$this->as( 'hub', fn () => $this->plugin->job_runner->run( 20 ) );
		}
	}

	private function deliveries( string $job_id, string $where = '1=1' ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}svmp_deliveries WHERE job_id = %s AND {$where} ORDER BY id", $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private function target( string $job_id ): array {
		return $this->plugin->jobs->targets( $job_id )[ self::DEST ];
	}

	public function test_initial_sync_discovers_and_queues_every_product(): void {
		$job = $this->start( array( 'status' => array( 'publish' ) ) );
		$this->work();

		$j = $this->plugin->jobs->find( $job );
		$this->assertSame( array( 'running', 'wait' ), array( $j['state'], $j['phase'] ), (string) wp_json_encode( $j['error_summary'] ) );
		$t = $this->target( $job );
		$this->assertSame( array( 5, 5 ), array( $t['discovered'], $t['eligible'] ), 'Eligible counts variations too.' );
		$this->assertSame( array( 'status' => 1, 'excluded' => 1 ), $t['skipped_by_reason'] );

		// 3 products and 2 variations, one bulk delivery each, never twice.
		$rows = $this->deliveries( $job );
		$this->assertCount( 5, $rows );
		$this->assertSame( array( '5' ), array_values( array_unique( array_column( $rows, 'priority' ) ) ) );
		$this->assertSame( 5, $t['pending'] );

		// The source now knows its GPIDs and baselines; nothing was emitted for it.
		$gpid = (string) get_post_meta( $this->ids['a'], DurableCapture::META_GPID, true );
		$this->assertStringStartsWith( 'gp_', $gpid );
		$this->assertSame( '1', get_post_meta( $this->ids['a'], DurableCapture::META_VERSION, true ) );
		$this->assertSame( 0, (int) $this->outbox(), 'No events from the export.' );
		$state = $this->plugin->states->get( $gpid );
		$this->assertSame( array( 1, 'Job a' ), array( (int) $state['version'], $state['fields']['name'] ) );
		$hood = (string) get_post_meta( $this->ids['variable'], DurableCapture::META_GPID, true );
		$this->assertCount( 2, $this->deliveries( $job, $GLOBALS['wpdb']->prepare( 'ordering_gpid = %s AND gpid <> %s', $hood, $hood ) ), 'Variations queue behind their parent.' );
		global $wpdb;
		$this->assertSame( '7', $wpdb->get_var( $wpdb->prepare( "SELECT stock_set FROM {$wpdb->prefix}svmp_events WHERE gpid = %s AND origin = 'export'", $gpid ) ), 'Stock baseline read with the snapshot.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		// A second job for the same pair is refused while this one is active.
		try {
			$this->start();
			$this->fail( 'Second job accepted.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 409, $e->getCode() );
		}

		// All deliveries final: the job completes; one needs an admin: completed with errors.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'succeeded', is_final = 1 WHERE job_id = %s", $job ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'needs_admin' WHERE job_id = %s ORDER BY id LIMIT 1", $job ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->work( 1 );
		$j = $this->plugin->jobs->find( $job );
		$this->assertSame( 'completed_with_errors', $j['state'] );
		$t = $this->target( $job );
		$this->assertSame( array( 4, 1, 0 ), array( $t['succeeded'], $t['failed_perm'], $t['pending'] ) );

		// Restart re-queues the failed item only.
		$this->assertTrue( $this->plugin->job_service->restart( $job, false ) );
		$this->assertSame( 1, $this->target( $job )['pending'] );
	}

	public function test_exclusion_filters_skip_with_their_reason_and_match_the_live_count(): void {
		$filter = array(
			'status'      => array( 'publish' ),
			'exclude_ids' => (string) $this->ids['a'],
			'exclude_sku' => 'job-b',
		);
		$job    = $this->start( $filter );
		$this->work();
		$t = $this->target( $job );
		$this->assertSame( 3, $t['eligible'], 'Only the variable product and its two variations are left.' );
		$this->assertSame(
			array(
				'excluded' => 1,
				'ids'      => 1,
				'sku'      => 1,
				'status'   => 1,
			),
			self::sorted( $t['skipped_by_reason'] )
		);

		// The wizard's live count splits the catalogue the same way, without loading products.
		$summary = \Svmpforge\ProductSync\Detection\CatalogSummary::build( $filter, true );
		$this->assertSame( 5, $summary['products'] );
		$this->assertSame( 1, $summary['eligible'] );
		$this->assertSame( self::sorted( $t['skipped_by_reason'] ), self::sorted( (array) $summary['skipped'] ) );
		$this->assertSame( 2, $summary['variations'] );

		// The pickers list the store's categories, most used first.
		wp_set_object_terms( $this->ids['b'], 'Job tees', 'product_cat' );
		$this->assertContains( 'Job tees', array_column( \Svmpforge\ProductSync\Detection\CatalogSummary::build( $filter, true )['categories'], 'name' ) );
	}

	public function test_job_view_names_the_job_and_keeps_its_history_and_notes(): void {
		$job = $this->start();
		$this->work();
		$this->assertTrue( $this->plugin->job_service->pause( $job, 'admin', 'Storefront peak' ) );
		$view     = new \Svmpforge\ProductSync\Hub\Jobs\JobView( $this->plugin->jobs );
		$progress = $view->progress( (array) $this->plugin->jobs->find( $job ) );
		$this->assertGreaterThan( 0, $progress['number'] );
		$this->assertSame( 'Storefront peak', $progress['note']['note'] );
		$this->assertSame( self::DEST, $progress['targets'][0]['site_id'] );

		$detail  = $view->detail( (array) $this->plugin->jobs->find( $job ) );
		$actions = array_column( $detail['history'], 'action' );
		$this->assertSame( 'job.create', $actions[0] );
		$this->assertContains( 'job.discovered', $actions, 'The worker records the steps it reached.' );
		$this->assertContains( 'job.paused', $actions );
		$this->assertNull( $detail['history'][1]['user'], 'Steps reached by the worker are the system\'s, not the admin\'s.' );

		$this->assertTrue( $this->plugin->job_service->cancel( $job, 'Wrong rule set' ) );
		$this->assertSame( 'Wrong rule set', $view->progress( (array) $this->plugin->jobs->find( $job ) )['note']['note'] );
	}

	public function test_a_job_waits_for_its_start_time_and_can_start_now(): void {
		$job = $this->plugin->job_service->create( 'initial_sync', $this->store, array( self::DEST ), array(), array( 'link_existing' => false, 'start_after' => gmdate( 'Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS ) ), 1 );
		$this->work( 2 );
		$this->assertSame( 'queued', $this->plugin->jobs->find( $job )['state'], 'Scheduled for later: not started.' );
		$this->assertTrue( $this->plugin->job_service->startNow( $job ) );
		$this->work();
		$this->assertNotSame( 'queued', $this->plugin->jobs->find( $job )['state'] );
		$this->assertFalse( $this->plugin->job_service->startNow( $job ), 'Only a scheduled, queued job can be started now.' );
	}

	/**
	 * Keys in order, for comparing reason maps.
	 *
	 * @param array<string, int> $map Map.
	 * @return array<string, int>
	 */
	private static function sorted( array $map ): array {
		$map = array_map( 'intval', $map );
		ksort( $map );
		return $map;
	}

	public function test_pause_resume_cancel(): void {
		$job = $this->start();
		$this->work();
		$this->assertTrue( $this->plugin->job_service->pause( $job ) );
		$this->assertSame( 'paused', $this->plugin->jobs->find( $job )['state'] );
		$this->assertCount( 6, $this->deliveries( $job, "status = 'paused'" ) );
		$this->assertFalse( $this->plugin->job_service->pause( $job ), 'Already paused.' );

		$this->assertTrue( $this->plugin->job_service->resume( $job ) );
		$this->assertCount( 6, $this->deliveries( $job, "status = 'pending'" ) );

		$this->assertTrue( $this->plugin->job_service->cancel( $job ) );
		$this->assertSame( 'cancelled', $this->plugin->jobs->find( $job )['state'] );
		$this->assertSame( 6, $this->target( $job )['cancelled'] );
		$this->assertTrue( $this->plugin->job_service->restart( $job, true ) );
		$this->work();
		$this->assertCount( 6, $this->deliveries( $job ), 'From scratch: no duplicate deliveries.' );
		$this->assertSame( 6, $this->target( $job )['pending'] );
	}

	public function test_stalled_job_is_detected_and_resumes(): void {
		$job = $this->start();
		global $wpdb;
		$old = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$wpdb->update( "{$wpdb->prefix}svmp_jobs", array( 'state' => 'running', 'started_at' => $old, 'last_progress_at' => $old ), array( 'job_id' => $job ), array( '%s', '%s', '%s' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 1, $this->plugin->job_runner->detectStalled() );
		$this->assertSame( 'stalled', $this->plugin->jobs->find( $job )['state'] );
		$this->work();
		$this->assertSame( 'wait', $this->plugin->jobs->find( $job )['phase'], 'A worker picked it up again.' );
	}

	public function test_products_whose_images_are_still_coming_count_as_synced(): void {
		$job = $this->plugin->job_service->create( 'initial_sync', $this->store, array( self::DEST ), array(), array( 'link_existing' => false, 'verify' => false ), 1 );
		$this->work();
		global $wpdb;
		$rows = $this->deliveries( $job );
		$set  = static function ( array $row, array $columns ) use ( $wpdb ): void {
			$wpdb->update( "{$wpdb->prefix}svmp_deliveries", $columns, array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		// Fields applied on three products: images still coming, all copied, or two missing.
		$set( $rows[0], array( 'phase' => 'media', 'status' => 'retry_scheduled', 'media_total' => 3, 'media_done' => 1, 'next_attempt_at' => gmdate( 'Y-m-d H:i:s', time() + 600 ), 'last_error_code' => 'SVMP-E4101' ) );
		$set( $rows[1], array( 'phase' => 'media', 'status' => 'succeeded', 'is_final' => 1, 'media_total' => 2, 'media_done' => 2, 'last_error_code' => 'SVMP-E4101' ) );
		$set( $rows[2], array( 'phase' => 'media', 'status' => 'partial', 'is_final' => 1, 'media_total' => 2, 'media_done' => 0 ) );
		$this->plugin->jobs->refreshCounters( $job );
		$t = $this->target( $job );
		$this->assertSame( array( 3, 0, count( $rows ) - 3, 0 ), array( $t['succeeded'], $t['retrying'], $t['pending'], $t['failed_perm'] ), 'Their products are on the store: synced, not failed or retrying.' );
		$this->assertSame( array( 2, 3, 2 ), array( $t['media_pending'], $t['media_done'], $t['media_failed'] ), 'Images are counted apart.' );
		$errors = ( new JobView( $this->plugin->jobs ) )->detail( $this->plugin->jobs->find( $job ) )['recent_errors'];
		$this->assertSame( array( $rows[0]['delivery_id'] ), array_column( $errors, 'delivery_id' ), 'An item that succeeded on a later try is no error any more.' );

		// The job waits for the images still coming, then reports the missing ones.
		foreach ( array_slice( $rows, 3 ) as $row ) {
			$set( $row, array( 'status' => 'succeeded', 'is_final' => 1 ) );
		}
		$this->work( 2 );
		$this->assertSame( 'running', $this->plugin->jobs->find( $job )['state'] );
		$set( $rows[0], array( 'status' => 'succeeded', 'is_final' => 1, 'media_done' => 3 ) );
		$this->work( 2 );
		$this->assertSame( 'completed_with_errors', $this->plugin->jobs->find( $job )['state'] );
		$this->assertSame( array( count( $rows ), 0, 2 ), array( $this->target( $job )['succeeded'], $this->target( $job )['failed_perm'], $this->target( $job )['media_failed'] ) );
	}

	public function test_a_job_that_waits_for_retries_is_not_stalled_and_a_stall_is_logged_once(): void {
		$job = $this->start();
		$this->work();
		global $wpdb;
		$old   = gmdate( 'Y-m-d H:i:s', time() - 600 );
		$retry = function ( string $at, string $touched ) use ( $wpdb, $job ): void {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}svmp_deliveries SET status = 'retry_scheduled', next_attempt_at = %s, updated_at = %s WHERE job_id = %s", $at, $touched, $job ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		$quiet = function () use ( $wpdb, $job, $old ): void {
			$wpdb->update( "{$wpdb->prefix}svmp_jobs", array( 'state' => 'running', 'last_progress_at' => $old, 'lease_until' => null ), array( 'job_id' => $job ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		};
		$retry( gmdate( 'Y-m-d H:i:s', time() + 900 ), $old );
		$this->plugin->jobs->refreshCounters( $job );
		$quiet();
		$this->assertSame( 0, $this->plugin->job_runner->detectStalled(), 'It only waits for its retry times.' );
		$this->assertSame( 'running', $this->plugin->jobs->find( $job )['state'] );
		$this->assertNotNull( ( new JobView( $this->plugin->jobs ) )->detail( $this->plugin->jobs->find( $job ) )['next_retry_at'] );

		// Retries keep failing (no counter moves), but they are being sent: work goes on.
		$retry( $old, gmdate( 'Y-m-d H:i:s', time() - 30 ) );
		$this->assertSame( 0, $this->plugin->job_runner->detectStalled(), 'A retry went out 30 s ago.' );

		// Retries overdue, but the store is held: still waiting, for an admin.
		$retry( $old, $old );
		$this->plugin->lanes->get( self::DEST );
		Formats::update( "{$wpdb->prefix}svmp_lanes", array( 'state' => 'held' ), array( 'site_id' => self::DEST ) );
		$this->assertSame( 0, $this->plugin->job_runner->detectStalled() );

		// Overdue on a store that takes them, and nothing moved: the runner stopped.
		Formats::update( "{$wpdb->prefix}svmp_lanes", array( 'state' => 'open' ), array( 'site_id' => self::DEST ) );
		$this->assertSame( 1, $this->plugin->job_runner->detectStalled() );
		$this->assertSame( 'stalled', $this->plugin->jobs->find( $job )['state'] );

		// Picked up again without progress and stalled again: one line in the job's history.
		$quiet();
		$this->assertSame( 1, $this->plugin->job_runner->detectStalled() );
		$stalls = static fn ( array $history ): array => array_values( array_filter( $history, static fn ( array $h ): bool => 'job.stalled' === $h['action'] ) );
		$this->assertCount( 1, $stalls( ( new JobView( $this->plugin->jobs ) )->history( $job ) ) );

		// Lines an earlier version wrote every minute show once, with how often.
		$this->plugin->logger->audit( 'job.stalled', array( 'actor' => 'system' ), 'job', $job, 'job' );
		$this->plugin->logger->audit( 'job.stalled', array( 'actor' => 'system' ), 'job', $job, 'job' );
		$line = $stalls( ( new JobView( $this->plugin->jobs ) )->history( $job ) );
		$this->assertCount( 1, $line );
		$this->assertSame( 3, $line[0]['repeats'] );
	}

	public function test_export_pages_are_idempotent_and_keyset(): void {
		$export = new ExportService( new SnapshotBuilder(), new SystemClock(), new Ulid( new SystemClock() ) );
		$filter = rtrim( strtr( base64_encode( '[]' ), '+/', '-_' ), '=' );
		$job    = 'job_01JAB3J9X1Y2Z3A4B5C6D7E8FK';
		$first  = $export->page( array( 'job_id' => $job, 'mode' => 'snapshots', 'page_seq' => '1', 'filter' => $filter ) );
		$again  = $export->page( array( 'job_id' => $job, 'mode' => 'snapshots', 'page_seq' => '1', 'filter_hash' => hash( 'sha256', '[]' ) ) );
		$this->assertSame( array_column( $first['items'], 'event_id' ), array_column( $again['items'], 'event_id' ), 'A retried page has the same event IDs.' );
		$this->assertCount( 4, $first['items'], 'Own products only, the copy is not exported.' );
		$this->assertTrue( $first['done'] );
		$hood = array_values( array_filter( $first['items'], fn ( $i ) => $i['local_id'] === $this->ids['variable'] ) )[0];
		$this->assertCount( 2, $hood['variations'] );

		$this->expectException( \Svmpforge\ProductSync\Errors\SyncException::class );
		$export->page( array( 'job_id' => $job, 'mode' => 'snapshots', 'page_seq' => '3', 'filter_hash' => hash( 'sha256', '[]' ) ) );
	}

	public function test_link_mode_and_variation_adoption_on_a_destination(): void {
		// The store acting as a destination: its own product gets linked to a source GPID.
		$gpid = 'gp_01JAB3J9X1Y2Z3A4B5C6D7E8FM';
		$out  = $this->plugin->applier->applyBatch(
			array(
				'items' => array(
					array(
						'delivery_id' => 'lnk_0',
						'mode'        => 'link',
						'link'        => array( 'local_id' => $this->ids['variable'], 'gid' => $gpid, 'source_site' => 'site_sourcegg', 'source_id' => 77 ),
					),
				),
			)
		);
		$this->assertSame( 'linked', $out['results'][0]['status'] );
		$this->assertSame( array( $gpid, 'copy' ), array( get_post_meta( $this->ids['variable'], DurableCapture::META_GPID, true ), get_post_meta( $this->ids['variable'], DurableCapture::META_ROLE, true ) ) );

		// A variation arriving for the linked parent adopts the existing one with the same SKU.
		$children = wc_get_product( $this->ids['variable'] )->get_children();
		$this->plugin->applier->apply(
			array(
				'delivery_id'     => 'dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH',
				'phase'           => 'fields',
				'mode'            => 'initial_sync',
				'event'           => array(
					'event_id'      => 'evt_01JAB3K2N4P6R8T0V2X4Z6B8CD',
					'type'          => 'variation.updated',
					'schema'        => 1,
					'emitting_site' => 'site_sourcegg',
					'source_site'   => 'site_sourcegg',
					'source_id'     => 78,
					'gpid'          => $gpid,
					'gvid'          => 'gv_01JAB3J9X1Y2Z3A4B5C6D7E8FN',
					'version'       => 1,
					'fields'        => array( 'sku' => 'JOB-HOOD-M', 'regular_price' => '33.00' ),
				),
				'target_local_id' => 0,
				'refs'            => array( 'parent_local_id' => $this->ids['variable'] ),
				'directives'      => array(),
			)
		);
		$this->assertSame( $children, wc_get_product( $this->ids['variable'] )->get_children(), 'No duplicate variation.' );
		$m = wc_get_product( (int) wc_get_product_id_by_sku( 'JOB-HOOD-M' ) );
		$this->assertSame( array( '33.00', 'gv_01JAB3J9X1Y2Z3A4B5C6D7E8FN' ), array( $m->get_regular_price(), $m->get_meta( DurableCapture::META_GPID ) ) );
	}

	public function test_dry_run_counts_and_writes_nothing(): void {
		// One product already has a copy on the destination: it would be overwritten.
		$job = $this->plugin->job_service->create( 'initial_sync', $this->store, array( self::DEST ), array(), array( 'dry_run' => true, 'link_existing' => false ), 1 );
		$this->work();
		$j = $this->plugin->jobs->find( $job );
		$this->assertSame( 'completed', $j['state'] );
		$this->assertSame( array(), $this->deliveries( $job ), 'Nothing queued.' );
		$detail = ( new \Svmpforge\ProductSync\Hub\Jobs\JobView( $this->plugin->jobs ) )->detail( $j );
		$this->assertSame( array( 4, 0, 0 ), array( $detail['targets'][0]['dry_run']['would_create'], $detail['targets'][0]['dry_run']['would_link'], $detail['targets'][0]['dry_run']['would_overwrite'] ) );

		// The reviewed dry run becomes the real job.
		$real = $this->plugin->job_service->run( $job, 1 );
		$this->work();
		$this->assertCount( 6, $this->deliveries( $real ) );
		$this->assertSame( $job, $this->plugin->jobs->find( $real )['options']['preview_job_id'] );
	}

	public function test_apply_rules_only_touches_existing_copies(): void {
		$gpid = $this->plugin->identity->assign( $this->store, 'product', $this->ids['a'], '', 'simple' )['gid'];
		$this->plugin->identity->upsertCopy( $gpid, self::DEST, 'product', 501, array( 'applied_version' => 1 ) );
		$job = $this->plugin->job_service->create( 'apply_rules', $this->store, array( self::DEST ), array(), array( 'verify' => false ), 1 );
		$this->work();
		$rows = $this->deliveries( $job );
		$this->assertSame( array( $gpid ), array_column( $rows, 'gpid' ) );
		$this->assertSame( 'resync', $rows[0]['reason'], 'Sent in full even though the copy holds that version.' );
	}

	public function test_progress_endpoint_and_etag(): void {
		$job  = $this->start();
		$this->work();
		$user = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user );
		$r = rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/jobs/' . $job . '/progress' ) );
		$this->assertSame( 200, $r->get_status() );
		$data = $r->get_data();
		$this->assertSame( array( 'running', 'calculating', 6 ), array( $data['state'], $data['eta_state'], $data['totals']['eligible'] ) );
		$etag    = $r->get_headers()['ETag'];
		$request = new \WP_REST_Request( 'GET', '/svmp/v1/admin/jobs/' . $job . '/progress' );
		$request->set_header( 'If-None-Match', $etag );
		$this->assertSame( 304, rest_do_request( $request )->get_status(), 'Unchanged.' );
		$this->plugin->job_service->pause( $job );
		$this->assertSame( 200, rest_do_request( $request )->get_status(), 'Changed after pause.' );

		$list = rest_do_request( new \WP_REST_Request( 'GET', '/svmp/v1/admin/jobs' ) )->get_data();
		$this->assertSame( array( $job ), array_column( $list['jobs'], 'job_id' ), 'One request for every active job.' );
		$items = new \WP_REST_Request( 'GET', '/svmp/v1/admin/jobs/' . $job . '/items' );
		$this->assertCount( 6, rest_do_request( $items )->get_data()['items'] );
		$bad = new \WP_REST_Request( 'POST', '/svmp/v1/admin/jobs/' . $job . '/recover' );
		$this->assertSame( 409, rest_do_request( $bad )->get_status(), 'Only stalled jobs can be recovered.' );
	}

	public function test_reconcile_job_goes_straight_to_verify(): void {
		$job = $this->plugin->job_service->create( 'reconcile', $this->store, array( self::DEST ), array(), array(), 1 );
		$this->work();
		$j = $this->plugin->jobs->find( $job );
		$this->assertSame( 'completed', $j['state'] );
		$this->assertSame( 0, (int) $j['discovered'], 'Nothing discovered or exported.' );
		$this->assertArrayHasKey( 'verify', $this->target( $job )['checkpoint'] );
	}

	private function outbox(): int {
		global $wpdb;
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_outbox WHERE status <> 'collecting'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
}
