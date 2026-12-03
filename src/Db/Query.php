<?php
/**
 * Placeholders for `$wpdb->prepare()` IN lists (WordPress.org plugin review).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds `%s,%s` (or `%d`) lists so values are passed to `prepare()`, never concatenated.
 */
final class Query {

	/**
	 * Placeholders for an IN list. Callers must pass the same values as `prepare()` arguments.
	 *
	 * @param list<mixed> $values Values that will be bound.
	 * @param string      $spec   `%s` or `%d`.
	 */
	public static function in( array $values, string $spec = '%s' ): string {
		$n = count( $values );
		return implode( ',', array_fill( 0, max( 1, $n ), '%d' === $spec ? '%d' : '%s' ) );
	}
}
