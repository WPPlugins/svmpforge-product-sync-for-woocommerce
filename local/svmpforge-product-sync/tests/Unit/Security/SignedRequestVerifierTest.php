<?php
/**
 * Inbound verification order and replay protection.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Security;

use Svmpforge\ProductSync\Core\FrozenClock;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\NonceStore;
use Svmpforge\ProductSync\Security\PeerKey;
use Svmpforge\ProductSync\Security\PeerKeyResolver;
use Svmpforge\ProductSync\Security\SignedRequestVerifier;
use Svmpforge\ProductSync\Security\Signer;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class SignedRequestVerifierTest extends TestCase {

	private function verifier( string $secret, NonceStore $nonces ): SignedRequestVerifier {
		$resolver = new class( $secret ) implements PeerKeyResolver {
			public function __construct( private string $secret ) {
			}
			public function resolve( string $site_id, string $key_id ): PeerKey {
				if ( 'k_good' !== $key_id ) {
					throw new SyncException( ErrorCode::KeyRevoked );
				}
				return new PeerKey( $site_id, $key_id, $this->secret );
			}
		};
		return new SignedRequestVerifier( new Signer( new FrozenClock() ), $resolver, $nonces );
	}

	private function memoryNonces(): NonceStore {
		return new class() implements NonceStore {
			private array $seen = array();
			public function add( string $site_id, string $nonce ): bool {
				if ( isset( $this->seen[ $site_id . '|' . $nonce ] ) ) {
					return false;
				}
				$this->seen[ $site_id . '|' . $nonce ] = true;
				return true;
			}
		};
	}

	public function test_accepts_once_then_rejects_replay(): void {
		$secret   = random_bytes( 32 );
		$verifier = $this->verifier( $secret, $this->memoryNonces() );
		$headers  = ( new Signer( new FrozenClock() ) )->signRequest( $secret, 'site_abcdefgh', 'k_good', 'POST', '/svmp/v1/hub/heartbeat', array(), '{}' );

		$key = $verifier->verify( $headers, 'POST', '/svmp/v1/hub/heartbeat', array(), '{}' );
		$this->assertSame( 'site_abcdefgh', $key->site_id );

		try {
			$verifier->verify( $headers, 'POST', '/svmp/v1/hub/heartbeat', array(), '{}' );
			$this->fail( 'Expected E2005.' );
		} catch ( SyncException $e ) {
			$this->assertSame( ErrorCode::ReplayedNonce, $e->error );
		}
	}

	public function test_bad_signature_does_not_burn_the_nonce(): void {
		$secret   = random_bytes( 32 );
		$nonces   = $this->memoryNonces();
		$verifier = $this->verifier( $secret, $nonces );
		$headers  = ( new Signer( new FrozenClock() ) )->signRequest( $secret, 'site_abcdefgh', 'k_good', 'POST', '/svmp/v1/hub/heartbeat', array(), '{}' );

		try {
			$verifier->verify( $headers, 'POST', '/svmp/v1/hub/heartbeat', array(), '{"x":1}' );
			$this->fail( 'Expected E2001.' );
		} catch ( SyncException $e ) {
			$this->assertSame( ErrorCode::BadSignature, $e->error );
		}

		$verifier->verify( $headers, 'POST', '/svmp/v1/hub/heartbeat', array(), '{}' );
		$this->addToAssertionCount( 1 );
	}

	public function test_unknown_key_is_rejected(): void {
		$secret  = random_bytes( 32 );
		$headers = ( new Signer( new FrozenClock() ) )->signRequest( $secret, 'site_abcdefgh', 'k_old', 'GET', '/svmp/v1/node/health', array(), '' );

		$this->expectException( SyncException::class );
		$this->verifier( $secret, $this->memoryNonces() )->verify( $headers, 'GET', '/svmp/v1/node/health', array(), '' );
	}

	public function test_missing_headers_are_rejected(): void {
		$this->expectException( SyncException::class );
		$this->verifier( random_bytes( 32 ), $this->memoryNonces() )->verify( array(), 'GET', '/svmp/v1/node/health', array(), '' );
	}

	public function test_peer_key_hides_secret_in_dumps(): void {
		$key = new PeerKey( 'site_abcdefgh', 'k_1', 'SUPERSECRETVALUE-32-bytes-long!!' );
		$this->assertStringNotContainsString( 'SUPERSECRET', print_r( $key, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}
