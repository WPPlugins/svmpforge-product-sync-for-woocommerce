<?php
/**
 * Delivery priorities and quiet hours (Performance screen, background-processing §6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * - `reserve`: parallel slots per store kept for live changes (`1`, `2` or `half`); bulk jobs use
 *   the rest.
 * - `media`: images as a separate phase with at most half of the bulk slots (`separate`), or as
 *   many slots as bulk (`same`).
 * - `reconcile`: repairs from reconciliation go out whenever a slot is free (`any`), or only in the
 *   network's quiet hours, 01:00–06:00 site time (`quiet`).
 *
 * Quiet hours of a store (lane `windows_json`, `[{from: "18:00", to: "21:00"}]`, site time) pause
 * bulk jobs and repairs for that store; live changes and images still go out.
 */
final class Priorities {

	public const OPTION = 'svmp_priorities';

	public const DEFAULTS = array(
		'reserve'   => '1',
		'media'     => 'separate',
		'reconcile' => 'any',
	);

	/** The network's quiet hours (the sync wizard's "start in the quiet hours" uses them too). */
	public const NETWORK_QUIET = array(
		'from' => '01:00',
		'to'   => '06:00',
	);

	/** Most quiet-hours windows per store. */
	public const MAX_WINDOWS = 3;

	/**
	 * Current settings.
	 *
	 * @return array{reserve: string, media: string, reconcile: string}
	 */
	public static function get(): array {
		return self::clean( (array) get_option( self::OPTION, array() ) );
	}

	/**
	 * Valid settings from any input (unknown values fall back to the defaults).
	 *
	 * @param array<string, mixed> $value Input.
	 * @return array{reserve: string, media: string, reconcile: string}
	 */
	public static function clean( array $value ): array {
		$reserve = (string) ( $value['reserve'] ?? self::DEFAULTS['reserve'] );
		return array(
			'reserve'   => in_array( $reserve, array( '1', '2', 'half' ), true ) ? $reserve : self::DEFAULTS['reserve'],
			'media'     => 'same' === ( $value['media'] ?? '' ) ? 'same' : 'separate',
			'reconcile' => 'quiet' === ( $value['reconcile'] ?? '' ) ? 'quiet' : 'any',
		);
	}

	/**
	 * Slots kept for live changes on a lane with `$concurrency` slots.
	 *
	 * @param int                   $concurrency Lane concurrency.
	 * @param array<string, string> $settings    Settings.
	 */
	public static function reserved( int $concurrency, array $settings ): int {
		return match ( $settings['reserve'] ?? '1' ) {
			'2'     => 2,
			'half'  => (int) ceil( max( 1, $concurrency ) / 2 ),
			default => 1,
		};
	}

	/**
	 * Quiet-hours windows from input: "18:00-21:00" strings or `{from, to}` pairs, at most three.
	 *
	 * @param mixed $value Input.
	 * @return list<array{from: string, to: string}>
	 */
	public static function windows( mixed $value ): array {
		$out = array();
		foreach ( is_array( $value ) ? $value : array() as $w ) {
			if ( is_string( $w ) && 1 === preg_match( '/^\s*(\d{1,2}:\d{2})\s*[-–]\s*(\d{1,2}:\d{2})\s*$/u', $w, $m ) ) {
				$w = array(
					'from' => $m[1],
					'to'   => $m[2],
				);
			}
			if ( ! is_array( $w ) ) {
				continue;
			}
			$from = self::time( (string) ( $w['from'] ?? '' ) );
			$to   = self::time( (string) ( $w['to'] ?? '' ) );
			if ( null !== $from && null !== $to && $from !== $to && count( $out ) < self::MAX_WINDOWS ) {
				$out[] = array(
					'from' => $from,
					'to'   => $to,
				);
			}
		}
		return $out;
	}

	/**
	 * Whether a time falls in one of the windows (site time zone; a window may cross midnight).
	 *
	 * @param array<int, array<string, string>> $windows Windows.
	 * @param int|null                          $ts      Unix time (now when null).
	 */
	public static function inWindow( array $windows, ?int $ts = null ): bool {
		if ( array() === $windows ) {
			return false;
		}
		$local = ( new \DateTimeImmutable( '@' . ( $ts ?? time() ) ) )->setTimezone( wp_timezone() );
		$now   = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
		foreach ( $windows as $w ) {
			$from = self::minutes( (string) ( $w['from'] ?? '' ) );
			$to   = self::minutes( (string) ( $w['to'] ?? '' ) );
			if ( null === $from || null === $to ) {
				continue;
			}
			$inside = $from < $to ? ( $now >= $from && $now < $to ) : ( $now >= $from || $now < $to );
			if ( $inside ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * "9:5" → null, "09:05" → "09:05", "24:00" → null.
	 *
	 * @param string $value Time.
	 */
	private static function time( string $value ): ?string {
		$m = self::minutes( $value );
		return null === $m ? null : sprintf( '%02d:%02d', intdiv( $m, 60 ), $m % 60 );
	}

	/**
	 * Minutes after midnight of "HH:MM".
	 *
	 * @param string $value Time.
	 */
	private static function minutes( string $value ): ?int {
		if ( 1 !== preg_match( '/^(\d{1,2}):(\d{2})$/', trim( $value ), $m ) || (int) $m[1] > 23 || (int) $m[2] > 59 ) {
			return null;
		}
		return (int) $m[1] * 60 + (int) $m[2];
	}
}
