<?php
/**
 * `svmp_lanes`: one row per destination with its lease and adaptive capacity (data-model §4.16).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Db\Formats;

/**
 * Lane rows as arrays: `backoff_until` as Unix time (0 for none) and `window` as the decoded
 * `latency_window` JSON (see Aimd).
 */
final class LaneRepository {

	public const LEASE_SECONDS = 120;

	/** Lane states (data-model §4.16). */
	public const STATES = array( 'open', 'held', 'paused' );

	/**
	 * "Pause all synchronization": `{ at, user_id, reason }` while every lane is paused. Lanes it
	 * paused carry the hold reason `pause_all`; held lanes that recover meanwhile stay paused.
	 */
	public const PAUSE_ALL = 'svmp_queue_paused';

	/**
	 * The global pause, or null when synchronization runs.
	 *
	 * @return array{at: int, user_id: int, reason: string}|null
	 */
	public static function pausedAll(): ?array {
		$value = get_option( self::PAUSE_ALL );
		if ( ! is_array( $value ) ) {
			return null;
		}
		return array(
			'at'      => (int) ( $value['at'] ?? 0 ),
			'user_id' => (int) ( $value['user_id'] ?? 0 ),
			'reason'  => (string) ( $value['reason'] ?? '' ),
		);
	}

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time (database time in production, so every worker agrees).
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * The lane of a site, created from the managed preset when missing.
	 *
	 * @param string $site Destination.
	 * @return array<string, mixed>
	 */
	public function get( string $site ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE site_id = %s",$this->table(), $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( ! is_array( $row ) ) {
			$this->create( $site, (string) get_option( 'svmp_default_preset', 'managed' ) );
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE site_id = %s",$this->table(), $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		}
		return self::decode( (array) $row );
	}

	/**
	 * Every lane.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare( "SELECT * FROM %i ORDER BY site_id",$this->table()), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, one row per site.
		return array_map( array( self::class, 'decode' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Create a lane with a preset's start values (no-op when it exists).
	 *
	 * @param string $site   Destination.
	 * @param string $preset Preset.
	 */
	public function create( string $site, string $preset ): void {
		global $wpdb;
		$v      = Preset::values( $preset );
		$paused = null !== self::pausedAll();
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (site_id, state, hold_reason, preset, concurrency, max_concurrency, batch_size, max_batch, rpm_limit, updated_at) VALUES (%s, %s, %s, %s, %d, %d, %d, %d, %d, %s)',
				$this->table(),
				$site,
				$paused ? 'paused' : 'open',
				$paused ? 'pause_all' : '',
				Preset::valid( $preset ) ? $preset : 'managed',
				$v['concurrency'],
				$v['max_concurrency'],
				$v['batch_size'],
				$v['max_batch'],
				$v['rpm_limit'],
				$this->now()
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Take or renew the lane lease (spec §18.2). Only one worker drives a lane at a time.
	 *
	 * @param string $site  Destination.
	 * @param string $owner Worker identity.
	 * @return bool Whether this worker holds the lease now.
	 */
	public function acquire( string $site, string $owner ): bool {
		global $wpdb;
		$now = $this->clock->now();
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET lease_owner = %s, lease_until = %s WHERE site_id = %s AND (lease_until IS NULL OR lease_until < %s OR lease_owner = %s)',
				$this->table(),
				$owner,
				$now->modify( '+' . self::LEASE_SECONDS . ' seconds' )->format( 'Y-m-d H:i:s' ),
				$site,
				$now->format( 'Y-m-d H:i:s' ),
				$owner
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		// MySQL reports 0 affected rows when a renewal writes identical values, so read back.
		$holder = $wpdb->get_var( $wpdb->prepare( "SELECT lease_owner FROM %i WHERE site_id = %s",$this->table(), $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( null === $holder ) {
			$this->create( $site, 'managed' );
			return $this->acquire( $site, $owner );
		}
		return $owner === (string) $holder;
	}

	/**
	 * Give the lease back.
	 *
	 * @param string $site  Destination.
	 * @param string $owner Worker identity.
	 */
	public function release( string $site, string $owner ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET lease_owner = '', lease_until = NULL WHERE site_id = %s AND lease_owner = %s",$this->table(), $site, $owner ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
	}

	/**
	 * Store capacity, latency, back-off and token state after a tick.
	 *
	 * @param array<string, mixed> $lane Lane.
	 */
	public function saveCapacity( array $lane ): void {
		Formats::update(
			$this->table(),
			array(
				'concurrency'        => (int) $lane['concurrency'],
				'batch_size'         => (int) $lane['batch_size'],
				'latency_p95_ms'     => (int) $lane['latency_p95_ms'],
				'latency_window'     => (string) wp_json_encode( (array) ( $lane['window'] ?? array() ) ),
				'error_rate'         => number_format( (float) ( $lane['error_rate'] ?? 0 ), 4, '.', '' ),
				'healthy_streak'     => (int) $lane['healthy_streak'],
				'last_load_hint'     => substr( (string) ( $lane['last_load_hint'] ?? '' ), 0, 64 ),
				'queue_depth_trend'  => (int) ( $lane['window']['qg'] ?? 0 ),
				'backoff_until'      => (int) $lane['backoff_until'] > 0 ? gmdate( 'Y-m-d H:i:s', (int) $lane['backoff_until'] ) : null,
				'tokens_milli'       => (int) $lane['tokens_milli'],
				'tokens_refilled_ms' => (int) $lane['tokens_refilled_ms'],
				'updated_at'         => $this->now(),
			),
			array( 'site_id' => (string) $lane['site_id'] )
		);
	}

	/**
	 * Hold, pause or open a lane.
	 *
	 * @param string $site   Destination.
	 * @param string $state  `open`, `held` or `paused`.
	 * @param string $reason Hold reason (`auth`, `circuit_open`, `node_outdated`, `admin`).
	 */
	public function setState( string $site, string $state, string $reason = '' ): void {
		$old   = $this->get( $site );
		$state = in_array( $state, self::STATES, true ) ? $state : 'open';
		Formats::update(
			$this->table(),
			array(
				'state'       => $state,
				'hold_reason' => 'open' === $state ? '' : substr( $reason, 0, 24 ),
				'updated_at'  => $this->now(),
			),
			array( 'site_id' => $site )
		);
		if ( $old['state'] !== $state ) {
			/**
			 * Fires when a lane opens, is held or is paused (spec §7, §18).
			 *
			 * @param string      $site_id Destination.
			 * @param string      $old     Previous state.
			 * @param string      $new     New state.
			 * @param string|null $reason  Hold reason.
			 */
			do_action( 'svmp_lane_state_changed', $site, (string) $old['state'], $state, '' === $reason ? null : $reason );
		}
	}

	/**
	 * Apply a preset: start values and ceilings (learned values are replaced).
	 *
	 * @param string $site   Destination.
	 * @param string $preset Preset name.
	 */
	public function setPreset( string $site, string $preset ): void {
		$this->get( $site );
		$v = Preset::values( $preset );
		Formats::update(
			$this->table(),
			array(
				'preset'          => Preset::valid( $preset ) ? $preset : 'managed',
				'concurrency'     => $v['concurrency'],
				'max_concurrency' => $v['max_concurrency'],
				'batch_size'      => $v['batch_size'],
				'max_batch'       => $v['max_batch'],
				'rpm_limit'       => $v['rpm_limit'],
				'healthy_streak'  => 0,
				'updated_at'      => $this->now(),
			),
			array( 'site_id' => $site )
		);
	}

	/**
	 * A store's quiet hours (bulk jobs and repairs wait; see Priorities).
	 *
	 * @param string                            $site    Destination.
	 * @param array<int, array<string, string>> $windows Windows from Priorities::windows().
	 */
	public function setWindows( string $site, array $windows ): void {
		$this->get( $site );
		Formats::update(
			$this->table(),
			array(
				'windows_json' => array() === $windows ? null : (string) wp_json_encode( array_values( $windows ) ),
				'updated_at'   => $this->now(),
			),
			array( 'site_id' => $site )
		);
	}

	/**
	 * Custom ceilings within the hard caps (preset becomes `custom`).
	 *
	 * @param string   $site            Destination.
	 * @param int|null $max_batch       Ceiling for the batch size.
	 * @param int|null $max_concurrency Ceiling for concurrency.
	 * @param int|null $rpm             Requests per minute.
	 */
	public function setLimits( string $site, ?int $max_batch, ?int $max_concurrency, ?int $rpm ): void {
		$lane = $this->get( $site );
		$mb   = null === $max_batch ? (int) $lane['max_batch'] : max( Preset::MIN_BATCH, min( Preset::HARD_MAX_BATCH, $max_batch ) );
		$mc   = null === $max_concurrency ? (int) $lane['max_concurrency'] : max( 1, min( Preset::HARD_MAX_CONCURRENCY, $max_concurrency ) );
		Formats::update(
			$this->table(),
			array(
				'preset'          => 'custom',
				'max_batch'       => $mb,
				'max_concurrency' => $mc,
				'batch_size'      => min( $mb, (int) $lane['batch_size'] ),
				'concurrency'     => min( $mc, (int) $lane['concurrency'] ),
				'rpm_limit'       => null === $rpm ? (int) $lane['rpm_limit'] : max( 1, min( 6000, $rpm ) ),
				'updated_at'      => $this->now(),
			),
			array( 'site_id' => $site )
		);
	}

	/**
	 * Row to lane array.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	public static function decode( array $row ): array {
		$window = json_decode( (string) ( $row['latency_window'] ?? '' ), true );
		foreach ( array( 'concurrency', 'max_concurrency', 'batch_size', 'max_batch', 'rpm_limit', 'tokens_milli', 'tokens_refilled_ms', 'latency_p95_ms', 'healthy_streak' ) as $int ) {
			$row[ $int ] = (int) ( $row[ $int ] ?? 0 );
		}
		$row['window']        = is_array( $window ) ? $window : array();
		$row['backoff_until'] = empty( $row['backoff_until'] ) ? 0 : (int) strtotime( $row['backoff_until'] . ' UTC' );
		return $row;
	}

	/**
	 * Now as MySQL datetime.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_lanes';
	}
}
