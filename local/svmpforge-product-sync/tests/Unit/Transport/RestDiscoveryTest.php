<?php
/**
 * REST root discovery from the Link header.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Transport;

use Svmpforge\ProductSync\Tests\Unit\TestCase;
use Svmpforge\ProductSync\Transport\RestDiscovery;

final class RestDiscoveryTest extends TestCase {

	public function test_link_header_variants(): void {
		$this->assertSame( 'https://shop.example/wp-json/', RestDiscovery::fromLinkHeader( '<https://shop.example/wp-json/>; rel="https://api.w.org/"' ) );
		$this->assertSame(
			'http://127.0.0.1:8082/index.php?rest_route=/',
			RestDiscovery::fromLinkHeader( '<http://127.0.0.1:8082/index.php?rest_route=/>; rel="https://api.w.org/"' )
		);
		$this->assertSame(
			'https://shop.example/wp-json/',
			RestDiscovery::fromLinkHeader( '<https://shop.example/wp-json/wp/v2/pages/2>; rel="alternate"; type="application/json", <https://shop.example/wp-json/>; rel="https://api.w.org/"' )
		);
		$this->assertNull( RestDiscovery::fromLinkHeader( '<https://shop.example/?p=2>; rel=shortlink' ) );
		$this->assertNull( RestDiscovery::fromLinkHeader( '' ) );
	}
}
