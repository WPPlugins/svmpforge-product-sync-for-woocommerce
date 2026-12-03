<?php
/**
 * Signed client behind caches and noisy peers.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Transport;

use Svmpforge\ProductSync\Core\FrozenClock;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\CanonicalRequest;
use Svmpforge\ProductSync\Security\PeerKey;
use Svmpforge\ProductSync\Security\Signer;
use Svmpforge\ProductSync\Tests\Unit\TestCase;
use Svmpforge\ProductSync\Transport\HttpClient;
use Svmpforge\ProductSync\Transport\HttpResponse;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * An HTTP client that answers from a callback and records the requests.
 */
final class ScriptedHttp extends HttpClient {

	/**
	 * Requests seen.
	 *
	 * @var list<array<string, mixed>>
	 */
	public array $seen = array();

	/**
	 * Constructor.
	 *
	 * @param \Closure $answer fn( array $request ): HttpResponse.
	 */
	public function __construct( private readonly \Closure $answer ) {
		// No URL policy: nothing leaves the test.
	}

	/**
	 * Answer one request.
	 *
	 * @param string                $method  Method.
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Headers.
	 * @param string                $body    Body.
	 * @param int                   $timeout Timeout.
	 */
	public function request( string $method, string $url, array $headers, string $body, int $timeout ): HttpResponse {
		$request      = compact( 'method', 'url', 'headers', 'body', 'timeout' );
		$this->seen[] = $request;
		return ( $this->answer )( $request );
	}
}

final class SignedClientTest extends TestCase {

	private static function key(): PeerKey {
		return new PeerKey( 'site_abcdefgh', 'k_x', implode( '', array_map( 'chr', range( 0, 31 ) ) ) );
	}

	/**
	 * A peer that signs `$body` for the request's nonce, then lets `$wrap` change what is sent.
	 *
	 * @param string        $body JSON the peer signs.
	 * @param \Closure|null $wrap fn( string $body ): string.
	 */
	private static function peer( string $body, ?\Closure $wrap = null ): \Closure {
		return static function ( array $request ) use ( $body, $wrap ): HttpResponse {
			$signer = new Signer( new FrozenClock() );
			$sig    = $signer->signResponse( self::key()->secret, $request['headers'][ Signer::H_NONCE ], 200, $body );
			return new HttpResponse( 200, array( strtolower( Signer::H_RESPONSE ) => $sig ), null === $wrap ? $body : $wrap( $body ) );
		};
	}

	public function test_every_get_has_its_own_signed_url(): void {
		$http   = new ScriptedHttp( self::peer( '{"status":"ok"}' ) );
		$client = new SignedClient( $http, new Signer( new FrozenClock() ) );
		$client->send( self::key(), 'site_abcdefgh', 'GET', 'https://shop.example/wp-json/', '/svmp/v1/node/health', array(), null, 10 );
		$client->send( self::key(), 'site_abcdefgh', 'GET', 'https://shop.example/wp-json/', '/svmp/v1/node/health', array(), null, 10 );

		$this->assertNotSame( $http->seen[0]['url'], $http->seen[1]['url'], 'a cache keyed on the URL never hits' );
		$this->assertMatchesRegularExpression( '#^https://shop\.example/wp-json/svmp/v1/node/health\?_svmp_nc=[0-9a-f]{12}$#', $http->seen[0]['url'] );

		// The parameter is part of what is signed, so the receiver verifies the URL it sees.
		parse_str( (string) parse_url( $http->seen[0]['url'], PHP_URL_QUERY ), $query );
		$headers   = $http->seen[0]['headers'];
		$canonical = CanonicalRequest::build( 'GET', '/svmp/v1/node/health', $query, $headers[ Signer::H_TIMESTAMP ], $headers[ Signer::H_NONCE ], '' );
		$this->assertSame( base64_encode( hash_hmac( 'sha256', $canonical, self::key()->secret, true ) ), $headers[ Signer::H_SIGNATURE ] );
	}

	public function test_posts_keep_their_url_and_escape_markup(): void {
		$http   = new ScriptedHttp( self::peer( '{"status":"applied"}' ) );
		$client = new SignedClient( $http, new Signer( new FrozenClock() ) );
		$client->send( self::key(), 'site_abcdefgh', 'POST', 'https://shop.example/?rest_route=/', '/svmp/v1/node/apply', array(), array( 'description' => '<p>Men\'s "fit" & <iframe src="x"></iframe></p>' ), 20 );

		$this->assertSame( 'https://shop.example/?rest_route=%2Fsvmp%2Fv1%2Fnode%2Fapply', $http->seen[0]['url'] );
		$this->assertDoesNotMatchRegularExpression( '/[<>\'&]/', $http->seen[0]['body'], 'no raw tags or quotes for a firewall to match' );
		$this->assertSame( array( 'description' => '<p>Men\'s "fit" & <iframe src="x"></iframe></p>' ), json_decode( $http->seen[0]['body'], true ) );
	}

	public function test_a_byte_order_mark_or_blank_lines_around_the_answer_are_tolerated(): void {
		$client   = new SignedClient( new ScriptedHttp( self::peer( '{"status":"ok"}', static fn ( string $b ): string => "\xEF\xBB\xBF\n\n" . $b . "\n" ) ), new Signer( new FrozenClock() ) );
		$response = $client->send( self::key(), 'site_abcdefgh', 'GET', 'https://shop.example/wp-json/', '/svmp/v1/node/health', array(), null, 10 );

		$this->assertSame( '{"status":"ok"}', $response->body );
		$this->assertSame( array( 'status' => 'ok' ), $response->json() );
	}

	public function test_a_stored_or_changed_answer_is_refused_with_advice(): void {
		$stored = null;
		$cache  = static function ( array $request ) use ( &$stored ): HttpResponse {
			// A page cache that ignores the request: the first answer, again and again.
			$stored = $stored ?? self::peer( '{"status":"ok"}' )( $request );
			return $stored;
		};
		$client = new SignedClient( new ScriptedHttp( $cache ), new Signer( new FrozenClock() ) );
		$client->send( self::key(), 'site_abcdefgh', 'GET', 'https://shop.example/wp-json/', '/svmp/v1/node/health', array(), null, 10 );
		try {
			$client->send( self::key(), 'site_abcdefgh', 'GET', 'https://shop.example/wp-json/', '/svmp/v1/node/health', array(), null, 10 );
			$this->fail( 'A copy of another answer was accepted.' );
		} catch ( SyncException $e ) {
			$this->assertSame( ErrorCode::BadSignature, $e->error );
			$this->assertStringContainsString( 'Exclude /wp-json/svmp/', $e->getMessage() );
		}
	}

	public function test_noise_is_stripped_before_decoding_any_answer(): void {
		$this->assertSame( array( 'code' => 'x' ), ( new HttpResponse( 500, array(), "\xEF\xBB\xBF{\"code\":\"x\"}" ) )->json() );
		$this->assertSame( '{"a":1}', HttpResponse::stripNoise( " \r\n\xEF\xBB\xBF{\"a\":1}\n" ) );
	}
}
