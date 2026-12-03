<?php
/**
 * The sync queue and the failures as the admin console shows them (ui-spec §5.3, §5.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Hub\ProductState\ProductNames;
use Svmpforge\ProductSync\Transport\Backoff;

/**
 * One row per change per destination: deliveries that are still open, and those that ended in the
 * last 24 hours. Every list is one filtered, paged query plus a handful of lookups for the page's
 * rows (names, copies, lanes, jobs), so it stays fast on a large queue.
 */
final class QueueView {

	/** Status tabs of the queue: key => delivery statuses. */
	public const TABS = array(
		'pend' => array( 'pending', 'held', 'awaiting_approval' ),
		'proc' => array( 'processing' ),
		'ok'   => array( 'succeeded' ),
		'fail' => array( 'retry_scheduled', 'needs_admin', 'partial' ),
		'conf' => array( 'conflict' ),
		'paus' => array( 'paused', 'excluded', 'cancelled', 'skipped_stale' ),
	);

	/** Event types offered as a filter. */
	public const EVENT_TYPES = array( 'product.created', 'product.updated', 'product.trashed', 'product.restored', 'product.deleted', 'variation.created', 'variation.updated', 'variation.deleted', 'stock.adjusted', 'stock.set' );

	/** Product types offered as a filter. */
	public const PRODUCT_TYPES = array( 'simple', 'variable', 'grouped', 'external' );

	/** How long finished changes stay in the queue. */
	public const WINDOW = DAY_IN_SECONDS;

	/** Most products a text search expands to. */
	private const MAX_MATCHES = 2000;

	/** Status order for sorting by status (what needs attention first). */
	private const STATUS_ORDER = array( 'needs_admin', 'held', 'retry_scheduled', 'conflict', 'awaiting_approval', 'processing', 'pending', 'partial', 'paused', 'succeeded', 'excluded', 'cancelled', 'skipped_stale' );

	/**
	 * Site rows by ID (name, url, rest_base, status, key_id), loaded once per request.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $site_rows = null;

	/**
	 * Constructor.
	 *
	 * @param LaneRepository $lanes Lanes.
	 */
	public function __construct( private readonly LaneRepository $lanes ) {
	}

	/**
	 * One page of the queue with its tab counts.
	 *
	 * @param array<string, mixed> $q `tab`, `q` (search), `source`, `dest`, `event`, `ptype`, `page`,
	 *                                `per_page`, `orderby` (product|status|attempts|activity), `order`.
	 * @return array<string, mixed>
	 */
	public function page( array $q ): array {
		global $wpdb;
		$tab    = isset( self::TABS[ (string) ( $q['tab'] ?? '' ) ] ) ? (string) $q['tab'] : 'all';
		$filter = $this->filters( $q );
		$counts = $this->counts( $filter );
		$total  = 'all' === $tab ? array_sum( $counts ) : $counts[ $tab ];
		$per    = max( 5, min( 200, (int) ( $q['per_page'] ?? 25 ) ) );
		$pages  = max( 1, (int) ceil( $total / $per ) );
		$page   = max( 1, min( $pages, (int) ( $q['page'] ?? 1 ) ) );

		$where = $filter['where'];
		$args  = $filter['args'];
		if ( 'all' !== $tab ) {
			$where[] = 'd.status IN (' . self::marks( self::TABS[ $tab ] ) . ')';
			$args    = array_merge( $args, self::TABS[ $tab ] );
		}
		$orderby = (string) ( $q['orderby'] ?? 'activity' );
		$asc     = 'asc' === strtolower( (string) ( $q['order'] ?? '' ) );
		switch ( $orderby ) {
			case 'product':
				$order = $asc ? 'ps.title ASC, d.id DESC' : 'ps.title DESC, d.id DESC';
				break;
			case 'status':
				$order = 'FIELD(d.status, ' . self::marks( self::STATUS_ORDER ) . ') ' . ( $asc ? 'ASC' : 'DESC' ) . ', d.updated_at DESC, d.id DESC';
				$args  = array_merge( $args, self::STATUS_ORDER );
				break;
			case 'attempts':
				$order = $asc ? 'd.attempts ASC, d.updated_at DESC, d.id DESC' : 'd.attempts DESC, d.updated_at DESC, d.id DESC';
				break;
			default:
				$orderby = 'activity';
				$order   = $asc ? 'd.updated_at ASC, d.id ASC' : 'd.updated_at DESC, d.id DESC';
		}
		$args   = array_merge( array( $wpdb->prefix . 'svmp_deliveries', $wpdb->prefix . 'svmp_events', $wpdb->prefix . 'svmp_product_state', '' ), $args, array( $per, ( $page - 1 ) * $per ) );
		$sql    = 'SELECT d.*, e.source_site, e.source_id, e.origin, e.changed_fields, e.stock_delta, e.stock_set, e.actor_order_id FROM %i d LEFT JOIN %i e ON e.event_id = d.event_id LEFT JOIN %i ps ON ps.gpid = IF(d.ordering_gpid <> %s, d.ordering_gpid, d.gpid) WHERE ' . implode( ' AND ', $where ) . ' ORDER BY ' . $order . ' LIMIT %d OFFSET %d';
		$rows   = $filter['none'] ? array() : (array) $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; WHERE placeholders built in filters(); ORDER BY is a whitelist.

		return array(
			'items'    => $this->decorate( $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per,
			'pages'    => $pages,
			'tab'      => $tab,
			'orderby'  => $orderby,
			'order'    => strtolower( $dir ),
			'counts'   => array( 'all' => array_sum( $counts ) ) + $counts,
		);
	}

	/**
	 * The destination lanes as cards: state, backlog, requests in flight and 24-hour success rate.
	 *
	 * @return array{lanes: list<array<string, mixed>>, open: int, max_concurrency: int, group: string, paused_all: array<string, mixed>|null}
	 */
	public function lanes(): array {
		global $wpdb;
		$depth = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, status, COUNT(*) n FROM %i WHERE status IN ('pending','retry_scheduled','held','processing') GROUP BY site_id, status",$wpdb->prefix . 'svmp_deliveries'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status_updated index; bounded by the backlog.
			$key                                       = 'processing' === $row['status'] ? 'running' : 'queued';
			$depth[ (string) $row['site_id'] ][ $key ] = ( $depth[ (string) $row['site_id'] ][ $key ] ?? 0 ) + (int) $row['n'];
		}
		$rate = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, metric, SUM(count_value) n FROM %i WHERE metric IN ('deliveries_succeeded','deliveries_needs_admin') AND bucket_start >= %s GROUP BY site_id, metric",$wpdb->prefix . 'svmp_metrics_hourly', gmdate( 'Y-m-d H:00:00', time() - DAY_IN_SECONDS ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, metric_bucket index.
			$rate[ (string) $row['site_id'] ][ (string) $row['metric'] ] = (int) $row['n'];
		}
		$lanes = array();
		foreach ( $this->lanes->all() as $lane ) {
			$lanes[ (string) $lane['site_id'] ] = $lane;
		}
		$out  = array();
		$max  = 0;
		$open = 0;
		foreach ( $this->sites() as $id => $site ) {
			if ( ! in_array( $site['status'], array( 'active', 'offline', 'paused' ), true ) ) {
				continue;
			}
			$lane  = $lanes[ $id ] ?? $this->lanes->get( $id );
			$good  = (int) ( $rate[ $id ]['deliveries_succeeded'] ?? 0 );
			$bad   = (int) ( $rate[ $id ]['deliveries_needs_admin'] ?? 0 );
			$state = 'paused' === $site['status'] ? 'paused' : (string) $lane['state'];
			$code  = '';
			if ( 'held' === $state && 'auth' === $lane['hold_reason'] ) {
				$code = (string) $wpdb->get_var( $wpdb->prepare( "SELECT last_error_code FROM %i WHERE site_id = %s AND status = 'held' ORDER BY id DESC LIMIT 1",$wpdb->prefix . 'svmp_deliveries', $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
			}
			$queued = (int) ( $depth[ $id ]['queued'] ?? 0 );
			$run    = (int) ( $depth[ $id ]['running'] ?? 0 );
			$open  += $queued + $run;
			$max    = max( $max, (int) $lane['max_concurrency'] );
			$out[]  = array(
				'site_id'         => $id,
				'name'            => (string) $site['name'],
				'state'           => $state,
				'hold_reason'     => 'paused' === $site['status'] ? 'site_paused' : (string) $lane['hold_reason'],
				'error_code'      => $code,
				'offline'         => 'offline' === $site['status'],
				'backoff'         => (int) $lane['backoff_until'] > time(),
				'slowed'          => (int) $lane['concurrency'] < (int) $lane['max_concurrency'] || (int) $lane['batch_size'] < (int) $lane['max_batch'],
				'queued'          => $queued,
				'running'         => $run,
				'success'         => $good + $bad > 0 ? round( 100 * $good / ( $good + $bad ), 1 ) : null,
				'concurrency'     => (int) $lane['concurrency'],
				'max_concurrency' => (int) $lane['max_concurrency'],
			);
		}
		$paused = LaneRepository::pausedAll();
		if ( null !== $paused ) {
			$user             = $paused['user_id'] > 0 ? get_userdata( $paused['user_id'] ) : false;
			$paused['user']   = $user instanceof \WP_User ? $user->display_name : '';
			$paused['at_iso'] = gmdate( 'Y-m-d\TH:i:s\Z', $paused['at'] );
		}
		return array(
			'lanes'           => $out,
			'open'            => $open,
			'max_concurrency' => $max,
			'group'           => Deactivator::GROUP,
			'paused_all'      => $paused,
		);
	}

	/**
	 * The open failures with their summary, filters and what "Retry all eligible" would do.
	 *
	 * @param array<string, mixed> $q `kind` (temp|admin|part), `category`, `job` ('' all, `live`, or a job ID),
	 *                                `dest`, `limit`.
	 * @return array<string, mixed>
	 */
	public function failures( array $q ): array {
		global $wpdb;
		$base   = self::openFailure();
		$since  = gmdate( 'Y-m-d H:i:s', time() - FailureAdvice::PARTIAL_DAYS * DAY_IN_SECONDS );
		$groups = (array) $wpdb->get_results( $wpdb->prepare( "SELECT d.status, d.phase, d.last_error_code, d.site_id, d.job_id, COUNT(*) n FROM %i d WHERE " . $base . " GROUP BY d.status, d.phase, d.last_error_code, d.site_id, d.job_id",$wpdb->prefix . 'svmp_deliveries', $since ), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, status_updated index; constant clause.

		$labels  = FailureAdvice::categories();
		$kinds   = array_fill_keys( array( 'temp', 'admin', 'part' ), 0 );
		$cats    = array();
		$codes   = array();
		$jobs    = array();
		$live    = 0;
		$dests   = array();
		$sites   = array();
		$retry   = 0;
		$media   = 0;
		$admin   = 0;
		$waiting = array();
		$names   = $this->names();
		foreach ( $groups as $g ) {
			$n    = (int) $g['n'];
			$kind = (string) FailureAdvice::kind( $g );
			$cat  = FailureAdvice::category( (string) $g['last_error_code'] );
			$site = (string) $g['site_id'];
			if ( ! isset( $kinds[ $kind ] ) ) {
				continue;
			}
			$sites[ $site ]                                  = true;
			$kinds[ $kind ]                                 += $n;
			$cats[ $cat ]                                    = ( $cats[ $cat ] ?? 0 ) + $n;
			$codes[ $cat ][ (string) $g['last_error_code'] ] = true;
			$dests[ $site ]                                  = ( $dests[ $site ] ?? 0 ) + $n;
			if ( '' === (string) $g['job_id'] ) {
				$live += $n;
			} else {
				$jobs[ (string) $g['job_id'] ] = ( $jobs[ (string) $g['job_id'] ] ?? 0 ) + $n;
			}
			if ( 'retry_scheduled' === $g['status'] ) {
				$retry           += $n;
				$media           += 'media' === $g['phase'] ? $n : 0;
				$waiting[ $site ] = ( $waiting[ $site ] ?? 0 ) + $n;
			} elseif ( 'part' !== $kind ) {
				$admin += $n;
			}
		}
		$total = array_sum( $kinds );

		$where = array( $base );
		$args  = array( $since );
		$kind  = (string) ( $q['kind'] ?? '' );
		if ( 'temp' === $kind ) {
			$where[] = "d.status = 'retry_scheduled' AND d.phase <> 'media'";
		} elseif ( 'admin' === $kind ) {
			$where[] = "d.status IN ('needs_admin','held')";
		} elseif ( 'part' === $kind ) {
			$where[] = "(d.status = 'partial' OR (d.status = 'retry_scheduled' AND d.phase = 'media'))";
		}
		$cat = (string) ( $q['category'] ?? '' );
		if ( isset( $labels[ $cat ] ) ) {
			$list    = array_keys( $codes[ $cat ] ?? array( '-' => true ) );
			$where[] = 'd.last_error_code IN (' . self::marks( $list ) . ')';
			$args    = array_merge( $args, $list );
		}
		$job = (string) ( $q['job'] ?? '' );
		if ( 'live' === $job ) {
			$where[] = "(d.job_id IS NULL OR d.job_id = '')";
		} elseif ( 1 === preg_match( '/^job_[0-9A-HJKMNP-TV-Z]{26}$/', $job ) ) {
			$where[] = 'd.job_id = %s';
			$args[]  = $job;
		}
		$dest = (string) ( $q['dest'] ?? '' );
		if ( '' !== $dest ) {
			$where[] = 'd.site_id = %s';
			$args[]  = $dest;
		}
		$limit    = max( 10, min( 500, (int) ( $q['limit'] ?? 100 ) ) );
		$matching = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i d WHERE " . implode( ' AND ', $where ),array_merge( array( $wpdb->prefix . 'svmp_deliveries' ), $args )) ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; clauses built above.
		$args[]   = $limit;
		$rows     = (array) $wpdb->get_results( $wpdb->prepare( "SELECT d.*, e.source_site, e.source_id, e.origin, e.changed_fields, e.stock_delta, e.stock_set, e.actor_order_id FROM %i d LEFT JOIN %i e ON e.event_id = d.event_id WHERE " . implode( ' AND ', $where ) . ' ORDER BY d.updated_at DESC, d.id DESC LIMIT %d',array_merge( array( $wpdb->prefix . 'svmp_deliveries', $wpdb->prefix . 'svmp_events' ), $args )), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; clauses built above.

		$items = $this->decorate( $rows );
		foreach ( $items as $i => $item ) {
			$items[ $i ]['kind']     = FailureAdvice::kind( $rows[ $i ] );
			$items[ $i ]['category'] = FailureAdvice::category( (string) $rows[ $i ]['last_error_code'] );
		}

		$lanes = $this->lanes->all();
		$held  = array();
		foreach ( $lanes as $lane ) {
			$held[ (string) $lane['site_id'] ] = 'held' === $lane['state'] || 'offline' === ( $this->sites()[ (string) $lane['site_id'] ]['status'] ?? '' );
		}
		$eligible = array();
		foreach ( $waiting as $site => $n ) {
			$eligible[] = array(
				'site_id' => $site,
				'name'    => $names[ $site ] ?? $site,
				'count'   => $n,
				'offline' => ! empty( $held[ $site ] ),
			);
		}
		usort( $eligible, static fn ( array $a, array $b ): int => $b['count'] <=> $a['count'] );

		$job_list = array();
		if ( array() !== $jobs ) {
			$ids = array_keys( $jobs );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT job_id, id, type FROM %i WHERE job_id IN (" . implode( ',', array_fill( 0, max( 1, count( $ids ) ), '%s' ) ) . ')',array_merge( array( $wpdb->prefix . 'svmp_jobs' ), $ids )), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, unique job_id.
				$job_list[] = array(
					'job_id' => (string) $row['job_id'],
					'number' => (int) $row['id'],
					'type'   => (string) $row['type'],
					'count'  => $jobs[ (string) $row['job_id'] ],
				);
			}
			usort( $job_list, static fn ( array $a, array $b ): int => $b['number'] <=> $a['number'] );
		}

		$cat_list = array();
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $cats[ $key ] ) ) {
				$cat_list[] = array(
					'id'    => $key,
					'label' => $label,
					'count' => $cats[ $key ],
				);
			}
		}
		usort( $cat_list, static fn ( array $a, array $b ): int => $b['count'] <=> $a['count'] );
		$dest_list = array();
		foreach ( $dests as $site => $n ) {
			$dest_list[] = array(
				'site_id' => $site,
				'name'    => $names[ $site ] ?? $site,
				'count'   => $n,
			);
		}

		$recovered = $this->recoveredToday();
		return array(
			'items'      => $items,
			'shown'      => count( $items ),
			'matching'   => $matching,
			'total'      => $total,
			'websites'   => count( $sites ),
			'counts'     => array( 'all' => $total ) + $kinds,
			'categories' => $cat_list,
			'jobs'       => $job_list,
			'live'       => $live,
			'dests'      => $dest_list,
			'summary'    => array(
				'retrying'         => $retry,
				'retrying_partial' => $media,
				'needs_admin'      => $admin,
				'partial'          => $kinds['part'],
				'recovered_today'  => $recovered['auto'],
				'recovered_pct'    => $recovered['auto'] + $recovered['manual'] > 0 ? (int) round( 100 * $recovered['auto'] / ( $recovered['auto'] + $recovered['manual'] ) ) : null,
				'max_attempts'     => Backoff::DEFAULT_MAX,
				'horizon_s'        => Backoff::horizon( Backoff::DEFAULT_MAX ),
			),
			'eligible'   => array(
				'total' => $retry,
				'sites' => $eligible,
			),
		);
	}

	/**
	 * One change with everything the detail panel and the log show.
	 *
	 * @param string $delivery_id Delivery.
	 * @return array<string, mixed>|null
	 */
	public function detail( string $delivery_id ): ?array {
		global $wpdb;
		$d = $wpdb->get_row( $wpdb->prepare( "SELECT d.*, e.source_site, e.source_id, e.origin, e.changed_fields, e.stock_delta, e.stock_set, e.actor_order_id FROM %i d LEFT JOIN %i e ON e.event_id = d.event_id WHERE d.delivery_id = %s",$wpdb->prefix . 'svmp_deliveries',$wpdb->prefix . 'svmp_events', $delivery_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables, unique keys.
		if ( ! is_array( $d ) ) {
			return null;
		}
		$item = $this->decorate( array( $d ) )[0];
		$site = $this->sites()[ (string) $d['site_id'] ] ?? array();
		$src  = $this->sites()[ (string) $d['source_site'] ] ?? array();

		$attempts = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, batch_ref, item_count, attempt_no, started_at, duration_ms, http_status, outcome, error_code, error_message, response_excerpt FROM %i WHERE delivery_id = %s ORDER BY id DESC LIMIT 40",$wpdb->prefix . 'svmp_attempts', $delivery_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, delivery_attempt index.
		$by_no    = array();
		$request  = null;
		$record   = null;
		foreach ( $attempts as $a ) {
			$no       = (int) $a['attempt_no'];
			$item_row = 0 === (int) $a['item_count'];
			if ( $item_row && null === $record ) {
				$record = $a;
			}
			if ( ! $item_row && null === $request ) {
				$request = $a;
			}
			// Per attempt, the item's own record (with its error) wins over the request row.
			if ( ! isset( $by_no[ $no ] ) || ( $item_row && '' !== (string) $a['error_code'] ) ) {
				$by_no[ $no ] = $a;
			}
		}
		if ( null === $request && null !== $record && '' !== (string) $record['batch_ref'] ) {
			$batch   = $wpdb->get_row( $wpdb->prepare( "SELECT id, batch_ref, item_count, attempt_no, started_at, duration_ms, http_status, outcome, error_code, error_message, response_excerpt FROM %i WHERE batch_ref = %s AND delivery_id = '' LIMIT 1",$wpdb->prefix . 'svmp_attempts', $record['batch_ref'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, batch_ref index.
			$request = is_array( $batch ) ? $batch : null;
		}
		$history = array();
		foreach ( $by_no as $no => $a ) {
			$history[] = array(
				'n'       => $no,
				'outcome' => self::outcome( $a ),
				'at'      => self::iso( $a['started_at'] ),
				'ms'      => (int) $a['duration_ms'],
				'http'    => (int) $a['http_status'],
				'code'    => (string) $a['error_code'],
				'message' => (string) $a['error_message'],
			);
		}
		usort( $history, static fn ( array $a, array $b ): int => $b['n'] <=> $a['n'] );

		$pl        = self::productGid( $d );
		$copy      = $wpdb->get_row( $wpdb->prepare( "SELECT local_id, last_synced_at FROM %i WHERE gpid = %s AND site_id = %s",$wpdb->prefix . 'svmp_map', $d['gpid'], $d['site_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, unique gpid_site.
		$source_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM %i WHERE gpid = %s AND role = 'source' LIMIT 1",$wpdb->prefix . 'svmp_map', $pl ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_site index.
		$edit      = $source_id > 0 && '' !== (string) ( $src['url'] ?? '' ) ? trailingslashit( (string) $src['url'] ) . 'wp-admin/post.php?post=' . $source_id . '&action=edit' : '';
		$held      = 'held' === $d['status'] ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE site_id = %s AND status IN ('held','pending','retry_scheduled')",$wpdb->prefix . 'svmp_deliveries', $d['site_id'] ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
		$holder    = 1 === preg_match( '/\(product #(\d+)\)/', (string) $d['last_error_message'], $m ) ? (int) $m[1] : 0;
		$advice    = FailureAdvice::advise(
			$d,
			array(
				'source'      => $item['source_name'],
				'destination' => $item['dest_name'],
				'sku'         => $item['sku'],
				'held'        => $held,
				'source_edit' => $edit,
			)
		);
		if ( isset( $advice['fix']['action'] ) && 'link' === $advice['fix']['action'] && $holder <= 0 ) {
			// Without the holder's ID the store has to be asked again: a retry reports it.
			$advice['fix'] = null;
		}

		return $item + array(
			'kind'           => FailureAdvice::kind( $d ),
			'category'       => FailureAdvice::category( (string) $d['last_error_code'] ),
			'category_label' => FailureAdvice::categories()[ FailureAdvice::category( (string) $d['last_error_code'] ) ] ?? '',
			'advice'         => $advice,
			'holder_id'      => $holder,
			'source_url'     => (string) ( $src['url'] ?? '' ),
			'source_edit'    => $edit,
			'dest_url'       => (string) ( $site['url'] ?? '' ),
			'last_ok_at'     => is_array( $copy ) ? self::iso( $copy['last_synced_at'] ) : null,
			'linked'         => is_array( $copy ),
			'history'        => $history,
			'first_sent_at'  => self::iso( $d['first_sent_at'] ),
			'completed_at'   => self::iso( $d['completed_at'] ),
			'diagnostics'    => FailureAdvice::diagnostics( $d, $request, $record, (string) ( $site['rest_base'] ?? '' ), (string) ( $site['key_id'] ?? '' ) ),
		);
	}

	/**
	 * Decorated rows: names, types, sites, IDs, lane state, queue position, job and duration.
	 *
	 * @param list<array<string, mixed>> $rows Delivery rows joined with their event.
	 * @return list<array<string, mixed>>
	 */
	public function decorate( array $rows ): array {
		global $wpdb;
		if ( array() === $rows ) {
			return array();
		}
		$gids    = array();
		$product = array();
		foreach ( $rows as $d ) {
			$gids[]    = (string) $d['gpid'];
			$product[] = self::productGid( $d );
		}
		$names = ProductNames::lookup( array_merge( $gids, $product ) );

		$variable = array_values( array_unique( array_filter( $product, static fn ( string $g ): bool => 'variable' === ( $names[ $g ]['type'] ?? '' ) ) ) );
		$counts   = array();
		if ( array() !== $variable ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT parent_gpid, COUNT(*) n FROM %i WHERE parent_gpid IN (" . implode( ',', array_fill( 0, max( 1, count( $variable ) ), '%s' ) ) . ') GROUP BY parent_gpid',array_merge( array( $wpdb->prefix . 'svmp_product_state' ), $variable )), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, parent index.
				$counts[ (string) $row['parent_gpid'] ] = (int) $row['n'];
			}
		}

		$unique = array_values( array_unique( $gids ) );
		$copies = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT gpid, site_id, local_id FROM %i WHERE gpid IN (" . implode( ',', array_fill( 0, max( 1, count( $unique ) ), '%s' ) ) . ')',array_merge( array( $wpdb->prefix . 'svmp_map' ), $unique )), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, gpid_site index.
			$copies[ (string) $row['gpid'] . '|' . (string) $row['site_id'] ] = (int) $row['local_id'];
		}

		$job_ids = array_values( array_unique( array_filter( array_map( static fn ( array $d ): string => (string) ( $d['job_id'] ?? '' ), $rows ) ) ) );
		$jobs    = array();
		if ( array() !== $job_ids ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT job_id, id, type FROM %i WHERE job_id IN (" . implode( ',', array_fill( 0, max( 1, count( $job_ids ) ), '%s' ) ) . ')',array_merge( array( $wpdb->prefix . 'svmp_jobs' ), $job_ids )), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, unique job_id.
				$jobs[ (string) $row['job_id'] ] = array(
					'job_id' => (string) $row['job_id'],
					'number' => (int) $row['id'],
					'type'   => (string) $row['type'],
				);
			}
		}

		$dlv       = array_map( static fn ( array $d ): string => (string) $d['delivery_id'], $rows );
		$durations = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT delivery_id, duration_ms FROM %i WHERE delivery_id IN (" . implode( ',', array_fill( 0, max( 1, count( $dlv ) ), '%s' ) ) . ') AND item_count > 0 ORDER BY id',array_merge( array( $wpdb->prefix . 'svmp_attempts' ), $dlv )), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, delivery_attempt index.
			$durations[ (string) $row['delivery_id'] ] = (int) $row['duration_ms'];
		}

		$lanes = array();
		foreach ( $this->lanes->all() as $lane ) {
			$lanes[ (string) $lane['site_id'] ] = $lane;
		}
		foreach ( $rows as $d ) {
			// A website that has never been sent to has no lane row yet; get() creates it.
			$lanes[ (string) $d['site_id'] ] ??= $this->lanes->get( (string) $d['site_id'] );
		}
		$paused_all = null !== LaneRepository::pausedAll();
		$site_names = $this->names();

		$out = array();
		foreach ( $rows as $d ) {
			$gid    = (string) $d['gpid'];
			$pl     = self::productGid( $d );
			$site   = (string) $d['site_id'];
			$lane   = $lanes[ $site ] ?? null;
			$local  = (int) $d['result_local_id'] > 0 ? (int) $d['result_local_id'] : ( (int) $d['target_local_id'] > 0 ? (int) $d['target_local_id'] : ( $copies[ $gid . '|' . $site ] ?? 0 ) );
			$fields = json_decode( (string) ( $d['changed_fields'] ?? '' ), true );
			$name   = (string) ( $names[ $gid ]['name'] ?? '' );
			$out[]  = array(
				'delivery_id'     => (string) $d['delivery_id'],
				'event_id'        => (string) $d['event_id'],
				'gpid'            => $gid,
				'product_gpid'    => $pl,
				'is_variation'    => str_starts_with( $gid, 'gv_' ),
				'name'            => '' !== $name ? $name : (string) ( $names[ $pl ]['name'] ?? '' ),
				'sku'             => (string) ( $names[ $gid ]['sku'] ?? '' ),
				'product_type'    => (string) ( $names[ $pl ]['type'] ?? '' ),
				'variations'      => $counts[ $pl ] ?? null,
				'event_type'      => (string) $d['type'],
				'origin'          => (string) ( $d['origin'] ?? '' ),
				'reason'          => (string) $d['reason'],
				'changed_fields'  => is_array( $fields ) ? array_values( array_map( 'strval', $fields ) ) : array(),
				'stock_delta'     => null === ( $d['stock_delta'] ?? null ) ? null : (int) $d['stock_delta'],
				'stock_set'       => null === ( $d['stock_set'] ?? null ) ? null : (int) $d['stock_set'],
				'order_id'        => (int) ( $d['actor_order_id'] ?? 0 ),
				'phase'           => (string) $d['phase'],
				'media_total'     => (int) $d['media_total'],
				'media_done'      => (int) $d['media_done'],
				'source_site'     => (string) ( $d['source_site'] ?? '' ),
				'source_name'     => $site_names[ (string) ( $d['source_site'] ?? '' ) ] ?? (string) ( $d['source_site'] ?? '' ),
				'dest_site'       => $site,
				'dest_name'       => $site_names[ $site ] ?? $site,
				'source_id'       => (int) ( $d['source_id'] ?? 0 ),
				'local_id'        => $local,
				'status'          => (string) $d['status'],
				'attempts'        => (int) $d['attempts'],
				'max_attempts'    => (int) $d['max_attempts'],
				'next_attempt_at' => self::iso( $d['next_attempt_at'] ),
				'position'        => 'pending' === $d['status'] && null !== $lane && 'open' === $lane['state'] ? $this->position( $d ) : null,
				'lane'            => null === $lane ? null : array(
					'state'       => $paused_all && 'paused' === $lane['state'] ? 'paused' : (string) $lane['state'],
					'hold_reason' => (string) $lane['hold_reason'],
				),
				'created_at'      => self::iso( $d['created_at'] ),
				'updated_at'      => self::iso( $d['updated_at'] ),
				'duration_ms'     => in_array( (string) $d['status'], array( 'succeeded', 'partial' ), true ) ? ( $durations[ (string) $d['delivery_id'] ] ?? null ) : null,
				'error'           => '' === (string) $d['last_error_code'] && ! in_array( (string) $d['status'], array( 'excluded', 'awaiting_approval' ), true ) ? null : array(
					'code'    => (string) $d['last_error_code'],
					'http'    => (int) $d['last_http_status'],
					'message' => (string) $d['last_error_message'],
				),
				'job'             => $jobs[ (string) ( $d['job_id'] ?? '' ) ] ?? null,
			);
		}
		return $out;
	}

	/**
	 * Where, join and args shared by the counts and the page.
	 *
	 * @param array<string, mixed> $q Query.
	 * @return array{where: list<string>, args: list<mixed>, join: string, none: bool}
	 */
	private function filters( array $q ): array {
		global $wpdb;
		$where = array( '(d.is_final = 0 OR d.updated_at >= %s)' );
		$args  = array( gmdate( 'Y-m-d H:i:s', time() - self::WINDOW ) );
		$join  = '';
		$none  = false;
		foreach ( array(
			'dest'  => 'd.site_id',
			'event' => 'd.type',
		) as $key => $column ) {
			$value = sanitize_text_field( (string) ( $q[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$where[] = $column . ' = %s';
				$args[]  = $value;
			}
		}
		$source = sanitize_text_field( (string) ( $q['source'] ?? '' ) );
		if ( '' !== $source ) {
			$where[] = 'e.source_site = %s';
			$args[]  = $source;
		}
		$ptype = sanitize_key( (string) ( $q['ptype'] ?? '' ) );
		if ( in_array( $ptype, self::PRODUCT_TYPES, true ) ) {
			$join    = self::stateJoin( $join );
			$where[] = 'ps.product_type = %s';
			$args[]  = $ptype;
		}

		$s = trim( ltrim( trim( (string) ( $q['q'] ?? '' ) ), '#' ) );
		if ( '' !== $s ) {
			if ( 1 === preg_match( '/^(dlv|evt)_([0-9a-z]{2,26})$/i', $s, $m ) ) {
				$where[] = ( 'dlv' === strtolower( $m[1] ) ? 'd.delivery_id' : 'd.event_id' ) . ' LIKE %s';
				$args[]  = strtolower( $m[1] ) . '_' . $wpdb->esc_like( strtoupper( $m[2] ) ) . '%';
			} elseif ( 1 === preg_match( '/^(g[pv])_([0-9a-z]{2,26})$/i', $s, $m ) ) {
				// A product's full ID also brings its variations' changes.
				$where[] = 26 === strlen( $m[2] ) && 'gp' === strtolower( $m[1] ) ? '(d.gpid LIKE %s OR d.ordering_gpid = %s)' : 'd.gpid LIKE %s';
				$args[]  = strtolower( $m[1] ) . '_' . $wpdb->esc_like( strtoupper( $m[2] ) ) . '%';
				if ( 26 === strlen( $m[2] ) && 'gp' === strtolower( $m[1] ) ) {
					$args[] = 'gp_' . strtoupper( $m[2] );
				}
			} else {
				$gids  = $this->matching( $s );
				$parts = array();
				if ( array() !== $gids ) {
					$parts[] = 'd.gpid IN (' . self::marks( $gids ) . ')';
					$args    = array_merge( $args, $gids );
				}
				if ( ctype_digit( $s ) ) {
					$parts[] = '(e.source_id = %d OR d.result_local_id = %d OR d.target_local_id = %d)';
					$args    = array_merge( $args, array( (int) $s, (int) $s, (int) $s ) );
				}
				if ( array() === $parts ) {
					$none = true;
				} else {
					$where[] = '(' . implode( ' OR ', $parts ) . ')';
				}
			}
		}
		return array(
			'where' => $where,
			'args'  => $args,
			'join'  => $join,
			'none'  => $none,
		);
	}

	/**
	 * Rows per status tab under the filters.
	 *
	 * @param array{where: list<string>, args: list<mixed>, join: string, none: bool} $filter Filters.
	 * @return array<string, int>
	 */
	private function counts( array $filter ): array {
		global $wpdb;
		$out = array_fill_keys( array_keys( self::TABS ), 0 );
		if ( $filter['none'] ) {
			return $out;
		}
		$sql  = 'SELECT d.status, COUNT(*) n FROM %i d LEFT JOIN %i e ON e.event_id = d.event_id LEFT JOIN %i ps ON ps.gpid = IF(d.ordering_gpid <> %s, d.ordering_gpid, d.gpid) WHERE ' . implode( ' AND ', $filter['where'] ) . ' GROUP BY d.status';
		$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $wpdb->prefix . 'svmp_deliveries', $wpdb->prefix . 'svmp_events', $wpdb->prefix . 'svmp_product_state', '' ), $filter['args'] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; WHERE placeholders built in filters().
		foreach ( $rows as $row ) {
			foreach ( self::TABS as $tab => $statuses ) {
				if ( in_array( (string) $row['status'], $statuses, true ) ) {
					$out[ $tab ] += (int) $row['n'];
				}
			}
		}
		return $out;
	}

	/**
	 * Products and variations whose name or SKU matches a search (a product brings its variations).
	 *
	 * @param string $s Search text.
	 * @return list<string>
	 */
	private function matching( string $s ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_product_state';
		$found = (array) $wpdb->get_col( $wpdb->prepare( "SELECT gpid FROM %i WHERE title LIKE %s OR sku LIKE %s LIMIT 500",$table, '%' . $wpdb->esc_like( $s ) . '%', $wpdb->esc_like( $s ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$found = array_values( array_map( 'strval', $found ) );
		$roots = array_values( array_filter( $found, static fn ( string $g ): bool => str_starts_with( $g, 'gp_' ) ) );
		if ( array() !== $roots ) {
			$kids  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT gpid FROM %i WHERE parent_gpid IN (" . implode( ',', array_fill( 0, max( 1, count( $roots ) ), '%s' ) ) . ') LIMIT %d',array_merge( array( $table ), array_merge( $roots, array( self::MAX_MATCHES ) ) )) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Plugin table, parent index.
			$found = array_merge( $found, array_map( 'strval', $kids ) );
		}
		return array_slice( array_values( array_unique( $found ) ), 0, self::MAX_MATCHES );
	}

	/**
	 * Place in the lane for a pending delivery (1 = next).
	 *
	 * @param array<string, mixed> $d Delivery.
	 */
	private function position( array $d ): int {
		global $wpdb;
		return 1 + (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE site_id = %s AND status = 'pending' AND ( priority < %d OR ( priority = %d AND ( created_at < %s OR ( created_at = %s AND id < %d ) ) ) )",$wpdb->prefix . 'svmp_deliveries', $d['site_id'], (int) $d['priority'], (int) $d['priority'], $d['created_at'], $d['created_at'], (int) $d['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
	}

	/**
	 * Today's recoveries: automatic ones (a retry succeeded) and admin retries.
	 *
	 * @return array{auto: int, manual: int}
	 */
	private function recoveredToday(): array {
		global $wpdb;
		$midnight = ( new \DateTimeImmutable( 'today', wp_timezone() ) )->getTimestamp();
		$auto     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT SUM(count_value) FROM %i WHERE metric = 'deliveries_recovered' AND bucket_start >= %s",$wpdb->prefix . 'svmp_metrics_hourly', gmdate( 'Y-m-d H:00:00', $midnight ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, metric_bucket index.
		$manual   = 0;
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT context FROM %i WHERE action = 'delivery.retry' AND occurred_at >= %s ORDER BY id DESC LIMIT 500",$wpdb->prefix . 'svmp_audit_log', gmdate( 'Y-m-d H:i:s', $midnight ) ) ) as $context ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, occurred_at index.
			$ctx     = json_decode( (string) $context, true );
			$manual += is_array( $ctx ) ? count( (array) ( $ctx['delivery_ids'] ?? array() ) ) : 0;
		}
		return array(
			'auto'   => $auto,
			'manual' => $manual,
		);
	}

	/**
	 * Site rows by ID (the Hub's own shop under its blog name).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function sites(): array {
		if ( null !== $this->site_rows ) {
			return $this->site_rows;
		}
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, name, url, rest_base, status, key_id, is_self FROM %i ORDER BY is_self DESC, name",$wpdb->prefix . 'svmp_sites'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, one row per site.
			$self                            = (int) $row['is_self'];
			$out[ (string) $row['site_id'] ] = array(
				'name'      => $self ? (string) get_bloginfo( 'name' ) : ( '' !== (string) $row['name'] ? (string) $row['name'] : (string) $row['url'] ),
				'url'       => $self ? home_url( '/' ) : (string) $row['url'],
				'rest_base' => (string) $row['rest_base'],
				'status'    => (string) $row['status'],
				'key_id'    => (string) $row['key_id'],
			);
		}
		$this->site_rows = $out;
		return $out;
	}

	/**
	 * Website names by ID.
	 *
	 * @return array<string, string>
	 */
	public function names(): array {
		return array_map( static fn ( array $s ): string => (string) $s['name'], $this->sites() );
	}

	/**
	 * Open failures (a partially applied change only until something newer for that copy exists).
	 */
	private static function openFailure(): string {
		global $wpdb;
		$inner = $wpdb->prepare( '%i', $wpdb->prefix . 'svmp_deliveries' );
		return '(d.status IN (\'retry_scheduled\',\'needs_admin\',\'held\') OR (d.status = \'partial\' AND d.updated_at >= %s AND NOT EXISTS (SELECT 1 FROM ' . $inner . ' n WHERE n.gpid = d.gpid AND n.site_id = d.site_id AND n.id > d.id)))';
	}

	/**
	 * The product a delivery belongs to (the parent for a variation).
	 *
	 * @param array<string, mixed> $d Delivery.
	 */
	private static function productGid( array $d ): string {
		$ordering = (string) ( $d['ordering_gpid'] ?? '' );
		return '' !== $ordering ? $ordering : (string) $d['gpid'];
	}

	/**
	 * The product-level state join (once).
	 *
	 * @param string $join Joins so far.
	 */
	private static function stateJoin( string $join ): string {
		global $wpdb;
		$ps = $wpdb->prepare( '%i', $wpdb->prefix . 'svmp_product_state' );
		return str_contains( $join, ' ps ' ) ? $join : $join . ' LEFT JOIN ' . $ps . ' ps ON ps.gpid = IF(d.ordering_gpid <> \'\', d.ordering_gpid, d.gpid)';
	}

	/**
	 * What an attempt row says happened.
	 *
	 * @param array<string, mixed> $a Attempt row.
	 */
	private static function outcome( array $a ): string {
		$outcome = (string) $a['outcome'];
		if ( 'ok' === $outcome ) {
			return 'ok';
		}
		if ( 'partial' === $outcome ) {
			return 'partial';
		}
		if ( 'not_sent' === $outcome ) {
			return 'not_sent';
		}
		return 429 === (int) $a['http_status'] ? 'rate' : 'failed';
	}

	/**
	 * Placeholders for a list.
	 *
	 * @param mixed[] $values Values.
	 */
	private static function marks( array $values ): string {
		return implode( ',', array_fill( 0, max( 1, count( $values ) ), is_int( $values[0] ?? null ) ? '%d' : '%s' ) );
	}

	/**
	 * MySQL datetime (UTC) to ISO 8601.
	 *
	 * @param mixed $value Datetime or null.
	 */
	private static function iso( $value ): ?string {
		return empty( $value ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $value . ' UTC' ) );
	}
}
