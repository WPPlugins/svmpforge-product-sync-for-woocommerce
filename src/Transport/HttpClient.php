<?php
/**
 * Outbound HTTP through the WordPress HTTP API (api-specification §3.7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Transport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wrapper around wp_safe_remote_request() with explicit timeouts, no redirects, TLS verification and size limits.
 */
class HttpClient {

	/** Response size limit for signed traffic (8 MiB); a larger answer is an error, never cut. */
	public const MAX_RESPONSE_BYTES = 8388608;

	/**
	 * Constructor.
	 *
	 * @param UrlPolicy $policy URL checks run before every request.
	 */
	public function __construct( private readonly UrlPolicy $policy ) {
	}

	/**
	 * Send a request.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $url     Absolute URL.
	 * @param array<string, string> $headers Request headers.
	 * @param string                $body    Raw body.
	 * @param int                   $timeout Seconds.
	 * @throws \Svmpforge\ProductSync\Errors\SyncException When the URL is not allowed.
	 */
	public function request( string $method, string $url, array $headers, string $body, int $timeout ): HttpResponse {
		$checked               = $this->policy->inspect( $url );
		$headers['User-Agent'] = self::agent();
		$pin                   = UrlPolicy::pinCurl( $checked['host'], $url, $checked['ips'] );
		add_action( 'http_api_curl', $pin );
		$start = microtime( true );
		try {
			$result = wp_safe_remote_request(
				$url,
				array(
					'method'              => strtoupper( $method ),
					'headers'             => $headers,
					'body'                => '' === $body ? null : $body,
					'timeout'             => $timeout,
					'redirection'         => 0,
					'sslverify'           => true,
					'reject_unsafe_urls'  => true,
					'limit_response_size' => self::MAX_RESPONSE_BYTES,
				)
			);
		} finally {
			remove_action( 'http_api_curl', $pin );
		}
		// Repeated headers (several Link headers, for example) are joined as RFC 9110 allows.
		return self::fromWordPress( $result, (int) round( ( microtime( true ) - $start ) * 1000 ) );
	}

	/**
	 * Send several requests through the WordPress HTTP API, in order.
	 *
	 * @param list<array{method: string, url: string, headers: array<string, string>, body: string, timeout: int}> $requests Requests.
	 * @return list<HttpResponse> Responses in the same order (status 0 with an error for failures).
	 */
	public function requestMany( array $requests ): array {
		return array_map( fn ( array $r ): HttpResponse => $this->one( $r ), array_values( $requests ) );
	}

	/**
	 * One request of requestMany(), through request().
	 *
	 * @param array{method: string, url: string, headers: array<string, string>, body: string, timeout: int} $r Request.
	 */
	private function one( array $r ): HttpResponse {
		try {
			return $this->request( $r['method'], $r['url'], $r['headers'], $r['body'], $r['timeout'] );
		} catch ( \Svmpforge\ProductSync\Errors\SyncException $e ) {
			return new HttpResponse( 0, array(), '', 'svmp_url_refused: ' . $e->getMessage() );
		}
	}

	/**
	 * A response in the WordPress HTTP API's array form (or a WP_Error) as an HttpResponse.
	 *
	 * @param mixed $result   Array or WP_Error.
	 * @param int   $duration Milliseconds.
	 */
	private static function fromWordPress( $result, int $duration ): HttpResponse {
		if ( is_wp_error( $result ) ) {
			return new HttpResponse( 0, array(), '', $result->get_error_code() . ': ' . $result->get_error_message(), $duration );
		}
		if ( strlen( (string) wp_remote_retrieve_body( $result ) ) >= self::MAX_RESPONSE_BYTES ) {
			// The HTTP API stops reading at the limit without saying so: a cut answer is no answer.
			return new HttpResponse( 0, array(), '', 'svmp_response_too_large: The answer was larger than ' . size_format( self::MAX_RESPONSE_BYTES ) . '.', $duration );
		}
		$raw_headers = wp_remote_retrieve_headers( $result );
		$headers     = array();
		foreach ( (array) ( is_object( $raw_headers ) && method_exists( $raw_headers, 'getAll' ) ? $raw_headers->getAll() : $raw_headers ) as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		}
		return new HttpResponse( (int) wp_remote_retrieve_response_code( $result ), $headers, (string) wp_remote_retrieve_body( $result ), null, $duration );
	}

	/**
	 * User agent of the plugin's requests.
	 */
	private static function agent(): string {
		return 'SvmpforgeProductSync/' . ( defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev' ) . '; ' . home_url();
	}
}
