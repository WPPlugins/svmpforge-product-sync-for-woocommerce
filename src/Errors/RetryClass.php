<?php
/**
 * Retry classes for failures (canonical spec §7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Errors;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What the delivery engine does after a failure.
 */
enum RetryClass: string {

	/** Retried with exponential backoff. */
	case Temporary = 'temporary';

	/** Goes straight to needs_admin. */
	case Permanent = 'permanent';

	/** Holds the whole destination lane until an admin fixes the connection. */
	case HoldLane = 'hold_lane';

	/** Dropped and logged; the copy is marked Drift (E2010). */
	case Drop = 'drop';

	/** Temporary while the parent's delivery to that site is not final, permanent after. */
	case TemporaryWhileParentPending = 'temporary_while_parent_pending';

	/** Fields applied; the media part failed permanently. */
	case Partial = 'partial';
}
