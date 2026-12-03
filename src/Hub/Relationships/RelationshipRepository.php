<?php
/**
 * `svmp_relationships` (canonical spec §15): routing is the set of active relationships.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Relationships;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

/**
 * Relationships: routing, mode, incoming fields (two-way), local edit and conflict policies.
 */
final class RelationshipRepository {

	public const STATUSES = array( 'draft', 'active', 'paused' );

	public const MODES = array( 'one_way', 'two_way' );

	public const LOCAL_EDIT_POLICIES = array( 'protect_excluded_only', 'allow_and_keep', 'allow_until_next_change' );

	public const CONFLICT_POLICIES = array( 'source_wins', 'master_wins', 'latest_wins', 'manual' );

	/**
	 * All relationships.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare( "SELECT relationship_id, source_site, destination_site, mode, status, created_at FROM %i ORDER BY id",$wpdb->prefix . 'svmp_relationships'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Create a relationship in `draft` (api-specification §7.7).
	 *
	 * @param string $id          `rel_` ID.
	 * @param string $source      Source site.
	 * @param string $destination Destination site.
	 * @param string $mode        `one_way` or `two_way`.
	 * @param int    $user_id     Creator.
	 * @throws \InvalidArgumentException When the pair is invalid or exists.
	 */
	public function create( string $id, string $source, string $destination, string $mode, int $user_id ): void {
		if ( $source === $destination ) {
			throw new \InvalidArgumentException( 'Source and destination must differ.' );
		}
		if ( null !== $this->between( $source, $destination ) ) {
			throw new \InvalidArgumentException( 'A relationship between these stores exists already.' );
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		\Svmpforge\ProductSync\Db\Formats::insert(
			$GLOBALS['wpdb']->prefix . 'svmp_relationships',
			array(
				'relationship_id'  => $id,
				'source_site'      => $source,
				'destination_site' => $destination,
				'mode'             => 'two_way' === $mode ? 'two_way' : 'one_way',
				'status'           => 'draft',
				'created_by'       => $user_id,
				'updated_by'       => $user_id,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
	}

	/**
	 * Change a relationship's status.
	 *
	 * @param string $id     `rel_` ID.
	 * @param string $status `draft`, `active` or `paused`.
	 * @return bool Whether a relationship was changed.
	 */
	public function setStatus( string $id, string $status ): bool {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return false;
		}
		return (bool) \Svmpforge\ProductSync\Db\Formats::update(
			$GLOBALS['wpdb']->prefix . 'svmp_relationships',
			array(
				'status'     => $status,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'relationship_id' => $id )
		);
	}

	/**
	 * Active relationships from a source store.
	 *
	 * @param string $source_site Source site.
	 * @return list<array<string, mixed>>
	 */
	public function activeFrom( string $source_site ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE source_site = %s AND status = 'active' ORDER BY id",$wpdb->prefix . 'svmp_relationships', $source_site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The relationship between two stores, or null.
	 *
	 * @param string $source_site      Source.
	 * @param string $destination_site Destination.
	 * @return array<string, mixed>|null
	 */
	public function between( string $source_site, string $destination_site ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE source_site = %s AND destination_site = %s",$wpdb->prefix . 'svmp_relationships', $source_site, $destination_site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * One relationship by ID, or null.
	 *
	 * @param string $id Relationship ID.
	 * @return array<string, mixed>|null
	 */
	public function find( string $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE relationship_id = %s",$wpdb->prefix . 'svmp_relationships', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Change mode, incoming fields or policies, guarded by the revision the editor saw.
	 *
	 * @param string               $id       `rel_` ID.
	 * @param array<string, mixed> $changes  `mode`, `incoming_fields`, `local_edit_policy`, `conflict_policy`.
	 * @param int                  $revision Revision the editor started from.
	 * @param int                  $user_id  Editor.
	 * @return array<string, mixed> The updated relationship.
	 * @throws \InvalidArgumentException For invalid values.
	 * @throws \RuntimeException With code 409 when the revision is stale, 404 when unknown.
	 */
	public function update( string $id, array $changes, int $revision, int $user_id ): array {
		$rel = $this->find( $id );
		if ( null === $rel ) {
			throw new \RuntimeException( 'Unknown relationship.', 404 );
		}
		if ( (int) $rel['revision'] !== $revision ) {
			throw new \RuntimeException( sprintf( 'The relationship changed since you opened it (revision %d).', (int) $rel['revision'] ), 409 );
		}
		$data = array();
		$mode = (string) ( $changes['mode'] ?? $rel['mode'] );
		if ( ! in_array( $mode, self::MODES, true ) ) {
			throw new \InvalidArgumentException( 'mode must be one_way or two_way.' );
		}
		$data['mode'] = $mode;
		$incoming     = array_key_exists( 'incoming_fields', $changes ) ? array_values( array_unique( array_map( 'strval', (array) $changes['incoming_fields'] ) ) ) : self::incoming( $rel );
		if ( 'one_way' === $mode && array() !== $incoming ) {
			throw new \InvalidArgumentException( 'incoming_fields must be empty for a one-way relationship.' );
		}
		foreach ( $incoming as $field ) {
			if ( ! \Svmpforge\ProductSync\Hub\Rules\FieldCatalog::canComeBack( $field ) ) {
				throw new \InvalidArgumentException( 'This field cannot come back from a destination: ' . $field . '.' );
			}
		}
		$data['incoming_fields'] = (string) wp_json_encode( $incoming );
		foreach ( array(
			'local_edit_policy' => self::LOCAL_EDIT_POLICIES,
			'conflict_policy'   => self::CONFLICT_POLICIES,
		) as $key => $allowed ) {
			if ( isset( $changes[ $key ] ) ) {
				if ( ! in_array( $changes[ $key ], $allowed, true ) ) {
					throw new \InvalidArgumentException( $key . ' must be one of ' . implode( ', ', $allowed ) . '.' );
				}
				$data[ $key ] = (string) $changes[ $key ];
			}
		}
		$data['revision']   = (int) $rel['revision'] + 1;
		$data['updated_by'] = $user_id;
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		global $wpdb;
		$changed = (int) $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET mode = %s, incoming_fields = %s, local_edit_policy = %s, conflict_policy = %s, revision = %d, updated_by = %d, updated_at = %s WHERE relationship_id = %s AND revision = %d',
				$wpdb->prefix . 'svmp_relationships',
				$data['mode'],
				$data['incoming_fields'],
				$data['local_edit_policy'] ?? $rel['local_edit_policy'],
				$data['conflict_policy'] ?? $rel['conflict_policy'],
				$data['revision'],
				$user_id,
				$data['updated_at'],
				$id,
				$revision
			)
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, conditional update.
		if ( 1 !== $changed ) {
			throw new \RuntimeException( 'The relationship changed while saving.', 409 );
		}
		return (array) $this->find( $id );
	}

	/**
	 * Delete a relationship row.
	 *
	 * @param string $id `rel_` ID.
	 */
	public function delete( string $id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( $wpdb->prefix . 'svmp_relationships', array( 'relationship_id' => $id ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Incoming fields of a relationship.
	 *
	 * @param array<string, mixed> $rel Row.
	 * @return list<string>
	 */
	public static function incoming( array $rel ): array {
		$list = json_decode( (string) ( $rel['incoming_fields'] ?? '' ), true );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : array();
	}
}
