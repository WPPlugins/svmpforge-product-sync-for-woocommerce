<?php
/**
 * ULID-based identifiers (canonical spec §4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use InvalidArgumentException;

/**
 * Generates and validates prefixed ULIDs such as `evt_01JA7Q…` and site IDs such as `site_04k2m9qa`.
 */
final class Ulid {

	/** Crockford base32 alphabet used by ULIDs. */
	private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

	/** Lower-case RFC 4648 base32 alphabet used by site IDs. */
	private const SITE_ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';

	/** Prefixes allowed for ULID-based IDs (spec §4, §15, §17; api-specification §3.1, §5.1). */
	public const PREFIXES = array( 'evt', 'dlv', 'gp', 'gv', 'gm', 'gt', 'ga', 'rul', 'cfl', 'rel', 'job', 'k', 'pr', 'inst', 'req', 'bop', 'drf', 'rot', 'bat', 'ntf', 'nch' );

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time source for the timestamp part.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * A new 26-character ULID (48-bit millisecond time + 80 random bits).
	 */
	public function generate(): string {
		$ms = (int) $this->clock->now()->format( 'Uv' );

		$time = '';
		for ( $i = 0; $i < 10; $i++ ) {
			$time = self::ALPHABET[ $ms % 32 ] . $time;
			$ms   = intdiv( $ms, 32 );
		}

		$random = '';
		$bytes  = random_bytes( 10 );
		$bits   = '';
		foreach ( str_split( $bytes ) as $byte ) {
			$bits .= str_pad( decbin( ord( $byte ) ), 8, '0', STR_PAD_LEFT );
		}
		foreach ( str_split( $bits, 5 ) as $chunk ) {
			$random .= self::ALPHABET[ bindec( $chunk ) ];
		}

		return $time . $random;
	}

	/**
	 * A new prefixed ID, for example `evt_01JA7Q4M2X…`.
	 *
	 * @param string $prefix One of self::PREFIXES.
	 * @throws InvalidArgumentException When the prefix is unknown.
	 */
	public function prefixed( string $prefix ): string {
		if ( ! in_array( $prefix, self::PREFIXES, true ) ) {
			throw new InvalidArgumentException( 'Unknown ID prefix.' );
		}
		return $prefix . '_' . $this->generate();
	}

	/**
	 * A new site ID: `site_` + 8 lower-case base32 characters (spec §4).
	 */
	public static function siteId(): string {
		$id = '';
		foreach ( str_split( random_bytes( 8 ) ) as $byte ) {
			$id .= self::SITE_ALPHABET[ ord( $byte ) % 32 ];
		}
		return 'site_' . $id;
	}

	/**
	 * Whether a string is a valid prefixed ULID with the given prefix.
	 *
	 * @param string $value  Candidate.
	 * @param string $prefix Expected prefix.
	 */
	public static function isValid( string $value, string $prefix ): bool {
		return 1 === preg_match( '/^' . preg_quote( $prefix, '/' ) . '_[0-9A-HJKMNP-TV-Z]{26}$/', $value );
	}

	/**
	 * Whether a string is a valid site ID.
	 *
	 * @param string $value Candidate.
	 */
	public static function isValidSiteId( string $value ): bool {
		return 1 === preg_match( '/^site_[a-z2-7]{8}$/', $value );
	}

	/**
	 * Millisecond timestamp encoded in a ULID (without prefix).
	 *
	 * @param string $ulid 26-character ULID.
	 * @throws InvalidArgumentException On malformed input.
	 */
	public static function timestampMs( string $ulid ): int {
		if ( 26 !== strlen( $ulid ) ) {
			throw new InvalidArgumentException( 'Malformed ULID.' );
		}
		$ms = 0;
		foreach ( str_split( substr( $ulid, 0, 10 ) ) as $char ) {
			$pos = strpos( self::ALPHABET, $char );
			if ( false === $pos ) {
				throw new InvalidArgumentException( 'Malformed ULID.' );
			}
			$ms = $ms * 32 + $pos;
		}
		return $ms;
	}
}
