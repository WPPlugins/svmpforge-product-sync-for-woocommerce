<?php
/**
 * Capacity presets per hosting profile (canonical spec §18.4, background-processing §7.5).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Start and ceiling values of a lane. Start values are canonical; ceilings are proposals.
 */
final class Preset {

	/** Hard caps an admin may raise ceilings to (background-processing §7.2). */
	public const HARD_MAX_BATCH = 50;

	public const HARD_MAX_CONCURRENCY = 8;

	/** Smallest batch AIMD shrinks to. */
	public const MIN_BATCH = 5;

	public const PRESETS = array(
		'shared'  => array(
			'batch_size'      => 10,
			'concurrency'     => 1,
			'rpm_limit'       => 30,
			'max_batch'       => 25,
			'max_concurrency' => 1,
		),
		'managed' => array(
			'batch_size'      => 25,
			'concurrency'     => 2,
			'rpm_limit'       => 120,
			'max_batch'       => 25,
			'max_concurrency' => 3,
		),
		'vps'     => array(
			'batch_size'      => 50,
			'concurrency'     => 4,
			'rpm_limit'       => 300,
			'max_batch'       => 50,
			'max_concurrency' => 6,
		),
	);

	/**
	 * Values of a preset; unknown names (and `custom`) fall back to managed.
	 *
	 * @param string $name Preset.
	 * @return array{batch_size: int, concurrency: int, rpm_limit: int, max_batch: int, max_concurrency: int}
	 */
	public static function values( string $name ): array {
		/**
		 * Lane presets (spec §18.4). Integrators may add presets; values are clamped.
		 *
		 * @param array $presets Name => {batch_size, concurrency, rpm_limit, max_batch, max_concurrency}.
		 */
		$presets = (array) apply_filters( 'svmp_lane_presets', self::PRESETS );
		$preset  = (array) ( $presets[ $name ] ?? $presets['managed'] ?? self::PRESETS['managed'] );
		$v       = $preset + self::PRESETS['managed'];
		$mb      = max( self::MIN_BATCH, min( self::HARD_MAX_BATCH, (int) $v['max_batch'] ) );
		$mc      = max( 1, min( self::HARD_MAX_CONCURRENCY, (int) $v['max_concurrency'] ) );
		return array(
			'batch_size'      => max( self::MIN_BATCH, min( $mb, (int) $v['batch_size'] ) ),
			'concurrency'     => max( 1, min( $mc, (int) $v['concurrency'] ) ),
			'rpm_limit'       => max( 1, min( 1200, (int) $v['rpm_limit'] ) ),
			'max_batch'       => $mb,
			'max_concurrency' => $mc,
		);
	}

	/**
	 * Whether a preset name is valid.
	 *
	 * @param string $name Preset.
	 */
	public static function valid( string $name ): bool {
		/** This filter is documented in src/Hub/Lanes/Preset.php */
		return isset( ( (array) apply_filters( 'svmp_lane_presets', self::PRESETS ) )[ $name ] ) || 'custom' === $name;
	}
}
