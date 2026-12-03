<?php
/**
 * Persistence for `svmp_pairing` rows.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Pairing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Formats;
/**
 * Small repository over the pairing table.
 */
class PairingStore {

	/**
	 * Table name with prefix.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_pairing';
	}

	/**
	 * Insert a new code row.
	 *
	 * @param array<string, mixed> $row Column values.
	 */
	public function insert( array $row ): int {
		global $wpdb;
		Formats::insert( $this->table(), $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Cancel every active code (only one may exist at a time).
	 */
	public function cancelActive(): void {
		global $wpdb;
		Formats::update( $this->table(), array( 'status' => 'cancelled' ), array( 'status' => 'active' ) );
	}

	/**
	 * The active, unexpired code row.
	 *
	 * @param string $now Current UTC time, `Y-m-d H:i:s`.
	 * @return array<string, mixed>|null
	 */
	public function findActive( string $now ): ?array {
		global $wpdb;
		$table = $this->table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE status = %s AND expires_at > %s ORDER BY id DESC LIMIT 1', $table, 'active', $now ),
			ARRAY_A
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The row waiting for confirmation of a pairing ID.
	 *
	 * @param string $pair_id Pairing ID.
	 * @return array<string, mixed>|null
	 */
	public function findPending( string $pair_id ): ?array {
		global $wpdb;
		$table = $this->table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE pair_id = %s AND status = %s LIMIT 1', $table, $pair_id, 'pending_confirm' ),
			ARRAY_A
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * The newest row still in play: an unexpired active code or a pairing awaiting confirmation.
	 *
	 * @param string $now Current UTC time, `Y-m-d H:i:s`.
	 * @return array<string, mixed>|null
	 */
	public function current( string $now ): ?array {
		global $wpdb;
		$table = $this->table();
		$row   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE (status = %s AND expires_at > %s) OR status = %s ORDER BY id DESC LIMIT 1', $table, 'active', $now, 'pending_confirm' ),
			ARRAY_A
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Count a failed MAC attempt.
	 *
	 * @param int $id Row ID.
	 */
	public function incrementAttempts( int $id ): void {
		global $wpdb;
		$table = $this->table();
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET attempts = attempts + 1 WHERE id = %d', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
	}

	/**
	 * Store the pending secret and wipe the ephemeral private key.
	 *
	 * @param int    $id                 Row ID.
	 * @param string $pair_id            Pairing ID.
	 * @param string $pending_secret_enc Encrypted pending data.
	 * @param string $key_id             Key ID.
	 */
	public function markPending( int $id, string $pair_id, string $pending_secret_enc, string $key_id ): void {
		global $wpdb;
		Formats::update(
			$this->table(),
			array(
				'pair_id'            => $pair_id,
				'status'             => 'pending_confirm',
				'pending_secret_enc' => $pending_secret_enc,
				'pending_key_id'     => $key_id,
				'eph_private_enc'    => '',
				'used_at'            => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id )
		);
	}

	/**
	 * Final status for a row; secrets are wiped.
	 *
	 * @param int    $id     Row ID.
	 * @param string $status `used`, `expired` or `cancelled`.
	 */
	public function markStatus( int $id, string $status ): void {
		global $wpdb;
		Formats::update(
			$this->table(),
			array(
				'status'             => $status,
				'pending_secret_enc' => null,
				'eph_private_enc'    => '',
			),
			array( 'id' => $id )
		);
	}
}
