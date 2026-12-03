<?php
/**
 * When alerts are raised (canonical spec §13).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;

/**
 * Listens to the plugin's own actions and raises the documented alerts.
 */
final class NotificationTriggers {

	public const OFFLINE_OPTION = 'svmp_offline_since';

	public const OFFLINE_ALERT_AFTER = 900;

	/**
	 * Constructor.
	 *
	 * @param NotificationCenter $center Center.
	 * @param SiteRegistry       $sites  Site names.
	 * @param Clock              $clock  Time.
	 */
	public function __construct(
		private readonly NotificationCenter $center,
		private readonly SiteRegistry $sites,
		private readonly Clock $clock
	) {
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'svmp_site_status_changed', array( $this, 'statusChanged' ), 10, 3 );
		add_action( 'svmp_site_disconnected', array( $this, 'disconnected' ), 10, 2 );
		add_action( 'svmp_identity_state_changed', array( $this, 'identity' ), 10, 2 );
		add_action( 'svmp_delivery_needs_admin', array( $this, 'needsAdmin' ), 10, 2 );
		add_action( 'svmp_reconcile_finished', array( $this, 'reconciled' ), 10, 2 );
		add_action( NotificationCenter::DIGEST_HOOK, array( $this, 'digest' ) );
	}

	/**
	 * Offline and recovery (the offline alert waits 15 minutes; see checkOffline()).
	 *
	 * @param string $site Site.
	 * @param string $old  Previous status.
	 * @param string $to   New status.
	 */
	public function statusChanged( string $site, string $old, string $to ): void {
		$since = (array) get_option( self::OFFLINE_OPTION, array() );
		if ( 'offline' === $to ) {
			$since[ $site ] = array(
				'at'      => $this->clock->now()->getTimestamp(),
				'alerted' => false,
			);
			update_option( self::OFFLINE_OPTION, $since, false );
			return;
		}
		if ( 'offline' === $old && isset( $since[ $site ] ) ) {
			if ( ! empty( $since[ $site ]['alerted'] ) ) {
				$this->raise( 'alert.site_recovered', $site, '%s is back online.' );
			}
			unset( $since[ $site ] );
			update_option( self::OFFLINE_OPTION, $since, false );
		}
	}

	/**
	 * Offline for more than 15 minutes (run by the watchdog).
	 */
	public function checkOffline(): void {
		$since = (array) get_option( self::OFFLINE_OPTION, array() );
		$now   = $this->clock->now()->getTimestamp();
		$dirty = false;
		foreach ( $since as $site => $info ) {
			if ( empty( $info['alerted'] ) && $now - (int) $info['at'] >= self::OFFLINE_ALERT_AFTER ) {
				global $wpdb;
				$held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE site_id = %s AND status IN ('pending','retry_scheduled','held')",$wpdb->prefix . 'svmp_deliveries', $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
				$this->raise( 'alert.site_offline', (string) $site, '%s has been offline for 15 minutes.', array( 'waiting_deliveries' => $held ) );
				$since[ $site ]['alerted'] = true;
				$dirty                     = true;
			}
		}
		if ( $dirty ) {
			update_option( self::OFFLINE_OPTION, $since, false );
		}
	}

	/**
	 * A key was revoked (disconnect from either side).
	 *
	 * @param string $site      Site.
	 * @param string $initiator `hub` or `node`.
	 */
	public function disconnected( string $site, string $initiator ): void {
		$this->raise( 'alert.key_revoked', $site, 'hub' === $initiator ? 'The connection to %s was removed on the Hub.' : '%s disconnected itself from the Hub.' );
	}

	/**
	 * Identity mismatch (E2008) or re-pair required (E2009).
	 *
	 * @param string $site  Site.
	 * @param string $state `suspect` or `repair`.
	 */
	public function identity( string $site, string $state ): void {
		if ( in_array( $state, array( 'suspect', 'repair' ), true ) ) {
			$this->raise( 'alert.identity_mismatch', $site, 'suspect' === $state ? '%s looks like a copy of another store; sync with it is paused.' : '%s must be paired again.' );
		}
	}

	/**
	 * A delivery needs an admin (throttled per store per hour).
	 *
	 * @param array<string, mixed> $delivery Delivery row.
	 * @param string               $code     SVMP code.
	 */
	public function needsAdmin( array $delivery, string $code ): void {
		global $wpdb;
		$site  = (string) $delivery['site_id'];
		$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE site_id = %s AND status = 'needs_admin'",$wpdb->prefix . 'svmp_deliveries', $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
		$this->raise(
			'alert.needs_admin_increased',
			$site,
			'Changes to %s need an admin (' . $code . ').',
			array( 'needs_admin' => $count )
		);
	}

	/**
	 * Drift above the threshold after a reconciliation.
	 *
	 * @param string             $site   Site.
	 * @param array<string, int> $report Counts.
	 */
	public function reconciled( string $site, array $report ): void {
		$found = (int) ( $report['drift'] ?? 0 ) + (int) ( $report['missing'] ?? 0 ) + (int) ( $report['behind'] ?? 0 ) + (int) ( $report['stock_fixed'] ?? 0 );
		if ( $found >= max( 1, (int) get_option( 'svmp_reconcile_drift_threshold', 10 ) ) ) {
			$this->raise(
				'alert.reconcile_drift',
				$site,
				'Reconciliation found %s out of sync.',
				array_intersect_key( $report, array_flip( array( 'drift', 'missing', 'behind', 'stock_fixed' ) ) )
			);
		}
	}

	/**
	 * Daily digest from the last 24 hours of metrics.
	 */
	public function digest(): void {
		global $wpdb;
		$from   = $this->clock->now()->modify( '-24 hours' )->format( 'Y-m-d H:00:00' );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT metric, SUM(count_value) AS n FROM %i WHERE bucket_start >= %s AND metric IN ('events_received','deliveries_succeeded','deliveries_needs_admin','deliveries_retried') GROUP BY metric",$wpdb->prefix . 'svmp_metrics_hourly', $from ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, metric_bucket index.
		$counts = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$counts[ (string) $row['metric'] ] = (int) $row['n'];
		}
		$offline = count( array_filter( $this->sites->all(), static fn ( array $s ): bool => 'offline' === $s['status'] ) );
		$this->center->raise(
			'digest.daily',
			'',
			sprintf( 'Last 24 hours: %d changes received, %d applied, %d need an admin.', $counts['events_received'] ?? 0, $counts['deliveries_succeeded'] ?? 0, $counts['deliveries_needs_admin'] ?? 0 ),
			$counts + array( 'sites_offline' => $offline )
		);
	}

	/**
	 * Raise with the site's name filled in.
	 *
	 * @param string             $type    Type.
	 * @param string             $site    Site.
	 * @param string             $summary Summary with one `%s` for the site name.
	 * @param array<string, int> $counts  Counts.
	 */
	private function raise( string $type, string $site, string $summary, array $counts = array() ): void {
		$row  = $this->sites->get( $site );
		$name = (string) ( $row['name'] ?? '' );
		$name = '' === $name ? $site : $name;
		$this->center->raise( $type, $site, sprintf( $summary, $name ), $counts, array( 'name' => $name ) );
	}
}
