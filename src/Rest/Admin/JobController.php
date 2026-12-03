<?php
/**
 * Hub admin routes for jobs and their progress (api-specification §7.9, canonical spec §19).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\RunnerHeartbeat;
use Svmpforge\ProductSync\Db\Query;
use Svmpforge\ProductSync\Hub\Jobs\JobProgress;
use Svmpforge\ProductSync\Hub\Jobs\JobRepository;
use Svmpforge\ProductSync\Hub\Jobs\JobService;
use Svmpforge\ProductSync\Hub\Jobs\JobView;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The browser only reads: jobs run in the server-side worker (spec §18.1). Progress responses
 * carry an ETag and answer `304` when nothing changed.
 */
final class JobController {

	private const NS = 'svmp/v1';

	private const JOB = '/admin/jobs/(?P<job_id>job_[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Constructor.
	 *
	 * @param JobRepository $jobs    Jobs.
	 * @param JobService    $service Controls.
	 */
	public function __construct( private readonly JobRepository $jobs, private readonly JobService $service ) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		$this->route( '/admin/jobs', WP_REST_Server::READABLE, 'index', $view );
		$this->route( '/admin/jobs/overview', WP_REST_Server::READABLE, 'overview', $view );
		$this->route( '/admin/jobs', WP_REST_Server::CREATABLE, 'create', $operate );
		$this->route( self::JOB, WP_REST_Server::READABLE, 'show', $view );
		$this->route( self::JOB . '/progress', WP_REST_Server::READABLE, 'progress', $view );
		$this->route( self::JOB . '/items', WP_REST_Server::READABLE, 'items', $view );
		foreach ( array( 'pause', 'resume', 'cancel', 'restart', 'run', 'recover', 'start' ) as $action ) {
			$this->route( self::JOB . '/' . $action, WP_REST_Server::CREATABLE, 'control', $operate );
		}
	}

	/**
	 * `POST admin/jobs` (`Idempotency-Key` header: the same key returns the same job for 24 h).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		$type = (string) ( $body['type'] ?? '' );
		if ( in_array( $type, array( 'initial_sync', 'apply_rules' ), true ) && ! current_user_can( Capabilities::MANAGE_RULES ) ) {
			return new WP_Error( 'rest_forbidden', 'This job type needs the rules capability.', array( 'status' => 403 ) );
		}
		$key = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $request->get_header( 'idempotency-key' ) ), 0, 64 );
		if ( '' !== $key ) {
			$seen = get_transient( 'svmp_job_idem_' . md5( get_current_user_id() . $key ) );
			if ( is_string( $seen ) && '' !== $seen ) {
				return new WP_REST_Response(
					array(
						'job_id' => $seen,
						'state'  => (string) ( $this->jobs->find( $seen )['state'] ?? 'queued' ),
					),
					200
				);
			}
		}
		try {
			$id = $this->service->create(
				$type,
				(string) ( $body['source_site'] ?? '' ),
				array_map( 'strval', (array) ( $body['destinations'] ?? array() ) ),
				(array) ( $body['filter'] ?? array() ),
				(array) ( $body['options'] ?? array() ),
				get_current_user_id()
			);
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'svmp_invalid_param', $e->getMessage(), array( 'status' => 422 ) );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 'svmp_job_exists', $e->getMessage(), array( 'status' => 409 ) );
		}
		if ( '' !== $key ) {
			set_transient( 'svmp_job_idem_' . md5( get_current_user_id() . $key ), $id, DAY_IN_SECONDS );
		}
		return new WP_REST_Response(
			array(
				'job_id' => $id,
				'state'  => 'queued',
			),
			201
		);
	}

	/**
	 * `GET admin/jobs?state=active|final|all`: one request for every job, ETag of their revisions.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$group = (string) ( $request->get_param( 'state' ) ?? 'active' );
		$type  = (string) $request->get_param( 'type' );
		$jobs  = $this->jobs->all( in_array( $group, array( 'active', 'final', 'all' ), true ) ? $group : 'active', 100 );
		if ( in_array( $type, JobRepository::TYPES, true ) ) {
			$jobs = array_values( array_filter( $jobs, static fn ( array $j ): bool => $type === $j['type'] ) );
		}
		$etag = JobProgress::etag( $jobs );
		if ( $request->get_header( 'if-none-match' ) === $etag ) {
			return self::notModified( $etag );
		}
		$view     = new JobView( $this->jobs );
		$response = new WP_REST_Response(
			array(
				'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'jobs'        => array_map( static fn ( array $j ): array => $view->progress( $j ), $jobs ),
			),
			200
		);
		$response->header( 'ETag', $etag );
		return $response;
	}

	/**
	 * `GET admin/jobs/overview`: the background runner, active jobs, the queue by priority class,
	 * realtime latency and job throughput (the Jobs page's worker strip), and counts per state.
	 */
	public function overview(): WP_REST_Response {
		global $wpdb;
		$now    = time();
		$states = array_fill_keys( array_merge( JobRepository::ACTIVE, JobRepository::FINAL ), 0 );
		$types  = array_fill_keys( JobRepository::TYPES, 0 );
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT state, type, COUNT(*) n FROM %i GROUP BY state, type",$wpdb->prefix . 'svmp_jobs'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, state_lease index.
			$states[ (string) $row['state'] ] = ( $states[ (string) $row['state'] ] ?? 0 ) + (int) $row['n'];
			$types[ (string) $row['type'] ]   = ( $types[ (string) $row['type'] ] ?? 0 ) + (int) $row['n'];
		}
		$queue = array(
			'realtime'  => 0,
			'bulk'      => 0,
			'reconcile' => 0,
		);
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT reason, COUNT(*) n FROM %i WHERE is_final = 0 GROUP BY reason",$wpdb->prefix . 'svmp_deliveries'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			$class = match ( (string) $row['reason'] ) {
				'job', 'resync' => 'bulk',
				'reconcile'     => 'reconcile',
				default         => 'realtime',
			};
			$queue[ $class ] += (int) $row['n'];
		}
		$since   = gmdate( 'Y-m-d H:i:s', $now - 5 * MINUTE_IN_SECONDS );
		$seconds = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT GREATEST(0, TIMESTAMPDIFF(SECOND, e.occurred_at, COALESCE(d.fields_applied_at, d.completed_at))) FROM %i d JOIN %i e ON e.event_id = d.event_id WHERE d.status = 'succeeded' AND d.updated_at >= %s AND d.reason IN ('event','proposal') LIMIT 2000",$wpdb->prefix . 'svmp_deliveries',$wpdb->prefix . 'svmp_events', $since ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables, status_updated index, bounded.
		sort( $seconds );
		$done = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('succeeded','skipped_stale','excluded') AND updated_at >= %s AND job_id IS NOT NULL AND job_id <> ''",$wpdb->prefix . 'svmp_deliveries', $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status_updated index.

		return new WP_REST_Response(
			array(
				'server_time'        => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
				'runner'             => self::runner( $now ),
				'jobs'               => array(
					'active'   => array_sum( array_intersect_key( $states, array_flip( JobRepository::ACTIVE ) ) ),
					'running'  => $states['running'] + $states['retrying'],
					'paused'   => $states['paused'],
					'queued'   => $states['queued'],
					'stalled'  => $states['stalled'],
					'by_state' => $states,
					'by_type'  => $types,
				),
				'queue'              => $queue + array( 'total' => array_sum( $queue ) ),
				'realtime_p95_s'     => array() === $seconds ? null : $seconds[ (int) floor( 0.95 * ( count( $seconds ) - 1 ) ) ],
				'realtime_n'         => count( $seconds ),
				'throughput_per_min' => round( $done / 5, 1 ),
			),
			200
		);
	}

	/**
	 * What moves background work on this Hub, and when it last ran.
	 *
	 * @param int $now Unix time.
	 * @return array{state: string, kind: string, last_at: string|null}
	 */
	public static function runner( int $now ): array {
		global $wpdb;
		$worker  = RunnerHeartbeat::state( $now );
		$console = (int) get_option( RunController::SEEN, 0 );
		$cron    = 0;
		$table   = $wpdb->prefix . 'actionscheduler_actions';
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Existence check.
			$last = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(last_attempt_gmt) FROM %i WHERE status = %s AND hook LIKE %s', $table, 'complete', $wpdb->esc_like( 'svmp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Action Scheduler table.
			$cron = '' === $last || str_starts_with( $last, '0000' ) ? 0 : (int) strtotime( $last . ' UTC' );
		}
		$seen = array(
			'worker'  => $worker['healthy'] && null !== $worker['last_seen'] ? (int) strtotime( (string) $worker['last_seen'] ) : 0,
			'cron'    => max( 0, $cron ),
			'console' => $console,
		);
		arsort( $seen );
		$kind = (string) array_key_first( $seen );
		$last = (int) $seen[ $kind ];
		return array(
			'state'   => $last > 0 && $now - $last <= RunnerHeartbeat::STALE_AFTER ? 'running' : ( $last > 0 ? 'stopped' : 'unknown' ),
			'kind'    => $last > 0 ? $kind : 'unknown',
			'mode'    => $worker['mode'],
			'last_at' => $last > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $last ) : null,
		);
	}

	/**
	 * `GET admin/jobs/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$job = $this->jobs->find( (string) $request['job_id'] );
		return null === $job ? self::notFound() : new WP_REST_Response( ( new JobView( $this->jobs ) )->detail( $job ), 200 );
	}

	/**
	 * `GET admin/jobs/{id}/progress` (ETag `"job_…:<progress_rev>"`, 304 when unchanged).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function progress( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$job = $this->jobs->find( (string) $request['job_id'] );
		if ( null === $job ) {
			return self::notFound();
		}
		$etag = '"' . $job['job_id'] . ':' . (int) $job['progress_rev'] . '"';
		if ( $request->get_header( 'if-none-match' ) === $etag ) {
			return self::notModified( $etag );
		}
		$response = new WP_REST_Response( array( 'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ) ) + ( new JobView( $this->jobs ) )->progress( $job, true ), 200 );
		$response->header( 'ETag', $etag );
		return $response;
	}

	/**
	 * `GET admin/jobs/{id}/items?site_id=&bucket=failed_perm|retrying|skipped|cancelled|pending&cursor=`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function items( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$job = $this->jobs->find( (string) $request['job_id'] );
		if ( null === $job ) {
			return self::notFound();
		}
		$statuses = match ( (string) $request->get_param( 'bucket' ) ) {
			'failed_perm' => array( 'needs_admin', 'partial' ),
			'retrying'    => array( 'retry_scheduled', 'held' ),
			'skipped'     => array( 'skipped_stale', 'excluded' ),
			'cancelled'   => array( 'cancelled' ),
			'succeeded'   => array( 'succeeded' ),
			default       => array( 'pending', 'paused', 'processing' ),
		};
		global $wpdb;
		$in     = Query::in( $statuses );
		$site   = sanitize_text_field( (string) $request->get_param( 'site_id' ) );
		$cursor = (int) $request->get_param( 'cursor' );
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT id, delivery_id, site_id, gpid, type, status, last_error_code, last_error_message, updated_at FROM %i WHERE job_id = %s AND ( %s = %s OR site_id = %s ) AND status IN (' . $in . ') AND id > %d ORDER BY id LIMIT 101', array_merge( array( $wpdb->prefix . 'svmp_deliveries', $job['job_id'], $site, '', $site ), $statuses, array( $cursor ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders from Query::in().
		$rows   = is_array( $rows ) ? $rows : array();
		$more   = count( $rows ) > 100;
		$rows   = array_slice( $rows, 0, 100 );
		$items  = array();
		foreach ( $rows as $r ) {
			$state   = $wpdb->get_row( $wpdb->prepare( "SELECT sku FROM %i WHERE gpid = %s AND role = 'source' LIMIT 1",$wpdb->prefix . 'svmp_map', $r['gpid'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_site index.
			$items[] = array(
				'delivery_id' => (string) $r['delivery_id'],
				'site_id'     => (string) $r['site_id'],
				'gpid'        => (string) $r['gpid'],
				'type'        => (string) $r['type'],
				'sku'         => (string) ( $state['sku'] ?? '' ),
				'status'      => (string) $r['status'],
				'error_code'  => '' === (string) $r['last_error_code'] ? null : (string) $r['last_error_code'],
				'message'     => '' === (string) $r['last_error_message'] ? null : (string) $r['last_error_message'],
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
	 * `POST admin/jobs/{id}/pause|resume|cancel|restart|run|recover`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function control( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id     = (string) $request['job_id'];
		$action = basename( $request->get_route() );
		$job    = $this->jobs->find( $id );
		if ( null === $job ) {
			return self::notFound();
		}
		if ( 'run' === $action ) {
			if ( in_array( $job['type'], array( 'initial_sync', 'apply_rules' ), true ) && ! current_user_can( Capabilities::MANAGE_RULES ) ) {
				return new WP_Error( 'rest_forbidden', 'This job type needs the rules capability.', array( 'status' => 403 ) );
			}
			try {
				return new WP_REST_Response( array( 'job_id' => $this->service->run( $id, get_current_user_id() ) ), 201 );
			} catch ( \RuntimeException | \InvalidArgumentException $e ) {
				return new WP_Error( 'svmp_invalid_transition', $e->getMessage(), array( 'status' => 409 ) );
			}
		}
		$body = (array) $request->get_json_params();
		$note = substr( sanitize_text_field( (string) ( $body['reason'] ?? '' ) ), 0, 200 );
		$done = match ( $action ) {
			'pause'   => $this->service->pause( $id, 'admin', $note ),
			'resume'  => $this->service->resume( $id ),
			'cancel'  => $this->service->cancel( $id, $note ),
			'recover' => $this->service->recover( $id ),
			'start'   => $this->service->startNow( $id ),
			default   => $this->service->restart( $id, ! empty( $body['from_scratch'] ) ),
		};
		if ( ! $done ) {
			return new WP_Error( 'svmp_invalid_transition', sprintf( 'Cannot %s a job that is %s.', $action, $job['state'] ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response( ( new JobView( $this->jobs ) )->progress( (array) $this->jobs->find( $id ) ), 200 );
	}

	/**
	 * 304 response.
	 *
	 * @param string $etag ETag.
	 */
	private static function notModified( string $etag ): WP_REST_Response {
		$response = new WP_REST_Response( null, 304 );
		$response->header( 'ETag', $etag );
		return $response;
	}

	/**
	 * 404.
	 */
	private static function notFound(): WP_Error {
		return new WP_Error( 'svmp_not_found', 'Unknown job.', array( 'status' => 404 ) );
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
