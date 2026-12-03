<?php
/**
 * X-Svmp-Load parsing.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Detection;

use Svmpforge\ProductSync\Apply\LoadHint;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class LoadHintTest extends TestCase {

	public function test_parse(): void {
		$this->assertSame( array( 'q' => 12.0, 't' => 850.0, 'm' => 63.0, 'l' => 1.42 ), LoadHint::parse( 'q=12; t=850; m=63; l=1.42' ) );
		$this->assertSame( array( 'q' => 1.0 ), LoadHint::parse( 'q=1; t=fast; x=9; m=-1' ), 'Malformed parts are ignored.' );
		$this->assertSame( array(), LoadHint::parse( '' ) );
	}
}
