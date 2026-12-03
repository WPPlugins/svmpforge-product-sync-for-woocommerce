<?php
/**
 * Canonical string for request signing (canonical spec §9.2, api-specification §3.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the exact bytes that are signed.
 */
final class CanonicalRequest {

	/**
	 * Canonical query string: keys and values rawurlencoded, sorted by key then value,
	 * joined with `&`. `rest_route` is excluded. Empty array gives an empty string.
	 *
	 * @param array<string, mixed> $query Query parameters.
	 */
	public static function query( array $query ): string {
		$pairs = array();
		foreach ( $query as $key => $value ) {
			$key = (string) $key;
			if ( 'rest_route' === $key ) {
				continue;
			}
			foreach ( self::flatten( $key, $value ) as $pair ) {
				$pairs[] = $pair;
			}
		}

		usort(
			$pairs,
			static fn ( array $a, array $b ): int => array( $a[0], $a[1] ) <=> array( $b[0], $b[1] )
		);

		return implode( '&', array_map( static fn ( array $p ): string => $p[0] . '=' . $p[1], $pairs ) );
	}

	/**
	 * The six-line string that is signed.
	 *
	 * @param string               $method    HTTP method.
	 * @param string               $route     REST route under /wp-json, e.g. `/svmp/v1/node/apply`.
	 * @param array<string, mixed> $query     Query parameters.
	 * @param string               $timestamp Exact X-Svmp-Timestamp header value.
	 * @param string               $nonce     Exact X-Svmp-Nonce header value.
	 * @param string               $body      Raw body bytes as transmitted.
	 */
	public static function build( string $method, string $route, array $query, string $timestamp, string $nonce, string $body ): string {
		return implode(
			"\n",
			array(
				strtoupper( $method ),
				$route,
				self::query( $query ),
				$timestamp,
				$nonce,
				hash( 'sha256', $body ),
			)
		);
	}

	/**
	 * The three-line string signed in responses (api-specification §3.6).
	 *
	 * @param string $request_nonce Nonce of the request being answered.
	 * @param int    $status        HTTP status.
	 * @param string $body          Raw response body.
	 */
	public static function response( string $request_nonce, int $status, string $body ): string {
		return $request_nonce . "\n" . $status . "\n" . hash( 'sha256', $body );
	}

	/**
	 * Expand nested query values (`a[]=1&a[]=2`) into encoded key/value pairs.
	 *
	 * @param string $key   Parameter key.
	 * @param mixed  $value Scalar or array value.
	 * @return list<array{0: string, 1: string}>
	 */
	private static function flatten( string $key, mixed $value ): array {
		if ( ! is_array( $value ) ) {
			if ( is_bool( $value ) ) {
				$value = $value ? '1' : '0';
			}
			return array( array( rawurlencode( $key ), rawurlencode( (string) $value ) ) );
		}
		$pairs = array();
		foreach ( $value as $sub_key => $sub_value ) {
			$name = is_int( $sub_key ) ? $key . '[]' : $key . '[' . $sub_key . ']';
			foreach ( self::flatten( $name, $sub_value ) as $pair ) {
				$pairs[] = $pair;
			}
		}
		return $pairs;
	}
}
