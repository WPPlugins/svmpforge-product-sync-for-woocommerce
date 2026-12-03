<?php
/**
 * Time limits of a web request that does sync work (background-processing §2.5).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared hosts commonly stop PHP after 30 seconds, and a caller that stops waiting must not cut a
 * product save in half. Only the functions that do that work (apply, export, dispatch, outbox push,
 * job run, cleanup, image sizes, reset) ask for more time, and only for that function: the previous
 * limit is restored before the request continues (other Action Scheduler actions in the same
 * process keep the host's limit). Health checks and other lightweight routes never raise it.
 */
final class Runtime {

	/** Seconds asked for one heavy sync function. */
	public const WORK_SECONDS = 120;

	/**
	 * When PHP may stop this request (Unix time with microseconds), null when it has no limit.
	 *
	 * @var float|null
	 */
	private static ?float $deadline = null;

	/**
	 * Nested forWork() calls still open (applyBatch wraps apply).
	 *
	 * @var int
	 */
	private static int $depth = 0;

	/**
	 * Host max_execution_time before the outermost forWork() raised it.
	 *
	 * @var int|null
	 */
	private static ?int $previous_limit = null;

	/**
	 * Whether this process called set_time_limit() to raise the host's limit.
	 *
	 * @var bool
	 */
	private static bool $raised = false;

	/**
	 * ignore_user_abort() before the outermost forWork().
	 *
	 * @var int|null
	 */
	private static ?int $previous_abort = null;

	/**
	 * Prepare this request for one heavy sync function. Call only from that function, never from
	 * a permission callback or a health check. Pair every call with endWork() in a finally block
	 * so later work in this process (including unrelated Action Scheduler actions) sees the host's
	 * original limit again.
	 *
	 * @param int $seconds Time to ask for.
	 */
	public static function forWork( int $seconds = self::WORK_SECONDS ): void {
		if ( self::$depth > 0 ) {
			++self::$depth;
			return;
		}
		++self::$depth;

		self::$previous_abort = (int) ignore_user_abort( true );
		$limit                = (int) ini_get( 'max_execution_time' );
		self::$previous_limit = $limit;
		self::$raised         = false;

		if ( 0 === $limit ) {
			self::$deadline = null;
			return;
		}
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		if ( $limit < $seconds && self::canExtend() && false !== @set_time_limit( $seconds ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Hosts that forbid it warn; the old limit then stays. Sync work asks for more time only when the host allows it, and endWork() puts that old limit back.
			self::$raised = true;
			$limit        = $seconds;
			$start        = microtime( true );
		}
		self::$deadline = $start + $limit;
	}

	/**
	 * Restore the execution limit and ignore_user_abort() that forWork() changed. Nested calls
	 * restore only when the outermost function returns.
	 */
	public static function endWork(): void {
		if ( self::$depth <= 0 ) {
			return;
		}
		--self::$depth;
		if ( self::$depth > 0 ) {
			return;
		}

		if ( self::$raised && null !== self::$previous_limit && self::canExtend() ) {
			@set_time_limit( self::$previous_limit ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, Squiz.PHP.DiscouragedFunctions.Discouraged -- Restore the host's previous limit so later work in this process is not left with 120 s.
		}
		if ( null !== self::$previous_abort ) {
			ignore_user_abort( (bool) self::$previous_abort );
		}
		self::$deadline       = null;
		self::$previous_limit = null;
		self::$raised         = false;
		self::$previous_abort = null;
	}

	/**
	 * Milliseconds of work left before the request risks being stopped, keeping a margin for
	 * the answer (a quarter of the limit, at least 5 s); null when there is no limit.
	 */
	public static function msLeft(): ?int {
		if ( null === self::$deadline ) {
			$limit = (int) ini_get( 'max_execution_time' );
			if ( 0 === $limit ) {
				return null;
			}
			$start          = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
			self::$deadline = $start + $limit;
		}
		$limit  = (int) ini_get( 'max_execution_time' );
		$margin = max( 5.0, $limit / 4 );
		return max( 0, (int) round( ( self::$deadline - $margin - microtime( true ) ) * 1000 ) );
	}

	/**
	 * Forget what forWork() set (tests) and restore the host's limit if it was still raised.
	 */
	public static function reset(): void {
		while ( self::$depth > 0 ) {
			self::endWork();
		}
		self::$deadline = null;
	}

	/**
	 * Whether set_time_limit() may be called on this server.
	 */
	private static function canExtend(): bool {
		if ( ! function_exists( 'set_time_limit' ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		return ! in_array( 'set_time_limit', $disabled, true );
	}
}
