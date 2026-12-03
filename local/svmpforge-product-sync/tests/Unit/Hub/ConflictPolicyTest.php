<?php
/**
 * Conflict policies (canonical spec §8, TC-MODE-11/12).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Unit\Hub;

use Brain\Monkey\Functions;
use Svmpforge\ProductSync\Hub\Conflicts\ConflictService;
use Svmpforge\ProductSync\Tests\Unit\TestCase;

final class ConflictPolicyTest extends TestCase {

	/**
	 * Policy, source time, copy time, proposal arriving now, master → winner.
	 *
	 * @return array<string, array{0: string, 1: int, 2: int, 3: bool, 4: string, 5: string}>
	 */
	public static function cases(): array {
		return array(
			'source_wins, source later'             => array( 'source_wins', 105, 100, false, '', 'source' ),
			'source_wins, same second'              => array( 'source_wins', 100, 100, true, '', 'source' ),
			'source_wins, copy later: review'       => array( 'source_wins', 100, 105, true, '', 'hold' ),
			'latest_wins, copy later'               => array( 'latest_wins', 100, 105, true, '', 'copy' ),
			'latest_wins, source later'             => array( 'latest_wins', 105, 100, false, '', 'source' ),
			'latest_wins, tie, proposal arrives'    => array( 'latest_wins', 100, 100, true, '', 'copy' ),
			'latest_wins, tie, source arrives'      => array( 'latest_wins', 100, 100, false, '', 'source' ),
			'manual'                                => array( 'manual', 105, 100, false, '', 'hold' ),
			'master_wins, master is the copy'       => array( 'master_wins', 105, 100, false, 'site_copyaaaa', 'copy' ),
			'master_wins, master is the source'     => array( 'master_wins', 100, 105, true, 'site_sourceaa', 'source' ),
			'master_wins, master is another store'  => array( 'master_wins', 100, 105, true, 'site_otheraaa', 'hold' ),
			'unknown policy behaves as source_wins' => array( '', 105, 100, false, '', 'source' ),
		);
	}

	/**
	 * @dataProvider cases
	 */
	public function test_decide( string $policy, int $ts, int $tc, bool $proposal, string $master, string $winner ): void {
		Functions\when( 'get_option' )->justReturn( $master );
		$this->assertSame( $winner, ConflictService::decide( $policy, $ts, $tc, 'site_copyaaaa', 'site_sourceaa', $proposal ) );
	}
}
