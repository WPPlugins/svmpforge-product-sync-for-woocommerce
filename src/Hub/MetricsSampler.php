<?php
/**
 * Hourly gauges: open backlog per destination and priority, copies per state (data-model §12.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Query;
use Svmpforge\ProductSync\Logging\Metrics;

/**
 * `svmp_metrics_sample`, hourly on the Hub. The grouped counts are bounded by the backlog and
 * the number of copies; dashboards read the stored gauges instead of counting live.
 */
final class MetricsSampler {

	public const HOOK = 'svmp_metrics_sample';

	/** Statuses that are not final (spec §6.1). */
	private const OPEN = array( 'pending', 'processing', 'retry_scheduled', 'held', 'needs_admin', 'conflict', 'awaiting_approval', 'paused' );

	/**
	 * Constructor.
	 *
	 * @param Metrics $metrics Metrics.
	 */
	public function __construct( private readonly Metrics $metrics ) {
	}

	/**
	 * Take one sample.
	 *
	 * @return int Gauges written.
	 */
	public function sample(): int {
		global $wpdb;
		$n       = 0;
		$backlog = $wpdb->get_results( $wpdb->prepare( 'SELECT site_id, priority, phase, COUNT(*) AS n FROM %i WHERE status IN (' . Query::in( self::OPEN ) . ') GROUP BY site_id, priority, phase', array_merge( array( $wpdb->prefix . 'svmp_deliveries' ), self::OPEN ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders from Query::in().
		$seen    = array();
		foreach ( is_array( $backlog ) ? $backlog : array() as $row ) {
			$class        = 'media' === $row['phase'] ? 'media' : ( (int) $row['priority'] >= 9 ? 'reconcile' : ( (int) $row['priority'] >= 5 ? 'bulk' : 'realtime' ) );
			$key          = $row['site_id'] . '|' . $class;
			$seen[ $key ] = ( $seen[ $key ] ?? 0 ) + (int) $row['n'];
		}
		foreach ( $seen as $key => $count ) {
			list( $site, $class ) = explode( '|', $key, 2 );
			$this->metrics->gauge( 'backlog_open_' . $class, $site, $count );
			++$n;
		}

		$kinds  = array( 'product', 'variation' );
		$copies = $wpdb->get_results( $wpdb->prepare( 'SELECT site_id, copy_state, COUNT(*) AS n FROM %i WHERE role = %s AND kind IN (' . Query::in( $kinds ) . ') GROUP BY site_id, copy_state', array_merge( array( $wpdb->prefix . 'svmp_map', 'copy' ), $kinds ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders from Query::in().
		foreach ( is_array( $copies ) ? $copies : array() as $row ) {
			$this->metrics->gauge( 'copies_' . substr( (string) $row['copy_state'], 0, 32 ), (string) $row['site_id'], (int) $row['n'] );
			++$n;
		}
		return $n;
	}
}
