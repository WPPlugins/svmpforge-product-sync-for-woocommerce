<?php
/**
 * Canonical state merge and self-healing decisions.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Hub\ProductState\StateMerger;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class StateMergerTest extends TestCase {

	private const T = '2026-10-16T14:31:20Z';

	/**
	 * Source fields at version 1.
	 *
	 * @return array<string, mixed>
	 */
	private static function v1(): array {
		return array(
			'name'          => 'Shirt',
			'regular_price' => '40.00',
			'description'   => 'Linen',
		);
	}

	public function test_first_full_event_is_consistent(): void {
		$r = StateMerger::merge( array(), array(), array(), 0, self::v1(), FieldHasher::hashAll( self::v1() ), 1, self::T );
		$this->assertTrue( $r['consistent'] );
		$this->assertSame( 1, $r['version'] );
		$this->assertSame( array( 'description' => 1, 'name' => 1, 'regular_price' => 1 ), $r['field_versions'] );
	}

	public function test_delta_merges_only_changed_fields(): void {
		$s = StateMerger::merge( array(), array(), array(), 0, self::v1(), FieldHasher::hashAll( self::v1() ), 1, self::T );

		$v2 = array( 'regular_price' => '49.00' ) + self::v1();
		$r  = StateMerger::merge( $s['fields'], $s['field_versions'], $s['field_changed'], 1, array( 'regular_price' => '49.00' ), FieldHasher::hashAll( $v2 ), 2, self::T );

		$this->assertTrue( $r['consistent'] );
		$this->assertSame( '49.00', $r['fields']['regular_price'] );
		$this->assertSame( 2, $r['field_versions']['regular_price'] );
		$this->assertSame( 1, $r['field_versions']['name'], 'Unchanged fields keep their version.' );
	}

	public function test_missing_history_needs_a_snapshot(): void {
		// The Hub never saw v1 (it was lost): a v2 delta alone cannot reproduce the source state.
		$v2 = array( 'regular_price' => '49.00' ) + self::v1();
		$r  = StateMerger::merge( array(), array(), array(), 0, array( 'regular_price' => '49.00' ), FieldHasher::hashAll( $v2 ), 2, self::T );
		$this->assertFalse( $r['consistent'] );
	}

	public function test_divergent_value_needs_a_snapshot(): void {
		$s  = StateMerger::merge( array(), array(), array(), 0, self::v1(), FieldHasher::hashAll( self::v1() ), 1, self::T );
		$v2 = array( 'regular_price' => '49.00', 'description' => 'Changed outside sync' ) + self::v1();
		$r  = StateMerger::merge( $s['fields'], $s['field_versions'], $s['field_changed'], 1, array( 'regular_price' => '49.00' ), FieldHasher::hashAll( $v2 ), 2, self::T );
		$this->assertFalse( $r['consistent'] );
	}

	public function test_stale_versions_never_overwrite(): void {
		$s = StateMerger::merge( array(), array(), array(), 0, array( 'regular_price' => '49.00' ) + self::v1(), null, 5, self::T );
		$r = StateMerger::merge( $s['fields'], $s['field_versions'], $s['field_changed'], 5, array( 'regular_price' => '10.00' ), null, 4, self::T );
		$this->assertFalse( $r['merged'] );
		$this->assertSame( '49.00', $r['fields']['regular_price'] );
		$this->assertSame( 5, $r['version'] );
	}

	public function test_fields_the_source_no_longer_has_are_dropped(): void {
		$s = StateMerger::merge( array(), array(), array(), 0, self::v1() + array( 'external_url' => 'https://x' ), null, 1, self::T );
		$r = StateMerger::merge( $s['fields'], $s['field_versions'], $s['field_changed'], 1, array(), FieldHasher::hashAll( self::v1() ), 2, self::T );
		$this->assertArrayNotHasKey( 'external_url', $r['fields'] );
		$this->assertTrue( $r['consistent'] );
	}

	public function test_snapshot_replace_bumps_only_changed_fields(): void {
		$s    = StateMerger::merge( array(), array(), array(), 0, self::v1(), null, 3, self::T );
		$snap = array( 'description' => 'Linen, washed' ) + self::v1();
		$r    = StateMerger::replace( $s['fields'], $s['field_versions'], $s['field_changed'], 3, $snap, 4, '2026-10-17T00:00:00Z' );

		$this->assertSame( 4, $r['version'] );
		$this->assertSame( 4, $r['field_versions']['description'] );
		$this->assertSame( 3, $r['field_versions']['name'] );
		$this->assertSame( FieldHasher::hashAll( $snap ), $r['field_hashes'] );
	}
}
