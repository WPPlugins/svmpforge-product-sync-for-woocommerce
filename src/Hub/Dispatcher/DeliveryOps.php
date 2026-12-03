<?php
/**
 * Admin operations on deliveries: retry, cancel, replay, pause and resume (canonical spec §7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Cleanup;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Logging\Logger;

/**
 * Shared by WP-CLI and the admin REST API. Every operation keeps the `event_id` and
 * `delivery_id`, so stores still deduplicate (spec §7 manual retry).
 */
final class DeliveryOps {

	/** Statuses a retry applies to. */
	public const RETRYABLE = array( 'needs_admin', 'retry_scheduled', 'held', 'partial', 'paused', 'cancelled' );

	/** Statuses a cancel applies to (not final, not in flight). */
	public const CANCELLABLE = array( 'pending', 'retry_scheduled', 'held', 'needs_admin', 'paused', 'conflict', 'awaiting_approval' );

	/**
	 * Constructor.
	 *
	 * @param LaneRepository $lanes  Lanes.
	 * @param Clock          $clock  Time.
	 * @param Logger         $logger Audit.
	 */
	public function __construct(
		private readonly LaneRepository $lanes,
		private readonly Clock $clock,
		private readonly Logger $logger
	) {
	}

	/**
	 * Delivery rows by ID or filter.
	 *
	 * @param string[]             $ids    Delivery IDs (empty: use the filter).
	 * @param array<string, mixed> $filter `status`, `site_id`, `code`, `event_id`, `gpid`, `limit`.
	 * @return list<array<string, mixed>>
	 */
	public function find( array $ids, array $filter = array() ): array {
		global $wpdb;
		$table = $this->table();
		if ( array() !== $ids ) {
			$ids = array_values( array_filter( array_map( 'strval', $ids ), static fn ( string $id ): bool => 1 === preg_match( '/^dlv_[0-9A-HJKMNP-TV-Z]{26}$/', $id ) ) );
			if ( array() === $ids ) {
				return array();
			}
			$in   = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE delivery_id IN (" . $in . ") ORDER BY id",array_merge( array( $table ), $ids )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
			return is_array( $rows ) ? $rows : array();
		}
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $filter['status'] ) ) {
			$where[] = 'status = %s';
			$args[]  = (string) $filter['status'];
		}
		if ( ! empty( $filter['site_id'] ) ) {
			$where[] = 'site_id = %s';
			$args[]  = (string) $filter['site_id'];
		}
		if ( ! empty( $filter['code'] ) ) {
			$where[] = 'last_error_code = %s';
			$args[]  = (string) $filter['code'];
		}
		if ( ! empty( $filter['event_id'] ) ) {
			$where[] = 'event_id = %s';
			$args[]  = (string) $filter['event_id'];
		}
		if ( ! empty( $filter['gpid'] ) ) {
			$where[] = 'gpid = %s';
			$args[]  = (string) $filter['gpid'];
		}
		$args[] = max( 1, min( 5000, (int) ( $filter['limit'] ?? 100 ) ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE " . implode( ' AND ', $where ) . ' ORDER BY id LIMIT %d',array_merge( array( $table ), $args )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; clauses built above.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Retry deliveries now with a fresh attempt count (blocked for stale stock deltas, E3401).
	 *
	 * @param list<array<string, mixed>> $rows Deliveries.
	 * @return array{retried: list<string>, skipped: array<string, string>}
	 */
	public function retry( array $rows ): array {
		global $wpdb;
		$out = array(
			'retried' => array(),
			'skipped' => array(),
		);
		$now = $this->now();
		foreach ( $rows as $d ) {
			$id = (string) $d['delivery_id'];
			if ( ErrorCode::StaleStockDelta->value === $d['last_error_code'] ) {
				$out['skipped'][ $id ] = 'A stale stock delta is never retried; a stock reconcile replaces it (E3401).';
				continue;
			}
			if ( ! in_array( $d['status'], self::RETRYABLE, true ) ) {
				$out['skipped'][ $id ] = 'Status ' . $d['status'] . ' cannot be retried.';
				continue;
			}
			$changed = (int) $wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET status = %s, is_final = 0, attempts = 0, next_attempt_at = NULL, completed_at = NULL, lock_token = %s, locked_until = NULL, updated_at = %s WHERE id = %d AND status = %s',
					$this->table(),
					'pending',
					'',
					$now,
					(int) $d['id'],
					$d['status']
				)
			); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			if ( 1 !== $changed ) {
				$out['skipped'][ $id ] = 'Changed meanwhile.';
				continue;
			}
			if ( (int) $d['is_final'] ) {
				$this->reopenEvent( (string) $d['event_id'] );
			}
			$out['retried'][] = $id;
		}
		$this->done( 'delivery.retry', $out['retried'] );
		return $out;
	}

	/**
	 * Approve deletions held by the `ask` deletion policy (`awaiting_approval` → `pending`).
	 *
	 * @param list<array<string, mixed>> $rows Deliveries.
	 * @return array{approved: list<string>, skipped: array<string, string>}
	 */
	public function approve( array $rows ): array {
		global $wpdb;
		$out = array(
			'approved' => array(),
			'skipped'  => array(),
		);
		foreach ( $rows as $d ) {
			$id = (string) $d['delivery_id'];
			if ( 'awaiting_approval' !== $d['status'] ) {
				$out['skipped'][ $id ] = 'Only deliveries awaiting approval can be approved.';
				continue;
			}
			$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', reason = 'approved', next_attempt_at = NULL, updated_at = %s WHERE id = %d AND status = 'awaiting_approval'",$this->table(), $this->now(), (int) $d['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( 1 === $changed ) {
				$out['approved'][] = $id;
			} else {
				$out['skipped'][ $id ] = 'Changed meanwhile.';
			}
		}
		$this->done( 'delivery.approve', $out['approved'] );
		return $out;
	}

	/**
	 * Cancel deliveries that are not final and not in flight.
	 *
	 * @param list<array<string, mixed>> $rows Deliveries.
	 * @return array{cancelled: list<string>, skipped: array<string, string>}
	 */
	public function cancel( array $rows ): array {
		global $wpdb;
		$out = array(
			'cancelled' => array(),
			'skipped'   => array(),
		);
		$now = $this->now();
		foreach ( $rows as $d ) {
			$id = (string) $d['delivery_id'];
			if ( ! in_array( $d['status'], self::CANCELLABLE, true ) ) {
				$out['skipped'][ $id ] = 'Status ' . $d['status'] . ' cannot be cancelled.';
				continue;
			}
			$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'cancelled', is_final = 1, completed_at = %s, updated_at = %s WHERE id = %d AND status = %s",$this->table(), $now, $now, (int) $d['id'], $d['status'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( 1 !== $changed ) {
				$out['skipped'][ $id ] = 'Changed meanwhile.';
				continue;
			}
			$events = $wpdb->prefix . 'svmp_events';
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET deliveries_open = GREATEST(deliveries_open - 1, 0) WHERE event_id = %s",$events, $d['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'final', final_at = %s WHERE event_id = %s AND deliveries_open = 0 AND state = 'routed'",$events, $now, $d['event_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			$out['cancelled'][] = $id;
		}
		if ( array() !== $out['cancelled'] ) {
			$this->logger->audit( 'delivery.cancel', array( 'delivery_ids' => $out['cancelled'] ), 'delivery', '' );
		}
		return $out;
	}

	/**
	 * Pause deliveries (`pending`, `retry_scheduled`, `held` → `paused`) or resume them (`paused` → `pending`).
	 *
	 * @param list<array<string, mixed>> $rows  Deliveries.
	 * @param bool                       $pause Pause or resume.
	 * @return array{changed: list<string>, skipped: array<string, string>}
	 */
	public function pause( array $rows, bool $pause ): array {
		global $wpdb;
		$out  = array(
			'changed' => array(),
			'skipped' => array(),
		);
		$from = $pause ? array( 'pending', 'retry_scheduled', 'held' ) : array( 'paused' );
		foreach ( $rows as $d ) {
			$id = (string) $d['delivery_id'];
			if ( ! in_array( $d['status'], $from, true ) ) {
				$out['skipped'][ $id ] = 'Status ' . $d['status'] . ' cannot be ' . ( $pause ? 'paused.' : 'resumed.' );
				continue;
			}
			$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = %s, next_attempt_at = NULL, updated_at = %s WHERE id = %d AND status = %s",$this->table(), $pause ? 'paused' : 'pending', $this->now(), (int) $d['id'], $d['status'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( 1 === $changed ) {
				$out['changed'][] = $id;
			} else {
				$out['skipped'][ $id ] = 'Changed meanwhile.';
			}
		}
		$this->done( $pause ? 'delivery.pause' : 'delivery.resume', $out['changed'] );
		return $out;
	}

	/**
	 * Send a processed event again to its destinations (or one). The store's version gate and
	 * inbox still apply, so nothing is applied twice. Refused for stock events older than the
	 * inbox retention, which is what guarantees a delta is never applied twice.
	 *
	 * @param string $event_id Event.
	 * @param string $site     Only this destination ('' for all).
	 * @return list<string> Deliveries queued again.
	 * @throws SyncException When the event is unknown or too old to replay safely.
	 */
	public function replay( string $event_id, string $site = '' ): array {
		global $wpdb;
		$event = $wpdb->get_row( $wpdb->prepare( "SELECT type, received_at FROM %i WHERE event_id = %s",$wpdb->prefix . 'svmp_events', $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		if ( ! is_array( $event ) ) {
			throw new SyncException( ErrorCode::MissingField, 'Unknown event.' );
		}
		$limit = $this->clock->now()->modify( '-' . Cleanup::INBOX_MIN_DAYS . ' days' )->getTimestamp();
		if ( str_starts_with( (string) $event['type'], 'stock.' ) && strtotime( $event['received_at'] . ' UTC' ) < $limit ) {
			throw new SyncException( ErrorCode::StaleStockDelta, 'This stock change is older than the stores keep their inbox; replaying it could apply it twice.' );
		}
		$rows = $this->find(
			array(),
			array(
				'event_id' => $event_id,
				'site_id'  => $site,
				'limit'    => 1000,
			)
		);
		$rows = array_values( array_filter( $rows, static fn ( array $d ): bool => (bool) (int) $d['is_final'] ) );
		$out  = array();
		$now  = $this->now();
		foreach ( $rows as $d ) {
			$changed = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', phase = 'fields', is_final = 0, attempts = 0, next_attempt_at = NULL, completed_at = NULL, updated_at = %s WHERE id = %d AND is_final = 1",$this->table(), $now, (int) $d['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( 1 === $changed ) {
				$this->reopenEvent( $event_id );
				$out[] = (string) $d['delivery_id'];
			}
		}
		$this->done( 'delivery.replay', $out );
		return $out;
	}

	/**
	 * Pause or resume synchronization for every website (`admin/queue/pause-all`, `resume-all`).
	 * Changes keep being recorded and queued meanwhile. Resuming opens the lanes this paused; a
	 * website paused on its own stays paused.
	 *
	 * @param bool   $pause   Pause (true) or resume.
	 * @param string $reason  Why (kept in the audit log).
	 * @param int    $user_id Who.
	 * @return int Lanes changed.
	 */
	public function pauseAll( bool $pause, string $reason = '', int $user_id = 0 ): int {
		global $wpdb;
		$n = 0;
		// Every connected website gets its lane first, so none is left out of the pause.
		foreach ( (array) $wpdb->get_col($wpdb->prepare( "SELECT site_id FROM %i WHERE status IN ('active','offline','paused')" ,$wpdb->prefix . 'svmp_sites')) as $site ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, one row per site.
			$this->lanes->get( (string) $site );
		}
		if ( $pause ) {
			update_option(
				LaneRepository::PAUSE_ALL,
				array(
					'at'      => $this->clock->now()->getTimestamp(),
					'user_id' => $user_id,
					'reason'  => substr( $reason, 0, 200 ),
				),
				true
			);
		} else {
			delete_option( LaneRepository::PAUSE_ALL );
		}
		foreach ( $this->lanes->all() as $lane ) {
			if ( $pause && 'open' === $lane['state'] ) {
				$this->lanes->setState( (string) $lane['site_id'], 'paused', 'pause_all' );
				++$n;
			} elseif ( ! $pause && 'paused' === $lane['state'] && in_array( (string) $lane['hold_reason'], array( 'pause_all', '' ), true ) ) {
				$this->lanes->setState( (string) $lane['site_id'], 'open' );
				++$n;
			}
		}
		$this->logger->audit(
			$pause ? 'queue.pause_all' : 'queue.resume_all',
			array(
				'lanes'  => $n,
				'reason' => '' === $reason ? null : substr( $reason, 0, 200 ),
			),
			'queue',
			''
		);
		if ( ! $pause ) {
			Dispatcher::schedule();
		}
		return $n;
	}

	/**
	 * An event has one more open delivery again.
	 *
	 * @param string $event_id Event.
	 */
	private function reopenEvent( string $event_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET deliveries_open = deliveries_open + 1, state = 'routed', final_at = NULL WHERE event_id = %s",$wpdb->prefix . 'svmp_events', $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Audit and wake the lanes.
	 *
	 * @param string   $action Audit action.
	 * @param string[] $ids    Deliveries.
	 */
	private function done( string $action, array $ids ): void {
		if ( array() === $ids ) {
			return;
		}
		$this->logger->audit( $action, array( 'delivery_ids' => array_slice( $ids, 0, 100 ) ), 'delivery', '' );
		Dispatcher::schedule();
	}

	/**
	 * Now.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Deliveries table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_deliveries';
	}
}
