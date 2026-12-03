<?php
/**
 * Fixed clock for tests and deterministic tools.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;
use DateTimeZone;

/**
 * Returns a fixed time until moved explicitly.
 */
final class FrozenClock implements Clock {

	/**
	 * The frozen time.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $now;

	/**
	 * Constructor.
	 *
	 * @param string $time Any time string DateTimeImmutable accepts; interpreted as UTC.
	 */
	public function __construct( string $time = '2026-10-16T14:31:20Z' ) {
		$this->now = new DateTimeImmutable( $time, new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The frozen time.
	 */
	public function now(): DateTimeImmutable {
		return $this->now;
	}

	/**
	 * Move the clock forward (or back with a negative value).
	 *
	 * @param int $seconds Seconds to add.
	 */
	public function advance( int $seconds ): void {
		$this->now = $this->now->modify( sprintf( '%+d seconds', $seconds ) );
	}
}
