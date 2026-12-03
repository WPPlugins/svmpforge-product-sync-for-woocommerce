<?php
/**
 * Runs initial sync and resync jobs on the Hub (canonical spec §17.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Core\Runtime;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Hub\Lanes\Priorities;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\ProductState\StateMerger;
use Svmpforge\ProductSync\Hub\Reconciler;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Phases, each resumable from its checkpoint (commit, then advance; at most one page is redone):
 *
 * 1. `discover`: source IDs in pages of 500; GPIDs assigned and sent back to the source.
 * 2. `link`: per destination, unlinked products matched by SKU, then GTIN; ambiguous → review.
 * 3. `transfer`: source snapshots (≤ 25 products / 200 objects) become canonical state and one
 *    bulk delivery per object and destination. Pulling pauses while a destination has more than
 *    2 × concurrency × batch open items of the job.
 * 4. `wait`: until every delivery of the job is final; then `completed` or `completed_with_errors`.
 *
 * Realtime changes during the job flow as usual with higher versions; stale bulk items end as
 * `skipped_stale` (catch-up, spec §17.3 step 5).
 */
final class JobRunner {

	public const HOOK = 'svmp_run_jobs';

	/** Source unreachable for longer than this fails the job (E5005, resumable). */
	public const TIMEOUT = 6 * HOUR_IN_SECONDS;

	/** A running job without progress for this long and an expired lease is stalled. */
	public const STALL_AFTER = 180;

	/**
	 * This worker's lease identity.
	 *
	 * @var string
	 */
	private string $owner;

	/**
	 * Constructor.
	 *
	 * @param JobRepository          $jobs   Jobs.
	 * @param IdentityMap            $map    Identity.
	 * @param ProductStateRepository $states Canonical state.
	 * @param SiteRegistry           $sites  Keys.
	 * @param SignedClient           $client Transport.
	 * @param LaneRepository         $lanes  Lane capacity (backpressure).
	 * @param Clock                  $clock  Time.
	 * @param Ulid                   $ulid   IDs.
	 * @param Logger                 $logger Log.
	 * @param Reconciler|null        $reconciler Verify phase (digest comparison).
	 */
	public function __construct(
		private readonly JobRepository $jobs,
		private readonly IdentityMap $map,
		private readonly ProductStateRepository $states,
		private readonly SiteRegistry $sites,
		private readonly SignedClient $client,
		private readonly LaneRepository $lanes,
		private readonly Clock $clock,
		private readonly Ulid $ulid,
		private readonly Logger $logger,
		private readonly ?Reconciler $reconciler = null
	) {
		$this->owner = substr( 'job:' . (string) gethostname() . ':' . getmypid() . ':' . bin2hex( random_bytes( 3 ) ), 0, 64 );
	}

	/**
	 * Queue a job run soon.
	 */
	public static function schedule(): void {
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::HOOK, array(), Deactivator::GROUP ) ) {
			as_enqueue_async_action( self::HOOK, array(), Deactivator::GROUP, true );
		}
	}

	/**
	 * Work on every runnable job for up to `$seconds`.
	 *
	 * @param int $seconds Time budget.
	 * @return int Steps done (pages ingested, links sent, jobs finished).
	 */
	public function run( int $seconds = 20 ): int {
		Runtime::forWork();
		try {
			$until = microtime( true ) + $seconds;
			$steps = 0;
			foreach ( $this->jobs->runnable() as $job_id ) {
				if ( microtime( true ) >= $until ) {
					break;
				}
				if ( ! $this->jobs->lease( $job_id, $this->owner ) ) {
					continue;
				}
				try {
					$steps += $this->step( $job_id, $until );
				} finally {
					$this->jobs->release( $job_id, $this->owner );
				}
			}
			return $steps;
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * Mark running jobs whose worker stopped (watchdog, spec §17.2): no progress and no delivery of
	 * the job sent for 3 minutes, the lease expired and work is due that nobody did. A job that only
	 * waits (for its deliveries' retry times, a store that is held, backed off or in its quiet hours,
	 * or a step that keeps failing and shows its error) is not stalled. A stall is written to the
	 * job's history once.
	 *
	 * @return int Jobs marked stalled.
	 */
	public function detectStalled(): int {
		global $wpdb;
		$now     = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$cut     = gmdate( 'Y-m-d H:i:s', $this->clock->now()->getTimestamp() - self::STALL_AFTER );
		$ids     = (array) $wpdb->get_col( $wpdb->prepare( "SELECT job_id FROM %i WHERE state IN ('running','retrying') AND ( lease_until IS NULL OR lease_until < %s ) AND COALESCE(last_progress_at, started_at, created_at) < %s",$wpdb->prefix . 'svmp_jobs', $now, $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, state_lease index.
		$changed = 0;
		foreach ( $ids as $id ) {
			$job = $this->jobs->find( (string) $id );
			// A recount that changes means its deliveries moved since: that is progress.
			if ( null === $job || $this->jobs->refreshCounters( (string) $id ) || $this->active( (string) $id, $cut ) || $this->waiting( $job, $cut ) ) {
				continue;
			}
			$marked = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'stalled', progress_rev = progress_rev + 1 WHERE job_id = %s AND state IN ('running','retrying') AND ( lease_until IS NULL OR lease_until < %s ) AND COALESCE(last_progress_at, started_at, created_at) < %s",$wpdb->prefix . 'svmp_jobs', $id, $now, $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_id key.
			if ( 1 !== $marked ) {
				continue;
			}
			++$changed;
			if ( ! $this->stallLogged( $job ) ) {
				$this->milestone( $job, 'job.stalled', array( 'no_progress_s' => self::STALL_AFTER ) );
			}
		}
		if ( $changed > 0 ) {
			self::schedule();
		}
		return $changed;
	}

	/**
	 * Whether the delivery engine touched one of the job's deliveries since the cut (a claim, a
	 * retry, a result): images tried again without success move no counter, but work goes on.
	 *
	 * @param string $job_id Job.
	 * @param string $cut    Since.
	 */
	private function active( string $job_id, string $cut ): bool {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE job_id = %s AND updated_at >= %s LIMIT 1",$wpdb->prefix . 'svmp_deliveries', $job_id, $cut ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site_status index; once a minute per job without progress.
	}

	/**
	 * Whether a job without progress only waits for something other than a worker.
	 *
	 * @param array<string, mixed> $job Job.
	 * @param string               $cut Retries due before this are overdue.
	 */
	private function waiting( array $job, string $cut ): bool {
		if ( ! empty( $job['error_summary'] ) ) {
			return true; // A step fails and is tried again on every run; the job page shows why.
		}
		$job_id = (string) $job['job_id'];
		if ( 'wait' !== $job['phase'] && ( 'transfer' !== $job['phase'] || ! $this->backpressure( $job_id ) ) ) {
			return false; // The job worker itself has the next step to do.
		}
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, SUM(status IN ('pending','processing') OR (status = 'retry_scheduled' AND next_attempt_at < %s)) AS due FROM %i WHERE job_id = %s AND status IN ('pending','processing','retry_scheduled','held','awaiting_approval','conflict','paused') GROUP BY site_id",$wpdb->prefix . 'svmp_deliveries', $cut, $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site_status index.
		if ( array() === $rows ) {
			return false; // Nothing open: the job worker has to finish it.
		}
		$now = $this->clock->now()->getTimestamp();
		foreach ( $rows as $r ) {
			if ( (int) $r['due'] <= 0 ) {
				continue;
			}
			$lane    = $this->lanes->get( (string) $r['site_id'] );
			$windows = json_decode( (string) ( $lane['windows_json'] ?? '' ), true );
			if ( 'open' === $lane['state'] && (int) $lane['backoff_until'] <= $now && ! Priorities::inWindow( is_array( $windows ) ? $windows : array(), $now ) ) {
				return false; // Due on a store that takes it, and nothing moved.
			}
		}
		return true;
	}

	/**
	 * Whether this stall is in the job's history already (since its last progress).
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private function stallLogged( array $job ): bool {
		global $wpdb;
		$last = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(occurred_at) FROM %i WHERE object_type = 'job' AND object_id = %s AND action = 'job.stalled'",$wpdb->prefix . 'svmp_audit_log', $job['job_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, object index.
		return '' !== $last && $last >= (string) ( $job['last_progress_at'] ?? $job['started_at'] ?? $job['created_at'] );
	}

	/**
	 * Recount the deliveries of running jobs, so their pages show what was just sent (a run of
	 * the delivery engine calls it; the job worker recounts after each of its own steps).
	 *
	 * @return int Jobs whose counters changed.
	 */
	public function refresh(): int {
		$changed = 0;
		foreach ( $this->jobs->runnable() as $job_id ) {
			if ( $this->jobs->refreshCounters( $job_id ) ) {
				$this->sample( $job_id );
				++$changed;
			}
		}
		return $changed;
	}

	/**
	 * One step of a job, bounded by the time budget.
	 *
	 * @param string $job_id Job.
	 * @param float  $until  Deadline.
	 * @return int Steps.
	 */
	private function step( string $job_id, float $until ): int {
		$job = $this->jobs->find( $job_id );
		if ( null === $job || ! in_array( $job['state'], JobRepository::RUNNABLE, true ) ) {
			return 0;
		}
		$after = (string) ( $job['options']['start_after'] ?? '' );
		if ( 'queued' === $job['state'] && '' !== $after && (int) strtotime( $after ) > $this->clock->now()->getTimestamp() ) {
			return 0; // Scheduled for later (quiet hours).
		}
		if ( 'running' !== $job['state'] ) {
			$this->jobs->update(
				$job_id,
				array(
					'state'      => 'running',
					'started_at' => $job['started_at'] ?? $this->now(),
				)
			);
		}
		$steps = 0;
		try {
			while ( microtime( true ) < $until ) {
				$job = (array) $this->jobs->find( $job_id );
				if ( 'running' !== $job['state'] ) {
					break;
				}
				$this->jobs->lease( $job_id, $this->owner );
				$moved = match ( (string) $job['phase'] ) {
					'discover' => 'reconcile' === $job['type'] ? $this->toPhase( $job, 'verify' ) : $this->discover( $job ),
					'link'     => $this->link( $job ),
					'transfer' => ! empty( $job['options']['dry_run'] ) ? $this->finish( $job ) : $this->transfer( $job ),
					'verify'   => $this->verify( $job ),
					default    => $this->wait( $job ),
				};
				$steps += $moved;
				if ( 0 === $moved ) {
					break;
				}
			}
			if ( ! empty( $job['error_summary'] ) ) {
				$this->jobs->update( $job_id, array( 'error_summary' => null ), false );
			}
		} catch ( SyncException $e ) {
			$this->trouble( $job, $e );
		}
		$this->jobs->refreshCounters( $job_id );
		$this->sample( $job_id );
		return $steps;
	}

	/**
	 * Record this minute's totals (`svmp_job_samples`, one row per job and minute).
	 *
	 * @param string $job_id Job.
	 */
	private function sample( string $job_id ): void {
		global $wpdb;
		$minute = (int) ( floor( $this->clock->now()->getTimestamp() / 60 ) * 60 );
		foreach ( $this->jobs->targets( $job_id ) as $site => $target ) {
			$cp   = (array) $target['checkpoint'];
			$list = (array) ( $cp['samples'] ?? array() );
			$last = end( $list );
			if ( is_array( $last ) && (int) $last[0] === $minute ) {
				continue;
			}
			$list[]        = array( $minute, (int) $target['succeeded'] + (int) $target['skipped'] );
			$cp['samples'] = array_slice( $list, -61 );
			$this->jobs->updateTarget( $job_id, (string) $site, array( 'checkpoint' => $cp ) );
		}
		$t = JobProgress::totals( $this->jobs->targets( $job_id ) );
		$wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (job_id, sampled_at, succeeded, failed, processing) VALUES (%s, %s, %d, %d, %d)",$wpdb->prefix . 'svmp_job_samples', $job_id, $this->clock->now()->format( 'Y-m-d H:i:00' ), $t['succeeded'] + $t['skipped'], $t['failed_perm'], $t['processing'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_minute unique key.
	}

	/**
	 * Move to a phase.
	 *
	 * @param array<string, mixed> $job   Job.
	 * @param string               $phase Phase.
	 */
	private function toPhase( array $job, string $phase ): int {
		$this->jobs->update(
			(string) $job['job_id'],
			array(
				'phase'         => $phase,
				'source_cursor' => array(),
			)
		);
		return 1;
	}

	/**
	 * Discover: count, filter and identify the source's products.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return int 1 when a page was ingested or the phase changed.
	 */
	private function discover( array $job ): int {
		$page    = $this->pull( $job, 'ids', (string) $job['source_site'], $job['cursor'] );
		$targets = $this->jobs->targets( (string) $job['job_id'] );
		$source  = (string) $job['source_site'];
		$assign  = array();
		$skipped = array();
		$dry     = array();
		$elig    = 0;
		foreach ( (array) $page['items'] as $item ) {
			if ( empty( $item['eligible'] ) ) {
				$reason             = (string) ( $item['skip_reason'] ?? 'filter' );
				$skipped[ $reason ] = ( $skipped[ $reason ] ?? 0 ) + 1;
				continue;
			}
			$elig += 1 + (int) ( $item['variation_count'] ?? 0 );
			$gid   = $this->map->assign( $source, 'product', (int) $item['local_id'], '', (string) $item['type'] )['gid'];
			if ( ! empty( $job['options']['dry_run'] ) ) {
				foreach ( array_keys( $targets ) as $site ) {
					$key                  = null === $this->map->row( $gid, (string) $site ) ? 'new' : 'existing';
					$dry[ $site ][ $key ] = ( $dry[ $site ][ $key ] ?? 0 ) + 1;
				}
			}
			$this->map->touch(
				$gid,
				$source,
				array_filter(
					array(
						'product_type' => (string) $item['type'],
						'sku'          => substr( trim( (string) $item['sku'] ), 0, 100 ),
						'gtin'         => substr( (string) ( $item['gtin'] ?? '' ), 0, 64 ),
					),
					static fn ( $v ) => '' !== $v
				)
			);
			$assign[] = array(
				'local_id' => (int) $item['local_id'],
				'gpid'     => $gid,
			);
		}
		$this->assign( $job, $assign );
		$count = count( (array) $page['items'] );
		foreach ( $targets as $site => $t ) {
			$reasons = (array) $t['skipped_by_reason'];
			foreach ( $skipped as $reason => $n ) {
				$reasons[ $reason ] = (int) ( $reasons[ $reason ] ?? 0 ) + $n;
			}
			$checkpoint = $t['checkpoint'];
			foreach ( (array) ( $dry[ $site ] ?? array() ) as $key => $n ) {
				$checkpoint['dry'][ $key ] = (int) ( $checkpoint['dry'][ $key ] ?? 0 ) + $n;
			}
			$this->jobs->updateTarget(
				(string) $job['job_id'],
				(string) $site,
				array(
					'discovered'        => $t['discovered'] + $count,
					'eligible'          => $t['eligible'] + $elig,
					'skipped_by_reason' => $reasons,
					'checkpoint'        => $checkpoint,
					'state'             => 'running',
				)
			);
		}
		$link = in_array( $job['type'], array( 'initial_sync' ), true ) && false !== ( $job['options']['link_existing'] ?? true );
		if ( $page['done'] ) {
			$sum = array(
				'discovered' => (int) $job['discovered'] + $count,
				'eligible'   => 0,
				'skipped'    => 0,
			);
			foreach ( $this->jobs->targets( (string) $job['job_id'] ) as $t ) {
				$sum['eligible'] += (int) $t['eligible'];
				$sum['skipped']   = max( $sum['skipped'], array_sum( array_map( 'intval', (array) $t['skipped_by_reason'] ) ) );
			}
			$this->milestone( $job, 'job.discovered', $sum );
		}
		$this->jobs->update(
			(string) $job['job_id'],
			array(
				'discovered'    => (int) $job['discovered'] + $count,
				'source_cursor' => $page['done'] ? array() : self::advance( $job['cursor'], 'ids', $page ),
			) + ( $page['done'] ? array( 'phase' => $link ? 'link' : 'transfer' ) : array() )
		);
		return 1;
	}

	/**
	 * Link: match the destinations' unlinked products to the source's by SKU, then GTIN.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return int 1 when a page was handled or the phase changed.
	 */
	private function link( array $job ): int {
		$job_id = (string) $job['job_id'];
		foreach ( $this->jobs->targets( $job_id ) as $site => $t ) {
			$cp = (array) ( $t['checkpoint']['link'] ?? array() );
			if ( ! empty( $cp['done'] ) ) {
				continue;
			}
			$page   = $this->pull( $job, 'link', (string) $site, $cp );
			$links  = array();
			$review = (array) ( $cp['review'] ?? array() );
			foreach ( (array) $page['items'] as $c ) {
				if ( (int) $c['parent_local_id'] > 0 ) {
					continue; // Variations are adopted by SKU under their linked parent when applied.
				}
				$current = (string) ( $c['gpid'] ?? '' );
				if ( '' !== $current && ! $this->relinkable( (string) $site, $current ) ) {
					continue;
				}
				$match = $this->match( (string) $job['source_site'], (string) $site, $c );
				if ( null === $match ) {
					continue;
				}
				if ( 'review' === $match['result'] ) {
					$cp['needs_review'] = (int) ( $cp['needs_review'] ?? 0 ) + 1;
					if ( count( $review ) < 200 ) {
						$review[] = array(
							'local_id' => (int) $c['local_id'],
							'sku'      => (string) $c['sku'],
							'reason'   => $match['reason'],
						);
					}
					continue;
				}
				$links[] = array(
					'gpid'      => $match['gpid'],
					'local_id'  => (int) $c['local_id'],
					'source_id' => $match['source_id'],
					'method'    => $match['method'],
					// The ID it carries now, when it is not the one it gets (that one stays).
					'from_gid'  => $current !== $match['gpid'] ? $current : '',
				);
			}
			if ( ! empty( $job['options']['dry_run'] ) ) {
				$cp['would_link'] = (int) ( $cp['would_link'] ?? 0 ) + count( $links );
				$list             = (array) ( $cp['would_link_list'] ?? array() );
				foreach ( $page['items'] as $c ) {
					if ( count( $list ) < 1000 && in_array( (int) $c['local_id'], array_column( $links, 'local_id' ), true ) ) {
						$list[] = array(
							'local_id' => (int) $c['local_id'],
							'sku'      => (string) $c['sku'],
							'name'     => substr( (string) ( $c['name'] ?? '' ), 0, 120 ),
						);
					}
				}
				$cp['would_link_list'] = $list;
			} else {
				$cp['linked'] = (int) ( $cp['linked'] ?? 0 ) + $this->sendLinks( $job, (string) $site, $links );
			}
			$cp['review']       = $review;
			$cp                 = array_merge( $cp, self::advance( $cp, 'link', $page ) );
			$cp['done']         = (bool) $page['done'];
			$checkpoint         = $t['checkpoint'];
			$checkpoint['link'] = $cp;
			$this->jobs->updateTarget( $job_id, (string) $site, array( 'checkpoint' => $checkpoint ) );
			$this->jobs->bump( $job_id );
			return 1;
		}
		$linked = 0;
		$review = 0;
		foreach ( $this->jobs->targets( $job_id ) as $t ) {
			$linked += (int) ( $t['checkpoint']['link'][ ! empty( $job['options']['dry_run'] ) ? 'would_link' : 'linked' ] ?? 0 );
			$review += (int) ( $t['checkpoint']['link']['needs_review'] ?? 0 );
		}
		$this->milestone(
			$job,
			'job.linked',
			array(
				'linked'       => $linked,
				'needs_review' => $review,
			)
		);
		$this->jobs->update(
			$job_id,
			array(
				'phase'         => 'transfer',
				'source_cursor' => array(),
			)
		);
		return 1;
	}

	/**
	 * Transfer: pull snapshots and create bulk deliveries.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return int 1 when a page was ingested or the phase changed, 0 when waiting for capacity.
	 */
	private function transfer( array $job ): int {
		$job_id = (string) $job['job_id'];
		$this->jobs->refreshCounters( $job_id );
		if ( $this->backpressure( $job_id ) ) {
			return 0;
		}
		$targets = $this->jobs->targets( $job_id );

		$cursor = $job['cursor'];
		$paged  = (array) ( $cursor['paged'] ?? array() );
		if ( array() !== $paged ) {
			// Variations of a large parent, 100 per page, in order behind the parent.
			$parent = (int) $paged[0]['local_id'];
			$page   = $this->pull( $job, 'variations', (string) $job['source_site'], (array) ( $paged[0]['cursor'] ?? array() ), $parent );
			foreach ( (array) $page['items'] as $item ) {
				$gvids = $this->ingestVariations( $job, $targets, (string) $paged[0]['gpid'], (array) $item['variations'] );
				$this->assign(
					$job,
					array(
						array(
							'local_id' => $parent,
							'gpid'     => (string) $paged[0]['gpid'],
							'gvids'    => (object) $gvids,
						),
					)
				);
			}
			if ( $page['done'] ) {
				array_shift( $paged );
			} else {
				$paged[0]['cursor'] = self::advance( (array) ( $paged[0]['cursor'] ?? array() ), 'variations', $page );
			}
			$cursor['paged'] = $paged;
			$this->jobs->update( $job_id, array( 'source_cursor' => $cursor ) );
			return 1;
		}
		if ( ! empty( $cursor['transfer_done'] ) ) {
			$this->milestone( $job, 'job.transferred', array() );
			$this->jobs->update(
				$job_id,
				array(
					'phase'         => 'wait',
					'source_cursor' => array(),
				)
			);
			return 1;
		}

		$page        = $this->pull( $job, 'snapshots', (string) $job['source_site'], $cursor );
		$assignments = array();
		foreach ( (array) $page['items'] as $item ) {
			$assignments[] = $this->ingest( $job, $targets, (array) $item );
			if ( ! empty( $item['variations_paged'] ) ) {
				$paged[] = array(
					'local_id' => (int) $item['local_id'],
					'gpid'     => end( $assignments )['gpid'],
				);
			}
		}
		$this->assign( $job, $assignments );
		$next                  = self::advance( $cursor, 'snapshots', $page );
		$next['paged']         = $paged;
		$next['transfer_done'] = (bool) $page['done'];
		$this->jobs->update( $job_id, array( 'source_cursor' => $next ) );
		if ( array() !== (array) $page['items'] ) {
			Dispatcher::schedule();
		}
		return 1;
	}

	/**
	 * Whether a destination already has as much of the job open as the transfer lets it have
	 * (products whose images are still coming do not count: fields never wait for media).
	 *
	 * @param string $job_id Job.
	 */
	private function backpressure( string $job_id ): bool {
		foreach ( $this->jobs->targets( $job_id ) as $site => $t ) {
			$lane = $this->lanes->get( (string) $site );
			if ( $t['pending'] + $t['processing'] + $t['retrying'] > 2 * max( 1, (int) $lane['concurrency'] ) * max( 5, (int) $lane['batch_size'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Wait until every delivery of the job is final, images included, then finish.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return int 1 when the job finished.
	 */
	private function wait( array $job ): int {
		$job_id = (string) $job['job_id'];
		$this->jobs->refreshCounters( $job_id );
		foreach ( $this->jobs->targets( $job_id ) as $t ) {
			if ( $t['pending'] + $t['processing'] + $t['retrying'] + $t['media_pending'] > 0 ) {
				return 0;
			}
		}
		if ( null !== $this->reconciler && false !== ( $job['options']['verify'] ?? true ) && 'verified' !== ( $job['cursor']['verify'] ?? '' ) ) {
			return $this->toPhase( $job, 'verify' );
		}
		return $this->finish( $job );
	}

	/**
	 * Verify: compare each destination with the Hub by digest; behind or missing copies are queued
	 * again once (as reconcile deliveries) and reported (spec §17.3 step 6).
	 *
	 * @param array<string, mixed> $job Job.
	 * @return int 1 when a destination page was checked or the phase ended.
	 */
	private function verify( array $job ): int {
		$job_id = (string) $job['job_id'];
		foreach ( $this->jobs->targets( $job_id ) as $site => $t ) {
			$v = (array) ( $t['checkpoint']['verify'] ?? array() );
			if ( ! empty( $v['done'] ) ) {
				continue;
			}
			if ( null === $this->reconciler ) {
				$v['done'] = true;
			} else {
				$report = $this->reconciler->reconcile(
					(string) $site,
					array(
						'cursor'   => (string) ( $v['cursor'] ?? '' ),
						// A reconciliation started as "check only" records what it finds, repairs nothing;
						// one started with repairs also recreates copies missing on the store.
						'repair'   => false !== ( $job['options']['repair'] ?? true ),
						'recreate' => 'reconcile' === $job['type'] && ! empty( $job['options']['repair'] ),
					),
					microtime( true ) + 10
				);
				foreach ( array( 'checked', 'behind', 'missing', 'drift', 'stock_fixed', 'queued', 'errors' ) as $key ) {
					$v[ $key ] = (int) ( $v[ $key ] ?? 0 ) + (int) ( $report[ $key ] ?? 0 );
				}
				$v['cursor'] = (string) $report['next_cursor'];
				// Done at the end of the digest; a store that cannot be read is reported, not waited for.
				$v['done'] = '' === $v['cursor'] || (int) ( $report['errors'] ?? 0 ) > 0;
			}
			$checkpoint           = $t['checkpoint'];
			$checkpoint['verify'] = $v;
			$this->jobs->updateTarget( $job_id, (string) $site, array( 'checkpoint' => $checkpoint ) );
			$this->jobs->bump( $job_id );
			return 1;
		}
		$found = array(
			'checked' => 0,
			'missing' => 0,
			'behind'  => 0,
			'queued'  => 0,
		);
		foreach ( $this->jobs->targets( $job_id ) as $t ) {
			foreach ( array_keys( $found ) as $key ) {
				$found[ $key ] += (int) ( $t['checkpoint']['verify'][ $key ] ?? 0 );
			}
		}
		$this->milestone( $job, 'job.verified', $found );
		if ( 'reconcile' === $job['type'] ) {
			return $this->finish( $job );
		}
		$this->jobs->update(
			$job_id,
			array(
				'phase'         => 'wait',
				'source_cursor' => array( 'verify' => 'verified' ),
			)
		);
		return 1;
	}

	/**
	 * Finish a job (a dry run ends here after Discover and Link: counts only, nothing written).
	 *
	 * @param array<string, mixed> $job Job.
	 */
	private function finish( array $job ): int {
		$job_id = (string) $job['job_id'];
		$failed = 0;
		foreach ( $this->jobs->targets( $job_id ) as $t ) {
			$failed += $t['failed_perm'] + $t['media_failed'];
		}
		$state = $failed > 0 ? 'completed_with_errors' : 'completed';
		foreach ( array_keys( $this->jobs->targets( $job_id ) ) as $site ) {
			$this->jobs->updateTarget( $job_id, (string) $site, array( 'state' => $state ) );
		}
		$this->jobs->update(
			$job_id,
			array(
				'state'       => $state,
				'phase'       => 'done',
				'finished_at' => $this->now(),
			)
		);
		$totals = JobProgress::totals( $this->jobs->targets( $job_id ) );
		$this->milestone(
			$job,
			'job.finished',
			array(
				'state'         => $state,
				'succeeded'     => $totals['succeeded'],
				'skipped'       => $totals['skipped'],
				'failed'        => $totals['failed_perm'],
				'images_failed' => $totals['media_failed'],
				'dry_run'       => ! empty( $job['options']['dry_run'] ),
			)
		);
		/**
		 * Fires when a job finishes.
		 *
		 * @param string $job_id Job.
		 * @param string $state  `completed` or `completed_with_errors`.
		 */
		do_action( 'svmp_job_finished', $job_id, $state );
		return 1;
	}

	/**
	 * Ingest one product snapshot: canonical state, an export event and one delivery per target.
	 *
	 * @param array<string, mixed>                $job     Job.
	 * @param array<string, array<string, mixed>> $targets Targets.
	 * @param array<string, mixed>                $item    Snapshot item.
	 * @return array{local_id: int, gpid: string, gvids: object} Assignment for the source.
	 */
	private function ingest( array $job, array $targets, array $item ): array {
		$source = (string) $job['source_site'];
		$gpid   = $this->map->assign( $source, 'product', (int) $item['local_id'], '', (string) $item['type'] )['gid'];
		$fields = (array) ( $item['fields'] ?? array() );
		$this->map->touch(
			$gpid,
			$source,
			array_filter(
				array(
					'product_type' => (string) $item['type'],
					'sku'          => isset( $fields['sku'] ) ? substr( (string) $fields['sku'], 0, 100 ) : null,
				),
				static fn ( $v ) => null !== $v
			)
		);
		$this->replaceState( $gpid, '', $source, (string) $item['type'], $fields, (int) $item['version'] );
		$event = $this->event( $job, $gpid, $gpid, 'product.updated', (int) $item['local_id'], (int) $item['version'], (array) ( $item['stock'] ?? array() ), (string) ( $item['event_id'] ?? '' ) );
		$this->deliver( $job, $targets, $event, $gpid, $gpid, 'product.updated', (int) $item['version'] );

		$gvids = $this->ingestVariations( $job, $targets, $gpid, (array) ( $item['variations'] ?? array() ) );
		return array(
			'local_id' => (int) $item['local_id'],
			'gpid'     => $gpid,
			'gvids'    => (object) $gvids,
		);
	}

	/**
	 * Send the global IDs of a page back to the source (one request per page).
	 *
	 * @param array<string, mixed>       $job         Job.
	 * @param list<array<string, mixed>> $assignments Assignments.
	 */
	private function assign( array $job, array $assignments ): void {
		if ( array() !== $assignments ) {
			$this->send(
				(string) $job['source_site'],
				'POST',
				'/svmp/v1/node/export/assign',
				array(),
				array(
					'job_id'      => (string) $job['job_id'],
					'assignments' => $assignments,
				)
			);
		}
	}

	/**
	 * Ingest variations of a product.
	 *
	 * @param array<string, mixed>                $job        Job.
	 * @param array<string, array<string, mixed>> $targets    Targets.
	 * @param string                              $gpid       Parent.
	 * @param list<array<string, mixed>>          $variations Variation snapshots.
	 * @return array<string, string> Local ID => GVID.
	 */
	private function ingestVariations( array $job, array $targets, string $gpid, array $variations ): array {
		$source = (string) $job['source_site'];
		$gvids  = array();
		foreach ( $variations as $v ) {
			$gvid                             = $this->map->assign( $source, 'variation', (int) $v['local_id'], $gpid, 'variation' )['gid'];
			$gvids[ (string) $v['local_id'] ] = $gvid;
			$fields                           = (array) ( $v['fields'] ?? array() );
			if ( isset( $fields['sku'] ) ) {
				$this->map->touch( $gvid, $source, array( 'sku' => substr( (string) $fields['sku'], 0, 100 ) ) );
			}
			$this->replaceState( $gvid, $gpid, $source, 'variation', $fields, (int) $v['version'] );
			$event = $this->event( $job, $gvid, $gpid, 'variation.updated', (int) $v['local_id'], (int) $v['version'], (array) ( $v['stock'] ?? array() ), '' );
			$this->deliver( $job, $targets, $event, $gvid, $gpid, 'variation.updated', (int) $v['version'] );
		}
		return $gvids;
	}

	/**
	 * Replace canonical state with a snapshot unless the Hub already holds a newer version.
	 *
	 * @param string               $gid     Object.
	 * @param string               $parent_id  Parent GPID ('' for products).
	 * @param string               $source  Source.
	 * @param string               $type    Product type.
	 * @param array<string, mixed> $fields  Full fields.
	 * @param int                  $version Version.
	 */
	private function replaceState( string $gid, string $parent_id, string $source, string $type, array $fields, int $version ): void {
		$state = $this->states->get( $gid, true );
		if ( null !== $state && (int) $state['version'] > $version ) {
			return; // A realtime change already moved it on (catch-up).
		}
		$r = StateMerger::replace(
			$state['fields'] ?? array(),
			$state['field_versions'] ?? array(),
			$state['field_changed'] ?? array(),
			(int) ( $state['version'] ?? 0 ),
			$fields,
			max( 1, $version ),
			$this->clock->now()->format( 'Y-m-d\TH:i:s\Z' )
		);
		$this->states->save( $gid, $parent_id, $source, $type, $r['version'], $r['fields'], $r['field_versions'], $r['field_changed'], $r['field_hashes'], false );
	}

	/**
	 * The export event of an object in this job (reused on a repeated page).
	 *
	 * @param array<string, mixed> $job       Job.
	 * @param string               $gid       Object.
	 * @param string               $ordering  Parent GPID.
	 * @param string               $type      Event type.
	 * @param int                  $source_id Source local ID.
	 * @param int                  $version   Version.
	 * @param array<string, mixed> $stock     Stock at export (`managed`, `quantity`).
	 * @param string               $event_id  Event ID from the source ('' to assign one).
	 * @return string Event ID.
	 */
	private function event( array $job, string $gid, string $ordering, string $type, int $source_id, int $version, array $stock, string $event_id ): string {
		global $wpdb;
		$existing = (string) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM %i WHERE gpid = %s AND job_id = %s AND version = %d AND origin = 'export' LIMIT 1",$wpdb->prefix . 'svmp_events', $gid, $job['job_id'], max( 1, $version ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_version index.
		if ( '' !== $existing ) {
			return $existing;
		}
		$id  = preg_match( '/^evt_[0-9A-HJKMNP-TV-Z]{26}$/', $event_id ) ? $event_id : $this->ulid->prefixed( 'evt' );
		$now = $this->now();
		Formats::insert(
			$wpdb->prefix . 'svmp_events',
			array(
				'event_id'      => $id,
				'type'          => $type,
				'origin'        => 'export',
				'emitting_site' => (string) $job['source_site'],
				'source_site'   => (string) $job['source_site'],
				'source_id'     => $source_id,
				'gpid'          => $gid,
				'ordering_gpid' => $ordering,
				'version'       => max( 1, $version ),
				'base_version'  => max( 0, $version - 1 ),
				'job_id'        => (string) $job['job_id'],
				'occurred_at'   => $now,
				'received_at'   => $now,
				'actor_type'    => 'system',
				'state'         => 'routed',
			) + ( true === ( $stock['managed'] ?? false ) && null !== ( $stock['quantity'] ?? null ) ? array( 'stock_set' => (int) $stock['quantity'] ) : array() )
		);
		return $id;
	}

	/**
	 * One bulk delivery per target (never twice for the same object: `job_item` key).
	 *
	 * @param array<string, mixed>                $job      Job.
	 * @param array<string, array<string, mixed>> $targets  Targets.
	 * @param string                              $event_id Event.
	 * @param string                              $gid      Object.
	 * @param string                              $ordering Parent GPID.
	 * @param string                              $type     Type.
	 * @param int                                 $version  Version.
	 */
	private function deliver( array $job, array $targets, string $event_id, string $gid, string $ordering, string $type, int $version ): void {
		global $wpdb;
		$now   = $this->now();
		$count = 0;
		foreach ( $targets as $site => $t ) {
			if ( 'apply_rules' === $job['type'] && null === $this->map->row( $gid, (string) $site ) ) {
				continue; // Rules are applied to existing copies only; nothing new is created.
			}
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE job_id = %s AND site_id = %s AND gpid = %s",$wpdb->prefix . 'svmp_deliveries', $job['job_id'], $site, $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_item index.
			if ( null !== $exists ) {
				continue;
			}
			Formats::insert(
				$wpdb->prefix . 'svmp_deliveries',
				array(
					'delivery_id'     => $this->ulid->prefixed( 'dlv' ),
					'event_id'        => $event_id,
					'job_id'          => (string) $job['job_id'],
					'site_id'         => (string) $site,
					'relationship_id' => (string) $t['relationship_id'],
					'type'            => $type,
					'gpid'            => $gid,
					'ordering_gpid'   => $ordering,
					'version'         => max( 1, $version ),
					'priority'        => 5,
					'status'          => 'pending',
					'reason'          => in_array( $job['type'], array( 'resync', 'apply_rules' ), true ) ? 'resync' : 'job',
					'created_at'      => $now,
					'updated_at'      => $now,
				)
			);
			++$count;
		}
		if ( $count > 0 ) {
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET deliveries_total = deliveries_total + %d, deliveries_open = deliveries_open + %d WHERE event_id = %s",$wpdb->prefix . 'svmp_events', $count, $count, $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		}
	}

	/**
	 * Match a destination candidate with a source product (exact trimmed SKU in the same type,
	 * then GTIN).
	 *
	 * @param string               $source Source.
	 * @param string               $site   Destination.
	 * @param array<string, mixed> $c      Candidate.
	 * @return array<string, mixed>|null `{result: link, gpid, source_id, method}` or `{result: review, reason}`.
	 */
	private function match( string $source, string $site, array $c ): ?array {
		global $wpdb;
		foreach ( array(
			'sku'  => trim( (string) $c['sku'] ),
			'gtin' => trim( (string) $c['gtin'] ),
		) as $column => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gpid, local_id, product_type FROM %i WHERE site_id = %s AND role = 'source' AND kind = 'product' AND %i = %s LIMIT 3",$wpdb->prefix . 'svmp_map', $source, $column, $value ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, site_sku index; column from a constant list.
			$rows = is_array( $rows ) ? $rows : array();
			if ( array() === $rows ) {
				continue;
			}
			if ( count( $rows ) > 1 ) {
				return array(
					'result' => 'review',
					'reason' => 'ambiguous_' . $column,
				);
			}
			$row = $rows[0];
			if ( null !== $this->map->row( (string) $row['gpid'], $site ) ) {
				return null; // Already has a copy there.
			}
			if ( '' !== (string) $row['product_type'] && (string) $row['product_type'] !== (string) $c['type'] ) {
				return array(
					'result' => 'review',
					'reason' => 'type_mismatch',
				);
			}
			return array(
				'result'    => 'link',
				'gpid'      => (string) $row['gpid'],
				'source_id' => (int) $row['local_id'],
				'method'    => $column,
			);
		}
		return null;
	}

	/**
	 * Whether a store product that already carries a global ID may be linked by SKU: when the Hub
	 * does not know that ID for this store (it is left from before a reset or from another Hub),
	 * or when it is the store's own product and the store is the source of no sync. Copies the
	 * Hub knows stay as they are, and so do products a store really sends elsewhere.
	 *
	 * @param string $site Store.
	 * @param string $gid  The ID the product carries.
	 */
	private function relinkable( string $site, string $gid ): bool {
		$row = $this->map->row( $gid, $site );
		if ( null === $row ) {
			return true;
		}
		if ( 'source' !== (string) $row['role'] ) {
			return false;
		}
		global $wpdb;
		return null === $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE source_site = %s AND status IN ('active','paused','draft') LIMIT 1",$wpdb->prefix . 'svmp_relationships', $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Link one existing product on a store as the copy of a source product (the Failures screen's
	 * "Link existing product" for a product whose SKU is held by an unlinked product there).
	 *
	 * @param string $source    Source store.
	 * @param string $site      Destination store.
	 * @param string $gpid      Product.
	 * @param int    $local_id  The existing product on the destination.
	 * @param int    $source_id The product on the source.
	 * @return bool Whether the store linked it.
	 * @throws SyncException When the store cannot be reached.
	 */
	public function linkExisting( string $source, string $site, string $gpid, int $local_id, int $source_id ): bool {
		$link = array(
			'gpid'      => $gpid,
			'local_id'  => $local_id,
			'source_id' => $source_id,
			'method'    => 'sku',
		);
		return 1 === $this->sendLinks( array( 'source_site' => $source ), $site, array( $link ) );
	}

	/**
	 * Write links to a destination (`apply-batch` items with `mode = link`) and record them.
	 *
	 * @param array<string, mixed>       $job   Job.
	 * @param string                     $site  Destination.
	 * @param list<array<string, mixed>> $links Links.
	 * @return int Links stored.
	 */
	private function sendLinks( array $job, string $site, array $links ): int {
		$stored = 0;
		foreach ( array_chunk( $links, 25 ) as $chunk ) {
			$items = array();
			foreach ( $chunk as $i => $l ) {
				$items[] = array(
					'delivery_id' => 'lnk_' . $i,
					'mode'        => 'link',
					'link'        => array(
						'local_id'    => $l['local_id'],
						'gid'         => $l['gpid'],
						'source_site' => (string) $job['source_site'],
						'source_id'   => $l['source_id'],
					) + ( '' !== (string) ( $l['from_gid'] ?? '' ) ? array( 'from_gid' => (string) $l['from_gid'] ) : array() ),
				);
			}
			$body = $this->send(
				$site,
				'POST',
				'/svmp/v1/node/apply-batch',
				array(),
				array(
					'batch_id' => 'bat_' . bin2hex( random_bytes( 12 ) ),
					'phase'    => 'fields',
					'items'    => $items,
				)
			);
			foreach ( (array) ( $body['results'] ?? array() ) as $i => $r ) {
				if ( 'linked' === ( $r['status'] ?? '' ) && isset( $chunk[ $i ] ) ) {
					if ( '' !== (string) ( $chunk[ $i ]['from_gid'] ?? '' ) ) {
						// The store's own identity for this product is not used any more.
						$this->map->retire( (string) $chunk[ $i ]['from_gid'], $site );
					}
					$this->map->upsertCopy(
						$chunk[ $i ]['gpid'],
						$site,
						'product',
						(int) $chunk[ $i ]['local_id'],
						array(
							'link_method'     => $chunk[ $i ]['method'],
							'applied_version' => 0,
							'copy_state'      => 'in_sync',
						)
					);
					++$stored;
				}
			}
		}
		return $stored;
	}

	/**
	 * Pull one export page (commit-then-advance: the page sequence only moves after ingestion).
	 *
	 * @param array<string, mixed> $job    Job.
	 * @param string               $mode   Mode.
	 * @param string               $site   Store to read.
	 * @param array<string, mixed> $cp     Checkpoint `{m, c, s}`.
	 * @param int                  $parent_id Parent for `variations`.
	 * @return array<string, mixed>
	 */
	private function pull( array $job, string $mode, string $site, array $cp, int $parent_id = 0 ): array {
		$same  = ( $cp['m'] ?? '' ) === $mode;
		$seq   = $same ? (int) ( $cp['s'] ?? 0 ) + 1 : 1;
		$query = array(
			'job_id'   => (string) $job['job_id'],
			'mode'     => $mode,
			'page_seq' => (string) $seq,
		);
		if ( $same && '' !== (string) ( $cp['c'] ?? '' ) ) {
			$query['cursor'] = (string) $cp['c'];
		}
		$filter = 'link' === $mode ? array() : (array) $job['filter'];
		if ( 1 === $seq ) {
			$query['filter'] = rtrim( strtr( base64_encode( (string) wp_json_encode( $filter ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url transport encoding.
		} else {
			$query['filter_hash'] = hash( 'sha256', (string) wp_json_encode( $filter ) );
		}
		if ( $parent_id > 0 ) {
			$query['parent'] = (string) $parent_id;
		}
		$body = $this->send( $site, 'GET', '/svmp/v1/node/export', $query, null );
		return $body + array(
			'items'       => array(),
			'done'        => true,
			'next_cursor' => null,
			'page_seq'    => $seq,
		);
	}

	/**
	 * Checkpoint after a page.
	 *
	 * @param array<string, mixed> $cp   Previous checkpoint.
	 * @param string               $mode Mode.
	 * @param array<string, mixed> $page Page.
	 * @return array{m: string, c: string, s: int}
	 */
	private static function advance( array $cp, string $mode, array $page ): array {
		unset( $cp );
		return array(
			'm' => $mode,
			'c' => (string) ( $page['next_cursor'] ?? '' ),
			's' => (int) $page['page_seq'],
		);
	}

	/**
	 * Signed request to a store; the JSON body on success.
	 *
	 * @param string                    $site   Store.
	 * @param string                    $method Method.
	 * @param string                    $route  Route.
	 * @param array<string, string>     $query  Query.
	 * @param array<string, mixed>|null $body   Body.
	 * @return array<string, mixed>
	 * @throws SyncException With E5005 when the store does not answer, or its own code.
	 */
	private function send( string $site, string $method, string $route, array $query, ?array $body ): array {
		$base     = $this->sites->restBase( $site );
		$response = $this->client->send( $this->sites->currentKey( $site ), $site, $method, $base, $route, $query, $body, 30 );
		if ( ! $response->ok() ) {
			$code = ErrorCode::fromAny( (string) ( $response->svmpCode() ?? '' ) ) ?? ErrorCode::SourceUnreachable;
			throw new SyncException( $code, sprintf( '%s %s answered HTTP %d.', $site, $route, $response->status ), array( 'site_id' => $site ) );
		}
		return (array) $response->json();
	}

	/**
	 * A step failed: keep the job running (it retries next tick), fail it after the job timeout.
	 *
	 * @param array<string, mixed> $job Job.
	 * @param SyncException        $e   Error.
	 */
	private function trouble( array $job, SyncException $e ): void {
		$since  = (string) ( $job['error_summary']['since'] ?? $this->now() );
		$error  = array(
			'code'    => $e->error->value,
			'message' => substr( $e->getMessage(), 0, 300 ),
			'since'   => $since,
		);
		$failed = strtotime( $since . ' UTC' ) < $this->clock->now()->getTimestamp() - self::TIMEOUT;
		$this->jobs->update(
			(string) $job['job_id'],
			array( 'error_summary' => $error ) + ( $failed ? array(
				'state'       => 'failed',
				'finished_at' => $this->now(),
			) : array() )
		);
		$this->logger->warning( 'A job step failed; it is retried on the next run.', array( 'job_id' => (string) $job['job_id'] ), 'jobs', $e->error->value );
		if ( $failed ) {
			$this->milestone( $job, 'job.failed', $error );
		}
	}

	/**
	 * A step of the job's history (shown on the job page), written by the system.
	 *
	 * @param array<string, mixed> $job     Job.
	 * @param string               $action  Action such as `job.discovered`.
	 * @param array<string, mixed> $context Details.
	 */
	private function milestone( array $job, string $action, array $context ): void {
		$this->logger->audit( $action, array( 'actor' => 'system' ) + $context, 'job', (string) $job['job_id'], 'job' );
	}

	/**
	 * Now.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}
}
