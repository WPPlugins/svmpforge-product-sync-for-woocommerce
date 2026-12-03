<?php
/**
 * Rule precedence, modes, eligibility and document validation (canonical spec §16).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Brain\Monkey\Functions;
use InvalidArgumentException;
use Svmpforge\ProductSync\Hub\Rules\RuleDocument;
use Svmpforge\ProductSync\Hub\Rules\RuleResolver;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class RuleResolverTest extends TestCase {

	private const SITE = 'site_aaaaaaaa';

	/** Per-level settings for one field. */
	private const VALUES = array( 'unset', 'on', 'off', 'excluded', 'on+excluded' );

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'sanitize_title' )->alias( static fn ( $s ) => strtolower( (string) $s ) );
	}

	private static function doc( string $value, string $field = 'description' ): ?array {
		return match ( $value ) {
			'unset'       => null,
			'on'          => array( 'fields' => array( $field => array( 'sync' => true ) ) ),
			'off'         => array( 'fields' => array( $field => array( 'sync' => false ) ) ),
			'excluded'    => array( 'exclude' => array( $field ) ),
			'on+excluded' => array(
				'fields'  => array( $field => array( 'sync' => true ) ),
				'exclude' => array( $field ),
			),
		};
	}

	/**
	 * Every combination of 4 levels × 5 settings (625 cases).
	 */
	public function test_precedence_table_is_exhaustive(): void {
		$levels = array_keys( RuleResolver::LEVELS );
		$cases  = 0;
		foreach ( self::VALUES as $p ) {
			foreach ( self::VALUES as $r ) {
				foreach ( self::VALUES as $s ) {
					foreach ( self::VALUES as $n ) {
						$values = array( $p, $r, $s, $n );
						$rules  = RuleResolver::resolve( self::doc( $p ), self::doc( $r ), self::doc( $s ), self::doc( $n ), self::SITE );
						$got    = $rules->field( 'description' );

						$expected = array(
							'sync'  => true,
							'state' => 'inherited',
							'scope' => 'default',
						);
						foreach ( $values as $i => $v ) {
							if ( 'unset' !== $v ) {
								$expected = array(
									'sync'  => 'on' === $v,
									'state' => RuleResolver::LEVELS[ $levels[ $i ] ],
									'scope' => $levels[ $i ],
								);
								break;
							}
						}
						$this->assertSame( $expected, $got, implode( ' / ', $values ) );
						++$cases;
					}
				}
			}
		}
		$this->assertSame( 625, $cases );
	}

	public function test_worked_example_of_the_rules_guide(): void {
		// Network: synced. Destination D: excluded. Product P: always sync.
		$network = array( 'fields' => array( 'description' => array( 'sync' => true ) ) );
		$site    = array( 'exclude' => array( 'description' ) );
		$p       = RuleResolver::resolve( array( 'fields' => array( 'description' => array( 'sync' => true ) ) ), null, $site, $network, self::SITE );
		$other   = RuleResolver::resolve( null, null, $site, $network, self::SITE );
		$this->assertSame( array( true, 'locked' ), array( $p->field( 'description' )['sync'], $p->field( 'description' )['state'] ) );
		$this->assertSame( array( false, 'overridden' ), array( $other->field( 'description' )['sync'], $other->field( 'description' )['state'] ) );
	}

	public function test_product_document_per_destination(): void {
		$product = array(
			'exclude'      => array( 'description' ),
			'destinations' => array(
				self::SITE      => array( 'fields' => array( 'description' => array( 'sync' => true ) ) ),
				'site_bbbbbbbb' => array( 'excluded' => true ),
			),
		);
		$this->assertTrue( RuleResolver::resolve( $product, null, null, null, self::SITE )->sends( 'description', false ), 'The store-specific part is more specific.' );
		$this->assertFalse( RuleResolver::resolve( $product, null, null, null, 'site_cccccccc' )->sends( 'description', false ) );
		$this->assertSame( array( 'eligible' => false, 'excluded_by' => 'product' ), RuleResolver::resolve( $product, null, null, null, 'site_bbbbbbbb' )->eligibility( array() ) );
	}

	public function test_defaults(): void {
		$rules = RuleResolver::resolve( null, null, null, null, self::SITE );
		$this->assertFalse( $rules->sends( 'status', true ), 'Status is opt-in.' );
		$this->assertFalse( $rules->sends( 'downloads', true ), 'Download files are opt-in.' );
		$this->assertTrue( $rules->sends( 'slug', true ) );
		$this->assertFalse( $rules->sends( 'slug', false ), 'Slug is written on create only.' );
		$this->assertTrue( $rules->sends( 'regular_price', false ) );
		$this->assertSame( 'shared', $rules->setting( 'inventory_model', 'shared' ) );
	}

	public function test_required_fields_stay_create_only(): void {
		$rules = RuleResolver::resolve( null, array( 'exclude' => array( 'name' ) ), null, null, self::SITE );
		$this->assertTrue( $rules->sends( 'name', true ), 'A copy needs a name.' );
		$this->assertFalse( $rules->sends( 'name', false ), 'Later, the local name is kept.' );
	}

	public function test_group_modes(): void {
		$main = RuleResolver::resolve( null, null, array( 'fields' => array( 'images' => array( 'mode' => 'main' ) ) ), null, self::SITE );
		$this->assertTrue( $main->sends( 'image', false ) );
		$this->assertFalse( $main->sends( 'gallery', false ) );

		$none = RuleResolver::resolve( null, array( 'fields' => array( 'images' => array( 'mode' => 'none' ) ) ), null, null, self::SITE );
		$this->assertFalse( $none->sends( 'image', false ) );

		// A more specific field-level setting beats a less specific group mode.
		$mixed = RuleResolver::resolve( null, array( 'fields' => array( 'gallery' => array( 'sync' => true ) ) ), array( 'fields' => array( 'images' => array( 'mode' => 'none' ) ) ), null, self::SITE );
		$this->assertTrue( $mixed->sends( 'gallery', false ) );
		$this->assertFalse( $mixed->sends( 'image', false ) );

		$map = RuleResolver::resolve( null, null, array( 'fields' => array( 'categories' => array( 'mode' => 'map', 'map' => array( 'gt_A' => 'gt_B' ) ) ) ), null, self::SITE );
		$this->assertSame( array( 'mode' => 'map', 'map' => array( 'gt_A' => 'gt_B' ), 'missing' => 'create' ), $map->group( 'categories' ) );

		// What a store does with a missing term comes from the most specific scope that says so,
		// independently of the mode.
		$missing = RuleResolver::resolve( null, array( 'fields' => array( 'categories' => array( 'missing' => 'fail' ) ) ), null, array( 'fields' => array( 'categories' => array( 'mode' => 'map', 'map' => array( 'gt_A' => 'gt_B' ), 'missing' => 'skip' ) ) ), self::SITE );
		$this->assertSame( array( 'mode' => 'map', 'map' => array( 'gt_A' => 'gt_B' ), 'missing' => 'fail' ), $missing->group( 'categories' ) );
		$this->assertTrue( $map->sends( 'categories', false ) );
		$this->assertFalse( RuleResolver::resolve( null, null, array( 'fields' => array( 'tags' => array( 'mode' => 'none' ) ) ), null, self::SITE )->sends( 'tags', false ) );
	}

	public function test_settings_and_price_rule_most_specific_scope(): void {
		$rules = RuleResolver::resolve(
			null,
			array( 'inventory_model' => 'independent' ),
			array( 'inventory_model' => 'shared', 'fields' => array( 'regular_price' => array( 'sync' => true, 'price_rule' => array( 'multiplier' => '1.2' ) ) ) ),
			array( 'deletion_policy' => 'trash' ),
			self::SITE
		);
		$this->assertSame( 'independent', $rules->setting( 'inventory_model', 'shared' ) );
		$this->assertSame( 'trash', $rules->setting( 'deletion_policy', 'draft' ) );
		$this->assertSame( array( 'multiplier' => '1.2' ), $rules->priceRule() );
		$this->assertNull( RuleResolver::resolve( null, array( 'exclude' => array( 'regular_price' ) ), array( 'fields' => array( 'regular_price' => array( 'price_rule' => array( 'multiplier' => '2' ) ) ) ), null, self::SITE )->priceRule(), 'No price rule for an excluded price.' );
	}

	public function test_eligibility(): void {
		$site  = array(
			'product_types'  => array( 'include' => array( 'simple' ) ),
			'product_filter' => array(
				'all' => array(
					array( 'attr' => 'category', 'op' => 'in', 'value' => array( 'outlet' ) ),
					array( 'attr' => 'sku', 'op' => 'matches', 'value' => 'LS-*' ),
					array( 'attr' => 'price', 'op' => 'between', 'value' => array( 10, 100 ) ),
				),
			),
		);
		$rules = RuleResolver::resolve( null, null, $site, null, self::SITE );
		$facts = array( 'type' => 'simple', 'category' => array( 'gt_X', 'outlet' ), 'sku' => 'ls-42', 'price' => '25.00' );
		$this->assertTrue( $rules->eligibility( $facts )['eligible'] );
		$this->assertSame( 'site:product_types', $rules->eligibility( array( 'type' => 'variable' ) + $facts )['excluded_by'] );
		$this->assertSame( 'site:product_filter', $rules->eligibility( array( 'sku' => 'XX-1' ) + $facts )['excluded_by'] );
		$this->assertTrue( $rules->eligibility( array( 'type' => 'variation' ) + $facts )['eligible'], 'Variations follow their parent.' );

		// The relationship's filter replaces the site's (most specific wins).
		$rel = RuleResolver::resolve( null, array( 'product_filter' => array( 'attr' => 'status', 'op' => 'eq', 'value' => 'publish' ) ), $site, null, self::SITE );
		$this->assertTrue( $rel->eligibility( array( 'category' => array(), 'status' => 'publish' ) + $facts )['eligible'] );
		$this->assertFalse( $rel->eligibility( array( 'status' => 'draft' ) + $facts )['eligible'] );

		// A SKU pattern can leave products out (the sync wizard's "Exclude if SKU pattern").
		$out = RuleResolver::resolve( null, array( 'product_filter' => array( 'attr' => 'sku', 'op' => 'not_matches', 'value' => 'TEST-*' ) ), null, null, self::SITE );
		$this->assertFalse( $out->eligibility( array( 'sku' => 'test-1' ) + $facts )['eligible'] );
		$this->assertTrue( $out->eligibility( array( 'sku' => 'LS-42' ) + $facts )['eligible'] );
		$this->assertTrue( $out->eligibility( array( 'sku' => '' ) + $facts )['eligible'], 'No SKU never matches a pattern.' );
	}

	public function test_documents_are_validated(): void {
		$doc = RuleDocument::normalize(
			array(
				'fields'          => array(
					'regular_price' => array( 'sync' => true, 'price_rule' => array( 'multiplier' => '1.10', 'rounding' => '0.99' ) ),
					'images'        => false,
					'slug'          => array( 'sync' => 'create_only' ),
				),
				'exclude'         => array( 'description' ),
				'inventory_model' => 'independent',
			)
		);
		$this->assertSame( array( 'mode' => 'none' ), $doc['fields']['images'] );
		$this->assertSame( array( 'description' ), $doc['exclude'] );

		foreach ( array(
			array( 'fields' => array( 'descripton' => false ) ),
			array( 'unknown_key' => 1 ),
			array( 'inventory_model' => 'magic' ),
			array( 'fields' => array( 'images' => array( 'mode' => 'banner' ) ) ),
			array( 'fields' => array( 'sale_price' => array( 'price_rule' => array( 'multiplier' => '2' ) ) ) ),
			array( 'fields' => array( 'regular_price' => array( 'price_rule' => array( 'multiplier' => '-1' ) ) ) ),
			array( 'product_filter' => array( 'attr' => 'name', 'op' => 'regex', 'value' => '.*' ) ),
			array( 'product_filter' => array( 'attr' => 'sku', 'op' => 'matches', 'value' => str_repeat( 'x', 65 ) ) ),
			array( 'product_filter' => array( 'attr' => 'category', 'op' => 'not_matches', 'value' => 'x*' ) ),
			array( 'product_filter' => array( 'all' => array( array( 'all' => array( array( 'all' => array( array( 'all' => array() ) ) ) ) ) ) ) ),
		) as $bad ) {
			try {
				RuleDocument::normalize( $bad );
				$this->fail( 'Accepted: ' . json_encode( $bad ) );
			} catch ( InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}
}
