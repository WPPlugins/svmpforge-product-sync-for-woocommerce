<?php
/**
 * Signer tests against the published vectors (api-specification §3.7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Security;

use Svmpforge\ProductSync\Core\FrozenClock;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\CanonicalRequest;
use Svmpforge\ProductSync\Security\Signer;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class SignerTest extends TestCase {

	private const NONCE = '6b1f0c9a2d4e8f7031a5c6d7e8f90a1b';
	private const BODY  = '{"delivery_id":"dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH","event":{"event_id":"evt_01JAB3K2N4P6R8T0V2X4Z6B8CD","type":"product.updated"}}';

	private static function secret(): string {
		return implode( '', array_map( 'chr', range( 0, 31 ) ) );
	}

	public function test_post_vector(): void {
		$this->assertSame( 127, strlen( self::BODY ) );
		$headers = ( new Signer( new FrozenClock() ) )->signRequest( self::secret(), 'site_abcdefgh', 'k_x', 'POST', '/svmp/v1/node/apply', array(), self::BODY, self::NONCE );

		$this->assertSame( '2026-10-16T14:31:20Z', $headers[ Signer::H_TIMESTAMP ] );
		$this->assertSame( 'rqZO7ZlJQxoryk2VgKrUtgIjZWVOgNzIhal6lg2F+2g=', $headers[ Signer::H_SIGNATURE ] );
	}

	public function test_get_vector_with_query(): void {
		$query   = array(
			'per_page' => '500',
			'cursor'   => 'eyJpZCI6NTUyMX0',
		);
		$headers = ( new Signer( new FrozenClock() ) )->signRequest( self::secret(), 'site_abcdefgh', 'k_x', 'GET', '/svmp/v1/node/digest', $query, '', self::NONCE );

		$this->assertSame( 'MwTb6Q99RmrIwB+LWziL0VMnOPkMR+ZCC9YAyqGv4Gw=', $headers[ Signer::H_SIGNATURE ] );
	}

	public function test_response_vector(): void {
		$body = '{"delivery_id":"dlv_01JAB3K9Q7M2V5X8Z0C4D6F8GH","status":"applied","local_id":5521,"applied_version":4}';
		$sig  = ( new Signer( new FrozenClock() ) )->signResponse( self::secret(), self::NONCE, 200, $body );

		$this->assertSame( 'nFANS1cLXi6RA23E85bkaijldHPedvcYYLLYg7Yqt8k=', $sig );
		$this->assertTrue( ( new Signer( new FrozenClock() ) )->verifyResponse( self::secret(), self::NONCE, 200, $body, $sig ) );
		$this->assertFalse( ( new Signer( new FrozenClock() ) )->verifyResponse( self::secret(), self::NONCE, 201, $body, $sig ) );
	}

	public function test_round_trip_with_wordpress_style_headers(): void {
		$signer  = new Signer( new FrozenClock() );
		$headers = $signer->signRequest( self::secret(), 'site_abcdefgh', 'k_x', 'POST', '/svmp/v1/node/apply', array(), self::BODY );

		// WP_REST_Request::get_headers() lower-cases names, turns dashes into underscores and wraps values in arrays.
		$wp = array();
		foreach ( $headers as $name => $value ) {
			$wp[ str_replace( '-', '_', strtolower( $name ) ) ] = array( $value );
		}

		$signer->verifyRequest( self::secret(), $wp, 'post', '/svmp/v1/node/apply', array(), self::BODY );
		$this->addToAssertionCount( 1 );
	}

	public function test_tampered_body_fails(): void {
		$signer  = new Signer( new FrozenClock() );
		$headers = $signer->signRequest( self::secret(), 's', 'k', 'POST', '/svmp/v1/node/apply', array(), self::BODY );

		try {
			$signer->verifyRequest( self::secret(), $headers, 'POST', '/svmp/v1/node/apply', array(), self::BODY . ' ' );
			$this->fail( 'Expected E2001.' );
		} catch ( SyncException $e ) {
			$this->assertSame( ErrorCode::BadSignature, $e->error );
		}
	}

	public function test_clock_skew_is_rejected(): void {
		$clock   = new FrozenClock();
		$headers = ( new Signer( $clock ) )->signRequest( self::secret(), 's', 'k', 'GET', '/svmp/v1/node/health', array(), '' );
		$clock->advance( 301 );

		try {
			( new Signer( $clock ) )->verifyRequest( self::secret(), $headers, 'GET', '/svmp/v1/node/health', array(), '' );
			$this->fail( 'Expected E2002.' );
		} catch ( SyncException $e ) {
			$this->assertSame( ErrorCode::ClockSkew, $e->error );
		}
	}

	public function test_skew_inside_window_is_accepted(): void {
		$clock   = new FrozenClock();
		$headers = ( new Signer( $clock ) )->signRequest( self::secret(), 's', 'k', 'GET', '/svmp/v1/node/health', array(), '' );
		$clock->advance( 300 );

		( new Signer( $clock ) )->verifyRequest( self::secret(), $headers, 'GET', '/svmp/v1/node/health', array(), '' );
		$this->addToAssertionCount( 1 );
	}

	public function test_malformed_nonce_is_rejected(): void {
		$signer                       = new Signer( new FrozenClock() );
		$headers                      = $signer->signRequest( self::secret(), 's', 'k', 'GET', '/svmp/v1/node/health', array(), '' );
		$headers[ Signer::H_NONCE ] = strtoupper( $headers[ Signer::H_NONCE ] );

		$this->expectException( SyncException::class );
		$signer->verifyRequest( self::secret(), $headers, 'GET', '/svmp/v1/node/health', array(), '' );
	}

	public function test_secret_must_be_32_bytes(): void {
		$this->expectException( \InvalidArgumentException::class );
		( new Signer( new FrozenClock() ) )->signRequest( 'short', 's', 'k', 'GET', '/x', array(), '' );
	}

	public function test_canonical_query_is_sorted_encoded_and_skips_rest_route(): void {
		$this->assertSame(
			'a=1&b=x%20y&c%5B%5D=1&c%5B%5D=2',
			CanonicalRequest::query(
				array(
					'rest_route' => '/svmp/v1/node/digest',
					'c'          => array( '2', '1' ),
					'b'          => 'x y',
					'a'          => '1',
				)
			)
		);
		$this->assertSame( '', CanonicalRequest::query( array() ) );
	}

	public function test_parse_timestamp(): void {
		$this->assertNotNull( Signer::parseTimestamp( '2026-10-16T14:31:20Z' ) );
		$this->assertSame( '2026-10-16T12:31:20Z', Signer::parseTimestamp( '2026-10-16T14:31:20+02:00' )?->format( 'Y-m-d\TH:i:s\Z' ) );
		$this->assertNull( Signer::parseTimestamp( '2026-10-16 14:31:20' ) );
		$this->assertNull( Signer::parseTimestamp( '1760625080' ) );
	}
}
