<?php
/**
 * Conflicts between a source change and a two-way proposal (canonical spec §8).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Conflicts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Db\Query;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;

/**
 * Only fields in a two-way relationship's `incoming_fields` can conflict. Two moments are checked:
 *
 * 1. A proposal arrives for a field the source changed after the copy's `base_version`, within the
 *    window (default 30 s) of the proposal.
 * 2. A source change arrives while a proposal for the same field is still waiting to be applied on
 *    the source (applying it later would overwrite the newer source value).
 *
 * The relationship's `conflict_policy` picks the winner, or holds the conflict for review. The
 * winning value always travels as a `resolve` apply on the source, which emits the next version;
 * the losing value is kept in `svmp_conflicts` (180 days).
 */
final class ConflictService {

	public const WINDOW_OPTION = 'svmp_conflict_window';

	public const MASTER_OPTION = 'svmp_master_site';

	/** Delivery statuses of a proposal not yet sent to the source. */
	private const WAITING = array( 'pending', 'retry_scheduled', 'held', 'paused' );

	/**
	 * Constructor.
	 *
	 * @param ProductStateRepository $states Canonical state.
	 * @param Clock                  $clock  Time.
	 * @param Ulid                   $ulid   IDs.
	 */
	public function __construct(
		private readonly ProductStateRepository $states,
		private readonly Clock $clock,
		private readonly Ulid $ulid
	) {
	}

	/**
	 * Conflict window in seconds.
	 */
	public static function window(): int {
		return max( 1, min( 3600, (int) get_option( self::WINDOW_OPTION, 30 ) ) );
	}

	/**
	 * Check a proposal's fields against canonical state (moment 1).
	 *
	 * @param array<string, mixed> $e        Proposal envelope (`occurred_at`, `base_version`, `event_id`).
	 * @param string               $sender   Copy's store.
	 * @param string               $gid      Object.
	 * @param array<string, mixed> $rel      Relationship.
	 * @param array<string, mixed> $fields   Allowed fields and values.
	 * @return array{fields: array<string, mixed>, held: array<string, string>, lost: array<string, string>}
	 *         Fields still to send, and the conflict IDs of fields held for review or lost to the source.
	 */
	public function proposal( array $e, string $sender, string $gid, array $rel, array $fields ): array {
		$out   = array(
			'fields' => array(),
			'held'   => array(),
			'lost'   => array(),
		);
		$state = $this->states->get( $gid );
		$base  = (int) ( $e['base_version'] ?? 0 );
		$tc    = self::time( (string) ( $e['occurred_at'] ?? '' ) );
		foreach ( $fields as $field => $value ) {
			$fv = (int) ( $state['field_versions'][ $field ] ?? 0 );
			if ( null === $state || $fv <= $base || self::same( $state['fields'][ $field ] ?? null, $value ) ) {
				$out['fields'][ $field ] = $value;
				continue;
			}
			$ts = self::time( (string) ( $state['field_changed'][ $field ] ?? '' ) );
			if ( abs( $tc - $ts ) > self::window() ) {
				// Not simultaneous: the copy changed it later, on purpose, after a lag.
				$out['fields'][ $field ] = $value;
				continue;
			}
			$policy = self::policy( (string) $rel['conflict_policy'], $gid, (string) $field, (string) $rel['relationship_id'] );
			$winner = self::decide( $policy, $ts, $tc, $sender, (string) $state['source_site'], true );
			$id     = $this->record(
				array(
					'gpid'            => $gid,
					'field'           => (string) $field,
					'relationship_id' => (string) $rel['relationship_id'],
					'policy'          => $policy,
					'event_id_a'      => $this->sourceEvent( $gid, (string) $state['source_site'], $fv ),
					'site_a'          => (string) $state['source_site'],
					'version_a'       => $fv,
					'value_a'         => $state['fields'][ $field ] ?? null,
					'event_id_b'      => (string) $e['event_id'],
					'site_b'          => $sender,
					'base_version_b'  => $base,
					'value_b'         => $value,
				),
				$winner
			);
			if ( 'copy' === $winner ) {
				$out['fields'][ $field ] = $value;
			} elseif ( 'source' === $winner ) {
				$out['lost'][ $field ] = $id;
			} else {
				$out['held'][ $field ] = $id;
			}
		}
		return $out;
	}

	/**
	 * A source change while proposals for the same fields still wait (moment 2).
	 *
	 * @param array<string, mixed> $e   Source envelope (`occurred_at`, `version`, `event_id`, `fields`).
	 * @param string               $gid Object.
	 * @return int Conflicts recorded.
	 */
	public function sourceChange( array $e, string $gid ): int {
		global $wpdb;
		$source  = (string) $e['emitting_site'];
		$changed = (array) ( $e['fields'] ?? array() );
		if ( array() === $changed ) {
			return 0;
		}
		$statuses = Query::in( self::WAITING );
		$rows     = $wpdb->get_results( $wpdb->prepare( 'SELECT d.id, d.delivery_id, d.status, d.relationship_id, e.event_id, e.emitting_site, e.occurred_at, e.base_version, e.payload, e.payload_encoding FROM %i d JOIN %i e ON e.event_id = d.event_id WHERE d.gpid = %s AND d.site_id = %s AND d.reason = %s AND d.status IN (' . $statuses . ') ORDER BY d.id', array_merge( array( $wpdb->prefix . 'svmp_deliveries', $wpdb->prefix . 'svmp_events', $gid, $source, 'proposal' ), self::WAITING ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; IN placeholders from Query::in().
		$count    = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $d ) {
			$fields = self::payloadFields( $d );
			$rel    = (array) $wpdb->get_row( $wpdb->prepare( "SELECT relationship_id, conflict_policy FROM %i WHERE relationship_id = %s",$wpdb->prefix . 'svmp_relationships', $d['relationship_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			$keep   = $fields;
			$hold   = false;
			foreach ( array_intersect_key( $fields, $changed ) as $field => $value ) {
				if ( self::same( $changed[ $field ], $value ) ) {
					continue;
				}
				$policy = self::policy( (string) ( $rel['conflict_policy'] ?? 'source_wins' ), $gid, (string) $field, (string) $d['relationship_id'] );
				$winner = self::decide( $policy, self::time( (string) ( $e['occurred_at'] ?? '' ) ), self::time( (string) $d['occurred_at'] . ' UTC' ), (string) $d['emitting_site'], $source, false );
				$this->record(
					array(
						'gpid'            => $gid,
						'field'           => (string) $field,
						'relationship_id' => (string) $d['relationship_id'],
						'policy'          => $policy,
						'event_id_a'      => (string) $e['event_id'],
						'site_a'          => $source,
						'version_a'       => (int) ( $e['version'] ?? 0 ),
						'value_a'         => $changed[ $field ],
						'event_id_b'      => (string) $d['event_id'],
						'site_b'          => (string) $d['emitting_site'],
						'base_version_b'  => (int) $d['base_version'],
						'value_b'         => $value,
					),
					$winner
				);
				++$count;
				if ( 'source' === $winner ) {
					unset( $keep[ $field ] );
				} elseif ( 'hold' === $winner ) {
					$hold = true;
				}
			}
			if ( $hold ) {
				$this->setStatus( (int) $d['id'], 'conflict', false );
			} elseif ( array() === $keep ) {
				$this->setStatus( (int) $d['id'], 'cancelled', true, (string) $d['event_id'] );
			} elseif ( $keep !== $fields ) {
				$this->rewrite( (string) $d['event_id'], $keep );
			}
		}
		return $count;
	}

	/**
	 * Resolve an open conflict (api-specification §7.4).
	 *
	 * @param string $conflict_id `cfl_` ID.
	 * @param string $choice      `source`, `copy` or `custom`.
	 * @param mixed  $custom      Value for `custom`.
	 * @param int    $user_id     Who.
	 * @return array{conflict_id: string, state: string, resolve_delivery_id: string|null}
	 * @throws \RuntimeException With code 404 (unknown) or 409 (not open).
	 * @throws \InvalidArgumentException For an unknown choice.
	 */
	public function resolve( string $conflict_id, string $choice, mixed $custom, int $user_id ): array {
		$c = $this->find( $conflict_id );
		if ( null === $c ) {
			throw new \RuntimeException( 'Unknown conflict.', 404 );
		}
		if ( 'open' !== $c['status'] ) {
			throw new \RuntimeException( 'The conflict is already ' . $c['status'] . '.', 409 );
		}
		if ( ! in_array( $choice, array( 'source', 'copy', 'custom' ), true ) ) {
			throw new \InvalidArgumentException( 'choice must be source, copy or custom.' );
		}
		$value = match ( $choice ) {
			'source' => $c['value_a'],
			'copy'   => $c['value_b'],
			default  => $custom,
		};
		$delivery = null;
		$held     = $this->heldDelivery( (string) $c['event_id_b'], (string) $c['site_a'] );
		if ( null !== $held ) {
			$fields = self::payloadFields( $held );
			unset( $fields[ $c['field'] ] );
			if ( array() === $fields ) {
				$this->setStatus( (int) $held['id'], 'cancelled', true, (string) $held['event_id'] );
			} else {
				// Other fields of the proposal were not in conflict: they go on.
				$this->rewrite( (string) $held['event_id'], $fields );
				$this->setStatus( (int) $held['id'], 'pending', false );
			}
		}
		$current = $this->states->get( (string) $c['gpid'] );
		if ( ! self::same( $current['fields'][ $c['field'] ] ?? null, $value ) ) {
			$delivery = $this->queueResolve( (string) $c['gpid'], (string) $c['site_a'], (string) $c['relationship_id'], (string) $c['site_b'], array( (string) $c['field'] => $value ) );
		}
		Formats::update(
			$this->table(),
			array(
				'status'         => 'resolved',
				'resolution'     => $choice,
				'resolved_value' => (string) wp_json_encode( $value ),
				'resolved_by'    => $user_id,
				'resolved_at'    => $this->now(),
			),
			array( 'conflict_id' => $conflict_id )
		);
		self::resolved( $conflict_id, $choice );
		return array(
			'conflict_id'         => $conflict_id,
			'state'               => 'resolved',
			'resolve_delivery_id' => $delivery,
		);
	}

	/**
	 * Dismiss an open conflict: the values stay as they are now.
	 *
	 * @param string $conflict_id `cfl_` ID.
	 * @param int    $user_id     Who.
	 */
	public function dismiss( string $conflict_id, int $user_id ): bool {
		$c = $this->find( $conflict_id );
		if ( null === $c || 'open' !== $c['status'] ) {
			return false;
		}
		$held = $this->heldDelivery( (string) $c['event_id_b'], (string) $c['site_a'] );
		if ( null !== $held ) {
			$this->setStatus( (int) $held['id'], 'cancelled', true, (string) $held['event_id'] );
		}
		Formats::update(
			$this->table(),
			array(
				'status'      => 'dismissed',
				'resolved_by' => $user_id,
				'resolved_at' => $this->now(),
			),
			array( 'conflict_id' => $conflict_id )
		);
		self::resolved( $conflict_id, 'dismissed' );
		return true;
	}

	/**
	 * The new version the source emitted for a resolution (called when a resolve apply succeeds).
	 *
	 * @param string $gid     Object.
	 * @param int    $version New version reported by the source.
	 */
	public function applied( string $gid, int $version ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET result_version = %d WHERE gpid = %s AND status = 'resolved' AND resolution IN ('copy','custom') AND result_version = 0",$this->table(), $version, $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid_field index.
	}

	/**
	 * One conflict, values decoded.
	 *
	 * @param string $conflict_id `cfl_` ID.
	 * @return array<string, mixed>|null
	 */
	public function find( string $conflict_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE conflict_id = %s",$this->table(), $conflict_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Conflicts, newest first.
	 *
	 * @param array<string, mixed> $filter `status`, `gpid`, `relationship_id`, `cursor` (id), `limit`.
	 * @return list<array<string, mixed>>
	 */
	public function all( array $filter = array() ): array {
		global $wpdb;
		$where = array( '1=1' );
		$args  = array();
		foreach ( array( 'status', 'gpid', 'relationship_id' ) as $key ) {
			if ( ! empty( $filter[ $key ] ) ) {
				$where[] = '%i = %s';
				$args[]  = $key;
				$args[]  = (string) $filter[ $key ];
			}
		}
		if ( ! empty( $filter['cursor'] ) ) {
			$where[] = 'id < %d';
			$args[]  = (int) $filter['cursor'];
		}
		$args[] = max( 1, min( 200, (int) ( $filter['limit'] ?? 50 ) ) );
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE " . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d',array_merge( array( $this->table() ), $args )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; clauses built above.
		return array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Policy for one product field (filterable per product).
	 *
	 * @param string $policy          Relationship's policy.
	 * @param string $gid             Object.
	 * @param string $field           Field.
	 * @param string $relationship_id Relationship.
	 */
	private static function policy( string $policy, string $gid, string $field, string $relationship_id ): string {
		/**
		 * Per-product override of the relationship's conflict policy (spec §8).
		 *
		 * @param string $policy          `source_wins`, `master_wins`, `latest_wins` or `manual`.
		 * @param string $gpid            GPID or GVID.
		 * @param string $field           Field.
		 * @param string $relationship_id Relationship.
		 */
		return (string) apply_filters( 'svmp_conflict_policy', $policy, $gid, $field, $relationship_id );
	}

	/**
	 * Fire `svmp_conflict_resolved`.
	 *
	 * @param string $conflict_id `cfl_` ID.
	 * @param string $resolution  `source`, `copy`, `custom` or `dismissed`.
	 */
	private static function resolved( string $conflict_id, string $resolution ): void {
		/**
		 * Fires when a conflict is decided: by its policy at once, or by an admin (spec §8).
		 *
		 * @param string $conflict_id `cfl_` ID.
		 * @param string $resolution  `source`, `copy`, `custom` or `dismissed`.
		 */
		do_action( 'svmp_conflict_resolved', $conflict_id, $resolution );
	}

	/**
	 * Who wins.
	 *
	 * @param string $policy   Conflict policy.
	 * @param int    $ts       Source change time.
	 * @param int    $tc       Copy change time.
	 * @param string $copy     Copy's store.
	 * @param string $source   Source.
	 * @param bool   $proposal Whether the proposal is the event arriving now (it is received later).
	 * @return string `source`, `copy` or `hold`.
	 */
	public static function decide( string $policy, int $ts, int $tc, string $copy, string $source, bool $proposal ): string {
		switch ( $policy ) {
			case 'latest_wins':
				if ( $ts === $tc ) {
					// Same second: the Hub's receive order decides.
					return $proposal ? 'copy' : 'source';
				}
				return $tc > $ts ? 'copy' : 'source';
			case 'master_wins':
				$master = (string) get_option( self::MASTER_OPTION, '' );
				if ( $master === $copy ) {
					return 'copy';
				}
				return $master === $source ? 'source' : 'hold';
			case 'manual':
				return 'hold';
			default:
				// source_wins: the source's later edit wins; a later edit on the copy is reviewed.
				return $ts >= $tc ? 'source' : 'hold';
		}
	}

	/**
	 * Insert a conflict row.
	 *
	 * @param array<string, mixed> $c      Columns (values unencoded).
	 * @param string               $winner `source`, `copy` or `hold`.
	 * @return string `cfl_` ID.
	 */
	private function record( array $c, string $winner ): string {
		$id      = $this->ulid->prefixed( 'cfl' );
		$now     = $this->now();
		$value_a = $c['value_a'];
		$value_b = $c['value_b'];
		Formats::insert(
			$this->table(),
			array(
				'conflict_id' => $id,
				'status'      => 'hold' === $winner ? 'open' : 'resolved',
				'value_a'     => (string) wp_json_encode( $value_a ),
				'value_b'     => (string) wp_json_encode( $value_b ),
				'created_at'  => $now,
			) + ( 'hold' === $winner ? array() : array(
				'resolution'     => $winner,
				'resolved_value' => (string) wp_json_encode( 'copy' === $winner ? $value_b : $value_a ),
				'resolved_at'    => $now,
			) ) + array_diff_key( $c, array_flip( array( 'value_a', 'value_b' ) ) )
		);
		/**
		 * Fires when a two-way change conflicts with a source change (spec §8).
		 *
		 * @param string $conflict_id `cfl_` ID.
		 * @param string $gpid        Object.
		 * @param string $field       Field.
		 * @param string $outcome     `source`, `copy` (decided by the policy) or `hold` (needs review).
		 */
		do_action( 'svmp_conflict_detected', $id, (string) $c['gpid'], (string) $c['field'], $winner );
		if ( 'hold' !== $winner ) {
			self::resolved( $id, $winner );
		}
		return $id;
	}

	/**
	 * A `resolve` delivery to the source carrying chosen values.
	 *
	 * @param string               $gid          Object.
	 * @param string               $source       Source.
	 * @param string               $relationship Relationship.
	 * @param string               $copy         Store whose change took part.
	 * @param array<string, mixed> $fields       Field values.
	 * @return string Delivery ID.
	 */
	private function queueResolve( string $gid, string $source, string $relationship, string $copy, array $fields ): string {
		$state    = $this->states->get( $gid );
		$event_id = $this->ulid->prefixed( 'evt' );
		$delivery = $this->ulid->prefixed( 'dlv' );
		$now      = $this->now();
		$type     = str_starts_with( $gid, 'gv_' ) ? 'variation.updated' : 'product.updated';
		$payload  = (string) wp_json_encode( array( 'fields' => $fields ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		global $wpdb;
		Formats::insert(
			$wpdb->prefix . 'svmp_events',
			array(
				'event_id'         => $event_id,
				'type'             => $type,
				'origin'           => 'conflict',
				'emitting_site'    => $copy,
				'source_site'      => $source,
				'gpid'             => $gid,
				'ordering_gpid'    => '' !== (string) ( $state['parent_gpid'] ?? '' ) ? (string) $state['parent_gpid'] : $gid,
				'version'          => (int) ( $state['version'] ?? 0 ),
				'base_version'     => (int) ( $state['version'] ?? 0 ),
				'occurred_at'      => $now,
				'received_at'      => $now,
				'actor_type'       => 'user',
				'changed_fields'   => (string) wp_json_encode( array_keys( $fields ) ),
				'payload_encoding' => 'json',
				'payload'          => $payload,
				'payload_sha256'   => hash( 'sha256', $payload ),
				'state'            => 'routed',
				'deliveries_total' => 1,
				'deliveries_open'  => 1,
			)
		);
		Formats::insert(
			$wpdb->prefix . 'svmp_deliveries',
			array(
				'delivery_id'     => $delivery,
				'event_id'        => $event_id,
				'site_id'         => $source,
				'relationship_id' => $relationship,
				'type'            => $type,
				'gpid'            => $gid,
				'ordering_gpid'   => '' !== (string) ( $state['parent_gpid'] ?? '' ) ? (string) $state['parent_gpid'] : $gid,
				'version'         => (int) ( $state['version'] ?? 0 ),
				'priority'        => 0,
				'status'          => 'pending',
				'reason'          => 'proposal',
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		Dispatcher::schedule();
		return $delivery;
	}

	/**
	 * The proposal delivery held by a conflict, if still held.
	 *
	 * @param string $event_id Proposal event.
	 * @param string $source   Source site.
	 * @return array<string, mixed>|null
	 */
	private function heldDelivery( string $event_id, string $source ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT d.id, d.event_id, e.payload, e.payload_encoding FROM %i d JOIN %i e ON e.event_id = d.event_id WHERE d.event_id = %s AND d.site_id = %s AND d.status = 'conflict' LIMIT 1",$wpdb->prefix . 'svmp_deliveries',$wpdb->prefix . 'svmp_events', $event_id, $source ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables.
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Change a delivery's status (and close its event when it becomes final).
	 *
	 * @param int    $id       Delivery row ID.
	 * @param string $status   Status.
	 * @param bool   $is_final Whether final.
	 * @param string $event_id Event (for final statuses).
	 */
	private function setStatus( int $id, string $status, bool $is_final, string $event_id = '' ): void {
		global $wpdb;
		$now = $this->now();
		Formats::update(
			$wpdb->prefix . 'svmp_deliveries',
			array(
				'status'       => $status,
				'is_final'     => $is_final ? 1 : 0,
				'completed_at' => $is_final ? $now : null,
				'updated_at'   => $now,
			) + ( $is_final ? array( 'last_error_message' => 'Lost a conflict with a source change.' ) : array() ),
			array( 'id' => $id )
		);
		if ( $is_final && '' !== $event_id ) {
			$events = $wpdb->prefix . 'svmp_events';
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET deliveries_open = GREATEST(deliveries_open - 1, 0) WHERE event_id = %s",$events, $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET state = 'final', final_at = %s WHERE event_id = %s AND deliveries_open = 0 AND state = 'routed'",$events, $now, $event_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		}
	}

	/**
	 * Replace the fields a proposal carries.
	 *
	 * @param string               $event_id Proposal event.
	 * @param array<string, mixed> $fields   Remaining fields.
	 */
	private function rewrite( string $event_id, array $fields ): void {
		global $wpdb;
		$payload = (string) wp_json_encode(
			array(
				'fields'       => $fields,
				'field_hashes' => null,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		Formats::update(
			$wpdb->prefix . 'svmp_events',
			array(
				'payload'          => $payload,
				'payload_encoding' => 'json',
				'payload_sha256'   => hash( 'sha256', $payload ),
				'changed_fields'   => (string) wp_json_encode( array_keys( $fields ) ),
			),
			array( 'event_id' => $event_id )
		);
	}

	/**
	 * Fields of a stored proposal.
	 *
	 * @param array<string, mixed> $row Row with `payload` and `payload_encoding`.
	 * @return array<string, mixed>
	 */
	private static function payloadFields( array $row ): array {
		$raw  = (string) $row['payload'];
		$data = json_decode( 'gzip' === (string) $row['payload_encoding'] ? (string) gzinflate( $raw ) : $raw, true );
		return is_array( $data['fields'] ?? null ) ? $data['fields'] : array();
	}

	/**
	 * The source event that last changed a field (by version), or ''.
	 *
	 * @param string $gid     Object.
	 * @param string $source  Source.
	 * @param int    $version Version.
	 */
	private function sourceEvent( string $gid, string $source, int $version ): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT event_id FROM %i WHERE gpid = %s AND emitting_site = %s AND version = %d AND origin = 'event' ORDER BY id DESC LIMIT 1",$wpdb->prefix . 'svmp_events', $gid, $source, $version ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Whether two field values are the same.
	 *
	 * @param mixed $a Value.
	 * @param mixed $b Value.
	 */
	private static function same( mixed $a, mixed $b ): bool {
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	/**
	 * Unix time of an ISO or MySQL UTC time (0 when unknown).
	 *
	 * @param string $time Time.
	 */
	private static function time( string $time ): int {
		$ts = strtotime( $time );
		return false === $ts ? 0 : $ts;
	}

	/**
	 * Row to API shape.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function shape( array $row ): array {
		foreach ( array( 'value_a', 'value_b', 'resolved_value' ) as $key ) {
			$row[ $key ] = null === $row[ $key ] ? null : json_decode( (string) $row[ $key ], true );
		}
		foreach ( array( 'id', 'version_a', 'base_version_b', 'resolved_by', 'result_version' ) as $key ) {
			$row[ $key ] = (int) $row[ $key ];
		}
		return $row;
	}

	/**
	 * Current UTC time for MySQL.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_conflicts';
	}
}
