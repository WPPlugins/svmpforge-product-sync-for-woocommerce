<?php
/**
 * Circuit breaker, authentication holds, probes and offline detection per destination
 * (canonical spec §7).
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
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * - 5 consecutive temporary failures within 10 minutes open the circuit: the lane is `held`
 *   (reason `circuit_open`) and nothing is sent until a probe succeeds.
 * - A site-level authentication or identity error holds the lane (reason `auth`); items wait as
 *   `held` instead of being dead-lettered one by one.
 * - While held, a signed `GET /node/health` probe runs every 2 minutes; success drains the lane in order.
 * - A site with no contact for 3 minutes that also fails a probe is `offline`.
 */
final class LaneHealth {

	public const OFFLINE_AFTER = 180;

	/**
	 * Constructor.
	 *
	 * @param LaneRepository $lanes  Lanes.
	 * @param SiteRegistry   $sites  Keys.
	 * @param SignedClient   $client Transport.
	 * @param Clock          $clock  Time.
	 * @param Logger         $logger Log.
	 */
	public function __construct(
		private readonly LaneRepository $lanes,
		private readonly SiteRegistry $sites,
		private readonly SignedClient $client,
		private readonly Clock $clock,
		private readonly Logger $logger
	) {
	}

	/**
	 * Breaker settings.
	 *
	 * @param string $site Destination.
	 * @return array{failures: int, window_s: int, probe_s: int}
	 */
	public static function settings( string $site ): array {
		/**
		 * Circuit breaker settings (spec §7 defaults).
		 *
		 * @param array  $settings {failures:5, window_s:600, probe_s:120}.
		 * @param string $site_id  Destination.
		 */
		$s = (array) apply_filters(
			'svmp_circuit_breaker',
			array(
				'failures' => 5,
				'window_s' => 600,
				'probe_s'  => 120,
			),
			$site
		);
		return array(
			'failures' => max( 1, (int) ( $s['failures'] ?? 5 ) ),
			'window_s' => max( 60, (int) ( $s['window_s'] ?? 600 ) ),
			'probe_s'  => max( 30, (int) ( $s['probe_s'] ?? 120 ) ),
		);
	}

	/**
	 * A request reached the store and was answered (any status that is not a temporary failure).
	 *
	 * @param string $site Destination.
	 */
	public function success( string $site ): void {
		$now = $this->now();
		Formats::update(
			$this->table(),
			array(
				'consecutive_failures' => 0,
				'first_failure_at'     => null,
				'last_success_at'      => $now,
			),
			array( 'site_id' => $site )
		);
		$this->setStatus( $site, 'active', array( 'offline' ) );
	}

	/**
	 * A temporary failure (network, timeout, 5xx, overload). Opens the circuit at the threshold.
	 *
	 * @param string $site Destination.
	 * @param string $code Error code.
	 */
	public function temporaryFailure( string $site, string $code ): void {
		global $wpdb;
		$row      = $wpdb->get_row( $wpdb->prepare( "SELECT consecutive_failures, first_failure_at, circuit_state FROM %i WHERE site_id = %s",$this->table(), $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$settings = self::settings( $site );
		$now      = $this->clock->now();
		$first    = empty( $row['first_failure_at'] ) ? 0 : (int) strtotime( $row['first_failure_at'] . ' UTC' );
		$count    = (int) ( $row['consecutive_failures'] ?? 0 );
		if ( 0 === $first || $now->getTimestamp() - $first > $settings['window_s'] ) {
			$first = $now->getTimestamp();
			$count = 0;
		}
		++$count;
		Formats::update(
			$this->table(),
			array(
				'consecutive_failures' => min( 65535, $count ),
				'first_failure_at'     => gmdate( 'Y-m-d H:i:s', $first ),
			),
			array( 'site_id' => $site )
		);
		if ( $count >= $settings['failures'] && 'open' !== ( $row['circuit_state'] ?? '' ) ) {
			Formats::update(
				$this->table(),
				array(
					'circuit_state'     => 'open',
					'circuit_opened_at' => $now->format( 'Y-m-d H:i:s' ),
				),
				array( 'site_id' => $site )
			);
			$this->lanes->setState( $site, 'held', 'circuit_open' );
			$this->logger->warning(
				'A store keeps failing: sending to it is paused until it answers again.',
				array(
					'site_id'    => $site,
					'failures'   => $count,
					'site_event' => 'failing',
				),
				'sync',
				$code
			);
		}
	}

	/**
	 * Hold the lane for a site-level authentication or identity error (spec §7).
	 *
	 * @param string $site Destination.
	 * @param string $code Error code.
	 */
	public function holdForAuth( string $site, string $code ): void {
		$lane = $this->lanes->get( $site );
		if ( 'held' === $lane['state'] && 'auth' === $lane['hold_reason'] ) {
			return;
		}
		$this->lanes->setState( $site, 'held', 'auth' );
		$this->logger->error(
			'A store refused our credentials: sending to it is paused until the connection is fixed.',
			array(
				'site_id'    => $site,
				'site_event' => 'auth',
			),
			'sync',
			$code
		);
	}

	/**
	 * Probe held lanes (every `probe_s`) and quiet sites, reopen what answers, mark what does not.
	 *
	 * @return int Probes sent.
	 */
	public function probeDue(): int {
		global $wpdb;
		$now   = $this->clock->now()->getTimestamp();
		$sent  = 0;
		$sites = $wpdb->get_results($wpdb->prepare( "SELECT site_id, status, is_self, last_contact_at, last_success_at, last_probe_ok_at FROM %i WHERE status IN ('active','offline')",$this->table()), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, status index.
		foreach ( is_array( $sites ) ? $sites : array() as $site ) {
			$id   = (string) $site['site_id'];
			$lane = $this->lanes->get( $id );
			$held = 'held' === $lane['state'] && in_array( $lane['hold_reason'], array( 'auth', 'circuit_open' ), true );
			// The Hub's own shop is this website: while this code runs it is up, so it is probed
			// only to reopen its lane (its requests to itself failed), never for being quiet.
			$self  = ! empty( $site['is_self'] );
			$quiet = ! $self && $now - self::lastContact( $site ) > self::OFFLINE_AFTER;
			// A heartbeat proves the store reaches the Hub, not the other way round: an offline
			// store whose heartbeats came back is probed until the Hub reaches it too.
			$down  = ! $self && 'offline' === $site['status'];
			$every = self::settings( $id )['probe_s'];
			if ( ( ! $held && ! $quiet && ! $down ) || $now - (int) ( $lane['window']['probe_at'] ?? 0 ) < $every ) {
				continue;
			}
			$this->probe( $id );
			++$sent;
		}
		return $sent;
	}

	/**
	 * Signed health probe; success reopens a held lane and clears offline.
	 *
	 * @param string $site Destination.
	 * @return bool Whether the store answered correctly.
	 */
	public function probe( string $site ): bool {
		global $wpdb;
		$lane                       = $this->lanes->get( $site );
		$lane['window']['probe_at'] = $this->clock->now()->getTimestamp();
		$this->lanes->saveCapacity( $lane );

		$start = microtime( true );
		try {
			$key      = $this->sites->currentKey( $site );
			$base     = $this->sites->restBase( $site );
			$response = $this->client->send( $key, $site, 'GET', $base, '/svmp/v1/node/health', array(), null, 10 );
			$ok       = $response->ok();
			$status   = $response->status;
			$error    = $ok ? '' : (string) ( $response->svmpCode() ?? ( $response->wp_error ?? 'HTTP ' . $status ) );
		} catch ( SyncException $e ) {
			$ok     = false;
			$status = 0;
			$error  = $e->error->value;
		} catch ( \Throwable $e ) {
			// A key that cannot be read (the encryption key changed, a damaged row) fails this
			// probe only; it must never stop the run that probes every store.
			$ok     = false;
			$status = 0;
			$error  = ErrorCode::KeyCheckFailed->value;
			$this->logger->warning( 'A store could not be probed.', array( 'site_id' => $site ), 'sync', ErrorCode::KeyCheckFailed->value );
		}

		Formats::insert(
			$wpdb->prefix . 'svmp_attempts',
			array(
				'site_id'       => $site,
				'attempt_no'    => 1,
				'started_at'    => $this->now(),
				'duration_ms'   => (int) round( ( microtime( true ) - $start ) * 1000 ),
				'http_status'   => $status,
				'outcome'       => $ok ? 'ok' : 'probe_failed',
				'error_code'    => substr( $error, 0, 16 ),
				'error_message' => $ok ? null : substr( $error, 0, 500 ),
				'is_probe'      => 1,
			)
		);

		$lane                         = $this->lanes->get( $site );
		$failures                     = $ok ? 0 : (int) ( $lane['window']['probe_fail'] ?? 0 ) + 1;
		$lane['window']['probe_fail'] = $failures;
		$this->lanes->saveCapacity( $lane );
		if ( ! $ok ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT last_contact_at, last_success_at, last_probe_ok_at, is_self FROM %i WHERE site_id = %s",$this->table(), $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			// Offline only after two failed probes in a row: one slow answer is no outage.
			if ( $failures >= 2 && empty( $row['is_self'] ) && $this->clock->now()->getTimestamp() - self::lastContact( (array) $row ) > self::OFFLINE_AFTER ) {
				$this->setStatus( $site, 'offline', array( 'active' ) );
			}
			return false;
		}

		Formats::update(
			$this->table(),
			array(
				'last_probe_ok_at'     => $this->now(),
				'circuit_state'        => 'closed',
				'circuit_opened_at'    => null,
				'consecutive_failures' => 0,
				'first_failure_at'     => null,
			),
			array( 'site_id' => $site )
		);
		$this->setStatus( $site, 'active', array( 'offline' ) );
		// What waits only because the store was down or busy goes now, not after its back-off.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET next_attempt_at = %s, updated_at = %s WHERE site_id = %s AND status = 'retry_scheduled' AND next_attempt_at > %s AND last_error_code IN ('SVMP-E1001','SVMP-E1002','SVMP-E1003','SVMP-E1004','SVMP-E1005','SVMP-E1006','SVMP-E1007')",$wpdb->prefix . 'svmp_deliveries', $this->now(), $this->now(), $site, $this->now() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_retry index.
		$this->reopen( $site );
		return true;
	}

	/**
	 * Open a held lane and put its held items back in order (the lane drains automatically).
	 *
	 * @param string $site Destination.
	 */
	public function reopen( string $site ): void {
		$lane = $this->lanes->get( $site );
		if ( 'held' !== $lane['state'] ) {
			return;
		}
		global $wpdb;
		// While synchronization is paused for every website, a recovered lane waits for the resume.
		if ( null === LaneRepository::pausedAll() ) {
			$this->lanes->setState( $site, 'open' );
		} else {
			$this->lanes->setState( $site, 'paused', 'pause_all' );
		}
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', updated_at = %s WHERE site_id = %s AND status = 'held'",$wpdb->prefix . 'svmp_deliveries', $this->now(), $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$this->logger->info(
			'A store answers again: sending resumes.',
			array(
				'site_id'    => $site,
				'site_event' => 'back',
			),
			'sync'
		);
		Dispatcher::schedule();
	}

	/**
	 * Since when a store has been unavailable: when its circuit opened (kept until a probe
	 * succeeds, so heartbeats arriving meanwhile do not reset it), else, for a store that went
	 * quiet without traffic, its last sign of life. The breaker's `first_failure_at` restarts with
	 * every failure window, so it cannot say this.
	 *
	 * @param array<string, mixed> $row Site row (status, circuit_state, circuit_opened_at,
	 *                                   last_contact_at, last_success_at, last_probe_ok_at).
	 * @return int|null Unix time.
	 */
	public static function downSince( array $row ): ?int {
		if ( 'open' === ( $row['circuit_state'] ?? '' ) && ! empty( $row['circuit_opened_at'] ) ) {
			return (int) strtotime( $row['circuit_opened_at'] . ' UTC' );
		}
		if ( 'offline' === ( $row['status'] ?? '' ) ) {
			$at = self::lastContact( $row );
			return $at > 0 ? $at : null;
		}
		return null;
	}

	/**
	 * Latest sign of life (heartbeat or Node request, successful delivery, probe).
	 *
	 * @param array<string, mixed> $row Site row.
	 */
	private static function lastContact( array $row ): int {
		$times = array();
		foreach ( array( 'last_contact_at', 'last_success_at', 'last_probe_ok_at' ) as $col ) {
			if ( ! empty( $row[ $col ] ) ) {
				$times[] = (int) strtotime( $row[ $col ] . ' UTC' );
			}
		}
		return array() === $times ? 0 : max( $times );
	}

	/**
	 * Change a site's status when it is currently one of `$from`.
	 *
	 * @param string   $site Destination.
	 * @param string   $to   New status.
	 * @param string[] $from Allowed current statuses.
	 */
	private function setStatus( string $site, string $to, array $from ): void {
		global $wpdb;
		$old = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM %i WHERE site_id = %s",$this->table(), $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( ! in_array( $old, $from, true ) ) {
			return;
		}
		Formats::update(
			$this->table(),
			array(
				'status'     => $to,
				'updated_at' => $this->now(),
			),
			array( 'site_id' => $site )
		);
		if ( 'offline' === $to ) {
			$this->logger->warning(
				'A store is offline.',
				array(
					'site_id'    => $site,
					'site_event' => 'offline',
				),
				'sync'
			);
		}
		/** This action is documented in src/Pairing/HubPairing.php */
		do_action( 'svmp_site_status_changed', $site, $old, $to );
	}

	/**
	 * Now.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Sites table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_sites';
	}
}
