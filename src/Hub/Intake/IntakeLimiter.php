<?php
/**
 * Incoming events per store: a token bucket per store in `svmp_rate_limits` (data-model §4.12).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Intake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A store may send `rate` events per second with bursts of `burst` (Performance screen). Over the
 * limit, `POST /hub/events` answers 429 with Retry-After; the store keeps the events in its outbox
 * and sends them again then, so nothing is lost. Best effort under concurrency: two requests that
 * race may both pass, which only lets a burst through, never loses an event.
 */
final class IntakeLimiter {

	public const OPTION = 'svmp_intake_limit';

	/** 20 events per second, bursts of 60 (`rate` 0 turns the limit off). */
	public const DEFAULTS = array(
		'rate'  => 20,
		'burst' => 60,
	);

	/** Choices offered on the Performance screen: rate => burst. */
	public const CHOICES = array(
		0  => 0,
		5  => 20,
		20 => 60,
		50 => 150,
	);

	/**
	 * Current setting.
	 *
	 * @return array{rate: int, burst: int}
	 */
	public static function settings(): array {
		$value = (array) get_option( self::OPTION, self::DEFAULTS );
		$rate  = (int) ( $value['rate'] ?? self::DEFAULTS['rate'] );
		return isset( self::CHOICES[ $rate ] ) ? array(
			'rate'  => $rate,
			'burst' => self::CHOICES[ $rate ],
		) : self::DEFAULTS;
	}

	/**
	 * Take tokens for `$events` events from a store's bucket.
	 *
	 * @param string $site   Store.
	 * @param int    $events Events in the batch.
	 * @return int Seconds to wait before sending again (0: accepted).
	 */
	public function take( string $site, int $events ): int {
		$limit = self::settings();
		if ( $limit['rate'] <= 0 || $events <= 0 ) {
			return 0;
		}
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_rate_limits';
		$key   = 'intake:' . $site;
		$now   = (int) floor( microtime( true ) * 1000 );
		$cap   = $limit['burst'] * 1000;
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT tokens_milli, refilled_ms FROM %i WHERE bucket_key = %s",$table, $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, unique key.
		$have  = is_array( $row ) ? min( $cap, (int) $row['tokens_milli'] + max( 0, $now - (int) $row['refilled_ms'] ) * $limit['rate'] ) : $cap;
		$need  = min( $cap, $events * 1000 );
		$left  = $have >= $need ? $have - $need : $have;
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (bucket_key, tokens_milli, refilled_ms, rate_milli_per_s, burst_milli, updated_at) VALUES (%s, %d, %d, %d, %d, %s) ON DUPLICATE KEY UPDATE tokens_milli = VALUES(tokens_milli), refilled_ms = VALUES(refilled_ms), rate_milli_per_s = VALUES(rate_milli_per_s), burst_milli = VALUES(burst_milli), updated_at = VALUES(updated_at)",$table, $key, $left, $now, $limit['rate'] * 1000, $cap, gmdate( 'Y-m-d H:i:s' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return $have >= $need ? 0 : max( 1, (int) ceil( ( $need - $have ) / ( $limit['rate'] * 1000 ) ) );
	}
}
