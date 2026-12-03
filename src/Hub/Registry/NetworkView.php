<?php
/**
 * The connected websites as the Websites, Health and Performance screens show them (ui-spec §5.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Apply\LoadHint;
use Svmpforge\ProductSync\Core\Environment;
use Svmpforge\ProductSync\Core\RunnerHeartbeat;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Hub\Lanes\LaneView;
use Svmpforge\ProductSync\Hub\Lanes\Preset;

/**
 * Grouped queries over sites, lanes, copies, deliveries, attempts and hourly metrics; one query
 * per kind of figure, whatever the number of websites.
 */
final class NetworkView {

	/** Time windows of the Health screen, in seconds. */
	public const WINDOWS = array(
		'15m' => 900,
		'1h'  => 3600,
		'24h' => 86400,
	);

	/**
	 * Constructor.
	 *
	 * @param SiteRegistry   $sites Sites.
	 * @param LaneRepository $lanes Lanes.
	 */
	public function __construct( private readonly SiteRegistry $sites, private readonly LaneRepository $lanes ) {
	}

	/**
	 * Websites screen: this Hub and every connected website with its figures.
	 *
	 * @return array{hub: array<string, mixed>, sites: list<array<string, mixed>>}
	 */
	public function websites(): array {
		global $wpdb;
		$rows    = $this->rows();
		$primary = $this->grouped( $wpdb->prefix . 'svmp_map', "role = 'source' AND kind = 'product'" );
		$copies  = $this->grouped( $wpdb->prefix . 'svmp_map', "role = 'copy' AND kind = 'product'" );
		$pending = $this->grouped( $wpdb->prefix . 'svmp_deliveries', "status IN ('pending','retry_scheduled','held','processing')" );
		$failed  = $this->grouped( $wpdb->prefix . 'svmp_deliveries', "status IN ('retry_scheduled','needs_admin','held')" );
		$held    = $this->grouped( $wpdb->prefix . 'svmp_deliveries', "status IN ('pending','retry_scheduled','held')" );
		$hours   = $this->hourly();
		$sends   = array();
		$gets    = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT source_site, destination_site FROM %i WHERE status = 'active'",$wpdb->prefix . 'svmp_relationships'), ARRAY_A ) as $rel ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, a few rows.
			$sends[ (string) $rel['source_site'] ]     = true;
			$gets[ (string) $rel['destination_site'] ] = true;
		}

		$out  = array();
		$self = null;
		foreach ( $rows as $id => $row ) {
			if ( (int) $row['is_self'] ) {
				$self = $row;
				continue;
			}
			if ( 'revoked' === $row['status'] ) {
				continue;
			}
			$lane    = $this->lanes->get( $id );
			$m       = $hours[ $id ] ?? array();
			$good    = array_sum( array_column( $m, 'succeeded' ) );
			$bad     = array_sum( array_column( $m, 'failed' ) );
			$version = (string) $row['plugin_version'];
			$out[]   = $this->common( $row, $lane ) + array(
				'primary'   => $primary[ $id ] ?? 0,
				'copies'    => $copies[ $id ] ?? 0,
				'pending'   => $pending[ $id ] ?? 0,
				'failed'    => $failed[ $id ] ?? 0,
				'held'      => $held[ $id ] ?? 0,
				'success'   => $good + $bad > 0 ? round( 100 * $good / ( $good + $bad ), 1 ) : null,
				'buckets'   => $this->buckets( $m, $row, $lane ),
				'direction' => isset( $sends[ $id ] ) && isset( $gets[ $id ] ) ? 'both' : ( isset( $sends[ $id ] ) ? 'sends' : ( isset( $gets[ $id ] ) ? 'receives' : 'none' ) ),
				'outdated'  => '' !== $version && defined( 'SVMP_VERSION' ) && version_compare( $version, (string) SVMP_VERSION, '<' ),
				'paired_at' => self::iso( $row['paired_at'] ),
			);
		}

		$env = Environment::facts();
		return array(
			'hub'   => array(
				'site_id'    => null === $self ? '' : (string) $self['site_id'],
				'name'       => (string) get_bloginfo( 'name' ),
				'url'        => home_url( '/' ),
				'wp'         => $env['wp'],
				'wc'         => $env['wc'],
				'php'        => $env['php'],
				'version'    => defined( 'SVMP_VERSION' ) ? (string) SVMP_VERSION : 'dev',
				'runner'     => RunnerHeartbeat::state(),
				'self_store' => null !== $self,
				'primary'    => null === $self ? 0 : ( $primary[ (string) $self['site_id'] ] ?? 0 ),
				'copies'     => null === $self ? 0 : ( $copies[ (string) $self['site_id'] ] ?? 0 ),
			),
			'sites' => $out,
		);
	}

	/**
	 * Health screen: how each store answers, what it can take now and what waits for it.
	 *
	 * @param string $window `15m`, `1h` or `24h`.
	 * @return list<array<string, mixed>>
	 */
	public function health( string $window ): array {
		global $wpdb;
		$span = self::WINDOWS[ $window ] ?? 900;
		$from = time() - $span;
		$out  = array();
		foreach ( $this->rows() as $id => $row ) {
			if ( ! in_array( (string) $row['status'], array( 'active', 'offline', 'paused' ), true ) ) {
				continue;
			}
			$lane  = $this->lanes->get( $id );
			$view  = LaneView::of( $lane );
			$reqs  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT started_at, duration_ms, http_status, outcome FROM %i WHERE site_id = %s AND item_count > 0 AND is_probe = 0 AND started_at >= %s ORDER BY id DESC LIMIT 5000",$wpdb->prefix . 'svmp_attempts', $id, gmdate( 'Y-m-d H:i:s', $from ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_started index.
			$probe = $wpdb->get_row( $wpdb->prepare( "SELECT started_at, outcome, http_status FROM %i WHERE site_id = %s AND is_probe = 1 ORDER BY id DESC LIMIT 1",$wpdb->prefix . 'svmp_attempts', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_started index.
			$ms    = array();
			$codes = array();
			$errs  = 0;
			$spark = array_fill( 0, 15, null );
			foreach ( $reqs as $r ) {
				// Requests that got no answer have no response time; they count as errors only.
				$answered = (int) $r['http_status'] > 0;
				$failed   = 'ok' !== $r['outcome'] && 'incomplete' !== $r['outcome'];
				if ( $answered ) {
					$ms[] = (int) $r['duration_ms'];
				}
				if ( $failed ) {
					++$errs;
					$codes[ (int) $r['http_status'] ] = ( $codes[ (int) $r['http_status'] ] ?? 0 ) + 1;
				}
				$slot           = min( 14, max( 0, (int) floor( ( (int) strtotime( $r['started_at'] . ' UTC' ) - $from ) / ( $span / 15 ) ) ) );
				$prev           = $spark[ $slot ] ?? array(
					'ms'  => 0,
					'err' => false,
				);
				$spark[ $slot ] = array(
					'ms'  => max( $prev['ms'], $answered ? (int) $r['duration_ms'] : 0 ),
					'err' => $prev['err'] || $failed,
				);
			}
			sort( $ms );
			arsort( $codes );
			$env   = $this->sites->env( $id );
			$queue = (array) $view['queue'];
			$out[] = $this->common( $row, $lane ) + array(
				'requests'   => count( $reqs ),
				'p50_ms'     => array() === $ms ? null : $ms[ intdiv( count( $ms ) - 1, 2 ) ],
				'p95_ms'     => array() === $ms ? null : $ms[ (int) floor( ( count( $ms ) - 1 ) * 0.95 ) ],
				'errors'     => $errs,
				'codes'      => array_map(
					static fn ( int $http, int $n ): array => array(
						'http' => $http,
						'n'    => $n,
					),
					array_keys( array_slice( $codes, 0, 2, true ) ),
					array_values( array_slice( $codes, 0, 2, true ) )
				),
				'capacity'   => array(
					'batch'           => (int) $lane['batch_size'],
					'concurrency'     => (int) $lane['concurrency'],
					'max_batch'       => (int) $lane['max_batch'],
					'max_concurrency' => (int) $lane['max_concurrency'],
					'rpm'             => (int) $lane['rpm_limit'],
				),
				'load'       => LoadHint::parse( (string) $lane['last_load_hint'] ),
				'load_raw'   => (string) $lane['last_load_hint'],
				'backlog'    => array(
					'live'      => (int) ( $queue['realtime'] ?? 0 ),
					'bulk'      => (int) ( $queue['bulk'] ?? 0 ) + (int) ( $queue['media'] ?? 0 ),
					'reconcile' => (int) ( $queue['reconcile'] ?? 0 ),
					'running'   => (int) ( $queue['processing'] ?? 0 ),
				),
				'spark'      => $spark,
				'circuit'    => (array) $view['circuit'],
				'breaker'    => LaneHealth::settings( $id ),
				'probe'      => is_array( $probe ) ? array(
					'at' => self::iso( $probe['started_at'] ),
					'ok' => 'ok' === $probe['outcome'],
				) : null,
				'change'     => $this->change( $lane ),
				'clock_skew' => isset( $env['clock_skew'] ) ? (int) $env['clock_skew'] : null,
				'php'        => (string) ( $env['php'] ?? '' ),
				'hpos'       => $env['hpos'] ?? null,
			);
		}
		return $out;
	}

	/**
	 * Performance screen: each store's limits and the speed the adaptive control uses now.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function limits(): array {
		$out = array();
		foreach ( $this->rows() as $id => $row ) {
			if ( ! in_array( (string) $row['status'], array( 'active', 'offline', 'paused' ), true ) ) {
				continue;
			}
			$lane    = $this->lanes->get( $id );
			$windows = json_decode( (string) ( $lane['windows_json'] ?? '' ), true );
			$out[]   = $this->common( $row, $lane ) + array(
				'preset'          => Preset::valid( (string) $lane['preset'] ) ? (string) $lane['preset'] : 'custom',
				'batch_size'      => (int) $lane['batch_size'],
				'max_batch'       => (int) $lane['max_batch'],
				'concurrency'     => (int) $lane['concurrency'],
				'max_concurrency' => (int) $lane['max_concurrency'],
				'rpm_limit'       => (int) $lane['rpm_limit'],
				'windows'         => is_array( $windows ) ? array_values( $windows ) : array(),
				'change'          => $this->change( $lane ),
			);
		}
		return $out;
	}

	/**
	 * Fields every screen uses: identity, status, lane state and what went wrong last.
	 *
	 * @param array<string, mixed> $row  Site row.
	 * @param array<string, mixed> $lane Lane.
	 * @return array<string, mixed>
	 */
	private function common( array $row, array $lane ): array {
		global $wpdb;
		$id    = (string) $row['site_id'];
		$state = (string) $lane['state'];
		$error = null;
		if ( 'held' === $state || 'offline' === $row['status'] || 'open' === $row['circuit_state'] ) {
			$error = $wpdb->get_row( $wpdb->prepare( "SELECT last_error_code code, last_http_status http, last_error_message message FROM %i WHERE site_id = %s AND last_error_code <> '' AND status IN ('held','retry_scheduled','needs_admin') ORDER BY updated_at DESC LIMIT 1",$wpdb->prefix . 'svmp_deliveries', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
		}
		$env = $this->sites->env( $id );
		return array(
			'site_id'           => $id,
			'name'              => '' !== (string) $row['name'] ? (string) $row['name'] : (string) $row['host'],
			'url'               => (string) $row['url'],
			'host'              => (string) $row['host'],
			'status'            => (string) $row['status'],
			'identity_state'    => (string) $row['identity_state'],
			'circuit_state'     => (string) $row['circuit_state'],
			'lane_state'        => $state,
			'hold_reason'       => (string) $lane['hold_reason'],
			'backoff'           => (int) $lane['backoff_until'] > time(),
			'slowed'            => (int) $lane['batch_size'] < (int) $lane['max_batch'] || (int) $lane['concurrency'] < (int) $lane['max_concurrency'],
			'plugin_version'    => (string) $row['plugin_version'],
			'wp_version'        => (string) $row['wp_version'],
			'wc_version'        => (string) $row['wc_version'],
			'php'               => (string) ( $env['php'] ?? '' ),
			'runner_state'      => (string) $row['runner_state'],
			'last_heartbeat_at' => self::iso( $row['last_heartbeat_at'] ),
			'last_contact_at'   => self::iso( $row['last_contact_at'] ),
			'last_success_at'   => self::iso( $row['last_success_at'] ),
			'down_since'        => null === LaneHealth::downSince( $row ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) LaneHealth::downSince( $row ) ),
			'last_error_code'   => is_array( $error ) ? (string) $error['code'] : '',
			'last_http_status'  => is_array( $error ) ? (int) $error['http'] : 0,
			'last_error'        => is_array( $error ) ? (string) $error['message'] : '',
			'refusal'           => is_array( $error ) && null !== ErrorCode::fromAny( (string) $error['code'] ) && str_starts_with( substr( (string) $error['code'], -4 ), '2' ),
		);
	}

	/**
	 * The latest automatic speed change of a lane (none older than a day).
	 *
	 * @param array<string, mixed> $lane Lane.
	 * @return array<string, mixed>|null
	 */
	private function change( array $lane ): ?array {
		$chg = $lane['window']['chg'] ?? null;
		if ( ! is_array( $chg ) || (int) ( $chg['at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
			return null;
		}
		return array(
			'at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) $chg['at'] ),
			'from' => array_map( 'intval', (array) ( $chg['from'] ?? array() ) ),
			'to'   => array_map( 'intval', (array) ( $chg['to'] ?? array() ) ),
			'http' => (int) ( $chg['http'] ?? 0 ),
			'mem'  => isset( $chg['mem'] ) ? (int) $chg['mem'] : null,
			'why'  => (string) ( $chg['why'] ?? '' ),
		);
	}

	/**
	 * 24 hourly buckets for a website's health strip, oldest first.
	 *
	 * @param array<int, array<string, int>> $hours Metrics by hour (Unix time of the hour).
	 * @param array<string, mixed>           $row   Site row.
	 * @param array<string, mixed>           $lane  Lane.
	 * @return list<array<string, mixed>>
	 */
	private function buckets( array $hours, array $row, array $lane ): array {
		$out       = array();
		$this_hour = (int) ( floor( time() / HOUR_IN_SECONDS ) * HOUR_IN_SECONDS );
		for ( $i = 23; $i >= 0; $i-- ) {
			$t    = $this_hour - $i * HOUR_IN_SECONDS;
			$m    = $hours[ $t ] ?? array();
			$good = (int) ( $m['succeeded'] ?? 0 );
			$bad  = (int) ( $m['failed'] ?? 0 );
			if ( 0 === $i && 'paused' === $lane['state'] ) {
				$health = 'paused';
			} elseif ( 0 === $i && ( 'offline' === $row['status'] || 'held' === $lane['state'] ) ) {
				$health = 'failing';
			} elseif ( $bad > 0 && 0 === $good ) {
				$health = 'failing';
			} elseif ( $bad > 0 ) {
				$health = 'degraded';
			} elseif ( $good > 0 || (int) ( $m['heartbeats'] ?? 0 ) > 0 ) {
				$health = 'ok';
			} else {
				$health = 'quiet';
			}
			$out[] = array(
				't'         => gmdate( 'Y-m-d\TH:i:s\Z', $t ),
				'health'    => $health,
				'succeeded' => $good,
				'failed'    => $bad,
			);
		}
		return $out;
	}

	/**
	 * Hourly delivery outcomes and heartbeats per website over the last 24 hours.
	 *
	 * @return array<string, array<int, array<string, int>>>
	 */
	private function hourly(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, bucket_start, metric, SUM(count_value) n FROM %i WHERE metric IN ('deliveries_succeeded','deliveries_needs_admin','deliveries_retried','heartbeats') AND bucket_start >= %s GROUP BY site_id, bucket_start, metric",$wpdb->prefix . 'svmp_metrics_hourly', gmdate( 'Y-m-d H:00:00', time() - 23 * HOUR_IN_SECONDS ) ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, metric_bucket index.
			$key = match ( (string) $r['metric'] ) {
				'deliveries_succeeded' => 'succeeded',
				'heartbeats'           => 'heartbeats',
				default                => 'failed',
			};
			$t = (int) strtotime( $r['bucket_start'] . ' UTC' );
			$out[ (string) $r['site_id'] ][ $t ][ $key ] = ( $out[ (string) $r['site_id'] ][ $t ][ $key ] ?? 0 ) + (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Site rows by ID (no secrets).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function rows(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, name, url, host, status, identity_state, is_self, circuit_state, circuit_opened_at, last_heartbeat_at, last_contact_at, last_success_at, last_probe_ok_at, runner_state, plugin_version, wp_version, wc_version, paired_at FROM %i ORDER BY name, id",$wpdb->prefix . 'svmp_sites'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, one row per site.
			$out[ (string) $row['site_id'] ] = $row;
		}
		return $out;
	}

	/**
	 * `k => n` from a grouped count query.
	 *
	 * @param string $table Plugin table.
	 * @param string $where Constant WHERE clause (no user input).
	 * @return array<string, int>
	 */
	private function grouped( string $table, string $where ): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT site_id k, COUNT(*) n FROM %i WHERE ' . $where . ' GROUP BY site_id', $table ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Constant WHERE on a plugin table.
			$out[ (string) $r['k'] ] = (int) $r['n'];
		}
		return $out;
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
