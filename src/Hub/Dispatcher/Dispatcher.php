<?php
/**
 * Delivery engine: one lane per destination (canonical spec §6.3, §18).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Apply\LoadHint;
use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Core\Runtime;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\RetryClass;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Conflicts\ConflictService;
use Svmpforge\ProductSync\Hub\Lanes\Aimd;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Hub\Lanes\LaneScheduler;
use Svmpforge\ProductSync\Hub\Lanes\Priorities;
use Svmpforge\ProductSync\Hub\Lanes\SlotPlanner;
use Svmpforge\ProductSync\Hub\Lanes\TokenBucket;
use Svmpforge\ProductSync\Hub\ProductState\SnapshotRequester;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Registry\TermMap;
use Svmpforge\ProductSync\Hub\Relationships\CopyState;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Logging\Metrics;
use Svmpforge\ProductSync\Security\PeerKey;
use Svmpforge\ProductSync\Transport\Backoff;
use Svmpforge\ProductSync\Transport\ErrorClassifier;
use Svmpforge\ProductSync\Transport\HttpResponse;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Each tick of a lane: take the lane lease, read due deliveries by class, plan slots (realtime
 * first, bulk and media capped), take tokens from the lane's rate limit, group rows into requests
 * (`/node/apply` for one item, `/node/apply-batch` for several), send the lane's requests in
 * parallel, record outcomes and attempts, and adapt the lane's capacity (AIMD). Fields and media
 * are separate phases: a delivery whose fields are applied goes back to the lane as a media item.
 */
final class Dispatcher {

	public const HOOK = 'svmp_dispatch';

	public const ROUTE = '/svmp/v1/node/apply';

	public const BATCH_ROUTE = '/svmp/v1/node/apply-batch';

	/** Delivery statuses that are final (spec §6.1). */
	public const FINAL = array( 'succeeded', 'partial', 'excluded', 'cancelled', 'skipped_stale' );

	/** Seconds one run may keep ticking (an Action Scheduler action or one worker iteration). */
	public const RUN_SECONDS = 20;

	/** Requests of the whole Hub in flight at once (canonical §18.4), option `svmp_hub_concurrency`. */
	public const HUB_CONCURRENCY = 8;

	/** Largest apply-batch body the Hub sends (the Node refuses more than 2 MB). */
	private const MAX_BATCH_BYTES = 2000000;

	private const PRODUCT_TYPES = '/^(product|variation)\.(created|updated)$/';

	/**
	 * This process's lease identity.
	 *
	 * @var string
	 */
	private string $owner;

	/**
	 * Constructor.
	 *
	 * @param PayloadBuilder    $payloads  Payloads.
	 * @param IdentityMap       $map       Identity.
	 * @param TermMap           $terms     Term identity.
	 * @param SiteRegistry      $sites     Keys and hosts.
	 * @param SnapshotRequester $snapshots Source snapshots (stock baseline on create).
	 * @param SignedClient      $client    Transport.
	 * @param Clock             $clock     Time.
	 * @param Logger            $logger    Log.
	 * @param LaneRepository    $lanes     Lanes.
	 * @param LaneScheduler     $scheduler Lane claim.
	 * @param LaneHealth        $health    Circuit breaker and holds.
	 * @param Metrics|null      $metrics   Hourly metrics.
	 * @param ConflictService   $conflicts Conflicts (result version of resolutions).
	 */
	public function __construct(
		private readonly PayloadBuilder $payloads,
		private readonly IdentityMap $map,
		private readonly TermMap $terms,
		private readonly SiteRegistry $sites,
		private readonly SnapshotRequester $snapshots,
		private readonly SignedClient $client,
		private readonly Clock $clock,
		private readonly Logger $logger,
		private readonly LaneRepository $lanes,
		private readonly LaneScheduler $scheduler,
		private readonly LaneHealth $health,
		private readonly ?Metrics $metrics = null,
		private readonly ?ConflictService $conflicts = null
	) {
		$this->owner = substr( (string) gethostname() . ':' . getmypid() . ':' . bin2hex( random_bytes( 4 ) ), 0, 64 );
	}

	/**
	 * Queue a dispatch run soon.
	 */
	public static function schedule(): void {
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::HOOK . '_now', array(), Deactivator::GROUP ) ) {
			as_enqueue_async_action( self::HOOK . '_now', array(), Deactivator::GROUP, true );
		}
	}

	/**
	 * Tick every lane with due work until nothing moves, the limit is reached or the run's time is up.
	 *
	 * @param int $limit   Maximum deliveries handled in this run.
	 * @param int $seconds Time budget (short slices keep the admin console moving without cron).
	 * @return int Deliveries handled (sent, closed as stale, or failed before sending).
	 */
	public function run( int $limit = 500, int $seconds = self::RUN_SECONDS ): int {
		Runtime::forWork();
		try {
			$until = microtime( true ) + max( 1, $seconds );
			$total = 0;
			do {
				$round = 0;
				foreach ( $this->sitesWithWork() as $site ) {
					$round += $this->tick( $site );
				}
				$total += $round;
			} while ( $round > 0 && $total < $limit && microtime( true ) < $until );
			$this->metrics?->flush();
			return $total;
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * One tick of one lane.
	 *
	 * @param string $site Destination.
	 * @return int Deliveries handled.
	 */
	public function tick( string $site ): int {
		$lane = $this->lanes->get( $site );
		$now  = $this->clock->now();
		if ( 'open' !== $lane['state'] || $lane['backoff_until'] > $now->getTimestamp() ) {
			return 0;
		}
		if ( ! $this->lanes->acquire( $site, $this->owner ) ) {
			return 0;
		}

		try {
			$batch      = max( 1, (int) $lane['batch_size'] );
			$candidates = $this->scheduler->candidates( $site, $batch, $now->format( 'Y-m-d H:i:s' ) );
			$priority   = Priorities::get();
			$waiting    = LaneScheduler::waiting( $candidates, $batch );
			$plan       = SlotPlanner::plan(
				(int) $lane['concurrency'],
				$waiting,
				array(),
				array(
					'reserved'   => Priorities::reserved( (int) $lane['concurrency'], $priority ),
					'media_same' => 'same' === $priority['media'],
					'media_turn' => ! empty( $lane['window']['turn'] ),
				)
			);
			if ( $waiting['media'] > 0 && $waiting['bulk'] > 0 ) {
				// Product fields and images take turns where they share one slot.
				$lane['window']['turn'] = empty( $lane['window']['turn'] );
			}
			// The store's quiet hours hold bulk jobs and repairs; live changes and images still go.
			$windows = json_decode( (string) ( $lane['windows_json'] ?? '' ), true );
			if ( Priorities::inWindow( is_array( $windows ) ? $windows : array(), $now->getTimestamp() ) ) {
				$plan['bulk']      = 0;
				$plan['reconcile'] = 0;
			}
			if ( 'quiet' === $priority['reconcile'] && ! Priorities::inWindow( array( Priorities::NETWORK_QUIET ), $now->getTimestamp() ) ) {
				$plan['reconcile'] = 0;
			}
			/**
			 * Global outbound concurrency of the Hub (canonical §18.4).
			 *
			 * @param int $n Default from the `svmp_hub_concurrency` option, else 8.
			 */
			$plan = self::cap( $plan, max( 1, (int) apply_filters( 'svmp_hub_concurrency', (int) get_option( 'svmp_hub_concurrency', self::HUB_CONCURRENCY ) ) ) );
			if ( 0 === array_sum( $plan ) ) {
				return 0;
			}

			$bucket                     = TokenBucket::take( (int) $lane['tokens_milli'], (int) $lane['tokens_refilled_ms'], (int) $lane['rpm_limit'], (int) floor( microtime( true ) * 1000 ), array_sum( $plan ) );
			$lane['tokens_milli']       = $bucket['tokens_milli'];
			$lane['tokens_refilled_ms'] = $bucket['refilled_ms'];
			$plan                       = self::cap( $plan, $bucket['granted'] );
			if ( 0 === array_sum( $plan ) ) {
				$this->lanes->saveCapacity( $lane );
				return 0;
			}

			$key     = $this->sites->currentKey( $site );
			$base    = $this->restBase( $site );
			$handled = 0;
			$jobs    = array();
			foreach ( $this->scheduler->group( $candidates, $plan, $batch, $site ) as $group ) {
				$job = $this->prepare( $group, $key, $site, $base, $handled );
				if ( null !== $job ) {
					$jobs[] = $job;
				}
			}

			// Unused tokens go back to the bucket.
			$lane['tokens_milli'] += max( 0, $bucket['granted'] - count( $jobs ) ) * 1000;

			if ( array() !== $jobs ) {
				$started = $this->now();
				foreach ( array_keys( $jobs ) as $i ) {
					$jobs[ $i ]['started'] = $started;
				}
				$responses = $this->client->sendMany( array_column( $jobs, 'prepared' ) );
				foreach ( $jobs as $i => $job ) {
					$handled += $this->complete( $job, $responses[ $i ], $lane );
				}
			}
			$this->lanes->saveCapacity( $lane );
			return $handled;
		} catch ( SyncException $e ) {
			$this->logger->warning( 'A lane could not run.', array( 'site_id' => $site ), 'sync', $e->error->value );
			return 0;
		} finally {
			$this->lanes->release( $site, $this->owner );
		}
	}

	/**
	 * Active sites with due work, in a stable order.
	 *
	 * @return list<string>
	 */
	private function sitesWithWork(): array {
		global $wpdb;
		$now   = $this->now();
		$sites = $wpdb->get_col($wpdb->prepare( "SELECT site_id FROM %i WHERE status IN ('active','offline') ORDER BY id" ,$wpdb->prefix . 'svmp_sites')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, one row per site; held lanes are skipped in tick().
		$out   = array();
		foreach ( (array) $sites as $site ) {
			// Both use the lane_claim index (site_id, status, …).
			$due = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE site_id = %s AND status = 'pending' LIMIT 1",$this->table(), $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( ! $due ) {
				$due = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE site_id = %s AND status = 'retry_scheduled' AND next_attempt_at <= %s LIMIT 1",$this->table(), $site, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			}
			if ( $due ) {
				$out[] = (string) $site;
			}
		}
		return $out;
	}

	/**
	 * Keep at most `$max` requests, dropping the lowest classes first.
	 *
	 * @param array<string, int> $plan Requests per class.
	 * @param int                $max  Ceiling.
	 * @return array<string, int>
	 */
	private static function cap( array $plan, int $max ): array {
		foreach ( array( 'reconcile', 'bulk', 'media', 'realtime' ) as $class ) {
			$over = array_sum( $plan ) - $max;
			if ( $over <= 0 ) {
				break;
			}
			$plan[ $class ] = max( 0, (int) ( $plan[ $class ] ?? 0 ) - $over );
		}
		return $plan;
	}

	/**
	 * Claim a group's rows and build its request.
	 *
	 * @param array{class: string, phase: string, rows: list<array<string, mixed>>} $group   Group.
	 * @param PeerKey                                                               $key     Destination key.
	 * @param string                                                                $site    Destination.
	 * @param string                                                                $base    REST base.
	 * @param int                                                                   $handled Rows handled without a request (updated).
	 * @return array<string, mixed>|null Job, or null when nothing is left to send.
	 */
	private function prepare( array $group, PeerKey $key, string $site, string $base, int &$handled ): ?array {
		$events  = $this->events( array_column( $group['rows'], 'event_id' ) );
		$items   = array();
		$blocked = array();
		foreach ( $group['rows'] as $row ) {
			$okey = '' !== (string) $row['ordering_gpid'] ? (string) $row['ordering_gpid'] : (string) $row['gpid'];
			if ( isset( $blocked[ $okey ] ) ) {
				continue;
			}
			$event = $events[ (string) $row['event_id'] ] ?? null;
			if ( null === $event ) {
				$this->finish( $row, 'cancelled', array( 'last_error_message' => 'Event not found.' ) );
				++$handled;
				continue;
			}
			$proposal = 'proposal' === (string) ( $row['reason'] ?? '' );
			// A reset re-sends the version the copy already holds, with every synced field.
			$reset = in_array( (string) ( $row['reason'] ?? '' ), array( 'reset', 'resync' ), true );
			if ( 'fields' === $group['phase'] && ! $proposal && ( $this->superseded( $row ) || ( ! $reset && $this->alreadyApplied( $row ) ) ) ) {
				$this->finish( $row, 'skipped_stale', array() );
				++$handled;
				continue;
			}
			// Deletions under the `ask` policy wait for an admin (spec §6.1 `awaiting_approval`).
			if ( 'fields' === $group['phase'] && in_array( (string) $row['type'], array( 'product.trashed', 'product.deleted' ), true ) && 'approved' !== (string) $row['reason'] && 'ask' === $this->payloads->deletionPolicy( $row ) ) {
				Formats::update(
					$this->table(),
					array(
						'status'             => 'awaiting_approval',
						'last_error_message' => 'Deletion waits for approval (deletion policy "ask").',
						'updated_at'         => $this->now(),
					),
					array( 'id' => (int) $row['id'] )
				);
				++$handled;
				continue;
			}
			// Rules are evaluated again at dispatch (sync-modes-and-field-rules §4.3).
			$excluded = 'fields' === $group['phase'] && ! $proposal ? $this->payloads->exclusion( $row ) : null;
			if ( null !== $excluded ) {
				$this->finish(
					$row,
					'excluded',
					array(
						'rule_set_version'   => $this->payloads->ruleVersion(),
						'last_error_message' => 'Excluded by ' . $excluded . '.',
					)
				);
				++$handled;
				continue;
			}
			if ( ! $this->claim( $row ) ) {
				continue;
			}
			$row['attempts'] = (int) $row['attempts'] + 1;

			try {
				if ( 'media' === $group['phase'] ) {
					$request = $this->mediaRequest( $row, $event );
				} elseif ( $proposal ) {
					$request = $this->payloads->proposal( $row, $event );
				} else {
					$request                = $this->payloads->build( $row, $event );
					$request['directives'] += $this->createDirectives( $row, $request, $event );
				}
			} catch ( SyncException $e ) {
				if ( ErrorCode::ParentMissing === $e->error && $this->parentPending( $row ) ) {
					// The parent goes out first; this variation follows in a later tick, in order.
					$this->unclaim( $row );
					$blocked[ $okey ] = true;
					continue;
				}
				$this->failed( $row, $e->error, $e->getMessage(), null );
				++$handled;
				continue;
			}
			$items[] = array(
				'row'     => $row,
				'request' => $request,
			);
		}
		if ( array() === $items ) {
			return null;
		}

		// The store stops starting work after its budget (20 s for fields, 25 s for images); the
		// rest of the wait covers WordPress starting, a queue at the web server and the answer.
		$media = 'media' === $group['phase'];
		if ( 1 === count( $items ) ) {
			$route   = self::ROUTE;
			$body    = $items[0]['request'];
			$timeout = $media ? 60 : 30;
		} else {
			$route   = self::BATCH_ROUTE;
			$timeout = $media ? 60 : 45;
			$body    = $this->batchBody( $group['phase'], $items );
			$size    = strlen( (string) wp_json_encode( $body, SignedClient::JSON_FLAGS ) );
			$left    = count( $items );
			while ( $left > 1 && $size > self::MAX_BATCH_BYTES ) {
				$this->unclaim( array_pop( $items )['row'] );
				$body = $this->batchBody( $group['phase'], $items );
				$size = strlen( (string) wp_json_encode( $body, SignedClient::JSON_FLAGS ) );
				$left = count( $items );
			}
		}

		return array(
			'class'    => $group['class'],
			'phase'    => $group['phase'],
			'batch'    => self::BATCH_ROUTE === $route,
			'batch_id' => (string) ( $body['batch_id'] ?? '' ),
			'items'    => $items,
			'bytes'    => strlen( (string) wp_json_encode( $body, SignedClient::JSON_FLAGS ) ),
			'prepared' => $this->client->prepare( $key, $site, 'POST', $base, $route, array(), $body, $timeout ),
		);
	}

	/**
	 * Body of an apply-batch request.
	 *
	 * @param string                     $phase Phase.
	 * @param list<array<string, mixed>> $items Items.
	 * @return array<string, mixed>
	 */
	private function batchBody( string $phase, array $items ): array {
		$budget = (array) get_option( 'svmp_apply_batch_budget', array() );
		return array(
			'batch_id' => 'bat_' . bin2hex( random_bytes( 12 ) ),
			'phase'    => $phase,
			'budget'   => array(
				'time_ms'    => (int) ( $budget['time_ms'] ?? 20000 ),
				'memory_pct' => (int) ( $budget['memory_pct'] ?? 75 ),
			),
			'items'    => array_column( $items, 'request' ),
		);
	}

	/**
	 * Record one request's outcome.
	 *
	 * @param array<string, mixed> $job      Job from prepare().
	 * @param HttpResponse         $response Response.
	 * @param array<string, mixed> $lane     Lane (capacity updated in place).
	 * @return int Deliveries handled.
	 */
	private function complete( array $job, HttpResponse $response, array &$lane ): int {
		$before  = array(
			'concurrency' => (int) $lane['concurrency'],
			'batch_size'  => (int) $lane['batch_size'],
		);
		$body    = $response->json();
		$code    = $response->ok() ? '' : ErrorClassifier::code( $response->status, $response->svmpCode(), $response->wp_error )->value;
		$timeout = 0 === $response->status && ErrorClassifier::isTimeout( $response->wp_error );

		$lane = Aimd::observe(
			$lane,
			array(
				'status'      => $response->status,
				'timeout'     => $timeout,
				'code'        => (string) ( $response->svmpCode() ?? '' ),
				'incomplete'  => ! empty( $body['incomplete'] ),
				'ms'          => self::unitMs( $job, $body, $response ),
				'retry_after' => Backoff::retryAfter( $response->header( 'retry-after' ), $this->clock->now()->getTimestamp() ),
				'hint'        => LoadHint::parse( $response->header( LoadHint::HEADER ) ),
			),
			$this->clock->now()->getTimestamp()
		);
		/**
		 * AIMD result for a lane (canonical §18.4). May decrease further, never increase beyond the
		 * computed step.
		 *
		 * @param array $decision {concurrency, batch_size, reason}.
		 * @param array $lane     Lane after the step.
		 * @param array $signals  Outcome that produced it.
		 */
		$decision            = (array) apply_filters(
			'svmp_lane_capacity_decision',
			array(
				'concurrency' => $lane['concurrency'],
				'batch_size'  => $lane['batch_size'],
				'reason'      => $lane['signal'],
			),
			$lane,
			array(
				'status' => $response->status,
				'code'   => $code,
			)
		);
		$lane['concurrency'] = max( 1, min( (int) $lane['concurrency'], (int) ( $decision['concurrency'] ?? $lane['concurrency'] ) ) );
		$lane['batch_size']  = max( 1, min( (int) $lane['batch_size'], (int) ( $decision['batch_size'] ?? $lane['batch_size'] ) ) );

		if ( ! (bool) get_option( 'svmp_adaptive', true ) ) {
			// Adaptive capacity off: lanes stay at their ceilings; Retry-After and the breaker still apply.
			$lane['concurrency'] = (int) $lane['max_concurrency'];
			$lane['batch_size']  = (int) $lane['max_batch'];
		}
		$after = array(
			'concurrency' => (int) $lane['concurrency'],
			'batch_size'  => (int) $lane['batch_size'],
		);
		if ( $after !== $before ) {
			$hint                  = LoadHint::parse( $response->header( LoadHint::HEADER ) );
			$lane['window']['chg'] = array(
				'at'   => $this->clock->now()->getTimestamp(),
				'from' => array( $before['batch_size'], $before['concurrency'] ),
				'to'   => array( $after['batch_size'], $after['concurrency'] ),
				'http' => $response->status,
				'mem'  => isset( $hint['m'] ) ? (int) $hint['m'] : null,
				'why'  => (string) $lane['signal'],
			);
			$this->metrics?->count( $after['concurrency'] * $after['batch_size'] < $before['concurrency'] * $before['batch_size'] ? 'lane_capacity_decrease' : 'lane_capacity_increase', (string) $lane['site_id'] );
			/**
			 * Fires when AIMD changes a lane's capacity (spec §18.4).
			 *
			 * @param string $site_id Destination.
			 * @param array  $old     {concurrency, batch_size}.
			 * @param array  $new     {concurrency, batch_size}.
			 * @param string $reason  Signal (`hard`, `soft`, `ok`).
			 */
			do_action( 'svmp_lane_capacity_changed', (string) $lane['site_id'], $before, $after, (string) $lane['signal'] );
		}
		$this->metrics?->observe( 'apply_latency_ms', (string) $lane['site_id'], self::unitMs( $job, $body, $response ) );

		$lane['error_rate']     = 0.9 * (float) ( $lane['error_rate'] ?? 0 ) + ( $response->ok() ? 0.0 : 0.1 );
		$lane['last_load_hint'] = $response->header( LoadHint::HEADER );
		if ( Aimd::HARD === $lane['signal'] ) {
			$this->logger->info(
				'A store is busy: sending less to it for a while.',
				array(
					'site_id'     => (string) $lane['site_id'],
					'batch_size'  => $lane['batch_size'],
					'concurrency' => $lane['concurrency'],
				),
				'sync'
			);
		}

		$this->attempt( $job, $response, $code, ! empty( $body['incomplete'] ) );
		$site  = (string) $lane['site_id'];
		$class = $response->ok() ? null : ( ErrorCode::fromAny( $code ) ?? ErrorCode::Unknown )->retryClass();
		if ( null === $class ) {
			$this->health->success( $site );
		} elseif ( RetryClass::HoldLane === $class ) {
			$this->health->holdForAuth( $site, $code );
		} elseif ( RetryClass::Temporary === $class ) {
			$this->health->temporaryFailure( $site, $code );
		}

		if ( ! $response->ok() ) {
			if ( 413 === $response->status && $job['batch'] ) {
				// Too large as a batch: send fewer items next time (spec §6.1 split on 413).
				foreach ( $job['items'] as $item ) {
					$this->unclaim( $item['row'] );
				}
				$lane['batch_size'] = max( 1, intdiv( count( $job['items'] ), 2 ) );
				return 0;
			}
			$error = ErrorCode::fromAny( $code ) ?? ErrorCode::Unknown;
			if ( $job['batch'] && RetryClass::HoldLane !== $class && self::isolates( $response, $timeout ) ) {
				// The answer says nothing about any one item, yet one of them may cause it (a rule
				// of a firewall, a PHP error while it is saved, a save that takes too long): no item
				// uses an attempt for it. Smaller batches follow, so such a product ends up alone
				// and only it uses its attempts.
				foreach ( $job['items'] as $item ) {
					$this->unclaim( $item['row'] );
				}
				$lane['batch_size'] = max( 1, min( (int) $lane['batch_size'], intdiv( count( $job['items'] ), 2 ) ) );
				return 0;
			}
			$message = $response->fromPlugin()
				? self::described( $error, (string) ( $body['message'] ?? ( $response->wp_error ?? 'HTTP ' . $response->status ) ), (array) ( $body['data']['details'] ?? array() ) )
				: self::blocked( $response );
			foreach ( $job['items'] as $item ) {
				$this->failed( $item['row'], $error, $message, $response, (string) $job['batch_id'], ! $job['batch'] );
			}
			return count( $job['items'] );
		}

		if ( ! $job['batch'] ) {
			$this->result( $job['phase'], $job['items'][0]['row'], $job['items'][0]['request'], $body, $response, '' );
			return 1;
		}

		$results = array();
		foreach ( (array) ( $body['results'] ?? array() ) as $r ) {
			$results[ (string) ( $r['delivery_id'] ?? '' ) ] = (array) $r;
		}
		$handled = 0;
		foreach ( $job['items'] as $item ) {
			$r = $results[ (string) $item['row']['delivery_id'] ] ?? null;
			if ( null === $r || 'not_processed' === ( $r['status'] ?? '' ) ) {
				// Not reached inside the Node's budget (E1008): back to the lane without using an attempt.
				$this->unclaim( $item['row'] );
				continue;
			}
			$this->result( $job['phase'], $item['row'], $item['request'], $r, $response, (string) $job['batch_id'] );
			++$handled;
		}
		return $handled;
	}

	/**
	 * Outcome of one item.
	 *
	 * @param string               $phase    `fields` or `media`.
	 * @param array<string, mixed> $d        Delivery.
	 * @param array<string, mixed> $request  Request sent.
	 * @param array<string, mixed> $result   Item result.
	 * @param HttpResponse         $response Response.
	 * @param string               $batch    Apply-batch ID ('' for a single request).
	 */
	private function result( string $phase, array $d, array $request, array $result, HttpResponse $response, string $batch ): void {
		if ( 'media' === $phase ) {
			$this->mediaResult( $d, $result, $response, $batch );
			return;
		}
		$status = (string) ( $result['status'] ?? '' );
		if ( 'skipped_stale' === $status ) {
			// The store already holds this version or a newer one: if the Hub had no record of that
			// copy (its own records were cleared, or an answer was lost), it has one now, so the
			// product's variations and images can follow.
			$local = (int) ( $result['local_id'] ?? 0 );
			if ( $local > 0 && preg_match( self::PRODUCT_TYPES, (string) $d['type'] ) && null === $this->map->row( (string) $d['gpid'], (string) $d['site_id'] ) ) {
				$this->map->upsertCopy(
					(string) $d['gpid'],
					(string) $d['site_id'],
					str_starts_with( (string) $d['gpid'], 'gv_' ) ? 'variation' : 'product',
					$local,
					array(
						'parent_gpid'      => str_starts_with( (string) $d['gpid'], 'gv_' ) ? (string) $d['ordering_gpid'] : '',
						'applied_version'  => (int) ( $result['applied_version'] ?? 0 ),
						'copy_state'       => 'in_sync',
						'last_delivery_id' => (string) $d['delivery_id'],
						'last_synced_at'   => $this->now(),
					)
				);
			}
			$this->finish( $d, 'skipped_stale', array( 'result_local_id' => $local ) );
			return;
		}
		if ( 'applied' !== $status ) {
			$error = ErrorCode::fromAny( (string) ( $result['svmp_code'] ?? '' ) ) ?? ErrorCode::ApplyException;
			$this->failed( $d, $error, self::described( $error, (string) ( $result['message'] ?? 'Apply failed.' ), (array) ( $result['details'] ?? array() ) ), $response, $batch );
			return;
		}

		if ( 'proposal' === (string) ( $d['reason'] ?? '' ) ) {
			// Saved on the source, which now emits the next version to every copy (§3.4).
			if ( isset( $result['new_version'] ) ) {
				$this->conflicts?->applied( (string) $d['gpid'], (int) $result['new_version'] );
			}
			$this->finish(
				$d,
				'succeeded',
				array(
					'result_local_id'   => (int) ( $result['local_id'] ?? 0 ),
					'applied_version'   => (int) ( $result['applied_version'] ?? 0 ),
					'fields_applied_at' => $this->now(),
				)
			);
			return;
		}
		$this->acknowledge( $d, $request, $result );
		if ( str_starts_with( (string) $d['gpid'], 'gp_' ) ) {
			// Variations that waited for this parent (E3301) can go now instead of after their back-off.
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET next_attempt_at = %s WHERE site_id = %s AND ordering_gpid = %s AND status = 'retry_scheduled' AND last_error_code = %s",$this->table(), $this->now(), $d['site_id'], $d['gpid'], ErrorCode::ParentMissing->value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, ordering index.
		}
		$all   = array_values( array_merge( (array) ( $request['hub_warnings'] ?? array() ), (array) ( $result['warnings'] ?? array() ) ) );
		$extra = array(
			'result_local_id'   => (int) ( $result['local_id'] ?? 0 ),
			'applied_version'   => (int) ( $result['applied_version'] ?? 0 ),
			'rule_set_version'  => $this->payloads->ruleVersion(),
			'warnings'          => array() === $all ? null : (string) wp_json_encode( $all ),
			'fields_applied_at' => $this->now(),
		);
		$media = array_values( (array) ( $result['media'] ?? array() ) );
		if ( (int) ( $result['media_pending'] ?? 0 ) > 0 && array() !== $media ) {
			// Fields are applied; images follow as their own phase with a smaller slot share.
			Formats::update(
				$this->table(),
				$extra + array(
					'phase'           => 'media',
					'status'          => 'pending',
					'attempts'        => 0,
					'media_json'      => (string) wp_json_encode( $media ),
					'media_total'     => count( $media ),
					'media_done'      => 0,
					'next_attempt_at' => null,
					'lock_token'      => '',
					'locked_until'    => null,
					'updated_at'      => $this->now(),
				),
				array( 'id' => (int) $d['id'] )
			);
			return;
		}
		$this->finish( $d, 'succeeded', $extra );
	}

	/**
	 * Outcome of a media phase: images that failed temporarily are retried; a permanent failure
	 * (image gone, wrong type, too large) ends the delivery as `partial` (spec §6.1).
	 *
	 * @param array<string, mixed> $d        Delivery.
	 * @param array<string, mixed> $result   Media result.
	 * @param HttpResponse         $response Response.
	 * @param string               $batch    Apply-batch ID ('' for a single request).
	 */
	private function mediaResult( array $d, array $result, HttpResponse $response, string $batch ): void {
		$site      = (string) $d['site_id'];
		$done      = 0;
		$fresh     = 0;
		$later     = 0;
		$temporary = null;
		$permanent = null;
		$images    = (array) ( $result['media'] ?? array() );
		foreach ( $images as $item ) {
			if ( in_array( $item['status'] ?? '', array( 'applied', 'reused' ), true ) && (int) ( $item['local_id'] ?? 0 ) > 0 ) {
				$this->map->upsertCopy( (string) $item['gmid'], $site, 'media', (int) $item['local_id'], array() );
				++$done;
				$fresh += 'applied' === $item['status'] ? 1 : 0;
				continue;
			}
			if ( 'not_processed' === ( $item['status'] ?? '' ) ) {
				++$later;
				continue;
			}
			$code    = ErrorCode::fromAny( (string) ( $item['svmp_code'] ?? '' ) ) ?? ErrorCode::MediaFetchFailed;
			$failure = array( $code, (string) ( $item['message'] ?? '' ) );
			if ( RetryClass::Temporary === $code->retryClass() ) {
				$temporary = $temporary ?? $failure;
			} else {
				$permanent = $permanent ?? $failure;
			}
		}
		if ( array() === $images && 'applied' !== ( $result['status'] ?? '' ) ) {
			// The store refused the whole item (the product not there yet, still being applied, an
			// error): its code decides, as for any failure.
			$code    = ErrorCode::fromAny( (string) ( $result['svmp_code'] ?? '' ) ) ?? ErrorCode::MediaFetchFailed;
			$failure = array( $code, (string) ( $result['message'] ?? 'Media failed.' ) );
			if ( in_array( $code->retryClass(), array( RetryClass::Temporary, RetryClass::TemporaryWhileParentPending, RetryClass::HoldLane ), true ) ) {
				$temporary = $failure;
			} else {
				$permanent = $failure;
			}
		}
		// Never fewer than an earlier request already copied.
		Formats::update( $this->table(), array( 'media_done' => max( $done, (int) ( $d['media_done'] ?? 0 ) ) ), array( 'id' => (int) $d['id'] ) );

		if ( 'applied' === ( $result['status'] ?? '' ) && null === $temporary && null === $permanent ) {
			$this->finish( $d, 'succeeded', array() );
			return;
		}
		if ( $later > 0 && $fresh > 0 ) {
			// The store ran out of time for this request after copying some: the rest goes next,
			// without using an attempt (images that failed are tried again with them).
			$this->unclaim( $d );
			return;
		}
		if ( null !== $temporary && (int) $d['attempts'] < (int) $d['max_attempts'] ) {
			$this->failed( $d, $temporary[0], $temporary[1], $response, $batch );
			return;
		}
		$failure = $permanent ?? $temporary ?? array( ErrorCode::fromAny( (string) ( $result['svmp_code'] ?? '' ) ) ?? ErrorCode::MediaFetchFailed, (string) ( $result['message'] ?? 'Media failed.' ) );
		$this->itemAttempt( $d, $failure[0], $failure[1], $response, $batch, 'partial' );
		$this->finish(
			$d,
			'partial',
			array(
				'last_error_code'    => $failure[0]->value,
				'last_error_message' => substr( $failure[1], 0, 500 ),
			)
		);
	}

	/**
	 * Media-phase request for a delivery whose fields are applied.
	 *
	 * @param array<string, mixed> $d     Delivery.
	 * @param array<string, mixed> $event Event row.
	 * @return array<string, mixed>
	 */
	private function mediaRequest( array $d, array $event ): array {
		$media = json_decode( (string) ( $d['media_json'] ?? '' ), true );
		return array(
			'delivery_id'        => (string) $d['delivery_id'],
			'attempt'            => (int) $d['attempts'],
			'phase'              => 'media',
			'event_id'           => (string) $d['event_id'],
			'gpid'               => (string) $d['gpid'],
			'target_local_id'    => (int) $d['result_local_id'],
			'media'              => is_array( $media ) ? array_values( $media ) : array(),
			'source_media_hosts' => $this->mediaHosts( (string) $event['source_site'] ),
		);
	}

	/**
	 * A newer product delivery for the same object and site makes this one redundant: the newer
	 * payload carries every change since the destination's applied version (sync-engine §7.1 rule 4).
	 *
	 * @param array<string, mixed> $d Delivery.
	 */
	private function superseded( array $d ): bool {
		if ( ! preg_match( self::PRODUCT_TYPES, (string) $d['type'] ) ) {
			return false;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE gpid = %s AND site_id = %s AND id > %d AND phase = 'fields' AND reason <> 'proposal' AND status IN ('pending','retry_scheduled') AND type IN ('product.created','product.updated','variation.created','variation.updated') LIMIT 1",$this->table(), $d['gpid'], $d['site_id'], (int) $d['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid_site index.
	}

	/**
	 * Whether the destination already holds this version or a newer one (spec §17.3 step 5).
	 *
	 * @param array<string, mixed> $d Delivery.
	 */
	private function alreadyApplied( array $d ): bool {
		if ( ! preg_match( self::PRODUCT_TYPES, (string) $d['type'] ) || (int) $d['version'] <= 0 ) {
			return false;
		}
		$copy = $this->map->row( (string) $d['gpid'], (string) $d['site_id'] );
		return null !== $copy && (int) $copy['applied_version'] >= (int) $d['version'];
	}

	/**
	 * Whether a variation's parent product still has an open delivery to this site.
	 *
	 * @param array<string, mixed> $d Delivery.
	 */
	private function parentPending( array $d ): bool {
		$parent = (string) $d['ordering_gpid'];
		if ( '' === $parent || $parent === (string) $d['gpid'] ) {
			return false;
		}
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE gpid = %s AND site_id = %s AND phase = 'fields' AND status IN ('pending','retry_scheduled','processing') LIMIT 1",$this->table(), $parent, $d['site_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid_site index.
	}

	/**
	 * Take a row for this worker (conditional update, data-model §4.3.1 step 5).
	 *
	 * @param array<string, mixed> $d Delivery.
	 */
	private function claim( array $d ): bool {
		global $wpdb;
		$now = $this->clock->now();
		return 1 === (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET status = %s, attempts = attempts + 1, lock_token = %s, locked_until = %s, first_sent_at = COALESCE(first_sent_at, %s), updated_at = %s WHERE id = %d AND status IN (%s,%s)',
				$this->table(),
				'processing',
				substr( $this->owner, -32 ),
				$now->modify( '+5 minutes' )->format( 'Y-m-d H:i:s' ),
				$now->format( 'Y-m-d H:i:s' ),
				$now->format( 'Y-m-d H:i:s' ),
				(int) $d['id'],
				'pending',
				'retry_scheduled'
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Give a claimed row back to the lane without using an attempt.
	 *
	 * @param array<string, mixed> $d Delivery.
	 */
	private function unclaim( array $d ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', attempts = GREATEST(attempts - 1, 0), lock_token = '', locked_until = NULL, updated_at = %s WHERE id = %d AND status = 'processing'",$this->table(), $this->now(), (int) $d['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
	}

	/**
	 * One attempt row per request (data-model §4.4).
	 *
	 * @param array<string, mixed> $job        Job.
	 * @param HttpResponse         $response   Response.
	 * @param string               $code       Error code, if any.
	 * @param bool                 $incomplete Whether the Node stopped early.
	 */
	private function attempt( array $job, HttpResponse $response, string $code, bool $incomplete ): void {
		global $wpdb;
		$first = $job['items'][0]['row'];
		Formats::insert(
			$wpdb->prefix . 'svmp_attempts',
			array(
				'delivery_id'      => $job['batch'] ? '' : (string) $first['delivery_id'],
				'batch_ref'        => (string) $job['batch_id'],
				'item_count'       => count( $job['items'] ),
				'site_id'          => (string) $first['site_id'],
				'attempt_no'       => (int) $first['attempts'],
				'started_at'       => (string) $job['started'],
				'duration_ms'      => $response->duration_ms,
				'http_status'      => $response->status,
				'outcome'          => $response->ok() ? ( $incomplete ? 'incomplete' : 'ok' ) : ( 0 === $response->status ? 'network_error' : 'http_error' ),
				'error_code'       => $code,
				'error_message'    => $response->ok() ? null : substr( (string) ( $response->wp_error ?? ( $response->json()['message'] ?? '' ) ), 0, 500 ),
				'response_excerpt' => $response->ok() ? null : substr( $response->body, 0, 500 ),
				'load_hint'        => substr( $response->header( LoadHint::HEADER ), 0, 64 ),
				'request_bytes'    => (int) $job['bytes'],
			)
		);
	}

	/**
	 * Time per unit of work of a request, the store's speed AIMD reacts to: per product in a
	 * batch, per downloaded image in the media phase. A batch that uses its whole time budget on
	 * purpose is not a slow store.
	 *
	 * @param array<string, mixed> $job      Job from prepare().
	 * @param array<string, mixed> $body     Decoded answer.
	 * @param HttpResponse         $response Response.
	 */
	private static function unitMs( array $job, array $body, HttpResponse $response ): int {
		$ms = (int) ( $body['elapsed_ms'] ?? $response->duration_ms );
		if ( ! $response->ok() ) {
			return $ms;
		}
		if ( 'media' === $job['phase'] ) {
			$images = 0;
			foreach ( $job['batch'] ? (array) ( $body['results'] ?? array() ) : array( $body ) as $result ) {
				foreach ( (array) ( $result['media'] ?? array() ) as $image ) {
					$images += in_array( $image['status'] ?? '', array( 'not_processed', 'reused' ), true ) ? 0 : 1;
				}
			}
			return intdiv( $ms, max( 1, $images ) );
		}
		return $job['batch'] ? intdiv( $ms, max( 1, (int) ( $body['processed'] ?? count( $job['items'] ) ) ) ) : $ms;
	}

	/**
	 * Whether a failed batch may have failed because of one of its products: a timeout, or a page
	 * that something in front of Product Sync answered (a firewall rule, a PHP error). A store
	 * that is down, redirects or is overloaded fails every request alike, whatever is in it.
	 *
	 * @param HttpResponse $response Response.
	 * @param bool         $timeout  Whether the request timed out.
	 */
	private static function isolates( HttpResponse $response, bool $timeout ): bool {
		if ( 0 === $response->status ) {
			return $timeout;
		}
		return $response->status >= 400 && ! $response->fromPlugin() && ! in_array( $response->status, Aimd::BUSY_STATUSES, true );
	}

	/**
	 * Why a request failed when something in front of the store answered instead of Product Sync.
	 *
	 * @param HttpResponse $response Response.
	 */
	private static function blocked( HttpResponse $response ): string {
		$what = $response->describe();
		if ( 0 === $response->status ) {
			return $what;
		}
		if ( $response->status >= 300 && $response->status < 400 ) {
			/* translators: %s: HTTP status and redirect target. */
			return sprintf( __( 'The store\'s address redirects (%s). If the website moved to a new address, connect it again with that address.', 'svmpforge-product-sync-for-woocommerce' ), $what );
		}
		if ( 401 === $response->status ) {
			/* translators: %s: HTTP status and server. */
			return sprintf( __( 'The store\'s website asks for a password before Product Sync can answer (%s): password protection by the host or a maintenance plugin. Allow requests to /wp-json/svmp/ there, or remove the protection. Changes wait until it answers.', 'svmpforge-product-sync-for-woocommerce' ), $what );
		}
		if ( 404 === $response->status || 410 === $response->status ) {
			/* translators: %s: HTTP status. */
			return sprintf( __( 'Product Sync did not answer on the store (%s): it is not active there, or the website is no longer set up as a store. Changes wait until it answers again.', 'svmpforge-product-sync-for-woocommerce' ), $what );
		}
		if ( 500 === $response->status ) {
			/* translators: %s: HTTP status, page title and server. */
			return sprintf( __( 'The store\'s website had a server error instead of answering (%s): a PHP error (often in another plugin while the product is saved), the host\'s limits, or a firewall. The store\'s PHP error log names the cause. Product Sync keeps trying.', 'svmpforge-product-sync-for-woocommerce' ), $what );
		}
		/* translators: %s: HTTP status, page title and server. */
		return sprintf( __( 'The store\'s server answered instead of Product Sync (%s): a firewall, security plugin, CDN or the host blocked the request. Allow requests to /wp-json/svmp/ (or ?rest_route=/svmp/) on that website. Product Sync keeps trying.', 'svmpforge-product-sync-for-woocommerce' ), $what );
	}

	/**
	 * A store's error message, naming the local product that holds a SKU or identity when the store
	 * said which (the Failures screen offers to link that product).
	 *
	 * @param ErrorCode            $code    Code.
	 * @param string               $message Message from the store.
	 * @param array<string, mixed> $details Details from the store (`local_id`).
	 */
	private static function described( ErrorCode $code, string $message, array $details ): string {
		$holder = (int) ( $details['local_id'] ?? 0 );
		if ( $holder > 0 && in_array( $code, array( ErrorCode::SkuExists, ErrorCode::IdentityConflict ), true ) && ! str_contains( $message, '#' . $holder ) ) {
			$message = rtrim( $message, '. ' ) . ' (product #' . $holder . ').';
		}
		return $message;
	}

	/**
	 * One delivery's own record of a failed attempt (`item_count` 0): a batch request has a single
	 * row for all its items, so each item's failure is kept here for its attempt history.
	 *
	 * @param array<string, mixed> $d        Delivery (attempts including this one).
	 * @param ErrorCode            $code     Code.
	 * @param string               $message  Message.
	 * @param HttpResponse|null    $response Response, if any.
	 * @param string               $batch    Apply-batch ID ('' for a single request).
	 * @param string               $outcome  `http_error`, `network_error`, `item_error`, `not_sent` or `partial`.
	 */
	private function itemAttempt( array $d, ErrorCode $code, string $message, ?HttpResponse $response, string $batch, string $outcome ): void {
		global $wpdb;
		Formats::insert(
			$wpdb->prefix . 'svmp_attempts',
			array(
				'delivery_id'   => (string) $d['delivery_id'],
				'batch_ref'     => $batch,
				'item_count'    => 0,
				'site_id'       => (string) $d['site_id'],
				'attempt_no'    => max( 1, (int) $d['attempts'] ),
				'started_at'    => $this->now(),
				'duration_ms'   => null === $response ? 0 : $response->duration_ms,
				'http_status'   => null === $response ? 0 : $response->status,
				'outcome'       => $outcome,
				'error_code'    => substr( $code->value, 0, 16 ),
				'error_message' => substr( $message, 0, 500 ),
				'load_hint'     => null === $response ? '' : substr( $response->header( LoadHint::HEADER ), 0, 64 ),
			)
		);
	}

	/**
	 * Events by ID.
	 *
	 * @param string[] $ids Event IDs.
	 * @return array<string, array<string, mixed>>
	 */
	private function events( array $ids ): array {
		$ids = array_values( array_unique( array_map( 'strval', $ids ) ) );
		if ( array() === $ids ) {
			return array();
		}
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE event_id IN (" . $in . ")",array_merge( array( $wpdb->prefix . 'svmp_events' ), $ids )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['event_id'] ] = $row;
		}
		return $out;
	}

	/**
	 * Record what the destination now holds (spec §6 step 7).
	 *
	 * @param array<string, mixed> $d       Delivery.
	 * @param array<string, mixed> $request Request sent.
	 * @param array<string, mixed> $result  Response.
	 */
	private function acknowledge( array $d, array $request, array $result ): void {
		$site  = (string) $d['site_id'];
		$gid   = (string) $d['gpid'];
		$local = (int) ( $result['local_id'] ?? 0 );
		if ( $local <= 0 ) {
			return;
		}
		if ( str_starts_with( (string) $d['type'], 'stock.' ) ) {
			if ( null !== $this->map->row( $gid, $site ) ) {
				$this->map->upsertCopy( $gid, $site, str_starts_with( $gid, 'gv_' ) ? 'variation' : 'product', $local, array( 'applied_stock_seq' => (int) ( $result['applied_stock_seq'] ?? 0 ) ) );
			}
			return;
		}
		if ( ! empty( $result['deleted'] ) ) {
			// Deleted permanently on the store: nothing is linked there any more.
			$this->map->forget( $gid, $site );
			return;
		}
		if ( ! str_contains( (string) $d['type'], 'created' ) && ! str_contains( (string) $d['type'], 'updated' ) ) {
			return;
		}
		$fields   = (array) ( $request['event']['fields'] ?? array() );
		$modified = array_values( array_map( 'strval', (array) ( $result['modified_fields'] ?? array() ) ) );
		$this->map->upsertCopy(
			$gid,
			$site,
			str_starts_with( $gid, 'gv_' ) ? 'variation' : 'product',
			$local,
			array(
				'parent_gpid'      => str_starts_with( $gid, 'gv_' ) ? (string) $request['event']['gpid'] : '',
				'applied_version'  => (int) ( $result['applied_version'] ?? 0 ),
				'product_type'     => substr( (string) ( $fields['type'] ?? ( str_starts_with( $gid, 'gv_' ) ? 'variation' : '' ) ), 0, 32 ),
				'snapshot_hash'    => substr( (string) ( $result['local_hash'] ?? '' ), 0, 64 ),
				'copy_state'       => CopyState::of( array(), $modified, (string) ( $request['event']['source_site'] ?? '' ), $site ),
				'modified_fields'  => array() === $modified ? null : (string) wp_json_encode( $modified ),
				'drift'            => 0,
				'drift_fields'     => null,
				'last_delivery_id' => (string) $d['delivery_id'],
				'last_synced_at'   => $this->now(),
			) + ( isset( $fields['sku'] ) ? array( 'sku' => substr( (string) $fields['sku'], 0, 100 ) ) : array() )
		);
		$this->terms->recordLinks( $site, array_map( 'intval', (array) ( $result['terms_linked'] ?? array() ) ) );
	}

	/**
	 * Stock baseline for a create: the source's current quantity and the Hub's current sequence
	 * (sync-engine §7.3 rule 6).
	 *
	 * @param array<string, mixed> $d       Delivery.
	 * @param array<string, mixed> $request Fields-phase request.
	 * @param array<string, mixed> $event   Event row.
	 * @return array<string, int>
	 * @throws SyncException With E5005 when the baseline of a stock-managed product cannot be read.
	 */
	private function createDirectives( array $d, array $request, array $event = array() ): array {
		if ( ! preg_match( self::PRODUCT_TYPES, (string) $d['type'] ) || null !== $this->map->row( (string) $d['gpid'], (string) $d['site_id'] ) ) {
			return array();
		}
		if ( 'export' === ( $event['origin'] ?? '' ) ) {
			// Job exports carry the quantity read with the snapshot: no extra request per product.
			if ( null === $event['stock_set'] ) {
				return array();
			}
			global $wpdb;
			return array(
				'stock_quantity'     => (int) $event['stock_set'],
				'stock_baseline_seq' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT stock_seq FROM %i WHERE gpid = %s",$wpdb->prefix . 'svmp_product_state', $d['gpid'] ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			);
		}
		$snap = $this->snapshots->fetch( (string) $d['gpid'] );
		if ( null === $snap ) {
			// A stock-managed copy must not start without its baseline: try again shortly.
			if ( true === ( $request['event']['fields']['manage_stock'] ?? null ) ) {
				throw new SyncException( ErrorCode::SourceUnreachable, 'Could not read the stock baseline from the source store.' );
			}
			return array();
		}
		$stock = (array) ( $snap['stock'] ?? array() );
		if ( true !== ( $stock['managed'] ?? false ) || null === ( $stock['quantity'] ?? null ) ) {
			return array();
		}
		global $wpdb;
		return array(
			'stock_quantity'     => (int) $stock['quantity'],
			'stock_baseline_seq' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT stock_seq FROM %i WHERE gpid = %s",$wpdb->prefix . 'svmp_product_state', $d['gpid'] ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		);
	}

	/**
	 * Record a failure (api-specification §5.2 status mapping).
	 *
	 * @param array<string, mixed> $d        Delivery (attempts including this one).
	 * @param ErrorCode            $code     Code.
	 * @param string               $message  Message.
	 * @param HttpResponse|null    $response Response, if any (none: the request was never sent).
	 * @param string               $batch    Apply-batch ID ('' for a single request).
	 * @param bool                 $logged   Whether this delivery's own request row already holds the failure.
	 */
	private function failed( array $d, ErrorCode $code, string $message, ?HttpResponse $response, string $batch = '', bool $logged = false ): void {
		if ( ! $logged ) {
			$this->itemAttempt( $d, $code, $message, $response, $batch, null === $response ? 'not_sent' : ( $response->ok() ? 'item_error' : ( 0 === $response->status ? 'network_error' : 'http_error' ) ) );
		}
		$class = $code->retryClass();
		$data  = array(
			'last_error_code'    => $code->value,
			'last_error_message' => substr( $message, 0, 500 ),
			'last_http_status'   => null === $response ? 0 : $response->status,
			'lock_token'         => '',
			'locked_until'       => null,
			'updated_at'         => $this->now(),
		);

		if ( RetryClass::HoldLane === $class ) {
			// Site-level authentication or identity problem: the whole lane waits until it is fixed (spec §7).
			Formats::update( $this->table(), $data + array( 'status' => 'held' ), array( 'id' => (int) $d['id'] ) );
			$this->health->holdForAuth( (string) $d['site_id'], $code->value );
		} elseif ( in_array( $class, array( RetryClass::Temporary, RetryClass::TemporaryWhileParentPending ), true ) && (int) $d['attempts'] < (int) $d['max_attempts'] ) {
			$delay = Backoff::delay( (int) $d['attempts'] );
			if ( null !== $response ) {
				$delay = max( $delay, (int) Backoff::retryAfter( $response->header( 'retry-after' ), $this->clock->now()->getTimestamp() ) );
			}
			$data['next_attempt_at'] = $this->clock->now()->modify( '+' . $delay . ' seconds' )->format( 'Y-m-d H:i:s' );
			Formats::update( $this->table(), $data + array( 'status' => 'retry_scheduled' ), array( 'id' => (int) $d['id'] ) );
			$this->metrics?->count( 'deliveries_retried', (string) $d['site_id'] );
		} else {
			Formats::update( $this->table(), $data + array( 'status' => 'needs_admin' ), array( 'id' => (int) $d['id'] ) );
			$this->metrics?->count( 'deliveries_needs_admin', (string) $d['site_id'] );
			/**
			 * Fires when a delivery becomes `needs_admin` (permanent error or retries exhausted).
			 *
			 * @param array  $delivery Delivery row.
			 * @param string $code     SVMP code.
			 */
			do_action( 'svmp_delivery_needs_admin', $d, $code->value );
			$this->logger->error(
				'A change could not be applied to a store and needs an admin.',
				array(
					'delivery_id' => $d['delivery_id'],
					'site_id'     => $d['site_id'],
				),
				'sync',
				$code->value
			);
		}
	}

	/**
	 * Final status, and the event's open-delivery count.
	 *
	 * @param array<string, mixed> $d      Delivery.
	 * @param string               $status Final status.
	 * @param array<string, mixed> $extra  Extra columns.
	 */
	private function finish( array $d, string $status, array $extra ): void {
		global $wpdb;
		$final = in_array( $status, self::FINAL, true );
		Formats::update(
			$this->table(),
			array(
				'status'       => $status,
				'is_final'     => $final ? 1 : 0,
				'lock_token'   => '',
				'locked_until' => null,
				'completed_at' => $this->now(),
				'updated_at'   => $this->now(),
			) + $extra,
			array( 'id' => (int) $d['id'] )
		);
		$this->metrics?->count( 'deliveries_' . $status, (string) $d['site_id'] );
		if ( 'succeeded' === $status && (int) $d['attempts'] > 1 ) {
			$this->metrics?->count( 'deliveries_recovered', (string) $d['site_id'] );
		}
		if ( $final ) {
			$events = $wpdb->prefix . 'svmp_events';
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET deliveries_open = GREATEST(deliveries_open - 1, 0) WHERE event_id = %s",$events, $d['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'final', final_at = %s WHERE event_id = %s AND deliveries_open = 0 AND state = 'routed'",$events, $this->now(), $d['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		}
	}

	/**
	 * Hosts a destination may download the source's images from (spec §6.5).
	 *
	 * @param string $source_site Source.
	 * @return list<string>
	 */
	private function mediaHosts( string $source_site ): array {
		global $wpdb;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT host, media_hosts FROM %i WHERE site_id = %s",$wpdb->prefix . 'svmp_sites', $source_site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$extra = json_decode( (string) ( $row['media_hosts'] ?? '' ), true );
		return array_values( array_filter( array_merge( array( (string) ( $row['host'] ?? '' ) ), is_array( $extra ) ? $extra : array() ) ) );
	}

	/**
	 * REST base of a site.
	 *
	 * @param string $site Site.
	 */
	private function restBase( string $site ): string {
		return $this->sites->restBase( $site );
	}

	/**
	 * Current UTC time.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_deliveries';
	}
}
