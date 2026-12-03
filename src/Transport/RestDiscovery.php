<?php
/**
 * Finds a site's REST API root (api-specification §1.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress advertises its REST root in a `Link: <…>; rel="https://api.w.org/"` header. Sites with
 * plain permalinks answer only at `?rest_route=`, so `/wp-json/` cannot be assumed.
 */
final class RestDiscovery {

	public const REL = 'https://api.w.org/';

	/**
	 * Constructor.
	 *
	 * @param HttpClient $http Transport (SSRF guard applies).
	 */
	public function __construct( private readonly HttpClient $http ) {
	}

	/**
	 * REST root of a site, for example `https://shop.example/wp-json/` or
	 * `https://shop.example/index.php?rest_route=/`. Falls back to `/wp-json/`.
	 *
	 * @param string $site_url Site address.
	 * @throws \Svmpforge\ProductSync\Errors\SyncException When the URL is not allowed.
	 */
	public function discover( string $site_url ): string {
		$fallback = trailingslashit( $site_url ) . 'wp-json/';
		$response = $this->http->request( 'HEAD', trailingslashit( $site_url ), array(), '', 10 );
		$root     = self::fromLinkHeader( $response->header( 'link' ) );

		// Only trust a root on the same host: a response must not move pairing to another server.
		if ( null === $root || strtolower( (string) wp_parse_url( $root, PHP_URL_HOST ) ) !== strtolower( (string) wp_parse_url( $site_url, PHP_URL_HOST ) ) ) {
			return $fallback;
		}
		return $root;
	}

	/**
	 * The api.w.org target of a Link header value, or null.
	 *
	 * @param string $header Link header (several links may be comma-separated).
	 */
	public static function fromLinkHeader( string $header ): ?string {
		if ( '' === $header ) {
			return null;
		}
		foreach ( preg_split( '/,(?=\s*<)/', $header ) ?: array() as $link ) {
			if ( preg_match( '/<([^>]+)>\s*;(.*)$/', trim( $link ), $m ) && preg_match( '/rel\s*=\s*"?' . preg_quote( self::REL, '/' ) . '"?/i', $m[2] ) ) {
				return $m[1];
			}
		}
		return null;
	}
}
