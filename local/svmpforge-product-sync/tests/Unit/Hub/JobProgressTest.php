<?php
/**
 * Progress maths (canonical spec §19, TC-PROG-*).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Svmpforge\ProductSync\Hub\Jobs\JobProgress;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class JobProgressTest extends TestCase {

	private static function counters( int $eligible, int $succeeded, int $failed = 0, int $skipped = 0 ): array {
		return array(
			'eligible'    => $eligible,
			'succeeded'   => $succeeded,
			'failed_perm' => $failed,
			'skipped'     => $skipped,
		);
	}

	/**
	 * Samples one minute apart.
	 *
	 * @param list<int> $succeeded Succeeded per sample.
	 */
	private static function samples( array $succeeded ): array {
		$out = array();
		foreach ( $succeeded as $i => $n ) {
			$out[] = array(
				't'         => 1000000 + 60 * $i,
				'succeeded' => $n,
			);
		}
		return $out;
	}

	public function test_percent_counts_done_items_only(): void {
		$this->assertSame( 0.0, JobProgress::percent( self::counters( 0, 0 ) ), 'Nothing eligible yet.' );
		$this->assertSame( 41.3, JobProgress::percent( self::counters( 100000, 41210, 12, 80 ) ) );
		$this->assertSame( 100.0, JobProgress::percent( self::counters( 10, 9, 0, 3 ) ), 'Never above 100.' );
	}

	public function test_rate_over_the_last_five_samples(): void {
		$this->assertNull( JobProgress::rate( self::samples( array( 10 ) ) )['rate'] );
		$r = JobProgress::rate( self::samples( array( 0, 50, 100, 200, 300, 400, 500 ) ) );
		$this->assertSame( 100.0, $r['rate'], 'Only the last 5 samples: (500-100)/4 min.' );
		$this->assertCount( 4, $r['rates'] );
	}

	public function test_average_since_the_start_for_the_first_minutes(): void {
		$this->assertSame( 50.0, JobProgress::average( 50, 30 ), 'Never more than the items done in the first minute.' );
		$this->assertSame( 40.0, JobProgress::average( 100, 150 ) );
		$this->assertSame( 0.0, JobProgress::average( 0, 0 ) );
	}

	public function test_eta_needs_five_samples_one_percent_and_a_steady_rate(): void {
		$steady = self::samples( array( 0, 100, 200, 300, 400 ) );
		$this->assertSame( 'calculating', JobProgress::eta( self::counters( 10000, 400 ), array_slice( $steady, 0, 4 ) )['eta_state'], 'Fewer than 5 samples.' );
		$this->assertSame( 'calculating', JobProgress::eta( self::counters( 100000, 400 ), $steady )['eta_state'], 'Below 1 %.' );
		$eta = JobProgress::eta( self::counters( 10000, 400 ), $steady );
		$this->assertSame( array( 'ok', 5760 ), array( $eta['eta_state'], $eta['eta_s'] ), '9600 left at 100/min.' );
		$bursty = self::samples( array( 0, 10, 390, 395, 400 ) );
		$this->assertSame( 'calculating', JobProgress::eta( self::counters( 10000, 400 ), $bursty )['eta_state'], 'CV ≥ 0.5.' );
		$stopped = self::samples( array( 400, 400, 400, 400, 400 ) );
		$this->assertSame( 'calculating', JobProgress::eta( self::counters( 10000, 400 ), $stopped )['eta_state'], 'No progress.' );
	}

	public function test_cv_and_etag(): void {
		$this->assertSame( 0.0, JobProgress::cv( array( 5.0, 5.0, 5.0 ) ) );
		$this->assertTrue( is_infinite( JobProgress::cv( array() ) ) );
		$a = JobProgress::etag( array( array( 'job_id' => 'job_1', 'progress_rev' => 3 ) ) );
		$b = JobProgress::etag( array( array( 'job_id' => 'job_1', 'progress_rev' => 4 ) ) );
		$this->assertNotSame( $a, $b );
		$this->assertSame( $a, JobProgress::etag( array( array( 'job_id' => 'job_1', 'progress_rev' => 3 ) ) ) );
	}
}
