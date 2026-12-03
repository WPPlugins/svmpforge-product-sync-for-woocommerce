<?php
/**
 * Signed calls between Hub and Nodes (canonical spec §9.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\PeerKey;
use Svmpforge\ProductSync\Security\Signer;

/**
 * Signs requests and refuses to use any response whose signature does not verify.
 */
final class SignedClient {

	/**
	 * Query parameter that makes every GET URL unique, so a cache in front of the peer (LiteSpeed
	 * Cache's REST caching, a CDN) never answers with a copy of an earlier response. It is signed
	 * like any other parameter and ignored by the routes.
	 */
	public const CACHE_BUSTER = '_svmp_nc';

	/**
	 * JSON flags of request bodies: HTML, quotes and ampersands in product texts travel as \u
	 * escapes, so firewall rules that scan raw request bodies for tags or SQL do not mistake a
	 * product description for an attack. The receiver decodes the same values.
	 */
	public const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

	/**
	 * Constructor.
	 *
	 * @param HttpClient $http   Transport.
	 * @param Signer     $signer Signatures.
	 */
	public function __construct( private readonly HttpClient $http, private readonly Signer $signer ) {
	}

	/**
	 * Send a signed request.
	 *
	 * @param PeerKey                   $key       Shared key.
	 * @param string                    $site_header Value for X-Svmp-Site (Hub → Node: the Node's ID; Node → Hub: own ID).
	 * @param string                    $method    HTTP method.
	 * @param string                    $rest_base Peer REST base, e.g. `https://shop.example/wp-json/`.
	 * @param string                    $route     REST route, e.g. `/svmp/v1/node/health`.
	 * @param array<string, mixed>      $query     Query parameters.
	 * @param array<string, mixed>|null $payload JSON payload, null for no body.
	 * @param int                       $timeout   Seconds.
	 * @throws SyncException With E2001 when a 2xx response is not correctly signed.
	 */
	public function send( PeerKey $key, string $site_header, string $method, string $rest_base, string $route, array $query, ?array $payload, int $timeout ): HttpResponse {
		$prepared = $this->prepare( $key, $site_header, $method, $rest_base, $route, $query, $payload, $timeout );
		return $this->verify( $prepared, $this->http->request( $prepared['method'], $prepared['url'], $prepared['headers'], $prepared['body'], $prepared['timeout'] ) );
	}

	/**
	 * Sign a request without sending it (for sendMany()).
	 *
	 * @param PeerKey                   $key         Shared key.
	 * @param string                    $site_header X-Svmp-Site value.
	 * @param string                    $method      HTTP method.
	 * @param string                    $rest_base   Peer REST base.
	 * @param string                    $route       REST route.
	 * @param array<string, mixed>      $query       Query parameters.
	 * @param array<string, mixed>|null $payload     JSON payload.
	 * @param int                       $timeout     Seconds.
	 * @return array{method: string, url: string, headers: array<string, string>, body: string, timeout: int, secret: string}
	 */
	public function prepare( PeerKey $key, string $site_header, string $method, string $rest_base, string $route, array $query, ?array $payload, int $timeout ): array {
		if ( in_array( strtoupper( $method ), array( 'GET', 'HEAD' ), true ) ) {
			$query[ self::CACHE_BUSTER ] = bin2hex( random_bytes( 6 ) );
		}
		$body    = null === $payload ? '' : (string) wp_json_encode( $payload, self::JSON_FLAGS );
		$headers = $this->signer->signRequest( $key->secret, $site_header, $key->key_id, $method, $route, $query, $body );

		$headers['Content-Type']          = 'application/json; charset=utf-8';
		$headers['X-Svmp-Plugin-Version'] = defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev';
		$headers['X-Svmp-Schema']         = '1';

		return array(
			'method'  => $method,
			'url'     => self::buildUrl( $rest_base, $route, $query ),
			'headers' => $headers,
			'body'    => $body,
			'timeout' => $timeout,
			'secret'  => $key->secret,
		);
	}

	/**
	 * Send prepared requests in parallel. A 2xx response whose signature does not verify becomes a
	 * status-0 response with an E2001 error instead of an exception, so one bad peer answer does not
	 * lose the others.
	 *
	 * @param list<array<string, mixed>> $prepared Results of prepare().
	 * @return list<HttpResponse>
	 */
	public function sendMany( array $prepared ): array {
		$responses = $this->http->requestMany(
			array_map(
				static fn ( array $p ): array => array(
					'method'  => (string) $p['method'],
					'url'     => (string) $p['url'],
					'headers' => (array) $p['headers'],
					'body'    => (string) $p['body'],
					'timeout' => (int) $p['timeout'],
				),
				$prepared
			)
		);
		$out       = array();
		foreach ( array_values( $prepared ) as $i => $p ) {
			try {
				$out[] = $this->verify( $p, $responses[ $i ] );
			} catch ( SyncException $e ) {
				// Kept as evidence for the attempt record: what answered, and the start of it.
				$out[] = new HttpResponse( 0, $responses[ $i ]->headers, substr( $responses[ $i ]->body, 0, 2000 ), ErrorCode::BadSignature->value . ': ' . $e->getMessage() . ' (HTTP ' . $responses[ $i ]->status . ')', $responses[ $i ]->duration_ms );
			}
		}
		return $out;
	}

	/**
	 * Check the response signature of a 2xx answer.
	 *
	 * @param array<string, mixed> $prepared Request.
	 * @param HttpResponse         $response Response.
	 * @throws SyncException With E2001 when a 2xx response is not correctly signed.
	 */
	private function verify( array $prepared, HttpResponse $response ): HttpResponse {
		if ( ! $response->ok() ) {
			return $response;
		}
		$secret    = (string) $prepared['secret'];
		$nonce     = (string) $prepared['headers'][ Signer::H_NONCE ];
		$signature = $response->header( Signer::H_RESPONSE );
		if ( $this->signer->verifyResponse( $secret, $nonce, $response->status, $response->body, $signature ) ) {
			return $response;
		}
		// A theme or plugin file that prints a byte-order mark or blank lines adds them around
		// the signed JSON on the peer; without them the answer is still the one that was signed.
		$clean = HttpResponse::stripNoise( $response->body );
		if ( $clean !== $response->body && $this->signer->verifyResponse( $secret, $nonce, $response->status, $clean, $signature ) ) {
			return new HttpResponse( $response->status, $response->headers, $clean, null, $response->duration_ms );
		}
		if ( '' === $signature ) {
			throw new SyncException( ErrorCode::BadSignature, 'The answer was not signed: a cache, CDN or security plugin in front of that website answered instead of Product Sync. Exclude /wp-json/svmp/ (and ?rest_route=/svmp/) from caching there.' );
		}
		throw new SyncException( ErrorCode::BadSignature, 'The answer did not arrive as it was sent: a cache, CDN or optimisation plugin in front of that website stored or changed it. Exclude /wp-json/svmp/ (and ?rest_route=/svmp/) from caching and optimisation there.' );
	}

	/**
	 * Build the URL for pretty (`…/wp-json/`) or plain (`…/?rest_route=`) REST bases.
	 *
	 * @param string               $rest_base Stored REST base.
	 * @param string               $route     Route.
	 * @param array<string, mixed> $query     Query.
	 */
	public static function buildUrl( string $rest_base, string $route, array $query ): string {
		if ( str_contains( $rest_base, 'rest_route=' ) ) {
			$url = preg_replace( '/rest_route=[^&]*/', 'rest_route=' . rawurlencode( $route ), $rest_base );
			$url = (string) $url;
		} else {
			$url = rtrim( $rest_base, '/' ) . $route;
		}
		if ( array() !== $query ) {
			$url .= ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
		}
		return $url;
	}
}
