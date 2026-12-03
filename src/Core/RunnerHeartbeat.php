<?php
/**
 * Records when a background runner last processed the queue (background-processing §6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the runner mode and last-seen time in an option.
 */
final class RunnerHeartbeat {

	public const OPTION = 'svmp_runner_seen';

	/** A runner silent for longer than this is reported as stalled. */
	public const STALE_AFTER = 180;

	public const MODES = array( 'cron_loop', 'daemon', 'wp_cron', 'unknown' );

	/**
	 * Record that a runner is alive.
	 *
	 * @param string   $mode One of MODES.
	 * @param int|null $now  Unix time.
	 */
	public static function touch( string $mode, ?int $now = null ): void {
		$mode = in_array( $mode, self::MODES, true ) ? $mode : 'unknown';
		update_option(
			self::OPTION,
			array(
				'mode' => $mode,
				'at'   => $now ?? time(),
			),
			false
		);
	}

	/**
	 * Current runner state.
	 *
	 * @param int|null $now Unix time.
	 * @return array{mode: string, last_seen: string|null, healthy: bool}
	 */
	public static function state( ?int $now = null ): array {
		$data = get_option( self::OPTION, array() );
		$at   = is_array( $data ) ? (int) ( $data['at'] ?? 0 ) : 0;
		$mode = is_array( $data ) && in_array( $data['mode'] ?? '', self::MODES, true ) ? (string) $data['mode'] : 'unknown';
		$now  = $now ?? time();

		return array(
			'mode'      => $at > 0 ? $mode : 'unknown',
			'last_seen' => $at > 0 ? gmdate( 'Y-m-d\TH:i:s\Z', $at ) : null,
			'healthy'   => $at > 0 && ( $now - $at ) <= self::STALE_AFTER && 'wp_cron' !== $mode,
		);
	}
}
