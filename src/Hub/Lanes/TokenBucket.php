<?php
/**
 * Per-destination request rate limit (canonical spec §18.4, `rpm_limit`).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Token bucket in thousandths of a request, refilled at `rpm / 60` per second. The burst is a
 * quarter of a minute's allowance, so a full bucket cannot fire a whole minute's requests at once.
 * Pure: state is `tokens_milli` and `tokens_refilled_ms` from `svmp_lanes`.
 */
final class TokenBucket {

	/**
	 * Burst size in requests.
	 *
	 * @param int $rpm Requests per minute.
	 */
	public static function capacity( int $rpm ): int {
		return max( 1, (int) ceil( max( 1, $rpm ) / 4 ) );
	}

	/**
	 * Refill, then take up to `$want` whole requests.
	 *
	 * @param int $tokens_milli Stored tokens (× 1000).
	 * @param int $refilled_ms  Last refill time in ms (0: never, the bucket starts full).
	 * @param int $rpm          Rate.
	 * @param int $now_ms       Now in ms.
	 * @param int $want         Requests wanted.
	 * @return array{granted: int, tokens_milli: int, refilled_ms: int}
	 */
	public static function take( int $tokens_milli, int $refilled_ms, int $rpm, int $now_ms, int $want ): array {
		$cap = self::capacity( $rpm ) * 1000;
		if ( $refilled_ms <= 0 || $now_ms < $refilled_ms ) {
			$tokens_milli = $cap;
		} else {
			$tokens_milli = min( $cap, $tokens_milli + intdiv( ( $now_ms - $refilled_ms ) * max( 1, $rpm ), 60 ) );
		}
		$granted = max( 0, min( $want, intdiv( max( 0, $tokens_milli ), 1000 ) ) );
		return array(
			'granted'      => $granted,
			'tokens_milli' => $tokens_milli - $granted * 1000,
			'refilled_ms'  => $now_ms,
		);
	}
}
