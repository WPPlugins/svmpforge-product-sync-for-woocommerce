<?php
/**
 * Rule document normalisation: what is stored, and what is left out.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Brain\Monkey\Functions;
use Svmpforge\ProductSync\Hub\Rules\RuleDocument;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class RuleDocumentTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'sanitize_title' )->alias( static fn ( $s ) => strtolower( (string) $s ) );
	}

	/**
	 * The console clears the last override of a scope by sending `fields: {}`. Stored as a PHP
	 * array that would come back as a JSON list, which the editors cannot add keys to.
	 */
	public function test_empty_maps_and_lists_are_left_out(): void {
		$doc = RuleDocument::normalize(
			array(
				'schema'             => 1,
				'fields'             => array(),
				'exclude'            => array(),
				'tax_class_map'      => array(),
				'shipping_class_map' => array(),
				'inventory_model'    => 'shared',
			)
		);
		$this->assertSame(
			array(
				'schema'          => 1,
				'inventory_model' => 'shared',
			),
			$doc
		);
		$this->assertSame( '{"schema":1,"inventory_model":"shared"}', wp_json_encode( $doc ) );
	}

	public function test_settings_that_are_set_stay(): void {
		$doc = RuleDocument::normalize(
			array(
				'fields'        => array(
					'regular_price' => array( 'sync' => false ),
					'tags'          => array( 'mode' => 'none' ),
				),
				'tax_class_map' => array( 'Reduced' => 'zero-rate' ),
			)
		);
		$this->assertSame( array( 'sync' => false ), $doc['fields']['regular_price'] );
		$this->assertSame( array( 'mode' => 'none' ), $doc['fields']['tags'] );
		$this->assertSame( array( 'reduced' => 'zero-rate' ), $doc['tax_class_map'] );
	}

	public function test_product_destinations_without_settings_are_left_out(): void {
		$doc = RuleDocument::normalize(
			array(
				'destinations' => array(
					'site_aaaaaaaa' => array( 'fields' => array() ),
					'site_bbbbbbbb' => array( 'excluded' => true ),
				),
			),
			true
		);
		$this->assertSame( array( 'site_bbbbbbbb' => array( 'excluded' => true ) ), $doc['destinations'] );
		$this->assertArrayNotHasKey( 'destinations', RuleDocument::normalize( array( 'destinations' => array() ), true ) );
	}
}
