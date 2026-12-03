<?php
/**
 * `X-Svmp-Load` on every store response (api-specification §9.2, canonical spec §18.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `q=…; t=…; m=…[; l=…]`: inbox depth, apply time in ms (batch: mean per item), peak memory as % of
 * memory_limit, and the 1-minute load average when available. Values are clamped. Advisory only:
 * the Hub uses it to slow a lane down, never to exceed its limits.
 */
final class LoadHint {

	public const HEADER = 'X-Svmp-Load';

	/**
	 * Per-item time set by a batch, used instead of the request time.
	 *
	 * @var int|null
	 */
	public static ?int $item_ms = null;

	/**
	 * Header value for the current request.
	 */
	public static function value(): string {
		global $wpdb;
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		$t     = self::$item_ms ?? (int) round( ( microtime( true ) - $start ) * 1000 );
		$q     = isset( $wpdb ) ? (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE state = 'processing'" ,$wpdb->prefix . 'svmp_inbox')) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, small indexed count.
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$m     = $limit > 0 ? (int) round( memory_get_peak_usage( true ) / $limit * 100 ) : 0;

		$value = sprintf( 'q=%d; t=%d; m=%d', min( 100000, max( 0, $q ) ), min( 600000, max( 0, $t ) ), min( 100, max( 0, $m ) ) );
		if ( function_exists( 'sys_getloadavg' ) ) {
			$load = sys_getloadavg();
			if ( is_array( $load ) ) {
				$value .= sprintf( '; l=%.2f', (float) $load[0] );
			}
		}
		return $value;
	}

	/**
	 * Parse a header value (Hub side); malformed values are ignored.
	 *
	 * @param string $header Header value.
	 * @return array<string, float>
	 */
	public static function parse( string $header ): array {
		$out = array();
		foreach ( explode( ';', $header ) as $part ) {
			if ( preg_match( '/^\s*([qtml])=(\d+(?:\.\d+)?)\s*$/', $part, $m ) ) {
				$out[ $m[1] ] = (float) $m[2];
			}
		}
		return $out;
	}
}
