<?php
/**
 * ID generation.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Core;

use Svmpforge\ProductSync\Core\FrozenClock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class UlidTest extends TestCase {

	public function test_format_and_timestamp(): void {
		$clock = new FrozenClock();
		$ulid  = ( new Ulid( $clock ) )->generate();

		$this->assertMatchesRegularExpression( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $ulid );
		$this->assertSame( (int) $clock->now()->format( 'Uv' ), Ulid::timestampMs( $ulid ) );
	}

	public function test_ids_sort_by_time(): void {
		$clock = new FrozenClock();
		$ids   = new Ulid( $clock );
		$a     = $ids->generate();
		$clock->advance( 1 );
		$this->assertGreaterThan( $a, $ids->generate() );
	}

	public function test_prefixed(): void {
		$id = ( new Ulid( new FrozenClock() ) )->prefixed( 'evt' );
		$this->assertTrue( Ulid::isValid( $id, 'evt' ) );
		$this->assertFalse( Ulid::isValid( $id, 'dlv' ) );

		$this->expectException( \InvalidArgumentException::class );
		( new Ulid( new FrozenClock() ) )->prefixed( 'nope' );
	}

	public function test_site_id(): void {
		$seen = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$id = Ulid::siteId();
			$this->assertTrue( Ulid::isValidSiteId( $id ), $id );
			$seen[ $id ] = true;
		}
		$this->assertCount( 200, $seen );
		$this->assertFalse( Ulid::isValidSiteId( 'site_ABCDEFGH' ) );
		$this->assertFalse( Ulid::isValidSiteId( 'site_abcdefg1' ) );
	}
}
