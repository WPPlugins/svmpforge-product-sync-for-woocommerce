<?php
/**
 * `svmp_inbox`: idempotency for applies on a store (data-model §5.2, canonical spec §6.5).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;

/**
 * One row per (event, phase). A repeated delivery returns the stored result; one still running is
 * answered with E1006 (temporary).
 */
final class Inbox {

	/** A `processing` row older than this is treated as abandoned (the request died). */
	private const STALE_SECONDS = 300;

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 */
	public function __construct( private readonly Clock $clock ) {
	}

	/**
	 * Claim an event phase.
	 *
	 * @param string               $event_id Event ID.
	 * @param string               $phase    `fields` or `media`.
	 * @param array<string, mixed> $meta     `delivery_id`, `type`, `gpid`, `version`, `stock_seq`, `stock_delta`.
	 * @return array<string, mixed>|null The stored result when the phase was already applied; null when claimed now.
	 * @throws SyncException With E1006 while another request applies the same event.
	 */
	public function claim( string $event_id, string $phase, array $meta ): ?array {
		global $wpdb;
		$table = $this->table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT id, state, result, received_at FROM %i WHERE event_id = %s AND phase = %s",$table, $event_id, $phase ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.

		if ( is_array( $row ) ) {
			if ( 'done' === $row['state'] ) {
				$result             = json_decode( (string) $row['result'], true );
				$result             = is_array( $result ) ? $result : array();
				$result['replayed'] = true;
				return $result;
			}
			$age = $this->clock->now()->getTimestamp() - (int) strtotime( $row['received_at'] . ' UTC' );
			if ( $age < self::STALE_SECONDS ) {
				throw new SyncException( ErrorCode::InProgress, 'This change is being applied.' );
			}
			// Abandoned by a request that died: take it over.
			Formats::update( $table, array( 'received_at' => $this->now() ), array( 'id' => (int) $row['id'] ) );
			return null;
		}

		$ok = Formats::insert(
			$table,
			array(
				'event_id'    => $event_id,
				'delivery_id' => (string) ( $meta['delivery_id'] ?? '' ),
				'phase'       => $phase,
				'type'        => (string) ( $meta['type'] ?? '' ),
				'gpid'        => (string) ( $meta['gpid'] ?? '' ),
				'version'     => (int) ( $meta['version'] ?? 0 ),
				'stock_seq'   => (int) ( $meta['stock_seq'] ?? 0 ),
				'stock_delta' => isset( $meta['stock_delta'] ) ? (int) $meta['stock_delta'] : null,
				'state'       => 'processing',
				'received_at' => $this->now(),
			)
		);
		if ( false === $ok ) {
			throw new SyncException( ErrorCode::InProgress, 'This change is being applied.' );
		}
		return null;
	}

	/**
	 * Store the final result of a phase.
	 *
	 * @param string               $event_id Event ID.
	 * @param string               $phase    Phase.
	 * @param array<string, mixed> $result   Result.
	 */
	public function finish( string $event_id, string $phase, array $result ): void {
		Formats::update(
			$this->table(),
			array(
				'state'         => 'done',
				'result_status' => substr( (string) ( $result['status'] ?? '' ), 0, 20 ),
				'result'        => (string) wp_json_encode( $result ),
				'local_id'      => (int) ( $result['local_id'] ?? 0 ),
				'processed_at'  => $this->now(),
			),
			array(
				'event_id' => $event_id,
				'phase'    => $phase,
			)
		);
	}

	/**
	 * Forget a claim after a temporary failure, so a retry can apply it.
	 *
	 * @param string $event_id Event ID.
	 * @param string $phase    Phase.
	 */
	public function release( string $event_id, string $phase ): void {
		Formats::delete(
			$this->table(),
			array(
				'event_id' => $event_id,
				'phase'    => $phase,
			)
		);
	}

	/**
	 * Sum of stock deltas already applied to a target after a sequence number (stock.set rebase).
	 *
	 * @param string $target  Stock target.
	 * @param int    $after   Base sequence.
	 */
	public function deltasAfter( string $target, int $after ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(stock_delta), 0) FROM %i WHERE gpid = %s AND stock_seq > %d AND state = 'done' AND result_status = 'applied' AND stock_delta IS NOT NULL",$this->table(), $target, $after ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
	}

	/**
	 * Current UTC time.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_inbox';
	}
}
