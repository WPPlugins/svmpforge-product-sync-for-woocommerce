<?php
/**
 * Clock abstraction so time-dependent logic can be tested.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DateTimeImmutable;

/**
 * Source of the current time, always in UTC.
 */
interface Clock {

	/**
	 * Current time in UTC.
	 */
	public function now(): DateTimeImmutable;
}
