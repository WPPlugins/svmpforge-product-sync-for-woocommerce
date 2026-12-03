<?php
/**
 * Hub admin routes for deliveries, lanes, performance settings and destination health
 * (api-specification §7.2, §7.10, §7.11).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Apply\LoadHint;
use Svmpforge\ProductSync\Core\RunnerHeartbeat;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Hub\Dispatcher\DeliveryOps;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Intake\IntakeLimiter;
use Svmpforge\ProductSync\Hub\Lanes\Aimd;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Hub\Lanes\LaneView;
use Svmpforge\ProductSync\Hub\Lanes\Preset;
use Svmpforge\ProductSync\Hub\Lanes\Priorities;
use Svmpforge\ProductSync\Hub\Reconciler;
use Svmpforge\ProductSync\Hub\Registry\NetworkView;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Watchdog;
use Svmpforge\ProductSync\Transport\Backoff;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registered only when the Hub role is enabled.
 */
final class DeliveryController {

	private const NS = 'svmp/v1';

	private const SITE = '(?P<site_id>site_[a-z2-7]{8})';

	private const DELIVERY = '/admin/deliveries/(?P<delivery_id>dlv_[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Constructor.
	 *
	 * @param DeliveryOps     $ops        Operations.
	 * @param LaneRepository  $lanes      Lanes.
	 * @param LaneHealth      $health     Probes.
	 * @param SiteRegistry    $sites      Sites.
	 * @param Logger          $logger     Audit.
	 * @param Reconciler|null $reconciler Copy reset.
	 */
	public function __construct(
		private readonly DeliveryOps $ops,
		private readonly LaneRepository $lanes,
		private readonly LaneHealth $health,
		private readonly SiteRegistry $sites,
		private readonly Logger $logger,
		private readonly ?Reconciler $reconciler = null
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		$rules   = static fn (): bool => current_user_can( Capabilities::MANAGE_RULES );

		$this->route( '/admin/deliveries', WP_REST_Server::READABLE, 'deliveries', $view );
		$this->route( self::DELIVERY, WP_REST_Server::READABLE, 'delivery', $view );
		foreach ( array( 'retry', 'cancel', 'pause', 'resume', 'approve' ) as $action ) {
			$this->route( self::DELIVERY . '/' . $action, WP_REST_Server::CREATABLE, 'deliveryAction', $operate );
		}

		$this->route( '/admin/lanes', WP_REST_Server::READABLE, 'lanes', $view );
		$this->route( '/admin/lanes/' . self::SITE, WP_REST_Server::READABLE, 'lane', $view );
		$this->route( '/admin/lanes/' . self::SITE, 'PATCH', 'updateLane', $rules );
		$this->route( '/admin/lanes/' . self::SITE . '/pause', WP_REST_Server::CREATABLE, 'pauseLane', $operate );
		$this->route( '/admin/lanes/' . self::SITE . '/resume', WP_REST_Server::CREATABLE, 'resumeLane', $operate );
		$this->route( '/admin/queue/pause-all', WP_REST_Server::CREATABLE, 'pauseAll', $operate );
		$this->route( '/admin/queue/resume-all', WP_REST_Server::CREATABLE, 'resumeAll', $operate );

		$this->route( '/admin/performance', WP_REST_Server::READABLE, 'performance', $view );
		$this->route( '/admin/performance', 'PATCH', 'updatePerformance', $rules );
		$this->route( '/admin/performance/presets', WP_REST_Server::READABLE, 'presets', $view );

		$this->route( '/admin/sites/' . self::SITE . '/health', WP_REST_Server::READABLE, 'health', $view );

		$this->route( '/admin/copies', WP_REST_Server::READABLE, 'copies', $view );
		$this->route( '/admin/copies/(?P<gid>g[pv]_[0-9A-HJKMNP-TV-Z]{26})/' . self::SITE . '/reset', WP_REST_Server::CREATABLE, 'resetCopy', $operate );
	}

	/**
	 * `GET admin/copies`: copies with local edits or drift (sync-modes-and-field-rules §3.3).
	 *
	 * @param WP_REST_Request $request Request (`site_id`, `state` = drift|modified|in_sync, `cursor`, `per_page`).
	 */
	public function copies( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$where = array( "role = 'copy'" );
		$args  = array();
		$state = (string) ( $request->get_param( 'state' ) ?? '' );
		if ( in_array( $state, array( 'drift', 'modified', 'in_sync' ), true ) ) {
			$where[] = 'copy_state = %s';
			$args[]  = $state;
		} else {
			$where[] = "copy_state IN ('drift','modified')";
		}
		if ( '' !== (string) $request->get_param( 'site_id' ) ) {
			$where[] = 'site_id = %s';
			$args[]  = sanitize_text_field( (string) $request->get_param( 'site_id' ) );
		}
		$cursor = (int) $request->get_param( 'cursor' );
		if ( $cursor > 0 ) {
			$where[] = 'id > %d';
			$args[]  = $cursor;
		}
		$per    = max( 1, min( 200, (int) ( $request->get_param( 'per_page' ) ?? 50 ) ) );
		$args[] = $per + 1;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE " . implode( ' AND ', $where ) . ' ORDER BY id LIMIT %d',array_merge( array( $wpdb->prefix . 'svmp_map' ), $args )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, site_state index; clauses built above.
		$rows   = is_array( $rows ) ? $rows : array();
		$more   = count( $rows ) > $per;
		$rows   = array_slice( $rows, 0, $per );
		$items  = array();
		foreach ( $rows as $r ) {
			$drift    = json_decode( (string) ( $r['drift_fields'] ?? '' ), true );
			$modified = json_decode( (string) ( $r['modified_fields'] ?? '' ), true );
			$items[]  = array(
				'gid'             => (string) $r['gpid'],
				'kind'            => (string) $r['kind'],
				'site_id'         => (string) $r['site_id'],
				'local_id'        => (int) $r['local_id'],
				'copy_state'      => (string) $r['copy_state'],
				'drift_fields'    => is_array( $drift ) ? $drift : array(),
				'modified_fields' => is_array( $modified ) ? $modified : array(),
				'applied_version' => (int) $r['applied_version'],
				'last_synced_at'  => self::iso( $r['last_synced_at'] ),
			);
		}
		return new WP_REST_Response(
			array(
				'items'       => $items,
				'next_cursor' => $more ? (string) end( $rows )['id'] : null,
			),
			200
		);
	}

	/**
	 * `POST admin/copies/{gid}/{site_id}/reset`: "Reset to source" (local edits are discarded).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function resetCopy( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$gid  = (string) $request['gid'];
		$site = (string) $request['site_id'];
		if ( null === $this->reconciler || ! $this->reconciler->reset( $gid, $site ) ) {
			return new WP_Error( 'svmp_not_found', 'No copy of this product on that store.', array( 'status' => 404 ) );
		}
		$this->logger->audit(
			'copy.reset',
			array(
				'gid'     => $gid,
				'site_id' => $site,
			),
			'map',
			$gid
		);
		return new WP_REST_Response( array( 'queued' => true ), 202 );
	}

	/**
	 * `GET admin/deliveries` (keyset on id, newest first).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function deliveries( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array();
		foreach ( array(
			'status'     => 'status',
			'site_id'    => 'site_id',
			'gpid'       => 'gpid',
			'error_code' => 'last_error_code',
			'phase'      => 'phase',
			'job_id'     => 'job_id',
		) as $param => $column ) {
			$values = array_values( array_filter( array_map( 'sanitize_text_field', (array) $request->get_param( $param ) ) ) );
			if ( array() !== $values ) {
				$where[] = $column . ' IN (' . implode( ',', array_fill( 0, count( $values ), '%s' ) ) . ')';
				$args    = array_merge( $args, $values );
			}
		}
		$cursor = (int) $request->get_param( 'cursor' );
		if ( $cursor > 0 ) {
			$where[] = 'id < %d';
			$args[]  = $cursor;
		}
		$per    = max( 1, min( 200, (int) ( $request->get_param( 'per_page' ) ?? 50 ) ) );
		$args[] = $per + 1;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d',array_merge( array( $wpdb->prefix . 'svmp_deliveries' ), $args )), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; clauses built above.
		$rows   = is_array( $rows ) ? $rows : array();
		$more   = count( $rows ) > $per;
		$rows   = array_slice( $rows, 0, $per );
		return new WP_REST_Response(
			array(
				'items'       => array_map( array( self::class, 'item' ), $rows ),
				'next_cursor' => $more ? (string) end( $rows )['id'] : null,
			),
			200
		);
	}

	/**
	 * `GET admin/deliveries/{delivery_id}`: item plus attempts.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function delivery( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rows = $this->ops->find( array( (string) $request['delivery_id'] ) );
		if ( array() === $rows ) {
			return new WP_Error( 'svmp_not_found', 'Unknown delivery.', array( 'status' => 404 ) );
		}
		global $wpdb;
		$d        = $rows[0];
		$attempts = $wpdb->get_results( $wpdb->prepare( "SELECT attempt_no, batch_ref, item_count, started_at, duration_ms, http_status, outcome, error_code, load_hint FROM %i WHERE delivery_id = %s ORDER BY id DESC LIMIT 20",$wpdb->prefix . 'svmp_attempts', $d['delivery_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, delivery_attempt index.
		return new WP_REST_Response( self::item( $d ) + array( 'attempts' => is_array( $attempts ) ? $attempts : array() ), 200 );
	}

	/**
	 * `POST admin/deliveries/{id}/retry|cancel|pause|resume`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function deliveryAction( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rows = $this->ops->find( array( (string) $request['delivery_id'] ) );
		if ( array() === $rows ) {
			return new WP_Error( 'svmp_not_found', 'Unknown delivery.', array( 'status' => 404 ) );
		}
		$action = basename( $request->get_route() );
		if ( 'retry' === $action && ErrorCode::StaleStockDelta->value === $rows[0]['last_error_code'] ) {
			return new WP_Error( 'svmp_retry_blocked_stale_stock', 'A stale stock delta is never retried; a stock reconcile replaces it.', array( 'status' => 409 ) );
		}
		$out = match ( $action ) {
			'retry'   => $this->ops->retry( $rows ),
			'cancel'  => $this->ops->cancel( $rows ),
			'pause'   => $this->ops->pause( $rows, true ),
			'approve' => $this->ops->approve( $rows ),
			default   => $this->ops->pause( $rows, false ),
		};
		if ( array() !== $out['skipped'] ) {
			return new WP_Error( 'svmp_invalid_transition', (string) reset( $out['skipped'] ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( self::item( $this->ops->find( array( (string) $request['delivery_id'] ) )[0] ), 200 );
	}

	/**
	 * `GET admin/lanes`.
	 */
	public function lanes(): WP_REST_Response {
		$out = array();
		foreach ( $this->sites->all() as $site ) {
			if ( in_array( $site['status'], array( 'active', 'offline', 'paused' ), true ) ) {
				$out[] = LaneView::of( $this->lanes->get( (string) $site['site_id'] ) );
			}
		}
		return new WP_REST_Response( array( 'lanes' => $out ), 200 );
	}

	/**
	 * `GET admin/lanes/{site_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function lane( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site = $this->site( $request );
		return $site instanceof WP_Error ? $site : new WP_REST_Response( LaneView::of( $this->lanes->get( $site ) ), 200 );
	}

	/**
	 * `PATCH admin/lanes/{site_id}`: preset, or custom ceilings (which switch the preset to custom).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function updateLane( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site = $this->site( $request );
		if ( $site instanceof WP_Error ) {
			return $site;
		}
		$body   = (array) $request->get_json_params();
		$preset = (string) ( $body['preset'] ?? '' );
		if ( '' !== $preset && 'custom' !== $preset ) {
			if ( ! Preset::valid( $preset ) ) {
				return new WP_Error( 'svmp_invalid_param', 'Unknown preset.', array( 'status' => 400 ) );
			}
			$this->lanes->setPreset( $site, $preset );
		}
		if ( isset( $body['windows'] ) ) {
			$this->lanes->setWindows( $site, Priorities::windows( $body['windows'] ) );
		}
		if ( isset( $body['max_concurrency'] ) || isset( $body['max_batch'] ) || isset( $body['rpm_limit'] ) ) {
			$this->lanes->setLimits(
				$site,
				isset( $body['max_batch'] ) ? (int) $body['max_batch'] : null,
				isset( $body['max_concurrency'] ) ? (int) $body['max_concurrency'] : null,
				isset( $body['rpm_limit'] ) ? max( 10, min( 1200, (int) $body['rpm_limit'] ) ) : null
			);
		}
		$this->logger->audit( 'lane.set', array_intersect_key( $body, array_flip( array( 'preset', 'max_concurrency', 'max_batch', 'rpm_limit', 'windows' ) ) ), 'site', $site );
		return new WP_REST_Response( LaneView::of( $this->lanes->get( $site ) ), 200 );
	}

	/**
	 * `POST admin/lanes/{site_id}/pause`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function pauseLane( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site = $this->site( $request );
		if ( $site instanceof WP_Error ) {
			return $site;
		}
		$this->lanes->setState( $site, 'paused', 'admin' );
		$this->logger->audit( 'lane.pause', array(), 'site', $site );
		return new WP_REST_Response( LaneView::of( $this->lanes->get( $site ) ), 200 );
	}

	/**
	 * `POST admin/lanes/{site_id}/resume`: a paused lane opens; a held lane is probed.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function resumeLane( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site = $this->site( $request );
		if ( $site instanceof WP_Error ) {
			return $site;
		}
		$lane = $this->lanes->get( $site );
		if ( 'held' === $lane['state'] ) {
			if ( ! $this->health->probe( $site ) ) {
				return new WP_Error( 'svmp_lane_held', 'The store still does not answer correctly; the lane stays held.', array( 'status' => 409 ) );
			}
		} else {
			$this->lanes->setState( $site, 'open' );
		}
		$this->logger->audit( 'lane.resume', array(), 'site', $site );
		Dispatcher::schedule();
		return new WP_REST_Response( LaneView::of( $this->lanes->get( $site ) ), 200 );
	}

	/**
	 * `POST admin/queue/pause-all` (`reason`, saved in the audit log).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function pauseAll( WP_REST_Request $request ): WP_REST_Response {
		$reason = sanitize_text_field( (string) ( $request->get_param( 'reason' ) ?? '' ) );
		return new WP_REST_Response( array( 'lanes_changed' => $this->ops->pauseAll( true, $reason, get_current_user_id() ) ), 200 );
	}

	/**
	 * `POST admin/queue/resume-all`.
	 */
	public function resumeAll(): WP_REST_Response {
		return new WP_REST_Response( array( 'lanes_changed' => $this->ops->pauseAll( false ) ), 200 );
	}

	/**
	 * `GET admin/performance`.
	 */
	public function performance(): WP_REST_Response {
		$budget = (array) get_option( 'svmp_apply_batch_budget', array() );
		return new WP_REST_Response(
			array(
				'hub_concurrency'    => (int) get_option( 'svmp_hub_concurrency', Dispatcher::HUB_CONCURRENCY ),
				'adaptive'           => (bool) get_option( 'svmp_adaptive', true ),
				'priority_weights'   => array(
					'realtime_reserved_slots' => 1,
					'bulk_max_slots'          => 'C-1',
					'media_share'             => 0.5,
				),
				'apply_batch_budget' => array(
					'time_ms'    => (int) ( $budget['time_ms'] ?? 20000 ),
					'memory_pct' => (int) ( $budget['memory_pct'] ?? 75 ),
				),
				'default_preset'     => (string) get_option( 'svmp_default_preset', 'managed' ),
				'presets'            => $this->presetList(),
				'priorities'         => Priorities::get(),
				'network_quiet'      => Priorities::NETWORK_QUIET,
				'intake'             => IntakeLimiter::settings() + array( 'choices' => IntakeLimiter::CHOICES ),
				'runner'             => JobController::runner( time() ) + array(
					'wp_cron_disabled' => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
					'action_scheduler' => class_exists( 'ActionScheduler_Versions' ) ? (string) \ActionScheduler_Versions::instance()->latest_version() : null,
					'as_batch'         => (int) apply_filters( 'action_scheduler_queue_runner_batch_size', 25 ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own filter, read only.
					'as_time_limit'    => (int) apply_filters( 'action_scheduler_queue_runner_time_limit', 30 ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own filter, read only.
					'watchdog_s'       => Watchdog::INTERVAL,
					'watchdog_at'      => (int) get_option( Watchdog::OPTION, 0 ) > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', (int) get_option( Watchdog::OPTION, 0 ) ) : null,
					'stalled_today'    => $this->stalledToday(),
					'path'             => untrailingslashit( ABSPATH ),
				),
				'rules'              => array(
					'p95_hard_ms'     => Aimd::P95_HARD_MS,
					'memory_hard_pct' => Aimd::MEMORY_HARD_PCT,
					'healthy_to_grow' => Aimd::HEALTHY_TO_GROW,
					'breaker'         => LaneHealth::settings( '' ),
					'retry_after_cap' => Backoff::RETRY_AFTER_CAP,
				),
				'stores'             => ( new NetworkView( $this->sites, $this->lanes ) )->limits(),
			),
			200
		);
	}

	/**
	 * Jobs the watchdog found stalled today (they resume from their checkpoint).
	 */
	private function stalledToday(): int {
		global $wpdb;
		$midnight = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE action = 'job.stalled' AND occurred_at >= %s",$wpdb->prefix . 'svmp_audit_log', gmdate( 'Y-m-d H:i:s', $midnight ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, category_action index.
	}

	/**
	 * `PATCH admin/performance`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function updatePerformance( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		if ( isset( $body['hub_concurrency'] ) ) {
			update_option( 'svmp_hub_concurrency', max( 1, min( 32, (int) $body['hub_concurrency'] ) ), false );
		}
		if ( isset( $body['adaptive'] ) ) {
			update_option( 'svmp_adaptive', $body['adaptive'] ? 1 : 0, false );
		}
		if ( isset( $body['apply_batch_budget'] ) && is_array( $body['apply_batch_budget'] ) ) {
			$old = (array) get_option( 'svmp_apply_batch_budget', array() );
			update_option(
				'svmp_apply_batch_budget',
				array(
					'time_ms'    => max( 5000, min( 25000, (int) ( $body['apply_batch_budget']['time_ms'] ?? $old['time_ms'] ?? 20000 ) ) ),
					'memory_pct' => max( 50, min( 85, (int) ( $body['apply_batch_budget']['memory_pct'] ?? $old['memory_pct'] ?? 75 ) ) ),
				),
				false
			);
		}
		if ( isset( $body['default_preset'] ) ) {
			if ( ! Preset::valid( (string) $body['default_preset'] ) || 'custom' === $body['default_preset'] ) {
				return new WP_Error( 'svmp_invalid_param', 'Unknown preset.', array( 'status' => 400 ) );
			}
			update_option( 'svmp_default_preset', (string) $body['default_preset'], false );
		}
		if ( isset( $body['priorities'] ) && is_array( $body['priorities'] ) ) {
			update_option( Priorities::OPTION, Priorities::clean( $body['priorities'] + Priorities::get() ), true );
		}
		if ( isset( $body['intake_rate'] ) ) {
			$rate = (int) $body['intake_rate'];
			if ( ! isset( IntakeLimiter::CHOICES[ $rate ] ) ) {
				return new WP_Error( 'svmp_invalid_param', 'Unknown limit for incoming events.', array( 'status' => 400 ) );
			}
			update_option(
				IntakeLimiter::OPTION,
				array(
					'rate'  => $rate,
					'burst' => IntakeLimiter::CHOICES[ $rate ],
				),
				true
			);
		}
		$this->logger->audit( 'performance.update', array_intersect_key( $body, array_flip( array( 'hub_concurrency', 'adaptive', 'apply_batch_budget', 'default_preset', 'priorities', 'intake_rate' ) ) ), 'settings', 'performance' );
		return $this->performance();
	}

	/**
	 * `GET admin/performance/presets`.
	 */
	public function presets(): WP_REST_Response {
		return new WP_REST_Response( array( 'presets' => $this->presetList() ), 200 );
	}

	/**
	 * `GET admin/sites/{site_id}/health`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function health( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site = $this->site( $request );
		if ( $site instanceof WP_Error ) {
			return $site;
		}
		global $wpdb;
		$row      = (array) $this->sites->get( $site );
		$requests = $wpdb->get_results( $wpdb->prepare( "SELECT started_at, batch_ref, item_count, duration_ms, http_status, outcome, error_code, load_hint, is_probe FROM %i WHERE site_id = %s AND item_count > 0 ORDER BY started_at DESC, id DESC LIMIT 50",$wpdb->prefix . 'svmp_attempts', $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_started index; item records (item_count 0) are not requests.
		$recent   = array();
		$last     = null;
		foreach ( is_array( $requests ) ? $requests : array() as $r ) {
			$recent[] = array(
				'at'          => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r['started_at'] . ' UTC' ) ),
				'kind'        => (int) $r['is_probe'] ? 'probe' : ( '' !== $r['batch_ref'] ? 'apply-batch' : 'apply' ),
				'items'       => (int) $r['item_count'],
				'duration_ms' => (int) $r['duration_ms'],
				'http'        => (int) $r['http_status'],
				'outcome'     => (string) $r['outcome'],
				'svmp_code'   => '' === $r['error_code'] ? null : (string) $r['error_code'],
				'load'        => (string) $r['load_hint'],
			);
			$last     = $last ?? LoadHint::parse( (string) $r['load_hint'] );
		}
		$runner = (string) ( $row['runner_state'] ?? 'unknown' );
		return new WP_REST_Response(
			array(
				'site_id'           => $site,
				'status'            => (string) ( $row['status'] ?? '' ),
				'identity_state'    => (string) ( $row['identity_state'] ?? '' ),
				'runner_state'      => in_array( $runner, array( 'cron_loop', 'daemon' ), true ) ? 'ok' : ( 'wp_cron' === $runner ? 'missing' : 'unknown' ),
				'runner_type'       => $runner,
				'last_contact_at'   => self::iso( $row['last_contact_at'] ?? null ),
				'last_heartbeat_at' => self::iso( $row['last_heartbeat_at'] ?? null ),
				'lane'              => LaneView::of( $this->lanes->get( $site ) ),
				'recent_requests'   => $recent,
				'recommendations'   => 'wp_cron' === $runner ? array(
					array(
						'id'       => 'enable_server_cron',
						'severity' => 'warning',
					),
				) : array(),
				'hub_runner'        => RunnerHeartbeat::state(),
			),
			200
		);
	}

	/**
	 * Delivery list item (api-specification §7.2).
	 *
	 * @param array<string, mixed> $d Row.
	 * @return array<string, mixed>
	 */
	private static function item( array $d ): array {
		return array(
			'delivery_id'     => (string) $d['delivery_id'],
			'event_id'        => (string) $d['event_id'],
			'event_type'      => (string) $d['type'],
			'gpid'            => (string) $d['gpid'],
			'site_id'         => (string) $d['site_id'],
			'relationship_id' => (string) $d['relationship_id'],
			'job_id'          => $d['job_id'] ?? null,
			'priority'        => (int) $d['priority'],
			'phase'           => (string) $d['phase'],
			'status'          => (string) $d['status'],
			'attempts'        => (int) $d['attempts'],
			'max_attempts'    => (int) $d['max_attempts'],
			'next_attempt_at' => self::iso( $d['next_attempt_at'] ?? null ),
			'last_error'      => '' === (string) $d['last_error_code'] ? null : array(
				'svmp_code'   => (string) $d['last_error_code'],
				'http_status' => (int) $d['last_http_status'],
				'message'     => (string) $d['last_error_message'],
			),
			'version'         => (int) $d['version'],
			'stock_seq'       => (int) $d['stock_seq'],
			'created_at'      => self::iso( $d['created_at'] ),
			'updated_at'      => self::iso( $d['updated_at'] ),
		);
	}

	/**
	 * Presets for the UI.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function presetList(): array {
		$out = array();
		foreach ( array_keys( (array) apply_filters( 'svmp_lane_presets', Preset::PRESETS ) ) as $id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Documented in Preset.
			$v     = Preset::values( (string) $id );
			$out[] = array(
				'id'              => (string) $id,
				'batch'           => $v['batch_size'],
				'concurrency'     => $v['concurrency'],
				'rpm'             => $v['rpm_limit'],
				'max_batch'       => $v['max_batch'],
				'max_concurrency' => $v['max_concurrency'],
			);
		}
		return $out;
	}

	/**
	 * Site route parameter, checked.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	private function site( WP_REST_Request $request ): string|WP_Error {
		$site = (string) $request['site_id'];
		return null === $this->sites->get( $site ) ? new WP_Error( 'svmp_not_found', 'Unknown store.', array( 'status' => 404 ) ) : $site;
	}

	/**
	 * MySQL datetime to ISO 8601 UTC.
	 *
	 * @param mixed $value Datetime or null.
	 */
	private static function iso( $value ): ?string {
		return empty( $value ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $value . ' UTC' ) );
	}

	/**
	 * Register one route.
	 *
	 * @param string   $path       Path.
	 * @param string   $methods    Methods.
	 * @param string   $callback   Method name.
	 * @param callable $permission Permission check.
	 */
	private function route( string $path, string $methods, string $callback, callable $permission ): void {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => array( $this, $callback ),
				'permission_callback' => $permission,
			)
		);
	}
}
