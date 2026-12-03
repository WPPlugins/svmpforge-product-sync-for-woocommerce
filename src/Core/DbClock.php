<?php
/**
 * Database time for leases and the watchdog (BPP RK-15).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use DateTimeZone;

/**
 * Reads UTC_TIMESTAMP() from the database, so lease expiry is judged by one clock even when web
 * servers and worker hosts disagree. Falls back to PHP time if the query fails.
 */
final class DbClock implements Clock {

	/**
	 * Current database time in UTC, with microseconds.
	 */
	public function now(): DateTimeImmutable {
		global $wpdb;
		$value = isset( $wpdb ) ? $wpdb->get_var( 'SELECT UTC_TIMESTAMP(6)' ) : null; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Clock read, never cached.
		$utc   = new DateTimeZone( 'UTC' );
		if ( is_string( $value ) && '' !== $value ) {
			$time = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s.u', $value, $utc );
			if ( false !== $time ) {
				return $time;
			}
		}
		return new DateTimeImmutable( 'now', $utc );
	}
}
