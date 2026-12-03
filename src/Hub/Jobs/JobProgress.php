<?php
/**
 * Job progress from persisted counters and per-minute samples (canonical spec §19).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure maths, no queries: `percent` = done / eligible (items not eligible are not in the
 * denominator), `rate` = Δsucceeded per minute over the last 5 samples, and an ETA only after at
 * least 5 samples, 1 % done and a coefficient of variation of the rate below 0.5.
 */
final class JobProgress {

	/** Counters summed over targets. */
	public const TOTALS = array( 'eligible', 'pending', 'processing', 'retrying', 'succeeded', 'skipped', 'failed_perm', 'cancelled', 'media_pending', 'media_done', 'media_failed' );

	/**
	 * Totals over a job's targets.
	 *
	 * @param array<string, array<string, mixed>> $targets Targets.
	 * @return array<string, int>
	 */
	public static function totals( array $targets ): array {
		$sum = array_fill_keys( self::TOTALS, 0 );
		foreach ( $targets as $t ) {
			foreach ( self::TOTALS as $key ) {
				$sum[ $key ] += (int) ( $t[ $key ] ?? 0 );
			}
		}
		return $sum;
	}

	/**
	 * Percent done (0–100, one decimal). Up-to-date items (`skipped`) count as done.
	 *
	 * @param array<string, int> $c Counters.
	 */
	public static function percent( array $c ): float {
		$eligible = (int) ( $c['eligible'] ?? 0 );
		if ( $eligible <= 0 ) {
			return 0.0;
		}
		$done = (int) $c['succeeded'] + (int) $c['failed_perm'] + (int) $c['skipped'];
		return round( min( 100.0, 100 * $done / $eligible ), 1 );
	}

	/**
	 * Items done per minute over the last 5 samples, and the per-minute rates used for the CV.
	 *
	 * @param list<array{t: int, succeeded: int}> $samples Oldest first.
	 * @return array{rate: float|null, rates: list<float>}
	 */
	public static function rate( array $samples ): array {
		$last = array_slice( $samples, -5 );
		if ( count( $last ) < 2 ) {
			return array(
				'rate'  => null,
				'rates' => array(),
			);
		}
		$rates  = array();
		$amount = count( $last );
		for ( $i = 1; $i < $amount; $i++ ) {
			$minutes = max( 1, $last[ $i ]['t'] - $last[ $i - 1 ]['t'] ) / 60;
			$rates[] = ( $last[ $i ]['succeeded'] - $last[ $i - 1 ]['succeeded'] ) / $minutes;
		}
		$span = max( 1, end( $last )['t'] - $last[0]['t'] ) / 60;
		return array(
			'rate'  => round( ( end( $last )['succeeded'] - $last[0]['succeeded'] ) / $span, 1 ),
			'rates' => $rates,
		);
	}

	/**
	 * Items done per minute since the job started, for its first minutes (before two minute
	 * samples exist): never more than the items done, so the first seconds do not overstate it.
	 *
	 * @param int $done    Items done.
	 * @param int $seconds Seconds since the job started.
	 */
	public static function average( int $done, int $seconds ): float {
		return round( max( 0, $done ) / max( 1.0, $seconds / 60 ), 1 );
	}

	/**
	 * ETA in seconds, or null while "Calculating…".
	 *
	 * @param array<string, int>                  $c       Counters.
	 * @param list<array{t: int, succeeded: int}> $samples Oldest first.
	 * @return array{eta_s: int|null, eta_state: string}
	 */
	public static function eta( array $c, array $samples ): array {
		$calculating = array(
			'eta_s'     => null,
			'eta_state' => 'calculating',
		);
		if ( count( $samples ) < 5 || self::percent( $c ) < 1.0 ) {
			return $calculating;
		}
		$r = self::rate( $samples );
		if ( null === $r['rate'] || $r['rate'] <= 0 || self::cv( $r['rates'] ) >= 0.5 ) {
			return $calculating;
		}
		$remaining = max( 0, (int) $c['eligible'] - (int) $c['succeeded'] - (int) $c['failed_perm'] - (int) $c['skipped'] );
		return array(
			'eta_s'     => (int) round( $remaining / $r['rate'] * 60 ),
			'eta_state' => 'ok',
		);
	}

	/**
	 * Coefficient of variation (standard deviation / mean); INF when the mean is not positive.
	 *
	 * @param float[] $values Values.
	 */
	public static function cv( array $values ): float {
		$n = count( $values );
		if ( 0 === $n ) {
			return INF;
		}
		$mean = array_sum( $values ) / $n;
		if ( $mean <= 0 ) {
			return INF;
		}
		$var = 0.0;
		foreach ( $values as $v ) {
			$var += ( $v - $mean ) ** 2;
		}
		return sqrt( $var / $n ) / $mean;
	}

	/**
	 * ETag of a set of jobs (their `progress_rev`).
	 *
	 * @param list<array<string, mixed>> $jobs Jobs.
	 */
	public static function etag( array $jobs ): string {
		$parts = array();
		foreach ( $jobs as $job ) {
			$parts[] = $job['job_id'] . ':' . (int) $job['progress_rev'];
		}
		return '"' . substr( hash( 'sha256', implode( ',', $parts ) ), 0, 32 ) . '"';
	}
}
