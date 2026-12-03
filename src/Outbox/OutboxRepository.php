<?php
/**
 * `svmp_outbox`: durable queue of local changes (data-model §5.1, sync-engine §3.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Outbox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;

/**
 * Row lifecycle: collecting → ready → sending → sent | rejected (| ready again on retry).
 */
final class OutboxRepository {

	/** Lease for rows being sent; an expired lease returns the row to `ready`. */
	public const LEASE_SECONDS = 300;

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 * @param Ulid  $ulid  Event IDs.
	 */
	public function __construct( private readonly Clock $clock, private readonly Ulid $ulid ) {
	}

	/**
	 * Insert a `collecting` row for an object, or reopen the unsent row with the same key (coalescing).
	 *
	 * @param string $type      Event type.
	 * @param int    $object_id Product or variation ID.
	 * @param int    $parent_id Parent product ID for variations.
	 * @return int Row ID.
	 */
	public function collect( string $type, int $object_id, int $parent_id = 0 ): int {
		global $wpdb;
		$key = 'p:' . $object_id;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, type FROM %i WHERE coalesce_key = %s AND status IN ('collecting','ready') ORDER BY id DESC LIMIT 1",$this->table(), $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$now = $this->now();

		if ( is_array( $row ) ) {
			// A create that was not sent yet stays a create.
			$keep = str_ends_with( (string) $row['type'], '.created' ) ? (string) $row['type'] : $type;
			Formats::update(
				$this->table(),
				array(
					'type'       => $keep,
					'status'     => 'collecting',
					'updated_at' => $now,
				),
				array( 'id' => (int) $row['id'] )
			);
			return (int) $row['id'];
		}

		return (int) Formats::insert(
			$this->table(),
			array(
				'event_id'     => $this->ulid->prefixed( 'evt' ),
				'type'         => $type,
				'object_id'    => $object_id,
				'parent_id'    => $parent_id,
				'coalesce_key' => $key,
				'status'       => 'collecting',
				'created_at'   => $now,
				'updated_at'   => $now,
			)
		);
	}

	/**
	 * Insert an event that is complete at once (stock deltas, lifecycle events). Never coalesced.
	 *
	 * @param array<string, mixed> $envelope Event envelope; `event_id` is assigned here.
	 * @param int                  $object_id Object ID.
	 * @param int                  $parent_id Parent ID.
	 * @return array{id: int, event_id: string}
	 */
	public function insertReady( array $envelope, int $object_id, int $parent_id = 0 ): array {
		$envelope['event_id'] = $this->ulid->prefixed( 'evt' );
		$json                 = (string) wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$now                  = $this->now();
		$id                   = (int) Formats::insert(
			$this->table(),
			array(
				'event_id'      => $envelope['event_id'],
				'type'          => (string) $envelope['type'],
				'object_id'     => $object_id,
				'parent_id'     => $parent_id,
				'gpid'          => (string) ( $envelope['gpid'] ?? '' ),
				'version'       => (int) ( $envelope['version'] ?? 0 ),
				'stock_delta'   => isset( $envelope['stock']['delta'] ) ? (int) $envelope['stock']['delta'] : null,
				'payload'       => $json,
				'payload_bytes' => strlen( $json ),
				'status'        => 'ready',
				'created_at'    => $now,
				'updated_at'    => $now,
			)
		);
		$this->recorded( $envelope, $id );
		return array(
			'id'       => $id,
			'event_id' => (string) $envelope['event_id'],
		);
	}

	/**
	 * One row.
	 *
	 * @param int $id Row ID.
	 * @return array<string, mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE id = %d",$this->table(), $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * `collecting` rows last touched before a time (the 5-minute sweep).
	 *
	 * @param string $before UTC `Y-m-d H:i:s`.
	 * @param int    $limit  Maximum rows.
	 * @return list<int>
	 */
	public function staleCollecting( string $before, int $limit = 200 ): array {
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'collecting' AND updated_at < %s ORDER BY id LIMIT %d",$this->table(), $before, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return array_map( 'intval', $ids );
	}

	/**
	 * Complete a `collecting` row with its built envelope.
	 *
	 * @param int                  $id       Row ID.
	 * @param array<string, mixed> $envelope Envelope (event_id, version, gpid filled in).
	 */
	public function markReady( int $id, array $envelope ): void {
		$json = (string) wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		Formats::update(
			$this->table(),
			array(
				'type'           => (string) $envelope['type'],
				'gpid'           => (string) ( $envelope['gvid'] ?? $envelope['gpid'] ?? '' ),
				'version'        => (int) $envelope['version'],
				'changed_fields' => (string) wp_json_encode( $envelope['changed_fields'] ?? array() ),
				'payload'        => $json,
				'payload_bytes'  => strlen( $json ),
				'status'         => 'ready',
				'updated_at'     => $this->now(),
			),
			array( 'id' => $id )
		);
		$this->recorded( $envelope, $id );
	}

	/**
	 * Remove a row (nothing changed after all, or the product is gone).
	 *
	 * @param int $id Row ID.
	 */
	public function delete( int $id ): void {
		Formats::delete( $this->table(), array( 'id' => $id ) );
	}

	/**
	 * Replace the payload of a ready row (for example to add the order reason to a stock delta).
	 *
	 * @param int                  $id       Row ID.
	 * @param array<string, mixed> $envelope Envelope.
	 */
	public function replacePayload( int $id, array $envelope ): void {
		$json = (string) wp_json_encode( $envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		Formats::update(
			$this->table(),
			array(
				'payload'       => $json,
				'payload_bytes' => strlen( $json ),
				'updated_at'    => $this->now(),
			),
			array(
				'id'     => $id,
				'status' => 'ready',
			)
		);
	}

	/**
	 * Claim up to `$limit` due rows for sending (≤ `$max_bytes` together). Expired leases come back first.
	 *
	 * @param int $limit     Maximum events (spec: 20).
	 * @param int $max_bytes Maximum total payload bytes (spec: 1 MB).
	 * @return list<array<string, mixed>>
	 */
	public function claim( int $limit = 20, int $max_bytes = 1048576 ): array {
		global $wpdb;
		$now = $this->now();

		// Recover rows whose sender died (lease expired).
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'ready' WHERE status = 'sending' AND next_attempt_at < %s",$this->table(), $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.

		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'ready' AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY id LIMIT %d",$this->table(), $now, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$lease = $this->clock->now()->modify( '+' . self::LEASE_SECONDS . ' seconds' )->format( 'Y-m-d H:i:s' );

		$claimed = array();
		$bytes   = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$size = (int) $row['payload_bytes'];
			if ( array() !== $claimed && $bytes + $size > $max_bytes ) {
				break;
			}
			$won = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'sending', next_attempt_at = %s, updated_at = %s WHERE id = %d AND status = 'ready'",$this->table(), $lease, $now, (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( 1 === (int) $won ) {
				$claimed[] = $row;
				$bytes    += $size;
			}
		}
		return $claimed;
	}

	/**
	 * Final success (`accepted`, `duplicate`, or E2010 dropped by design).
	 *
	 * @param int    $id   Row ID.
	 * @param string $code Result code, empty on success.
	 */
	public function markSent( int $id, string $code = '' ): void {
		$now = $this->now();
		Formats::update(
			$this->table(),
			array(
				'status'          => 'sent',
				'result_code'     => $code,
				'sent_at'         => $now,
				'next_attempt_at' => null,
				'updated_at'      => $now,
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Permanent rejection; needs an admin on this store.
	 *
	 * @param int    $id      Row ID.
	 * @param string $code    SVMP code.
	 * @param string $message Message.
	 */
	public function markRejected( int $id, string $code, string $message ): void {
		Formats::update(
			$this->table(),
			array(
				'status'             => 'rejected',
				'result_code'        => $code,
				'last_error_message' => $message,
				'next_attempt_at'    => null,
				'updated_at'         => $this->now(),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Temporary failure: back to `ready` after a delay.
	 *
	 * @param int    $id       Row ID.
	 * @param int    $attempts Attempts made so far.
	 * @param int    $delay    Seconds to wait.
	 * @param string $code     SVMP code.
	 * @param string $message  Message.
	 */
	public function retryLater( int $id, int $attempts, int $delay, string $code, string $message ): void {
		Formats::update(
			$this->table(),
			array(
				'status'             => 'ready',
				'attempts'           => $attempts,
				'next_attempt_at'    => $this->clock->now()->modify( '+' . max( 1, $delay ) . ' seconds' )->format( 'Y-m-d H:i:s' ),
				'result_code'        => $code,
				'last_error_message' => $message,
				'updated_at'         => $this->now(),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Counts by status.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare( "SELECT status, COUNT(*) AS n FROM %i GROUP BY status",$this->table()), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Announce an event that is ready to be sent.
	 *
	 * @param array<string, mixed> $envelope Envelope.
	 * @param int                  $id       Outbox row ID.
	 */
	private function recorded( array $envelope, int $id ): void {
		/**
		 * Fires when an outbox row becomes `ready`.
		 *
		 * @param array<string, mixed> $envelope  Event envelope.
		 * @param int                  $outbox_id Outbox row ID.
		 */
		do_action( 'svmp_event_recorded', $envelope, $id );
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
		return $wpdb->prefix . 'svmp_outbox';
	}
}
