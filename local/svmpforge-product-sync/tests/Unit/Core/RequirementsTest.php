<?php
/**
 * Minimum versions.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Core;

use Svmpforge\ProductSync\Core\Requirements;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class RequirementsTest extends TestCase {

	public function test_supported_environment(): void {
		$this->assertTrue( ( new Requirements( '8.1.0', '6.9', '10.8.0', true ) )->met() );
		$this->assertTrue( ( new Requirements( '8.4.1', '7.0-RC1', '11.2.0-beta.1', true ) )->met() );
	}

	public function test_each_problem_is_reported(): void {
		$this->assertCount( 1, ( new Requirements( '8.0.30', '6.9', '10.8', true ) )->problems() );
		$this->assertCount( 1, ( new Requirements( '8.2', '6.8.3', '10.8', true ) )->problems() );
		$this->assertCount( 1, ( new Requirements( '8.2', '6.9', '10.7.1', true ) )->problems() );
		$this->assertCount( 1, ( new Requirements( '8.2', '6.9', null, true ) )->problems() );
		$this->assertCount( 1, ( new Requirements( '8.2', '6.9', '10.8', false ) )->problems() );
		$this->assertCount( 4, ( new Requirements( '7.4', '6.0', null, false ) )->problems() );
	}
}
