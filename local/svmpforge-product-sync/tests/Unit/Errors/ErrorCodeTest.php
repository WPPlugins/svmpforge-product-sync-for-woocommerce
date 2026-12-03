<?php
/**
 * Error catalogue.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Errors;

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\RetryClass;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class ErrorCodeTest extends TestCase {

	public function test_every_code_is_well_formed(): void {
		foreach ( ErrorCode::cases() as $code ) {
			$this->assertMatchesRegularExpression( '/^SVMP-E[1-5]\d{3}$/', $code->value );
			$this->assertMatchesRegularExpression( '/^svmp_e\d{4}$/', $code->restCode() );
			$this->assertSame( $code, ErrorCode::fromAny( $code->restCode() ) );
			$this->assertSame( $code, ErrorCode::fromAny( strtolower( $code->value ) ) );
			$this->assertGreaterThanOrEqual( 200, $code->httpStatus() );
		}
	}

	public function test_auth_failures_hold_the_lane(): void {
		foreach ( array( 'E2001', 'E2002', 'E2003', 'E2004', 'E2007', 'E2008', 'E2009' ) as $c ) {
			$this->assertSame( RetryClass::HoldLane, ErrorCode::from( 'SVMP-' . $c )->retryClass(), $c );
		}
		$this->assertSame( RetryClass::Drop, ErrorCode::ModeNotAllowed->retryClass() );
	}

	public function test_a_repeated_request_is_sent_again_with_a_new_nonce(): void {
		// A proxy or CDN that repeats a request makes the store refuse the copy: not the change's fault.
		$this->assertSame( RetryClass::Temporary, ErrorCode::ReplayedNonce->retryClass() );
	}

	public function test_unknown_strings(): void {
		$this->assertNull( ErrorCode::fromAny( 'SVMP-E0000' ) );
		$this->assertNull( ErrorCode::fromAny( '' ) );
	}
}
