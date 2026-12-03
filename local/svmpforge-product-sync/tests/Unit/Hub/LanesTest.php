<?php
/**
 * Slot planning, AIMD and the token bucket (TC-PRIO, TC-AIMD).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Svmpforge\ProductSync\Hub\Lanes\Aimd;
use Svmpforge\ProductSync\Hub\Lanes\Preset;
use Svmpforge\ProductSync\Hub\Lanes\SlotPlanner;
use Svmpforge\ProductSync\Hub\Lanes\TokenBucket;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class LanesTest extends TestCase {

	private const T = 1800000000;

	/**
	 * Worked example of background-processing §6.3 (C = 3).
	 */
	public function test_slot_plan_worked_example(): void {
		$p = SlotPlanner::plan( 3, array( 'bulk' => 9, 'media' => 9 ), array( 'bulk' => 1 ) );
		$this->assertSame( array( 'realtime' => 0, 'bulk' => 1, 'media' => 1, 'reconcile' => 0 ), $p, 't0: no live change waits, so no slot is held back: media takes its half, bulk the rest.' );

		$p = SlotPlanner::plan( 3, array( 'bulk' => 9, 'media' => 9 ), array( 'bulk' => 1, 'realtime' => 1 ) );
		$this->assertSame( array( 'realtime' => 0, 'bulk' => 1, 'media' => 0, 'reconcile' => 0 ), $p, 't0 with a live change in flight: one slot left for bulk and media, fields\' turn.' );
		$p = SlotPlanner::plan( 3, array( 'bulk' => 9, 'media' => 9 ), array( 'bulk' => 1, 'realtime' => 1 ), array( 'media_turn' => true ) );
		$this->assertSame( array( 'realtime' => 0, 'bulk' => 0, 'media' => 1, 'reconcile' => 0 ), $p, '…and the images\' turn.' );

		$p = SlotPlanner::plan( 3, array( 'realtime' => 2, 'bulk' => 9 ), array( 'bulk' => 1, 'media' => 1 ) );
		$this->assertSame( 1, $p['realtime'], 't1: the free slot goes to realtime.' );

		$p = SlotPlanner::plan( 3, array( 'realtime' => 1, 'bulk' => 9 ), array( 'realtime' => 1, 'media' => 1 ) );
		$this->assertSame( array( 'realtime' => 1, 'bulk' => 0, 'media' => 0, 'reconcile' => 0 ), $p, 't2: realtime still waiting, bulk gets nothing.' );

		$p = SlotPlanner::plan( 3, array( 'bulk' => 9 ), array( 'realtime' => 1, 'media' => 1 ) );
		$this->assertSame( 1, $p['bulk'], 't3: bulk + media = 2 within the cap.' );

		$p = SlotPlanner::plan( 3, array( 'realtime' => 1, 'bulk' => 9, 'media' => 9 ), array( 'bulk' => 1, 'media' => 1 ) );
		$this->assertSame( array( 'realtime' => 1, 'bulk' => 0, 'media' => 0, 'reconcile' => 0 ), $p, 't4: the last slot goes to the waiting live change.' );
	}

	public function test_fields_and_images_take_turns_on_a_single_slot(): void {
		$fields = SlotPlanner::plan( 1, array( 'bulk' => 9, 'media' => 9 ) );
		$images = SlotPlanner::plan( 1, array( 'bulk' => 9, 'media' => 9 ), array(), array( 'media_turn' => true ) );
		$this->assertSame( array( 1, 0 ), array( $fields['bulk'], $fields['media'] ) );
		$this->assertSame( array( 0, 1 ), array( $images['bulk'], $images['media'] ) );
		$this->assertSame( 1, SlotPlanner::plan( 1, array( 'media' => 9 ) )['media'], 'Images alone use the slot.' );
	}

	public function test_bulk_never_takes_the_last_slot_while_realtime_waits(): void {
		// TC-PRIO-01: with C slots, a waiting realtime item always gets one.
		foreach ( array( 1, 2, 3, 4, 8 ) as $c ) {
			$p = SlotPlanner::plan( $c, array( 'realtime' => 1, 'bulk' => 50, 'media' => 50 ) );
			$this->assertSame( 1, $p['realtime'], "C=$c" );
			$this->assertLessThanOrEqual( max( 1, $c - 1 ), $p['bulk'] + $p['media'], "C=$c" );
			$this->assertLessThanOrEqual( $c, array_sum( $p ), "C=$c" );
		}
		$this->assertSame( array( 'realtime' => 3, 'bulk' => 0, 'media' => 0, 'reconcile' => 0 ), SlotPlanner::plan( 3, array( 'realtime' => 7, 'bulk' => 9 ) ), 'A realtime burst may use every slot.' );
		$this->assertSame( 1, SlotPlanner::plan( 1, array( 'bulk' => 3 ) )['bulk'], 'C=1: bulk uses the single slot when realtime is idle.' );
	}

	public function test_reconcile_only_when_nothing_else_waits(): void {
		$this->assertSame( 0, SlotPlanner::plan( 3, array( 'bulk' => 1, 'reconcile' => 5 ) )['reconcile'] );
		$this->assertSame( 1, SlotPlanner::plan( 3, array( 'reconcile' => 5 ) )['reconcile'] );
		$this->assertSame( 0, SlotPlanner::plan( 3, array( 'reconcile' => 5 ), array( 'reconcile' => 1 ) )['reconcile'] );
	}

	private static function lane( array $over = array() ): array {
		return $over + Preset::values( 'managed' ) + array(
			'healthy_streak' => 0,
			'latency_p95_ms' => 0,
			'backoff_until'  => 0,
			'window'         => array(),
		);
	}

	private static function ok( int $ms = 800 ): array {
		return array( 'status' => 200, 'ms' => $ms, 'hint' => array( 'q' => 0, 'm' => 40 ) );
	}

	public function test_additive_increase_after_five_healthy_batches(): void {
		// TC-AIMD-01: batch first (already at max 25 for managed), then concurrency.
		$lane = self::lane();
		for ( $i = 0; $i < 4; $i++ ) {
			$lane = Aimd::observe( $lane, self::ok(), self::T );
		}
		$this->assertSame( 2, $lane['concurrency'] );
		$lane = Aimd::observe( $lane, self::ok(), self::T );
		$this->assertSame( 3, $lane['concurrency'] );
		$this->assertSame( 0, $lane['healthy_streak'] );
		for ( $i = 0; $i < 10; $i++ ) {
			$lane = Aimd::observe( $lane, self::ok(), self::T );
		}
		$this->assertSame( 3, $lane['concurrency'], 'Capped at max_concurrency.' );

		$lane = Aimd::observe( self::lane( array( 'batch_size' => 10 ) ), self::ok(), self::T );
		for ( $i = 0; $i < 4; $i++ ) {
			$lane = Aimd::observe( $lane, self::ok(), self::T );
		}
		$this->assertSame( 15, $lane['batch_size'], 'Batch grows by 5 before concurrency.' );
		$this->assertSame( 2, $lane['concurrency'] );
	}

	public function test_multiplicative_decrease_on_overload(): void {
		// TC-AIMD-02: a 503 storm halves capacity down to the floor, then recovers.
		$lane = self::lane( array( 'batch_size' => 25, 'concurrency' => 3 ) );
		$lane = Aimd::observe( $lane, array( 'status' => 503, 'ms' => 200 ), self::T );
		$this->assertSame( array( 12, 1, Aimd::HARD ), array( $lane['batch_size'], $lane['concurrency'], $lane['signal'] ) );
		$lane = Aimd::observe( $lane, array( 'status' => 503, 'ms' => 200 ), self::T + 1 );
		$lane = Aimd::observe( $lane, array( 'status' => 429, 'ms' => 200 ), self::T + 2 );
		$this->assertSame( array( 5, 1 ), array( $lane['batch_size'], $lane['concurrency'] ) );
		$this->assertSame( self::T + 2 + 30, $lane['backoff_until'], 'Three 429/503 in two minutes: 30 s back-off.' );

		for ( $i = 0; $i < 5; $i++ ) {
			$lane = Aimd::observe( $lane, self::ok(), self::T + 100 );
		}
		$this->assertSame( 10, $lane['batch_size'], 'Recovery is additive.' );
	}

	public function test_retry_after_is_honoured_and_capped(): void {
		$lane = Aimd::observe( self::lane(), array( 'status' => 429, 'ms' => 50, 'retry_after' => 120 ), self::T );
		$this->assertSame( self::T + 120, $lane['backoff_until'] );
		$lane = Aimd::observe( self::lane(), array( 'status' => 503, 'ms' => 50, 'retry_after' => 99999 ), self::T );
		$this->assertSame( self::T + 3600, $lane['backoff_until'] );
	}

	public function test_hard_signals(): void {
		$this->assertSame( Aimd::HARD, Aimd::observe( self::lane(), array( 'status' => 0, 'timeout' => true, 'ms' => 30000 ), self::T )['signal'], 'Timeout.' );
		$this->assertSame( Aimd::HARD, Aimd::observe( self::lane(), array( 'status' => 200, 'ms' => 11000 ), self::T )['signal'], 'Slow request.' );
		$this->assertSame( Aimd::HARD, Aimd::observe( self::lane(), array( 'status' => 200, 'ms' => 500, 'hint' => array( 'm' => 90 ) ), self::T )['signal'], 'Node memory above 85 %.' );
		$this->assertSame( Aimd::HARD, Aimd::observe( self::lane(), array( 'status' => 503, 'ms' => 50, 'code' => 'SVMP-E1007' ), self::T )['signal'], 'E1007.' );

		$lane = self::lane();
		foreach ( array( 3, 8, 15 ) as $q ) {
			$lane = Aimd::observe( $lane, array( 'status' => 200, 'ms' => 500, 'hint' => array( 'q' => $q ) ), self::T );
		}
		$this->assertSame( Aimd::HARD, $lane['signal'], 'Inbox queue growing for 3 batches.' );
	}

	public function test_neutral_errors_do_not_cut_capacity(): void {
		$lane = Aimd::observe( self::lane( array( 'healthy_streak' => 3 ) ), array( 'status' => 0, 'ms' => 0 ), self::T );
		$this->assertSame( array( Aimd::NEUTRAL, 25, 2, 0 ), array( $lane['signal'], $lane['batch_size'], $lane['concurrency'], $lane['healthy_streak'] ) );
		$lane = Aimd::observe( self::lane(), array( 'status' => 401, 'ms' => 30 ), self::T );
		$this->assertSame( Aimd::NEUTRAL, $lane['signal'] );
	}

	public function test_incomplete_twice_halves_the_batch(): void {
		$lane = Aimd::observe( self::lane(), array( 'status' => 200, 'ms' => 900, 'incomplete' => true ), self::T );
		$this->assertSame( array( Aimd::SOFT, 25 ), array( $lane['signal'], $lane['batch_size'] ) );
		$lane = Aimd::observe( $lane, array( 'status' => 200, 'ms' => 900, 'incomplete' => true ), self::T );
		$this->assertSame( 12, $lane['batch_size'] );
		$this->assertSame( 2, $lane['concurrency'], 'Concurrency holds on soft signals.' );
	}

	public function test_old_slow_samples_do_not_keep_cutting(): void {
		$lane = self::lane();
		$lane = Aimd::observe( $lane, array( 'status' => 200, 'ms' => 15000 ), self::T );
		$this->assertSame( Aimd::HARD, $lane['signal'] );
		$lane = Aimd::observe( $lane, self::ok( 300 ), self::T );
		$this->assertNotSame( Aimd::HARD, $lane['signal'], 'A fast request after a slow one is not a new cut.' );
	}

	public function test_p95(): void {
		$this->assertSame( 0, Aimd::p95( array() ) );
		$this->assertSame( 95, Aimd::p95( range( 1, 100 ) ) );
		$this->assertSame( 7, Aimd::p95( array( 7 ) ) );
	}

	public function test_token_bucket(): void {
		// 120 rpm: burst 30, refill 2 per second.
		$b = TokenBucket::take( 0, 0, 120, 1000, 40 );
		$this->assertSame( 30, $b['granted'], 'A new bucket starts full, capped at the burst.' );
		$b = TokenBucket::take( $b['tokens_milli'], $b['refilled_ms'], 120, 1500, 5 );
		$this->assertSame( 1, $b['granted'], 'Half a second refills one request.' );
		$b = TokenBucket::take( $b['tokens_milli'], $b['refilled_ms'], 120, 1500, 5 );
		$this->assertSame( 0, $b['granted'] );
		$b = TokenBucket::take( $b['tokens_milli'], $b['refilled_ms'], 120, 601500, 99 );
		$this->assertSame( 30, $b['granted'], 'Refill never exceeds the burst.' );
		$this->assertSame( 1, TokenBucket::capacity( 1 ) );
	}
}
