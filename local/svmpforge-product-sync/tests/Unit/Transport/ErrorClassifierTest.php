<?php
/**
 * Response → error code → retry class.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Transport;

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\RetryClass;
use Svmpforge\ProductSync\Tests\Unit\TestCase;
use Svmpforge\ProductSync\Transport\ErrorClassifier;

final class ErrorClassifierTest extends TestCase {

	/**
	 * @dataProvider cases
	 */
	public function test_classification( int $status, ?string $svmp, ?string $wp_error, ErrorCode $code, RetryClass $class ): void {
		$this->assertSame( $code, ErrorClassifier::code( $status, $svmp, $wp_error ) );
		$this->assertSame( $class, ErrorClassifier::classify( $status, $svmp, $wp_error ) );
	}

	public static function cases(): array {
		return array(
			'svmp code wins'      => array( 400, 'SVMP-E3301', null, ErrorCode::ParentMissing, RetryClass::TemporaryWhileParentPending ),
			'rest form'           => array( 401, 'svmp_e2008', null, ErrorCode::IdentityMismatch, RetryClass::HoldLane ),
			'unknown svmp code'   => array( 503, 'SVMP-E9999', null, ErrorCode::DestinationUnavailable, RetryClass::Temporary ),
			'timeout'             => array( 0, null, 'cURL error 28: Operation timed out', ErrorCode::Timeout, RetryClass::Temporary ),
			'no response'         => array( 0, null, 'http_request_failed', ErrorCode::ConnectionError, RetryClass::Temporary ),
			'429'                 => array( 429, null, null, ErrorCode::RateLimited, RetryClass::Temporary ),
			'redirect'            => array( 301, null, null, ErrorCode::ConnectionError, RetryClass::Temporary ),
			'401'                 => array( 401, null, null, ErrorCode::BadSignature, RetryClass::HoldLane ),
			'404 route missing'   => array( 404, null, null, ErrorCode::SiteDisabled, RetryClass::HoldLane ),
			'plugin 403'          => array( 403, 'SVMP-E2006', null, ErrorCode::PermissionDenied, RetryClass::Permanent ),
			'firewall 403'        => array( 403, null, null, ErrorCode::DestinationUnavailable, RetryClass::Temporary ),
			'firewall 406'        => array( 406, null, null, ErrorCode::DestinationUnavailable, RetryClass::Temporary ),
			'proxy 400'           => array( 400, null, null, ErrorCode::DestinationUnavailable, RetryClass::Temporary ),
			'entry processes 508' => array( 508, null, null, ErrorCode::DestinationUnavailable, RetryClass::Temporary ),
			'CDN timeout 524'     => array( 524, null, null, ErrorCode::Timeout, RetryClass::Temporary ),
			'connect timeout'     => array( 0, null, 'http_request_failed: cURL error 28: Connection timeout after 10001 ms', ErrorCode::Timeout, RetryClass::Temporary ),
			'413'                 => array( 413, null, null, ErrorCode::EventTooLarge, RetryClass::Permanent ),
			'500'                 => array( 500, null, null, ErrorCode::DestinationUnavailable, RetryClass::Temporary ),
			'one-way reverse'     => array( 403, 'SVMP-E2010', null, ErrorCode::ModeNotAllowed, RetryClass::Drop ),
			'missing media'       => array( 207, 'SVMP-E4102', null, ErrorCode::MediaNotFound, RetryClass::Partial ),
		);
	}
}
