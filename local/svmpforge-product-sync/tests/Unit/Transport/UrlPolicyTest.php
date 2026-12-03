<?php
/**
 * SSRF guard.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Transport;

use Brain\Monkey\Functions;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Tests\Unit\TestCase;
use Svmpforge\ProductSync\Transport\SignedClient;
use Svmpforge\ProductSync\Transport\UrlPolicy;

final class UrlPolicyTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_parse_url' )->alias( static fn ( $url, $component = -1 ) => parse_url( $url, $component ) );
	}

	private static function resolver( string ...$ips ): callable {
		return static fn ( string $host ): array => $ips;
	}

	public function test_public_https_host_is_allowed(): void {
		$this->assertSame( 'shop.example', ( new UrlPolicy() )->assertAllowed( 'https://Shop.Example./wp-json/', array(), self::resolver( '93.184.216.34' ) ) );
	}

	/**
	 * @dataProvider blocked
	 */
	public function test_blocked_urls( string $url, array $ips, ErrorCode $code ): void {
		try {
			( new UrlPolicy() )->assertAllowed( $url, array(), self::resolver( ...$ips ) );
			$this->fail( 'Expected rejection.' );
		} catch ( SyncException $e ) {
			$this->assertSame( $code, $e->error );
		}
	}

	public static function blocked(): array {
		return array(
			'plain http'         => array( 'http://shop.example/', array( '93.184.216.34' ), ErrorCode::ConnectionError ),
			'credentials in url' => array( 'https://u:p@shop.example/', array( '93.184.216.34' ), ErrorCode::ConnectionError ),
			'resolves to lan'    => array( 'https://shop.example/', array( '192.168.1.5' ), ErrorCode::MediaHostNotAllowed ),
			'one bad answer'     => array( 'https://shop.example/', array( '93.184.216.34', '10.0.0.1' ), ErrorCode::MediaHostNotAllowed ),
			'loopback literal'   => array( 'https://127.0.0.1/', array(), ErrorCode::MediaHostNotAllowed ),
			'metadata ip'        => array( 'https://169.254.169.254/', array(), ErrorCode::MediaHostNotAllowed ),
			'ipv6 loopback'      => array( 'https://[::1]/', array(), ErrorCode::MediaHostNotAllowed ),
			'unresolvable'       => array( 'https://nowhere.example/', array(), ErrorCode::ConnectionError ),
			'not a url'          => array( 'shop.example', array(), ErrorCode::ConnectionError ),
		);
	}

	public function test_media_allow_list(): void {
		$policy = new UrlPolicy();
		$this->assertSame( 'cdn.example', $policy->assertAllowed( 'https://cdn.example/a.jpg', array( 'CDN.example' ), self::resolver( '93.184.216.34' ) ) );

		$this->expectException( SyncException::class );
		$policy->assertAllowed( 'https://other.example/a.jpg', array( 'cdn.example' ), self::resolver( '93.184.216.34' ) );
	}

	public function test_opt_ins(): void {
		$this->assertSame( 'shop.test', ( new UrlPolicy( true, true ) )->assertAllowed( 'http://shop.test/', array(), self::resolver( '10.0.0.2' ) ) );
	}

	public function test_is_private(): void {
		foreach ( array( '10.1.2.3', '172.16.0.1', '192.168.0.1', '127.0.0.1', '0.0.0.0', '100.64.0.1', '169.254.1.1', '::1', 'fe80::1', 'fd00::1', '::ffff:127.0.0.1', 'garbage' ) as $ip ) {
			$this->assertTrue( UrlPolicy::isPrivate( $ip ), $ip );
		}
		foreach ( array( '93.184.216.34', '8.8.8.8', '100.128.0.1', '2606:4700:4700::1111' ) as $ip ) {
			$this->assertFalse( UrlPolicy::isPrivate( $ip ), $ip );
		}
	}

	public function test_signed_client_urls_for_both_permalink_styles(): void {
		$this->assertSame( 'https://shop.example/wp-json/svmp/v1/node/health', SignedClient::buildUrl( 'https://shop.example/wp-json/', '/svmp/v1/node/health', array() ) );
		$this->assertStringStartsWith( 'https://shop.example/?rest_route=', SignedClient::buildUrl( 'https://shop.example/?rest_route=/', '/svmp/v1/node/health', array() ) );
	}
}
