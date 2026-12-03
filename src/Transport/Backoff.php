<?php
/**
 * Exponential backoff with cap and jitter (canonical spec §7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Delays of 1, 2, 4 … 128 minutes, then 128 minutes per later attempt, each ±20 % jitter.
 */
final class Backoff {

	public const BASE_SECONDS    = 60;
	public const CAP_SECONDS     = 7680; // 128 minutes.
	public const JITTER          = 0.2;
	public const DEFAULT_MAX     = 8;
	public const MIN_ATTEMPTS    = 1;
	public const MAX_ATTEMPTS    = 15;
	public const RETRY_AFTER_CAP = 3600;

	/**
	 * Delay before the next attempt, without jitter.
	 *
	 * @param int $failed_attempts Attempts already made (≥ 1).
	 */
	public static function baseDelay( int $failed_attempts ): int {
		$failed_attempts = max( 1, $failed_attempts );
		if ( $failed_attempts > 8 ) {
			return self::CAP_SECONDS;
		}
		return min( self::CAP_SECONDS, self::BASE_SECONDS * ( 2 ** ( $failed_attempts - 1 ) ) );
	}

	/**
	 * Delay with ±20 % jitter.
	 *
	 * @param int        $failed_attempts Attempts already made.
	 * @param float|null $unit            Random value in [0, 1]; random when null.
	 */
	public static function delay( int $failed_attempts, ?float $unit = null ): int {
		$unit   = $unit ?? ( random_int( 0, PHP_INT_MAX ) / PHP_INT_MAX );
		$unit   = max( 0.0, min( 1.0, $unit ) );
		$factor = 1 - self::JITTER + ( 2 * self::JITTER * $unit );
		return (int) round( self::baseDelay( $failed_attempts ) * $factor );
	}

	/**
	 * Total wait over a full retry budget, without jitter (8 attempts: 255 minutes).
	 *
	 * @param int $max_attempts Attempt budget.
	 */
	public static function horizon( int $max_attempts ): int {
		$max_attempts = self::clampAttempts( $max_attempts );
		$total        = 0;
		for ( $i = 1; $i <= $max_attempts; $i++ ) {
			$total += self::baseDelay( $i );
		}
		return $total;
	}

	/**
	 * Keep a configured attempt budget inside 1…15.
	 *
	 * @param int $max_attempts Configured value.
	 */
	public static function clampAttempts( int $max_attempts ): int {
		return max( self::MIN_ATTEMPTS, min( self::MAX_ATTEMPTS, $max_attempts ) );
	}

	/**
	 * Seconds to wait from a Retry-After header (delta-seconds or HTTP date), capped at 1 hour.
	 *
	 * @param string $header Header value.
	 * @param int    $now    Current Unix time.
	 */
	public static function retryAfter( string $header, int $now ): ?int {
		$header = trim( $header );
		if ( '' === $header ) {
			return null;
		}
		if ( ctype_digit( $header ) ) {
			return min( self::RETRY_AFTER_CAP, (int) $header );
		}
		$time = strtotime( $header );
		if ( false === $time ) {
			return null;
		}
		return max( 0, min( self::RETRY_AFTER_CAP, $time - $now ) );
	}
}
