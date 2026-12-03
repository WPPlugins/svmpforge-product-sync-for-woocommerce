<?php
/**
 * Time limits of requests doing sync work.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Core;

use Svmpforge\ProductSync\Core\Runtime;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class RuntimeTest extends TestCase {

	protected function tearDown(): void {
		set_time_limit( 0 );
		Runtime::reset();
		parent::tearDown();
	}

	public function test_a_30_second_host_limit_is_raised_and_the_budget_keeps_a_margin(): void {
		set_time_limit( 30 );
		Runtime::reset();
		Runtime::forWork( 120 );

		$this->assertSame( '120', ini_get( 'max_execution_time' ) );
		$left = (int) Runtime::msLeft();
		$this->assertGreaterThan( 85000, $left, '120 s less a quarter for the answer' );
		$this->assertLessThanOrEqual( 90000, $left );
	}

	public function test_a_higher_limit_is_kept(): void {
		set_time_limit( 300 );
		Runtime::reset();
		Runtime::forWork( 120 );

		$this->assertSame( '300', ini_get( 'max_execution_time' ) );
		$this->assertGreaterThan( 200000, (int) Runtime::msLeft() );
	}

	public function test_no_limit_means_no_cap(): void {
		set_time_limit( 0 );
		Runtime::reset();
		Runtime::forWork();

		$this->assertNull( Runtime::msLeft() );
	}
}
