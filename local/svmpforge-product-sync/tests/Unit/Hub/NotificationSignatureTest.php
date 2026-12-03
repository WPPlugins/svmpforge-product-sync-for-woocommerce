<?php
/**
 * Webhook signature (api-specification §11.3 test vector).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Svmpforge\ProductSync\Hub\Notifications\NotificationCenter;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class NotificationSignatureTest extends TestCase {

	public function test_documented_vector(): void {
		$this->assertSame(
			'v1=3885c32d1397fc0a542b2c0962118be422ca2820a24a632a882e9bb2cf3a01e6',
			NotificationCenter::signature( 'whsec_example_only', 'ntf_01JAB3M0000000000000000001', 1792161080, '{"type":"alert.site_offline","site_id":"site_04k2m9qa"}' )
		);
	}
}
