<?php
/**
 * Adaptive capacity per destination (canonical spec §18.4, background-processing §7.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Additive increase, multiplicative decrease of a lane's batch size and concurrency, from the
 * outcome of each request. Pure: the caller loads and stores the lane.
 *
 * Lane keys used: `batch_size`, `concurrency`, `max_batch`, `max_concurrency`, `healthy_streak`,
 * `latency_p95_ms`, `backoff_until` (Unix time, 0 for none) and `window` (the decoded
 * `latency_window` JSON: `ms` ring buffer, `inc` incomplete streak, `hard` recent 429/503 times,
 * `k` backoff exponent, `q` last queue depth, `qg` queue growth streak).
 */
final class Aimd {

	public const HARD = 'hard';

	public const SOFT = 'soft';

	public const OK = 'ok';

	/** An error that says nothing about congestion (connection refused, 500, auth, a firewall). */
	public const NEUTRAL = 'neutral';

	public const WINDOW = 50;

	public const HEALTHY_TO_GROW = 5;

	public const P95_OK_MS = 4000;

	public const P95_HARD_MS = 10000;

	public const MEMORY_HARD_PCT = 85;

	public const QUEUE_GROWTH_HARD = 3;

	/**
	 * Overload answers of web servers, hosts and CDNs: 508 is the entry-process limit of shared
	 * hosting (LiteSpeed, CloudLinux), 502/504 and 520–524 a proxy that gave up waiting.
	 */
	public const BUSY_STATUSES = array( 429, 502, 503, 504, 508, 520, 521, 522, 523, 524 );

	/**
	 * Apply one request's outcome.
	 *
	 * @param array<string, mixed> $lane Lane.
	 * @param array<string, mixed> $obs  `status` (HTTP, 0 for none), `timeout`, `code` (svmp code),
	 *                                   `incomplete`, `ms`, `retry_after` (seconds or null), `hint`.
	 * @param int                  $now  Unix time.
	 * @return array<string, mixed> Updated lane, with `signal` set.
	 */
	public static function observe( array $lane, array $obs, int $now ): array {
		$window = (array) ( $lane['window'] ?? array() );
		$ms     = array_map( 'intval', (array) ( $window['ms'] ?? array() ) );
		if ( (int) ( $obs['status'] ?? 0 ) > 0 || ! empty( $obs['timeout'] ) ) {
			$ms[] = max( 0, (int) ( $obs['ms'] ?? 0 ) );
			$ms   = array_slice( $ms, -self::WINDOW );
		}
		$window['ms']           = $ms;
		$lane['latency_p95_ms'] = self::p95( $ms );

		$hint   = (array) ( $obs['hint'] ?? array() );
		$growth = (int) ( $window['qg'] ?? 0 );
		if ( isset( $hint['q'] ) ) {
			$growth      = (int) $hint['q'] > (int) ( $window['q'] ?? 0 ) && (int) $hint['q'] > 0 ? $growth + 1 : 0;
			$window['q'] = (int) $hint['q'];
		}
		$window['qg'] = $growth;

		$signal = self::classify( $obs, (int) $lane['latency_p95_ms'], $growth );
		$batch  = (int) $lane['batch_size'];
		$conc   = (int) $lane['concurrency'];

		switch ( $signal ) {
			case self::HARD:
				$batch                  = max( Preset::MIN_BATCH, intdiv( $batch, 2 ) );
				$conc                   = max( 1, intdiv( $conc, 2 ) );
				$lane['healthy_streak'] = 0;
				$window['inc']          = 0;
				$lane['backoff_until']  = max( (int) ( $lane['backoff_until'] ?? 0 ), self::backoff( $window, $obs, $now ) );
				break;
			case self::SOFT:
				$lane['healthy_streak'] = 0;
				$window['inc']          = ! empty( $obs['incomplete'] ) ? (int) ( $window['inc'] ?? 0 ) + 1 : 0;
				if ( ! empty( $obs['incomplete'] ) ) {
					$window['full'] = $now; // The store's time budget, not the batch size, limits a request.
				}
				if ( $window['inc'] >= 2 ) {
					$batch         = max( Preset::MIN_BATCH, intdiv( $batch, 2 ) );
					$window['inc'] = 0;
				}
				break;
			case self::OK:
				$window['inc']          = 0;
				$window['k']            = 0;
				$lane['healthy_streak'] = (int) ( $lane['healthy_streak'] ?? 0 ) + 1;
				if ( $lane['healthy_streak'] >= self::HEALTHY_TO_GROW ) {
					// A batch that recently filled the store's time budget would not get faster by
					// growing; a second request at a time would.
					$budget_bound = $now - (int) ( $window['full'] ?? 0 ) < 300;
					if ( $batch < (int) $lane['max_batch'] && ! $budget_bound ) {
						$batch = min( (int) $lane['max_batch'], $batch + Preset::MIN_BATCH );
					} elseif ( $conc < (int) $lane['max_concurrency'] ) {
						++$conc;
					} elseif ( $batch < (int) $lane['max_batch'] ) {
						$batch = min( (int) $lane['max_batch'], $batch + Preset::MIN_BATCH );
					}
					$lane['healthy_streak'] = 0;
				}
				break;
			default:
				$lane['healthy_streak'] = 0;
		}

		$lane['batch_size']  = min( max( Preset::MIN_BATCH, (int) $lane['max_batch'] ), $batch );
		$lane['concurrency'] = min( max( 1, (int) $lane['max_concurrency'] ), $conc );
		$lane['window']      = $window;
		$lane['signal']      = $signal;
		return $lane;
	}

	/**
	 * Congestion signal of one outcome.
	 *
	 * @param array<string, mixed> $obs    Outcome.
	 * @param int                  $p95    Current p95 in ms.
	 * @param int                  $growth Consecutive queue-depth increases.
	 */
	public static function classify( array $obs, int $p95, int $growth ): string {
		$status = (int) ( $obs['status'] ?? 0 );
		$hint   = (array) ( $obs['hint'] ?? array() );
		$ms     = (int) ( $obs['ms'] ?? 0 );
		// A slow window halves only while requests are still slow, so old samples do not keep cutting.
		$slow = $ms > self::P95_HARD_MS || ( $p95 > self::P95_HARD_MS && $ms >= self::P95_OK_MS );
		if ( in_array( $status, self::BUSY_STATUSES, true ) || ! empty( $obs['timeout'] ) || 'SVMP-E1007' === ( $obs['code'] ?? '' )
			|| $slow || (float) ( $hint['m'] ?? 0 ) > self::MEMORY_HARD_PCT || $growth >= self::QUEUE_GROWTH_HARD ) {
			return self::HARD;
		}
		if ( $status < 200 || $status >= 300 ) {
			return self::NEUTRAL;
		}
		if ( ! empty( $obs['incomplete'] ) || $p95 >= self::P95_OK_MS ) {
			return self::SOFT;
		}
		return self::OK;
	}

	/**
	 * 95th percentile (nearest rank) of a sample.
	 *
	 * @param int[] $sample Durations.
	 */
	public static function p95( array $sample ): int {
		if ( array() === $sample ) {
			return 0;
		}
		sort( $sample );
		return (int) $sample[ (int) max( 0, ceil( 0.95 * count( $sample ) ) - 1 ) ];
	}

	/**
	 * Back-off end after a hard signal: `Retry-After` (≤ 1 h), or exponential after three 429/503
	 * within two minutes (30 s × 2^k, ≤ 10 min).
	 *
	 * @param array<string, mixed> $window Window (updated in place).
	 * @param array<string, mixed> $obs    Outcome.
	 * @param int                  $now    Unix time.
	 */
	private static function backoff( array &$window, array $obs, int $now ): int {
		if ( null !== ( $obs['retry_after'] ?? null ) ) {
			return $now + min( 3600, max( 0, (int) $obs['retry_after'] ) );
		}
		if ( ! in_array( (int) ( $obs['status'] ?? 0 ), array( 429, 503 ), true ) ) {
			return 0;
		}
		$hard           = array_values( array_filter( array_map( 'intval', (array) ( $window['hard'] ?? array() ) ), static fn ( int $t ): bool => $t > $now - 120 ) );
		$hard[]         = $now;
		$window['hard'] = array_slice( $hard, -5 );
		if ( count( $window['hard'] ) < 3 ) {
			return 0;
		}
		$k              = (int) ( $window['k'] ?? 0 );
		$window['k']    = $k + 1;
		$window['hard'] = array();
		return $now + min( 600, 30 * ( 2 ** $k ) );
	}
}
