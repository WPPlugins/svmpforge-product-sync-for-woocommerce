<?php
/**
 * Pairing handshake tests (canonical spec §9.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Security;

use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\PairingCrypto;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class PairingCryptoTest extends TestCase {

	public function test_code_format_round_trip(): void {
		$code = PairingCrypto::generateCode();
		$this->assertMatchesRegularExpression( '/^SVMP(-[0-9A-HJKMNP-TV-Z]{4}){6}-[0-9A-HJKMNP-TV-Z]{2}$/', $code['code'] );
		$this->assertSame( $code['bytes'], PairingCrypto::parseCode( $code['code'] ) );
	}

	public function test_parse_is_forgiving_about_case_spacing_and_lookalikes(): void {
		$bytes = str_repeat( "\x00", 15 ) . "\x01";
		$code  = PairingCrypto::formatCode( $bytes );
		$typed = strtolower( str_replace( array( '-', '0' ), array( ' ', 'o' ), $code ) );

		$this->assertSame( $bytes, PairingCrypto::parseCode( $typed ) );
	}

	/**
	 * @dataProvider badCodes
	 */
	public function test_malformed_codes_are_rejected( string $code ): void {
		$this->expectException( SyncException::class );
		PairingCrypto::parseCode( $code );
	}

	public static function badCodes(): array {
		return array(
			'empty'      => array( '' ),
			'too short'  => array( 'SVMP-1234' ),
			'bad char'   => array( 'SVMP-UUUU-0000-0000-0000-0000-0000-00' ),
			'pad bits'   => array( 'SVMP-0000-0000-0000-0000-0000-0000-01' ),
		);
	}

	/**
	 * Run both halves of the handshake.
	 *
	 * @return array{hub: string, node: string, t2: string, node_mac: string, hub_code_key: string}
	 */
	private function handshake( string $hub_code, string $node_code ): array {
		$hub_key  = PairingCrypto::codeKey( PairingCrypto::parseCode( $hub_code ) );
		$node_key = PairingCrypto::codeKey( PairingCrypto::parseCode( $node_code ) );

		$hub        = PairingCrypto::keyPair();
		$node       = PairingCrypto::keyPair();
		$hub_nonce  = random_bytes( 32 );
		$node_nonce = random_bytes( 32 );

		$fields = array(
			'pair_id'        => 'pr_01JAB3K9Q7M2V5X8Z0C4D6F8GH',
			'mode'           => 'new',
			'hub_site_id'    => 'site_hubhubhu',
			'node_site_id'   => 'site_nodenode',
			'hub_host'       => 'Hub.Example',
			'node_host'      => 'shop.example',
			'hub_public_key' => $hub['public'],
			'hub_nonce'      => $hub_nonce,
		);

		// Hub → Node: T1 and its MAC.
		$t1      = PairingCrypto::transcript1( $fields );
		$hub_mac = PairingCrypto::mac( $hub_key, $t1 );

		// Node verifies T1 with its own copy of the code.
		$node_t1 = PairingCrypto::transcript1( $fields );
		if ( ! PairingCrypto::verifyMac( $node_key, $node_t1, $hub_mac ) ) {
			throw new \RuntimeException( 'node rejected T1' );
		}
		$t2          = PairingCrypto::transcript2( $node_t1, 'site_nodenode', $node['public'], $node_nonce );
		$node_secret = PairingCrypto::deriveSecret( $node['private'], $hub['public'], $hub_nonce, $node_nonce, 'site_hubhubhu', 'site_nodenode', 'k_01JAB3K9Q7M2V5X8Z0C4D6F8GH', $t2 );

		$hub_secret = PairingCrypto::deriveSecret( $hub['private'], $node['public'], $hub_nonce, $node_nonce, 'site_hubhubhu', 'site_nodenode', 'k_01JAB3K9Q7M2V5X8Z0C4D6F8GH', $t2 );

		return array(
			'hub'          => $hub_secret,
			'node'         => $node_secret,
			't2'           => $t2,
			'node_mac'     => PairingCrypto::mac( $node_key, $t2 ),
			'hub_code_key' => $hub_key,
		);
	}

	public function test_both_sides_derive_the_same_secret(): void {
		$code   = PairingCrypto::generateCode()['code'];
		$result = $this->handshake( $code, $code );

		$this->assertSame( 32, strlen( $result['hub'] ) );
		$this->assertSame( $result['hub'], $result['node'] );
		$this->assertTrue( PairingCrypto::verifyMac( $result['hub_code_key'], $result['t2'], $result['node_mac'] ) );
	}

	public function test_wrong_code_is_rejected_by_the_node(): void {
		$this->expectException( \RuntimeException::class );
		$this->handshake( PairingCrypto::generateCode()['code'], PairingCrypto::generateCode()['code'] );
	}

	public function test_secret_is_not_derivable_from_the_code_alone(): void {
		$code = PairingCrypto::generateCode()['code'];
		$a    = $this->handshake( $code, $code );
		$b    = $this->handshake( $code, $code );

		// Same code, fresh key pairs: different secrets, and neither equals the code key.
		$this->assertNotSame( $a['hub'], $b['hub'] );
		$this->assertNotSame( $a['hub_code_key'], $a['hub'] );
	}

	public function test_host_change_breaks_the_transcript_mac(): void {
		$key    = PairingCrypto::codeKey( random_bytes( 16 ) );
		$fields = array(
			'pair_id'        => 'pr_1',
			'mode'           => 'new',
			'hub_site_id'    => 'site_hubhubhu',
			'node_site_id'   => '',
			'hub_host'       => 'hub.example',
			'node_host'      => 'shop.example',
			'hub_public_key' => random_bytes( 32 ),
			'hub_nonce'      => random_bytes( 32 ),
		);
		$mac    = PairingCrypto::mac( $key, PairingCrypto::transcript1( $fields ) );

		$fields['node_host'] = 'evil.example';
		$this->assertFalse( PairingCrypto::verifyMac( $key, PairingCrypto::transcript1( $fields ), $mac ) );
	}

	public function test_all_zero_shared_secret_is_rejected(): void {
		$this->expectException( SyncException::class );
		$t2 = str_repeat( 'x', 10 );
		PairingCrypto::deriveSecret( random_bytes( 32 ), str_repeat( "\0", 32 ), random_bytes( 32 ), random_bytes( 32 ), 'a', 'b', 'k', $t2 );
	}

	public function test_rotation_derives_the_same_new_secret_on_both_sides(): void {
		$hub        = PairingCrypto::keyPair();
		$node       = PairingCrypto::keyPair();
		$hub_nonce  = random_bytes( 32 );
		$node_nonce = random_bytes( 32 );
		$t          = PairingCrypto::rotationTranscript( 'rot_1', 'hub', 'site_hubhubhu', 'site_nodenode', 'k_2', $hub['public'], $hub_nonce, $node['public'], $node_nonce );

		$on_hub  = PairingCrypto::deriveSecret( $hub['private'], $node['public'], $hub_nonce, $node_nonce, 'site_hubhubhu', 'site_nodenode', 'k_2', $t );
		$on_node = PairingCrypto::deriveSecret( $node['private'], $hub['public'], $hub_nonce, $node_nonce, 'site_hubhubhu', 'site_nodenode', 'k_2', $t );
		$this->assertSame( $on_hub, $on_node );

		$other = PairingCrypto::rotationTranscript( 'rot_1', 'node', 'site_hubhubhu', 'site_nodenode', 'k_2', $hub['public'], $hub_nonce, $node['public'], $node_nonce );
		$this->assertNotSame( $on_hub, PairingCrypto::deriveSecret( $hub['private'], $node['public'], $hub_nonce, $node_nonce, 'site_hubhubhu', 'site_nodenode', 'k_2', $other ), 'The initiator is bound into the key.' );
	}

	public function test_decode32(): void {
		$this->assertSame( 32, strlen( PairingCrypto::decode32( base64_encode( random_bytes( 32 ) ) ) ) );
		$this->expectException( SyncException::class );
		PairingCrypto::decode32( base64_encode( random_bytes( 31 ) ) );
	}
}
