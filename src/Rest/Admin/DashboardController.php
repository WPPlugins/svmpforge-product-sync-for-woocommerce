<?php
/**
 * Hub admin dashboard: KPIs, hourly series, per-site health and the activity feed
 * (api-specification §7.1, ui-specification S01).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Query;
use Svmpforge\ProductSync\Hub\Jobs\JobRepository;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use Svmpforge\ProductSync\Hub\ProductState\ProductNames;
use Svmpforge\ProductSync\Hub\Registry\SiteNames;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Read-only. KPIs come from indexed counts over `svmp_deliveries`, `svmp_conflicts`, `svmp_map`
 * and `svmp_sites`; the series and per-site buckets come from `svmp_metrics_hourly`. The browser
 * never counts deliveries row by row (canonical spec §19).
 */
final class DashboardController {

	private const NS = 'svmp/v1';

	private const RANGES = array(
		'24h' => 24,
		'7d'  => 168,
		'14d' => 336,
		'30d' => 720,
	);

	/**
	 * Constructor.
	 *
	 * @param JobRepository $jobs Jobs (active count).
	 */
	public function __construct( private readonly JobRepository $jobs ) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view = static fn (): bool => current_user_can( Capabilities::VIEW );
		foreach ( array(
			'/admin/dashboard/metrics' => 'metrics',
			'/admin/dashboard/feed'    => 'feed',
		) as $path => $callback ) {
			register_rest_route(
				self::NS,
				$path,
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, $callback ),
					'permission_callback' => $view,
				)
			);
		}
	}

	/**
	 * `GET admin/dashboard/metrics?range=24h|7d|14d|30d`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function metrics( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$hours = self::RANGES[ (string) $request->get_param( 'range' ) ] ?? 24;
		$from  = gmdate( 'Y-m-d H:00:00', time() - $hours * HOUR_IN_SECONDS );
		$site  = (string) $request->get_param( 'site' );

		// Open work, grouped once (lane_claim index covers site/status).
		$by_status = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT status, COUNT(*) n FROM %i WHERE is_final = 0 GROUP BY status",$wpdb->prefix . 'svmp_deliveries'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status index.
			$by_status[ (string) $row['status'] ] = (int) $row['n'];
		}
		$retrying    = ( $by_status['retry_scheduled'] ?? 0 ) + ( $by_status['held'] ?? 0 );
		$needs_admin = ( $by_status['needs_admin'] ?? 0 );
		// What waits for a person (failed for good, or held for a website's credentials); changes
		// that are only retried on their own are not failures yet.
		$attention = $needs_admin + ( $by_status['held'] ?? 0 );
		if ( '1' === (string) $request->get_param( 'badges' ) ) {
			// The console's section badges, polled on every screen: three small counts only.
			return new WP_REST_Response(
				array(
					'kpis' => array(
						'attention'      => $attention,
						'jobs_active'    => count( $this->jobs->all( 'active' ) ),
						'conflicts_open' => (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'open'" ,$wpdb->prefix . 'svmp_conflicts')), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status_created index.
					),
				),
				200
			);
		}

		$sites  = (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, name, url, host, status, circuit_state, circuit_opened_at, runner_state, last_heartbeat_at, last_contact_at, last_success_at, last_probe_ok_at FROM %i WHERE is_self = 0 AND status <> 'revoked' ORDER BY name, site_id",$wpdb->prefix . 'svmp_sites'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table; disconnected sites are history, not the network.
		$online = count( array_filter( $sites, static fn ( array $s ): bool => 'active' === $s['status'] && 'open' !== $s['circuit_state'] ) );

		// Range sums and hourly series from svmp_metrics_hourly (metric_bucket index).
		$metrics = array( 'events_received', 'deliveries_succeeded', 'deliveries_recovered', 'deliveries_retried', 'deliveries_needs_admin', 'proposals_received' );
		$in      = Query::in( $metrics );
		$filter  = 1 === preg_match( '/^site_[a-z2-7]{8}$/', $site ) ? 1 : 0;
		$rows    = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT bucket_start, metric, SUM(count_value) n FROM %i WHERE metric IN (' . $in . ') AND bucket_start >= %s AND (%d = 0 OR site_id = %s) GROUP BY bucket_start, metric ORDER BY bucket_start', array_merge( array( $wpdb->prefix . 'svmp_metrics_hourly' ), $metrics, array( $from, $filter, $filter ? $site : '' ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders from Query::in().
		$sums    = array_fill_keys( $metrics, 0 );
		$series  = array();
		foreach ( $rows as $row ) {
			$t                       = gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['bucket_start'] . ' UTC' ) );
			$metric                  = (string) $row['metric'];
			$series[ $t ][ $metric ] = (int) $row['n'];
			$sums[ $metric ]        += (int) $row['n'];
		}
		$latency = (array) $wpdb->get_row( $wpdb->prepare( "SELECT SUM(count_value) n, SUM(sum_value) s, MAX(max_value) m FROM %i WHERE metric = 'apply_latency_ms' AND bucket_start >= %s",$wpdb->prefix . 'svmp_metrics_hourly', $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, metric_bucket index.

		$done    = $sums['deliveries_succeeded'] + $sums['deliveries_needs_admin'];
		$by_site = $this->bySite( $sites );

		// The previous period of the same length, for the deltas.
		$prev = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT metric, SUM(count_value) n FROM %i WHERE metric IN (%s,%s) AND bucket_start >= %s AND bucket_start < %s AND (%d = 0 OR site_id = %s) GROUP BY metric', $wpdb->prefix . 'svmp_metrics_hourly', 'deliveries_succeeded', 'deliveries_needs_admin', gmdate( 'Y-m-d H:00:00', time() - 2 * $hours * HOUR_IN_SECONDS ), $from, $filter, $filter ? $site : '' ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table; site filter is bound.
			$prev[ (string) $row['metric'] ] = (int) $row['n'];
		}
		$prev_done = (int) ( $prev['deliveries_succeeded'] ?? 0 ) + (int) ( $prev['deliveries_needs_admin'] ?? 0 );
		$held      = (array) $wpdb->get_row($wpdb->prepare( "SELECT d.site_id, s.name, s.host, COUNT(*) n FROM %i d LEFT JOIN %i s ON s.site_id = d.site_id WHERE d.is_final = 0 AND d.status = 'held' GROUP BY d.site_id ORDER BY n DESC LIMIT 1",$wpdb->prefix . 'svmp_deliveries',$wpdb->prefix . 'svmp_sites'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables, lane_claim index.
		$next      = (string) $wpdb->get_var($wpdb->prepare( "SELECT MIN(next_attempt_at) FROM %i WHERE is_final = 0 AND status = 'retry_scheduled'" ,$wpdb->prefix . 'svmp_deliveries')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status index.

		return new WP_REST_Response(
			array(
				'range'       => $hours . 'h',
				'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				'kpis'        => array(
					'sites_total'          => count( $sites ),
					'sites_online'         => $online,
					'sites_offline'        => count( array_filter( $sites, static fn ( array $s ): bool => 'offline' === $s['status'] || 'open' === $s['circuit_state'] ) ),
					'sites_paused'         => count( array_filter( $sites, static fn ( array $s ): bool => 'paused' === $s['status'] ) ),
					'pending'              => ( $by_status['pending'] ?? 0 ) + ( $by_status['paused'] ?? 0 ),
					'processing'           => $by_status['processing'] ?? 0,
					'retry_scheduled'      => $retrying,
					'needs_admin'          => $needs_admin,
					'awaiting_approval'    => $by_status['awaiting_approval'] ?? 0,
					'failed'               => $retrying + $needs_admin,
					'attention'            => $attention,
					'conflicts_open'       => (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'open'" ,$wpdb->prefix . 'svmp_conflicts')), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status_created index.
					'copies_drift'         => (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE role = 'copy' AND copy_state IN ('drift','modified')" ,$wpdb->prefix . 'svmp_map')), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_state index.
					'products_source'      => (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE role = 'source' AND kind = 'product'" ,$wpdb->prefix . 'svmp_map')), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
					'copies_total'         => (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE role = 'copy' AND kind = 'product'" ,$wpdb->prefix . 'svmp_map')), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
					'jobs_active'          => count( $this->jobs->all( 'active' ) ),
					'events_received'      => $sums['events_received'],
					'deliveries_succeeded' => $sums['deliveries_succeeded'],
					'proposals_received'   => $sums['proposals_received'],
					'success_rate'         => $done > 0 ? round( 100 * $sums['deliveries_succeeded'] / $done, 1 ) : null,
					'apply_latency_avg_ms' => (int) ( $latency['n'] ?? 0 ) > 0 ? (int) round( (int) $latency['s'] / (int) $latency['n'] ) : null,
					'apply_latency_max_ms' => null === ( $latency['m'] ?? null ) ? null : (int) $latency['m'],
					'success_rate_prev'    => $prev_done > 0 ? round( 100 * (int) ( $prev['deliveries_succeeded'] ?? 0 ) / $prev_done, 1 ) : null,
					'products_source_new'  => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE role = 'source' AND kind = 'product' AND created_at >= %s",$wpdb->prefix . 'svmp_map', $from ) ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
					'copies_in_sync'       => (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE role = 'copy' AND kind = 'product' AND copy_state IN ('in_sync','')" ,$wpdb->prefix . 'svmp_map')), // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
					'held_top'             => empty( $held['site_id'] ) ? null : array(
						'site_id' => (string) $held['site_id'],
						'name'    => '' !== (string) $held['name'] ? (string) $held['name'] : (string) $held['host'],
						'count'   => (int) $held['n'],
					),
					'next_retry_at'        => '' === $next ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $next . ' UTC' ) ),
				),
				'series'      => self::fill( $series, $hours ),
				'by_site'     => $by_site,
				'latency'     => $this->latency( $from, $hours, $filter, $site ),
				'volume'      => $this->volume( $sites, $from ),
				'failing'     => $this->failing(),
				'errors'      => $this->errorCategories( $from ),
				'retries'     => $this->retryOutcomes( $from ),
			),
			200
		);
	}

	/**
	 * `GET admin/dashboard/feed?since=<id>&limit=`: latest delivery outcomes, newest first.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function feed( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$since = (int) $request->get_param( 'since' );
		$limit = max( 1, min( 50, (int) ( $request->get_param( 'limit' ) ?? 20 ) ) );
		$floor = max( $since, (int) $wpdb->get_var($wpdb->prepare( "SELECT MAX(id) FROM %i" ,$wpdb->prefix . 'svmp_deliveries')) - 5000 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, primary key.
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT d.id, d.delivery_id, d.site_id, d.job_id, d.gpid, d.type, d.phase, d.status, d.reason, d.attempts, d.max_attempts, d.next_attempt_at, d.last_error_code, d.last_error_message, d.last_http_status, d.media_total, d.media_done, d.updated_at, d.completed_at, e.emitting_site, e.occurred_at, j.source_site job_source FROM %i d LEFT JOIN %i e ON e.event_id = d.event_id LEFT JOIN %i j ON j.job_id = d.job_id WHERE d.id > %d ORDER BY d.updated_at DESC, d.id DESC LIMIT %d",$wpdb->prefix . 'svmp_deliveries',$wpdb->prefix . 'svmp_events',$wpdb->prefix . 'svmp_jobs', $floor, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables; the newest 5,000 rows by primary key, then by last change.
		$names = SiteNames::all();
		$info  = ProductNames::lookup( array_map( static fn ( array $r ): string => (string) $r['gpid'], $rows ) );
		$items = array();
		foreach ( $rows as $r ) {
			$from    = (string) ( $r['emitting_site'] ?? '' );
			$from    = '' !== $from ? $from : (string) ( $r['job_source'] ?? '' );
			$to      = (string) $r['site_id'];
			$gpid    = (string) $r['gpid'];
			$done    = empty( $r['completed_at'] ) || empty( $r['occurred_at'] ) ? null : max( 0, (int) strtotime( $r['completed_at'] . ' UTC' ) - (int) strtotime( $r['occurred_at'] . ' UTC' ) );
			$items[] = array(
				'key'          => 'd' . (int) $r['id'],
				'kind'         => 'delivery',
				'id'           => (int) $r['id'],
				'delivery_id'  => (string) $r['delivery_id'],
				'job_id'       => (string) $r['job_id'],
				'gpid'         => $gpid,
				'product'      => (string) ( $info[ $gpid ]['name'] ?? '' ),
				'sku'          => (string) ( $info[ $gpid ]['sku'] ?? '' ),
				'type'         => (string) $r['type'],
				'phase'        => (string) $r['phase'],
				'status'       => (string) $r['status'],
				'reason'       => (string) $r['reason'],
				'from'         => $from,
				'from_name'    => $names[ $from ] ?? $from,
				'to'           => $to,
				'to_name'      => $names[ $to ] ?? $to,
				'attempts'     => (int) $r['attempts'],
				'max_attempts' => (int) $r['max_attempts'],
				'next_at'      => empty( $r['next_attempt_at'] ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r['next_attempt_at'] . ' UTC' ) ),
				'seconds'      => $done,
				'http'         => (int) $r['last_http_status'],
				'media_total'  => (int) $r['media_total'],
				'media_done'   => (int) $r['media_done'],
				'error_code'   => '' === (string) $r['last_error_code'] ? null : (string) $r['last_error_code'],
				'message'      => '' === (string) $r['last_error_message'] ? null : (string) $r['last_error_message'],
				'at'           => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $r['updated_at'] . ' UTC' ) ),
			);
		}

		// Website events (offline, failing, credentials refused, back) from the Hub log.
		$oldest = array() === $items ? gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) : gmdate( 'Y-m-d H:i:s', (int) strtotime( (string) end( $items )['at'] ) );
		$events = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, logged_at, code, context FROM %i WHERE category = 'sync' AND logged_at >= %s AND context LIKE %s ORDER BY logged_at DESC, id DESC LIMIT %d",$wpdb->prefix . 'svmp_node_log', $oldest, '%' . $wpdb->esc_like( '"site_event"' ) . '%', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table; category_logged index bounds the scan.
		foreach ( $events as $row ) {
			$context = json_decode( (string) $row['context'], true );
			$site    = is_array( $context ) ? (string) ( $context['site_id'] ?? '' ) : '';
			$event   = is_array( $context ) ? (string) ( $context['site_event'] ?? '' ) : '';
			if ( '' === $site || ! in_array( $event, array( 'offline', 'failing', 'auth', 'back' ), true ) ) {
				continue;
			}
			$items[] = array(
				'key'        => 's' . (int) $row['id'],
				'kind'       => 'site',
				'id'         => (int) $row['id'],
				'site_id'    => $site,
				'site_name'  => $names[ $site ] ?? $site,
				'event'      => $event,
				'failures'   => is_array( $context ) ? (int) ( $context['failures'] ?? 0 ) : 0,
				'error_code' => '' === (string) $row['code'] ? null : (string) $row['code'],
				'at'         => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['logged_at'] . ' UTC' ) ),
			);
		}
		usort( $items, static fn ( array $a, array $b ): int => array( $b['at'], $b['id'] ) <=> array( $a['at'], $a['id'] ) );
		$items = array_slice( $items, 0, $limit );

		$last = $since;
		foreach ( $items as $item ) {
			if ( 'delivery' === $item['kind'] ) {
				$last = max( $last, $item['id'] );
			}
		}
		return new WP_REST_Response(
			array(
				'items'       => $items,
				'last_id'     => $last,
				'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	/**
	 * Source save → applied on the destination, p50 and p95 seconds per bucket (the latest
	 * 20,000 successful deliveries of the period; percentiles cannot come from hourly sums).
	 *
	 * @param string $from   Range start (MySQL).
	 * @param int    $hours  Range length.
	 * @param int    $filter 1 to limit to `$site`.
	 * @param string $site   Site id when `$filter` is 1.
	 * @return list<array{t: string, p50: float|null, p95: float|null, n: int}>
	 */
	private function latency( string $from, int $hours, int $filter, string $site ): array {
		global $wpdb;
		$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT d.completed_at c, TIMESTAMPDIFF(SECOND, e.occurred_at, COALESCE(d.fields_applied_at, d.completed_at)) s FROM %i d JOIN %i e ON e.event_id = d.event_id WHERE d.status = %s AND d.completed_at >= %s AND (%d = 0 OR d.site_id = %s) ORDER BY d.id DESC LIMIT 20000', $wpdb->prefix . 'svmp_deliveries', $wpdb->prefix . 'svmp_events', 'succeeded', $from, $filter, $filter ? $site : '' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables; bounded.
		$step   = $hours > 72 ? DAY_IN_SECONDS : HOUR_IN_SECONDS;
		$by     = array();
		foreach ( $rows as $row ) {
			$at                        = (int) strtotime( $row['c'] . ' UTC' );
			$by[ $at - $at % $step ][] = max( 0, (int) $row['s'] );
		}
		$out   = array();
		$now   = time();
		$first = $now - $hours * HOUR_IN_SECONDS;
		for ( $t = $first - $first % $step; $t <= $now; $t += $step ) {
			$values = $by[ $t ] ?? array();
			sort( $values );
			$n     = count( $values );
			$out[] = array(
				't'   => gmdate( $step > HOUR_IN_SECONDS ? 'Y-m-d' : 'Y-m-d\TH:00:00\Z', $t ),
				'p50' => 0 === $n ? null : (float) $values[ (int) floor( 0.5 * ( $n - 1 ) ) ],
				'p95' => 0 === $n ? null : (float) $values[ (int) floor( 0.95 * ( $n - 1 ) ) ],
				'n'   => $n,
			);
		}
		return $out;
	}

	/**
	 * Changes sent (events from the site) and received (deliveries applied there) per website.
	 *
	 * @param list<array<string, mixed>> $sites Sites.
	 * @param string                     $from  Range start (MySQL).
	 * @return list<array{site_id: string, name: string, sent: int, received: int}>
	 */
	private function volume( array $sites, string $from ): array {
		global $wpdb;
		$per = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, metric, SUM(count_value) n FROM %i WHERE metric IN ('events_received','deliveries_succeeded') AND bucket_start >= %s GROUP BY site_id, metric",$wpdb->prefix . 'svmp_metrics_hourly', $from ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, metric_bucket index.
			$per[ (string) $row['site_id'] ][ (string) $row['metric'] ] = (int) $row['n'];
		}
		$out = array();
		foreach ( $sites as $site ) {
			$id    = (string) $site['site_id'];
			$out[] = array(
				'site_id'  => $id,
				'name'     => '' !== (string) $site['name'] ? (string) $site['name'] : (string) $site['host'],
				'sent'     => (int) ( $per[ $id ]['events_received'] ?? 0 ),
				'received' => (int) ( $per[ $id ]['deliveries_succeeded'] ?? 0 ),
			);
		}
		$self = (string) $wpdb->get_var($wpdb->prepare( "SELECT site_id FROM %i WHERE is_self = 1 AND status = 'active' LIMIT 1" ,$wpdb->prefix . 'svmp_sites')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		if ( '' !== $self ) {
			$out[] = array(
				'site_id'  => $self,
				'name'     => get_bloginfo( 'name' ),
				'sent'     => (int) ( $per[ $self ]['events_received'] ?? 0 ),
				'received' => (int) ( $per[ $self ]['deliveries_succeeded'] ?? 0 ),
			);
		}
		usort( $out, static fn ( array $a, array $b ): int => ( $b['sent'] + $b['received'] ) <=> ( $a['sent'] + $a['received'] ) );
		return $out;
	}

	/**
	 * Open failures (retrying, held, needs admin) by destination, most first.
	 *
	 * @return list<array{site_id: string, name: string, count: int}>
	 */
	private function failing(): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results($wpdb->prepare( "SELECT d.site_id, s.name, s.host, COUNT(*) n FROM %i d LEFT JOIN %i s ON s.site_id = d.site_id WHERE d.is_final = 0 AND d.status IN ('retry_scheduled','held','needs_admin') GROUP BY d.site_id ORDER BY n DESC LIMIT 5",$wpdb->prefix . 'svmp_deliveries',$wpdb->prefix . 'svmp_sites'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables, lane_claim index.
		return array_map(
			static fn ( array $r ): array => array(
				'site_id' => (string) $r['site_id'],
				'name'    => '' !== (string) $r['name'] ? (string) $r['name'] : ( '' !== (string) $r['host'] ? (string) $r['host'] : get_bloginfo( 'name' ) ),
				'count'   => (int) $r['n'],
			),
			$rows
		);
	}

	/**
	 * Errors of the period grouped into categories an admin can act on.
	 *
	 * @param string $from Range start (MySQL).
	 * @return list<array{category: string, label: string, count: int}>
	 */
	private function errorCategories( string $from ): array {
		global $wpdb;
		$labels = array(
			'unreachable' => __( 'Destination unavailable', 'svmpforge-product-sync-for-woocommerce' ),
			'timeout'     => __( 'Network timeout', 'svmpforge-product-sync-for-woocommerce' ),
			'rate'        => __( 'Rate limited', 'svmpforge-product-sync-for-woocommerce' ),
			'auth'        => __( 'Authentication', 'svmpforge-product-sync-for-woocommerce' ),
			'duplicate'   => __( 'SKU conflict', 'svmpforge-product-sync-for-woocommerce' ),
			'data'        => __( 'Invalid data', 'svmpforge-product-sync-for-woocommerce' ),
			'terms'       => __( 'Missing attribute, term or parent', 'svmpforge-product-sync-for-woocommerce' ),
			'stock'       => __( 'Stock', 'svmpforge-product-sync-for-woocommerce' ),
			'media'       => __( 'Image transfer', 'svmpforge-product-sync-for-woocommerce' ),
			'server'      => __( 'Server error', 'svmpforge-product-sync-for-woocommerce' ),
		);
		$counts = array_fill_keys( array_keys( $labels ), 0 );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT last_error_code c, COUNT(*) n FROM %i WHERE last_error_code <> '' AND updated_at >= %s GROUP BY last_error_code",$wpdb->prefix . 'svmp_deliveries', $from ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			$num = (int) substr( (string) $row['c'], -4 );
			$key = match ( true ) {
				in_array( $num, array( 1002, 1003 ), true ) => 'timeout',
				in_array( $num, array( 1004, 1007 ), true ) => 'rate',
				$num >= 1000 && $num < 2000, 5005 === $num  => 'unreachable',
				$num >= 2000 && $num < 3000                 => 'auth',
				$num >= 3000 && $num < 3100                 => 'duplicate',
				$num >= 3100 && $num < 3200                 => 'data',
				$num >= 3200 && $num < 3400                 => 'terms',
				$num >= 3400 && $num < 4000                 => 'stock',
				$num >= 4000 && $num < 5000                 => 'media',
				default                                     => 'server',
			};
			$counts[ $key ] += (int) $row['n'];
		}
		$out = array();
		foreach ( $counts as $key => $n ) {
			if ( $n > 0 ) {
				$out[] = array(
					'category' => $key,
					'label'    => $labels[ $key ],
					'count'    => $n,
				);
			}
		}
		usort( $out, static fn ( array $a, array $b ): int => $b['count'] <=> $a['count'] );
		return $out;
	}

	/**
	 * How deliveries that needed a retry ended (period).
	 *
	 * @param string $from Range start (MySQL).
	 * @return array{retry1: int, retry2: int, retry3plus: int, exhausted: int, total: int}
	 */
	private function retryOutcomes( string $from ): array {
		global $wpdb;
		$row = (array) $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status = 'succeeded' AND attempts = 2) r1, SUM(status = 'succeeded' AND attempts = 3) r2, SUM(status = 'succeeded' AND attempts >= 4) r3, SUM(status = 'needs_admin' AND attempts >= 2) ex FROM %i WHERE attempts >= 2 AND updated_at >= %s",$wpdb->prefix . 'svmp_deliveries', $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$out = array(
			'retry1'     => (int) ( $row['r1'] ?? 0 ),
			'retry2'     => (int) ( $row['r2'] ?? 0 ),
			'retry3plus' => (int) ( $row['r3'] ?? 0 ),
			'exhausted'  => (int) ( $row['ex'] ?? 0 ),
		);
		return $out + array( 'total' => array_sum( $out ) );
	}

	/**
	 * Per-site row with 24 hourly health buckets.
	 *
	 * @param list<array<string, mixed>> $sites Sites.
	 * @return list<array<string, mixed>>
	 */
	private function bySite( array $sites ): array {
		global $wpdb;
		$per  = array();
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, bucket_start, metric, SUM(count_value) n FROM %i WHERE metric IN ('deliveries_succeeded','deliveries_needs_admin','deliveries_retried','heartbeats') AND bucket_start >= %s GROUP BY site_id, bucket_start, metric",$wpdb->prefix . 'svmp_metrics_hourly', gmdate( 'Y-m-d H:00:00', time() - DAY_IN_SECONDS ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_metric_bucket index.
		foreach ( $rows as $row ) {
			$per[ (string) $row['site_id'] ][ (string) $row['bucket_start'] ][ (string) $row['metric'] ] = (int) $row['n'];
		}
		$open = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, SUM(status IN ('pending','paused','retry_scheduled','held')) pending, SUM(status = 'held') held, SUM(status IN ('needs_admin','awaiting_approval')) failed, SUM(status IN ('needs_admin','retry_scheduled','held')) blocked FROM %i WHERE is_final = 0 GROUP BY site_id",$wpdb->prefix . 'svmp_deliveries'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
			$open[ (string) $row['site_id'] ] = $row;
		}
		$lanes = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, state, hold_reason FROM %i",$wpdb->prefix . 'svmp_lanes'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table; one row per website.
			$lanes[ (string) $row['site_id'] ] = $row;
		}

		$out = array();
		foreach ( $sites as $site ) {
			$id      = (string) $site['site_id'];
			$buckets = array();
			$sum     = array(
				'succeeded' => 0,
				'failed'    => 0,
			);
			for ( $i = 23; $i >= 0; $i-- ) {
				$t                 = gmdate( 'Y-m-d H:00:00', time() - $i * HOUR_IN_SECONDS );
				$m                 = (array) ( $per[ $id ][ $t ] ?? array() );
				$good              = (int) ( $m['deliveries_succeeded'] ?? 0 );
				$bad               = (int) ( $m['deliveries_needs_admin'] ?? 0 ) + (int) ( $m['deliveries_retried'] ?? 0 );
				$beats             = (int) ( $m['heartbeats'] ?? 0 );
				$sum['succeeded'] += $good;
				$sum['failed']    += (int) ( $m['deliveries_needs_admin'] ?? 0 );
				$buckets[]         = array(
					't'          => gmdate( 'Y-m-d\TH:00:00\Z', (int) strtotime( $t . ' UTC' ) ),
					'succeeded'  => $good,
					'failed'     => $bad,
					'heartbeats' => $beats,
					'health'     => $bad > 0 ? ( 0 === $good ? 'failing' : 'degraded' ) : ( $good > 0 || $beats > 0 ? 'ok' : 'quiet' ),
				);
			}
			$lane  = $lanes[ $id ] ?? array();
			$error = array();
			if ( 'closed' !== (string) $site['circuit_state'] || 'held' === (string) ( $lane['state'] ?? '' ) || 'offline' === (string) $site['status'] ) {
				$error = (array) $wpdb->get_row( $wpdb->prepare( "SELECT last_error_code, last_http_status, last_error_message FROM %i WHERE site_id = %s AND last_error_code <> '' ORDER BY id DESC LIMIT 1",$wpdb->prefix . 'svmp_deliveries', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_site/lane_claim index; only for a website in trouble.
			}
			$out[] = array(
				'site_id'           => $id,
				'name'              => (string) $site['name'],
				'url'               => (string) $site['url'],
				'host'              => (string) $site['host'],
				'status'            => (string) $site['status'],
				'circuit_state'     => (string) $site['circuit_state'],
				'runner_state'      => (string) $site['runner_state'],
				'lane_state'        => (string) ( $lane['state'] ?? 'open' ),
				'hold_reason'       => (string) ( $lane['hold_reason'] ?? '' ),
				'last_heartbeat_at' => self::iso( $site['last_heartbeat_at'] ?? null ),
				'last_contact_at'   => self::iso( $site['last_contact_at'] ?? null ),
				'down_since'        => null === LaneHealth::downSince( $site ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) LaneHealth::downSince( $site ) ),
				'last_error_code'   => '' === (string) ( $error['last_error_code'] ?? '' ) ? null : (string) $error['last_error_code'],
				'last_http_status'  => (int) ( $error['last_http_status'] ?? 0 ),
				'last_error'        => '' === (string) ( $error['last_error_message'] ?? '' ) ? null : (string) $error['last_error_message'],
				'pending'           => (int) ( $open[ $id ]['pending'] ?? 0 ),
				'held'              => (int) ( $open[ $id ]['held'] ?? 0 ),
				'blocked'           => (int) ( $open[ $id ]['blocked'] ?? 0 ),
				'failed'            => (int) ( $open[ $id ]['failed'] ?? 0 ),
				'succeeded_24h'     => $sum['succeeded'],
				'failed_24h'        => $sum['failed'],
				'buckets_24h'       => $buckets,
			);
		}
		return $out;
	}

	/**
	 * ISO 8601 UTC for a MySQL datetime, or null.
	 *
	 * @param mixed $value Datetime string or null.
	 */
	private static function iso( mixed $value ): ?string {
		return empty( $value ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $value . ' UTC' ) );
	}

	/**
	 * Continuous hourly series over the range (missing hours as zeros), oldest first.
	 *
	 * @param array<string, array<string, int>> $series Buckets by ISO hour.
	 * @param int                               $hours  Range length.
	 * @return list<array<string, mixed>>
	 */
	private static function fill( array $series, int $hours ): array {
		$out  = array();
		$step = $hours > 72 ? 24 : 1;
		for ( $i = $hours - 1; $i >= 0; $i -= $step ) {
			$bucket = array(
				'succeeded' => 0,
				'recovered' => 0,
				'retried'   => 0,
				'failed'    => 0,
				'events'    => 0,
			);
			$t      = '';
			for ( $j = 0; $j < $step; $j++ ) {
				$t                    = gmdate( 'Y-m-d\TH:00:00\Z', time() - ( $i - $j ) * HOUR_IN_SECONDS );
				$m                    = (array) ( $series[ $t ] ?? array() );
				$bucket['succeeded'] += (int) ( $m['deliveries_succeeded'] ?? 0 );
				$bucket['recovered'] += (int) ( $m['deliveries_recovered'] ?? 0 );
				$bucket['retried']   += (int) ( $m['deliveries_retried'] ?? 0 );
				$bucket['failed']    += (int) ( $m['deliveries_needs_admin'] ?? 0 );
				$bucket['events']    += (int) ( $m['events_received'] ?? 0 );
			}
			$out[] = array( 't' => $step > 1 ? substr( $t, 0, 10 ) : $t ) + $bucket;
		}
		return $out;
	}
}
