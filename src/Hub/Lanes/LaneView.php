<?php
/**
 * Lane object of the admin API and CLI (api-specification §7.10).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Apply\LoadHint;

/**
 * Turns a lane row (plus its site's circuit state) into the documented shape. Backlog counts
 * group the lane's open deliveries (bounded by the backlog) and are cached for 30 seconds.
 */
final class LaneView {

	/**
	 * The lane object.
	 *
	 * @param array<string, mixed> $lane Lane (LaneRepository::decode()).
	 * @return array<string, mixed>
	 */
	public static function of( array $lane ): array {
		global $wpdb;
		$site    = (string) $lane['site_id'];
		$circuit = $wpdb->get_row( $wpdb->prepare( "SELECT circuit_state, consecutive_failures FROM %i WHERE site_id = %s",$wpdb->prefix . 'svmp_sites', $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$window  = (array) ( $lane['window'] ?? array() );
		$ms      = array_map( 'intval', (array) ( $window['ms'] ?? array() ) );
		sort( $ms );
		$windows = json_decode( (string) ( $lane['windows_json'] ?? '' ), true );
		$probe   = (int) ( $window['probe_at'] ?? 0 );
		$held    = 'held' === $lane['state'];

		return array(
			'site_id'         => $site,
			'state'           => (string) $lane['state'],
			'hold_reason'     => '' === (string) $lane['hold_reason'] ? null : (string) $lane['hold_reason'],
			'preset'          => (string) $lane['preset'],
			'max_concurrency' => (int) $lane['max_concurrency'],
			'max_batch'       => (int) $lane['max_batch'],
			'rpm_limit'       => (int) $lane['rpm_limit'],
			'current'         => array(
				'concurrency'    => (int) $lane['concurrency'],
				'batch_size'     => (int) $lane['batch_size'],
				'latency_p50_ms' => array() === $ms ? 0 : $ms[ intdiv( count( $ms ) - 1, 2 ) ],
				'latency_p95_ms' => (int) $lane['latency_p95_ms'],
				'error_rate'     => round( (float) $lane['error_rate'], 4 ),
				'backoff_until'  => (int) $lane['backoff_until'] > time() ? gmdate( 'Y-m-d\TH:i:s\Z', (int) $lane['backoff_until'] ) : null,
				'last_load'      => LoadHint::parse( (string) $lane['last_load_hint'] ),
			),
			'queue'           => self::queue( $site ),
			'windows'         => is_array( $windows ) ? $windows : array(),
			'lease'           => array(
				'owner' => '' === (string) $lane['lease_owner'] ? null : (string) $lane['lease_owner'],
				'until' => empty( $lane['lease_until'] ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $lane['lease_until'] . ' UTC' ) ),
			),
			'circuit'         => array(
				'state'         => (string) ( $circuit['circuit_state'] ?? 'closed' ),
				'failures'      => (int) ( $circuit['consecutive_failures'] ?? 0 ),
				'next_probe_at' => $held ? gmdate( 'Y-m-d\TH:i:s\Z', max( time(), $probe + LaneHealth::settings( $site )['probe_s'] ) ) : null,
			),
		);
	}

	/**
	 * Open deliveries per class and in flight.
	 *
	 * @param string $site Destination.
	 * @return array{realtime: int, bulk: int, media: int, reconcile: int, processing: int}
	 */
	public static function queue( string $site ): array {
		$cached = get_transient( 'svmp_lane_queue_' . $site );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, priority, phase, COUNT(*) AS n FROM %i WHERE site_id = %s AND status IN ('pending','retry_scheduled','processing','held') GROUP BY status, priority, phase",$wpdb->prefix . 'svmp_deliveries', $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index, bounded by the backlog.
		$out  = array(
			'realtime'   => 0,
			'bulk'       => 0,
			'media'      => 0,
			'reconcile'  => 0,
			'processing' => 0,
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( 'processing' === $row['status'] ) {
				$out['processing'] += (int) $row['n'];
				continue;
			}
			$out[ LaneScheduler::classOf( $row ) ] += (int) $row['n'];
		}
		set_transient( 'svmp_lane_queue_' . $site, $out, 30 );
		return $out;
	}
}
