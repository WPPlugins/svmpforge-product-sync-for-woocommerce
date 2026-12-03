<?php
/**
 * Retry schedule (canonical spec §7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Transport;

use Svmpforge\ProductSync\Tests\Unit\TestCase;
use Svmpforge\ProductSync\Transport\Backoff;

final class BackoffTest extends TestCase {

	public function test_doubling_from_one_minute_to_the_cap(): void {
		$minutes = array_map( static fn ( int $n ): int => Backoff::baseDelay( $n ) / 60, range( 1, 10 ) );
		$this->assertSame( array( 1, 2, 4, 8, 16, 32, 64, 128, 128, 128 ), $minutes );
	}

	public function test_eight_attempts_span_255_minutes(): void {
		$this->assertSame( 255 * 60, Backoff::horizon( 8 ) );
	}

	public function test_budget_is_clamped(): void {
		$this->assertSame( 1, Backoff::clampAttempts( 0 ) );
		$this->assertSame( 15, Backoff::clampAttempts( 99 ) );
		$this->assertSame( Backoff::horizon( 15 ), Backoff::horizon( 40 ) );
	}

	public function test_jitter_is_plus_or_minus_twenty_percent(): void {
		$this->assertSame( 48, Backoff::delay( 1, 0.0 ) );
		$this->assertSame( 60, Backoff::delay( 1, 0.5 ) );
		$this->assertSame( 72, Backoff::delay( 1, 1.0 ) );
		for ( $i = 0; $i < 50; $i++ ) {
			$d = Backoff::delay( 3 );
			$this->assertGreaterThanOrEqual( 192, $d );
			$this->assertLessThanOrEqual( 288, $d );
		}
	}

	public function test_retry_after(): void {
		$now = 1_800_000_000;
		$this->assertSame( 120, Backoff::retryAfter( '120', $now ) );
		$this->assertSame( 3600, Backoff::retryAfter( '86400', $now ) );
		$this->assertSame( 30, Backoff::retryAfter( gmdate( 'D, d M Y H:i:s \G\M\T', $now + 30 ), $now ) );
		$this->assertSame( 0, Backoff::retryAfter( gmdate( 'D, d M Y H:i:s \G\M\T', $now - 30 ), $now ) );
		$this->assertNull( Backoff::retryAfter( '', $now ) );
		$this->assertNull( Backoff::retryAfter( 'soon', $now ) );
	}
}
