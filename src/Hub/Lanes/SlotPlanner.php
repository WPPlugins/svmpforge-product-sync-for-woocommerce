<?php
/**
 * Weighted slots per lane (canonical spec §18.3, background-processing §6.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * How many requests of each class a lane may start now. Realtime may use every slot; bulk and
 * media together at most `max(1, C − R)` (R slots reserved for live changes, 1 by default, and
 * only while live changes wait or are in flight: a lane is ticked by one runner at a time, so an
 * idle reservation would only slow a job down), media at most `max(1, floor((C − R) / 2))` of that
 * (or all of it when media runs like fields); while realtime is still waiting nothing else
 * starts; when bulk and media must share a single slot they take turns (`media_turn`), so product
 * fields never wait for every image before them; reconcile takes one free slot only when nothing
 * else waits. Pure.
 */
final class SlotPlanner {

	public const CLASSES = array( 'realtime', 'bulk', 'media', 'reconcile' );

	/**
	 * Plan one tick.
	 *
	 * @param int                  $concurrency Lane concurrency C.
	 * @param array<string, int>   $waiting     Requests waiting per class.
	 * @param array<string, int>   $in_flight   Requests in flight per class.
	 * @param array<string, mixed> $options     `reserved` (slots kept for live changes, default 1),
	 *                                          `media_same` (media may use every bulk slot),
	 *                                          `media_turn` (with one shared slot, images go now).
	 * @return array<string, int> Requests to start per class.
	 */
	public static function plan( int $concurrency, array $waiting, array $in_flight = array(), array $options = array() ): array {
		$c    = max( 1, $concurrency );
		$plan = array_fill_keys( self::CLASSES, 0 );
		$wait = array();
		$busy = array();
		foreach ( self::CLASSES as $class ) {
			$wait[ $class ] = max( 0, (int) ( $waiting[ $class ] ?? 0 ) );
			$busy[ $class ] = max( 0, (int) ( $in_flight[ $class ] ?? 0 ) );
		}
		$live = $wait['realtime'] + $busy['realtime'] > 0;
		$bulk = max( 1, $c - ( $live ? max( 1, (int) ( $options['reserved'] ?? 1 ) ) : 0 ) );
		$free = $c - array_sum( $busy );
		if ( $free <= 0 ) {
			return $plan;
		}

		$plan['realtime'] = min( $free, $wait['realtime'] );
		$free            -= $plan['realtime'];
		if ( $wait['realtime'] > $plan['realtime'] || $free <= 0 ) {
			return $plan;
		}

		// Reconcile counts against the bulk cap too, so it never takes the realtime reservation.
		$bulk_cap = min( $free, $bulk - $busy['bulk'] - $busy['media'] - $busy['reconcile'] );
		if ( $bulk_cap <= 0 ) {
			return $plan;
		}
		$media_cap     = ( empty( $options['media_same'] ) ? max( 1, intdiv( $bulk, 2 ) ) : $bulk ) - $busy['media'];
		$plan['media'] = max( 0, min( $bulk_cap, $media_cap, $wait['media'] ) );
		if ( 1 === $bulk_cap && $plan['media'] > 0 && $wait['bulk'] > 0 && empty( $options['media_turn'] ) ) {
			$plan['media'] = 0; // One slot for both: product fields this time, images the next.
		}
		$plan['bulk'] = max( 0, min( $bulk_cap - $plan['media'], $wait['bulk'] ) );

		$left = $bulk_cap - $plan['media'] - $plan['bulk'];
		if ( $left > 0 && 0 === $wait['realtime'] + $wait['bulk'] + $wait['media'] && 0 === $busy['reconcile'] && $wait['reconcile'] > 0 ) {
			$plan['reconcile'] = 1;
		}
		return $plan;
	}
}
