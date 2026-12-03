<?php
/**
 * Explicit `$wpdb` formats for plugin tables.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress maps some column names to formats globally (`$wpdb->field_types`): `site_id`, `user_id`,
 * `post_id`, `object_id`, `active` and others are forced to `%d`. Our `site_id` holds strings such as
 * `site_ab12cd34`, which would silently become 0. Every write to a plugin table therefore passes
 * formats derived from the PHP value types.
 */
final class Formats {

	/**
	 * Formats for a column => value map, in the same order.
	 *
	 * @param array<string, mixed> $row Column values.
	 * @return string[]
	 */
	public static function of( array $row ): array {
		$formats = array();
		foreach ( $row as $value ) {
			$formats[] = match ( true ) {
				is_int( $value ), is_bool( $value ) => '%d',
				is_float( $value ) => '%f',
				default => '%s',
			};
		}
		return $formats;
	}

	/**
	 * Insert a row with explicit formats.
	 *
	 * @param string               $table Full table name.
	 * @param array<string, mixed> $row   Column values.
	 * @return int|false Insert ID, or false on failure.
	 */
	public static function insert( string $table, array $row ): int|false {
		global $wpdb;
		$ok = $wpdb->insert( $table, $row, self::of( $row ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		return false === $ok ? false : (int) $wpdb->insert_id;
	}

	/**
	 * Update rows with explicit formats.
	 *
	 * @param string               $table Full table name.
	 * @param array<string, mixed> $data  Column values to set.
	 * @param array<string, mixed> $where Equality conditions.
	 * @return int|false Rows affected, or false on failure.
	 */
	public static function update( string $table, array $data, array $where ): int|false {
		global $wpdb;
		return $wpdb->update( $table, $data, $where, self::of( $data ), self::of( $where ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Delete rows with explicit formats.
	 *
	 * @param string               $table Full table name.
	 * @param array<string, mixed> $where Equality conditions.
	 * @return int|false Rows affected, or false on failure.
	 */
	public static function delete( string $table, array $where ): int|false {
		global $wpdb;
		return $wpdb->delete( $table, $where, self::of( $where ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}
}
