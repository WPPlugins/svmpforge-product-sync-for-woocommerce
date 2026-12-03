<?php
/**
 * Priorities from the Performance screen: reserved slots, media share and quiet hours.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Brain\Monkey\Functions;
use Svmpforge\ProductSync\Hub\Lanes\Priorities;
use Svmpforge\ProductSync\Hub\Lanes\SlotPlanner;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

/**
 * Pure rules; the site time zone is stubbed.
 */
final class PrioritiesTest extends TestCase {

	public function test_unknown_values_fall_back_to_the_defaults(): void {
		$this->assertSame( Priorities::DEFAULTS, Priorities::clean( array() ) );
		$this->assertSame(
			array(
				'reserve'   => 'half',
				'media'     => 'same',
				'reconcile' => 'quiet',
			),
			Priorities::clean(
				array(
					'reserve'   => 'half',
					'media'     => 'same',
					'reconcile' => 'quiet',
				)
			)
		);
		$this->assertSame( '1', Priorities::clean( array( 'reserve' => '7' ) )['reserve'] );
	}

	public function test_reserved_slots(): void {
		$this->assertSame( 1, Priorities::reserved( 3, array( 'reserve' => '1' ) ) );
		$this->assertSame( 2, Priorities::reserved( 3, array( 'reserve' => '2' ) ) );
		$this->assertSame( 2, Priorities::reserved( 3, array( 'reserve' => 'half' ) ) );
		$this->assertSame( 3, Priorities::reserved( 6, array( 'reserve' => 'half' ) ) );
	}

	public function test_reserved_slots_cap_bulk_and_media(): void {
		$plan = SlotPlanner::plan( 4, array( 'bulk' => 9 ), array( 'realtime' => 1 ), array( 'reserved' => 2 ) );
		$this->assertSame( 2, $plan['bulk'], 'While live changes go out, two of four slots stay free for them.' );
		$idle = SlotPlanner::plan( 4, array( 'bulk' => 9 ), array(), array( 'reserved' => 2 ) );
		$this->assertSame( 4, $idle['bulk'], 'With no live change waiting, nothing is held back.' );

		$first = SlotPlanner::plan( 6, array( 'media' => 9, 'realtime' => 1 ), array( 'realtime' => 1 ), array( 'reserved' => 1 ) );
		$this->assertSame( array( 1, 2 ), array( $first['realtime'], $first['media'] ), 'A waiting live change gets its slot first.' );
		$separate = SlotPlanner::plan( 6, array( 'media' => 9 ), array( 'realtime' => 1 ), array( 'reserved' => 1 ) );
		$this->assertSame( 2, $separate['media'], 'Media gets half of the five bulk slots.' );
		$same = SlotPlanner::plan( 6, array( 'media' => 9 ), array( 'realtime' => 1 ), array( 'reserved' => 1, 'media_same' => true ) );
		$this->assertSame( 5, $same['media'], 'Like fields, media may use every bulk slot.' );

		$this->assertSame( 1, SlotPlanner::plan( 1, array( 'bulk' => 3 ), array(), array( 'reserved' => 2 ) )['bulk'], 'One slot is never reserved away from bulk.' );
	}

	public function test_quiet_hour_windows(): void {
		$this->assertSame(
			array(
				array(
					'from' => '18:00',
					'to'   => '21:00',
				),
				array(
					'from' => '23:30',
					'to'   => '02:00',
				),
			),
			Priorities::windows( array( '18:00-21:00', ' 23:30 – 2:00 ', '25:00-26:00', '9:00-9:00', 'nonsense' ) )
		);
		$this->assertCount( Priorities::MAX_WINDOWS, Priorities::windows( array( '01:00-02:00', '03:00-04:00', '05:00-06:00', '07:00-08:00' ) ) );

		Functions\when( 'wp_timezone' )->justReturn( new \DateTimeZone( 'UTC' ) );
		$at = static fn ( string $time ): int => (int) strtotime( '2026-10-19 ' . $time . ' UTC' );
		$windows = Priorities::windows( array( '18:00-21:00', '23:30-02:00' ) );
		$this->assertTrue( Priorities::inWindow( $windows, $at( '18:00' ) ) );
		$this->assertFalse( Priorities::inWindow( $windows, $at( '21:00' ) ), 'The end is outside.' );
		$this->assertTrue( Priorities::inWindow( $windows, $at( '00:15' ) ), 'A window may cross midnight.' );
		$this->assertFalse( Priorities::inWindow( $windows, $at( '12:00' ) ) );
		$this->assertFalse( Priorities::inWindow( array(), $at( '18:30' ) ) );
	}
}
