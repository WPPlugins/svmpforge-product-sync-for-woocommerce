<?php
/**
 * Marks writes made by the plugin itself, so change listeners ignore them (canonical spec §5.3 rule 4a).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `ApplyContext::run( fn )` executes a callback with the flag set; nesting is allowed.
 */
final class ApplyContext {

	/**
	 * Nesting depth.
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Run a callback inside the context.
	 *
	 * @template T
	 * @param callable(): T $callback Work that must not be detected as a local change.
	 * @return T
	 */
	public static function run( callable $callback ) {
		++self::$depth;
		try {
			return $callback();
		} finally {
			--self::$depth;
		}
	}

	/**
	 * Whether code is running inside the context.
	 */
	public static function active(): bool {
		return self::$depth > 0;
	}
}
