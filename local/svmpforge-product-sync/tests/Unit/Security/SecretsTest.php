<?php
/**
 * Secrets encryption tests.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Security;

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\Secrets;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class SecretsTest extends TestCase {

	public function test_round_trip(): void {
		$secrets = new Secrets( str_repeat( 'k', 32 ), 'constant' );
		$plain   = random_bytes( 32 );
		$stored  = $secrets->encrypt( $plain );

		$this->assertStringStartsWith( 'v1:', $stored );
		$this->assertStringNotContainsString( $plain, $stored );
		$this->assertSame( $plain, $secrets->decrypt( $stored ) );
		$this->assertNotSame( $stored, $secrets->encrypt( $plain ), 'Each encryption uses a fresh nonce.' );
	}

	public function test_other_key_cannot_decrypt(): void {
		$stored = ( new Secrets( str_repeat( 'a', 32 ), 'constant' ) )->encrypt( 'secret' );

		try {
			( new Secrets( str_repeat( 'b', 32 ), 'constant' ) )->decrypt( $stored );
			$this->fail( 'Expected E2009.' );
		} catch ( SyncException $e ) {
			$this->assertSame( ErrorCode::KeyCheckFailed, $e->error );
		}
	}

	public function test_garbage_is_rejected(): void {
		$this->expectException( SyncException::class );
		( new Secrets( str_repeat( 'a', 32 ), 'constant' ) )->decrypt( 'not-encrypted' );
	}

	public function test_key_check_value(): void {
		$a = new Secrets( str_repeat( 'a', 32 ), 'constant' );
		$b = new Secrets( str_repeat( 'b', 32 ), 'constant' );

		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $a->keyCheckValue() );
		$this->assertTrue( $a->matchesKeyCheck( $a->keyCheckValue() ) );
		$this->assertFalse( $b->matchesKeyCheck( $a->keyCheckValue() ) );
	}

	public function test_key_source(): void {
		$this->assertTrue( ( new Secrets( str_repeat( 'a', 32 ), 'constant' ) )->usesDedicatedKey() );
		$this->assertFalse( ( new Secrets( str_repeat( 'a', 32 ), 'salts' ) )->usesDedicatedKey() );
	}

	public function test_short_key_material_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		new Secrets( 'short', 'constant' );
	}
}
