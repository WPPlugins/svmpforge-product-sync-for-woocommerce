<?php
/**
 * Hub watchdog (canonical spec §18.2, background-processing §4.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Lanes\LaneHealth;
use Svmpforge\ProductSync\Logging\Logger;

/**
 * Fixes state that a crashed or stopped worker left behind; it never sends deliveries itself.
 *
 * - Reaper: `processing` deliveries whose 5-minute lock expired go back to `pending`.
 * - Expired lane leases are cleared.
 * - Probes held lanes and quiet sites (offline detection), when probes are allowed.
 *
 * Runs from the recurring `svmp_watchdog` action, at the start of worker iterations, and on Hub
 * admin REST calls and heartbeat intake (without probes, so those requests make no outbound calls).
 * At most once a minute across all processes.
 */
final class Watchdog {

	public const HOOK = 'svmp_watchdog';

	public const OPTION = 'svmp_watchdog_at';

	public const INTERVAL = 60;

	/**
	 * Constructor.
	 *
	 * @param LaneHealth $health Probes.
	 * @param Clock      $clock  Time.
	 * @param Logger     $logger Log.
	 */
	public function __construct(
		private readonly LaneHealth $health,
		private readonly Clock $clock,
		private readonly Logger $logger
	) {
	}

	/**
	 * Run when the last run is older than a minute (atomic across processes).
	 *
	 * @param bool $probes Whether probes (outbound requests) may run.
	 * @return bool Whether it ran.
	 */
	public function runIfDue( bool $probes = true ): bool {
		global $wpdb;
		$now = $this->clock->now()->getTimestamp();
		add_option( self::OPTION, '0', '', false );
		$won = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",$wpdb->options, (string) $now, self::OPTION, $now - self::INTERVAL ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Atomic claim; the option cache is refreshed below.
		wp_cache_delete( self::OPTION, 'options' );
		if ( 1 !== $won ) {
			return false;
		}
		$this->run( $probes );
		return true;
	}

	/**
	 * One pass.
	 *
	 * @param bool $probes Whether probes may run.
	 * @return array{reaped: int, leases: int, probes: int}
	 */
	public function run( bool $probes = true ): array {
		global $wpdb;
		$now    = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$reaped = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', lock_token = '', locked_until = NULL, updated_at = %s WHERE status = 'processing' AND locked_until < %s",$wpdb->prefix . 'svmp_deliveries', $now, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status_updated index.
		$leases = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET lease_owner = '', lease_until = NULL WHERE lease_until < %s",$wpdb->prefix . 'svmp_lanes', $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lease_until index.
		if ( $reaped > 0 ) {
			$this->logger->warning( 'Deliveries stuck in sending were returned to the queue.', array( 'count' => $reaped ), 'sync' );
		}
		if ( $reaped > 0 || $leases > 0 ) {
			Dispatcher::schedule();
		}
		$result = array(
			'reaped' => $reaped,
			'leases' => $leases,
			'probes' => $probes ? $this->health->probeDue() : 0,
		);
		/**
		 * Fires after each watchdog pass (offline alerts hook in here).
		 *
		 * @param array $result {reaped, leases, probes}.
		 */
		do_action( 'svmp_watchdog_ran', $result );
		return $result;
	}
}
