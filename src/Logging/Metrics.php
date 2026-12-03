<?php
/**
 * Hourly metrics (`svmp_metrics_hourly`, data-model §4.10, §12.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;

/**
 * Counters and sum/count/max values buffered per request and flushed in one statement per bucket
 * (at shutdown, or when a run ends). Display-only: decisions always read the source tables.
 */
final class Metrics {

	/**
	 * Buffer: "bucket|site|metric" => [count, sum, max].
	 *
	 * @var array<string, array{0: int, 1: int, 2: int}>
	 */
	private array $buffer = array();

	/**
	 * Whether the shutdown flush is registered.
	 *
	 * @var bool
	 */
	private bool $hooked = false;

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * Add to a counter.
	 *
	 * @param string $metric Metric name.
	 * @param string $site   Site ('' for the Hub as a whole).
	 * @param int    $count  Increment.
	 */
	public function count( string $metric, string $site = '', int $count = 1 ): void {
		$this->add( $metric, $site, $count, 0, 0 );
	}

	/**
	 * Record one observed value (sum, count and max).
	 *
	 * @param string $metric Metric name.
	 * @param string $site   Site.
	 * @param int    $value  Value.
	 */
	public function observe( string $metric, string $site, int $value ): void {
		$this->add( $metric, $site, 1, $value, $value );
	}

	/**
	 * Set a gauge for the current hour (replaces the stored value).
	 *
	 * @param string $metric Metric name.
	 * @param string $site   Site.
	 * @param int    $value  Value.
	 */
	public function gauge( string $metric, string $site, int $value ): void {
		global $wpdb;
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (bucket_start, site_id, metric, count_value, sum_value, max_value) VALUES (%s, %s, %s, %d, %d, %d) ON DUPLICATE KEY UPDATE count_value = %d, sum_value = %d, max_value = GREATEST(max_value, %d)',
				$this->table(),
				$this->bucket(),
				substr( $site, 0, 16 ),
				substr( $metric, 0, 48 ),
				$value,
				$value,
				$value,
				$value,
				$value,
				$value
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Write the buffer.
	 */
	public function flush(): void {
		if ( array() === $this->buffer ) {
			return;
		}
		global $wpdb;
		$values = array();
		$args   = array();
		foreach ( $this->buffer as $key => $v ) {
			list( $bucket, $site, $metric ) = explode( '|', $key, 3 );
			$values[]                       = '(%s, %s, %s, %d, %d, %d)';
			array_push( $args, $bucket, $site, $metric, $v[0], $v[1], $v[2] );
		}
		$this->buffer = array();
		// VALUES() is deprecated in MySQL 8.0.20+ but the row-alias form is missing in MariaDB (data-model §4.10).
		$sql = 'INSERT INTO %i (bucket_start, site_id, metric, count_value, sum_value, max_value) VALUES ' . implode( ', ', $values ) . ' ON DUPLICATE KEY UPDATE count_value = count_value + VALUES(count_value), sum_value = sum_value + VALUES(sum_value), max_value = GREATEST(max_value, VALUES(max_value))';
		$wpdb->query( $wpdb->prepare( $sql, array_merge( array( $this->table() ), $args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
	}

	/**
	 * Buffer an increment.
	 *
	 * @param string $metric Metric.
	 * @param string $site   Site.
	 * @param int    $count  Count.
	 * @param int    $sum    Sum.
	 * @param int    $max    Max.
	 */
	private function add( string $metric, string $site, int $count, int $sum, int $max ): void {
		$key = $this->bucket() . '|' . substr( $site, 0, 16 ) . '|' . substr( $metric, 0, 48 );
		$old = $this->buffer[ $key ] ?? array( 0, 0, 0 );

		$this->buffer[ $key ] = array( $old[0] + $count, $old[1] + $sum, max( $old[2], $max ) );
		if ( ! $this->hooked && function_exists( 'add_action' ) ) {
			add_action( 'shutdown', array( $this, 'flush' ) );
			$this->hooked = true;
		}
	}

	/**
	 * Current hour bucket.
	 */
	private function bucket(): string {
		return $this->clock->now()->format( 'Y-m-d H:00:00' );
	}

	/**
	 * Table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_metrics_hourly';
	}
}
