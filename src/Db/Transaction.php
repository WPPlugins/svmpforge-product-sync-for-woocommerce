<?php
/**
 * Database transactions for multi-table writes (intake, data-model §4.13 write pattern).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs a callback in one InnoDB transaction and rolls back on any exception.
 *
 * The WordPress test suite wraps each test in a transaction, and a nested START TRANSACTION would
 * commit it; tests switch to savepoints with `Transaction::$use_savepoints = true`.
 */
final class Transaction {

	/**
	 * Use savepoints instead of top-level transactions (tests only).
	 *
	 * @var bool
	 */
	public static bool $use_savepoints = false;

	/**
	 * Nesting depth.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Run a callback atomically.
	 *
	 * @template T
	 * @param callable(): T $callback Work.
	 * @return T
	 * @throws \Throwable After rolling back.
	 */
	public static function run( callable $callback ) {
		global $wpdb;
		$savepoint = self::$use_savepoints || self::$depth > 0;
		$name      = 'svmp_sp_' . absint( self::$depth );

		if ( $savepoint ) {
			$wpdb->query( $wpdb->prepare( 'SAVEPOINT %i', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control.
		} else {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control.
		}
		++self::$depth;
		try {
			$result = $callback();
			--self::$depth;
			if ( $savepoint ) {
				$wpdb->query( $wpdb->prepare( 'RELEASE SAVEPOINT %i', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control.
			} else {
				$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control.
			}
			return $result;
		} catch ( \Throwable $e ) {
			--self::$depth;
			if ( $savepoint ) {
				$wpdb->query( $wpdb->prepare( 'ROLLBACK TO SAVEPOINT %i', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control.
			} else {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Transaction control.
			}
			throw $e;
		}
	}
}
