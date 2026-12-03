<?php
/**
 * Failure categories, kinds and redaction of diagnostics.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Svmpforge\ProductSync\Hub\Dispatcher\FailureAdvice;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class FailureAdviceTest extends TestCase {

	public function test_categories_follow_the_error_code(): void {
		$cases = array(
			'SVMP-E1001' => 'unavail',
			'SVMP-E1002' => 'timeout',
			'SVMP-E1003' => 'unavail',
			'SVMP-E1004' => 'rate',
			'SVMP-E1007' => 'rate',
			'SVMP-E2003' => 'auth',
			'SVMP-E3001' => 'sku',
			'SVMP-E3101' => 'data',
			'SVMP-E3104' => 'invalid',
			'SVMP-E3105' => 'invalid',
			'SVMP-E3204' => 'var',
			'SVMP-E3301' => 'parent',
			'SVMP-E3401' => 'stock',
			'SVMP-E4102' => 'image',
			'SVMP-E5002' => 'server',
			'SVMP-E5005' => 'source',
			''           => 'server',
		);
		foreach ( $cases as $code => $category ) {
			$this->assertSame( $category, FailureAdvice::category( $code ), $code );
		}
	}

	public function test_kinds(): void {
		$this->assertSame( 'temp', FailureAdvice::kind( array( 'status' => 'retry_scheduled', 'phase' => 'fields' ) ) );
		$this->assertSame( 'part', FailureAdvice::kind( array( 'status' => 'retry_scheduled', 'phase' => 'media' ) ) );
		$this->assertSame( 'admin', FailureAdvice::kind( array( 'status' => 'held', 'phase' => 'fields' ) ) );
		$this->assertSame( 'part', FailureAdvice::kind( array( 'status' => 'partial', 'phase' => 'media' ) ) );
		$this->assertNull( FailureAdvice::kind( array( 'status' => 'succeeded', 'phase' => 'fields' ) ) );
	}

	public function test_diagnostics_never_show_secrets(): void {
		$code = implode( '-', array( 'SVMP', 'TEST', 'CODE', 'ONLY' ) );
		$text = "X-Svmp-Signature: [redacted]\n{\"secret\":\"abc123\",\"code\":\"svmp_e2003\",\"app_password\":\"xxxx yyyy\",\"key_id\":\"k_1\"}\nAuthorization: Basic dXNlcjpwYXNz\nconnection code {$code} and error SVMP-E2003";
		$out  = FailureAdvice::redact( $text );
		$this->assertStringNotContainsString( 'abc123', $out );
		$this->assertStringNotContainsString( 'yyyy', $out );
		$this->assertStringNotContainsString( 'dXNlcjpwYXNz', $out );
		$this->assertStringNotContainsString( 'TEST-CODE', $out );
		$this->assertStringContainsString( 'X-Svmp-Signature: [redacted]', $out, 'Already redacted values stay as they are.' );
		$this->assertStringContainsString( 'SVMP-E2003', $out, 'Error codes stay readable.' );
		$this->assertStringContainsString( '"code":"svmp_e2003"', $out );
	}
}
