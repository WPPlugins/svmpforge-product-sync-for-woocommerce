<?php
/**
 * Field hashing rules shared by stores and the Hub.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Detection;

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class FieldHasherTest extends TestCase {

	public function test_object_key_order_does_not_matter_list_order_does(): void {
		$this->assertSame(
			FieldHasher::hash( 'dimensions', array( 'length' => '1', 'width' => '2', 'height' => '3' ) ),
			FieldHasher::hash( 'dimensions', array( 'height' => '3', 'width' => '2', 'length' => '1' ) )
		);
		$this->assertNotSame( FieldHasher::hash( 'upsell_ids', array( 1, 2 ) ), FieldHasher::hash( 'upsell_ids', array( 2, 1 ) ) );
	}

	public function test_types_matter(): void {
		$this->assertNotSame( FieldHasher::hash( 'menu_order', 1 ), FieldHasher::hash( 'menu_order', '1' ) );
		$this->assertNotSame( FieldHasher::hash( 'sale_price', '' ), FieldHasher::hash( 'sale_price', null ) );
	}

	public function test_media_is_hashed_by_identity_only(): void {
		$a = array( 'source_id' => 7, 'sha256' => 'abc', 'alt' => 'Front', 'src' => 'https://a/x.jpg' );
		$b = array( 'source_id' => 7, 'sha256' => 'abc', 'alt' => 'Back', 'src' => 'https://cdn/x.jpg' );
		$this->assertSame( FieldHasher::hash( 'image', $a ), FieldHasher::hash( 'image', $b ) );
		$this->assertSame( FieldHasher::hash( 'gallery', array( $a ) ), FieldHasher::hash( 'gallery', array( $b ) ) );
		$this->assertNotSame( FieldHasher::hash( 'image', $a ), FieldHasher::hash( 'image', array( 'sha256' => 'def' ) + $a ) );
		// Other fields are hashed by full value.
		$this->assertNotSame( FieldHasher::hash( 'other', $a ), FieldHasher::hash( 'other', $b ) );
	}

	public function test_json_round_trip_keeps_hashes(): void {
		$fields = array(
			'name'               => 'Linen shirt',
			'regular_price'      => '49.00',
			'menu_order'         => 0,
			'featured'           => false,
			'stock_status'       => null,
			'default_attributes' => array(),
			'attributes'         => array( array( 'name' => 'pa_color', 'options' => array( array( 'term_id' => 5, 'slug' => 'red' ) ) ) ),
		);
		$decoded = json_decode( (string) json_encode( $fields ), true );
		$this->assertSame( FieldHasher::hashAll( $fields ), FieldHasher::hashAll( $decoded ) );
	}
}
