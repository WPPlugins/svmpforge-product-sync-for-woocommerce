<?php
/**
 * Secrets never reach logs.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Logging;

use Svmpforge\ProductSync\Logging\Redactor;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class RedactorTest extends TestCase {

	public function test_sensitive_keys_are_masked_recursively(): void {
		$out = Redactor::redact(
			array(
				'site_id' => 'site_abcdefgh',
				'key_id'  => 'k_01',
				'headers' => array(
					'Authorization'    => 'Basic abc',
					'X-Svmp-Signature' => 'sig',
				),
				'hub_mac' => 'xx',
				'secret'  => 'raw',
				'count'   => 3,
			)
		);

		$this->assertSame( 'site_abcdefgh', $out['site_id'] );
		$this->assertSame( 'k_01', $out['key_id'] );
		$this->assertSame( Redactor::MASK, $out['headers']['Authorization'] );
		$this->assertSame( Redactor::MASK, $out['headers']['X-Svmp-Signature'] );
		$this->assertSame( Redactor::MASK, $out['hub_mac'] );
		$this->assertSame( Redactor::MASK, $out['secret'] );
		$this->assertSame( 3, $out['count'] );
	}

	public function test_free_text(): void {
		$text = "Authorization: Bearer abc.def\nX-Svmp-Signature: rqZO7Zl=\ncode SVMP-1A2B-3C4D-5E6F-7G8H-9J0K-1M2N-3P failed with SVMP-E2001\n"
			. 'stored v1:' . str_repeat( 'A', 60 ) . "==\n"
			. '{"node_mac":"abc","secret":"xyz","site_id":"site_abcdefgh"}';
		$out  = Redactor::redactString( $text );

		$this->assertStringNotContainsString( 'abc.def', $out );
		$this->assertStringNotContainsString( 'rqZO7Zl', $out );
		$this->assertStringNotContainsString( '1A2B', $out );
		$this->assertStringContainsString( 'SVMP-E2001', $out, 'Error codes stay readable.' );
		$this->assertStringNotContainsString( str_repeat( 'A', 60 ), $out );
		$this->assertStringNotContainsString( '"xyz"', $out );
		$this->assertStringContainsString( 'site_abcdefgh', $out );
	}
}
