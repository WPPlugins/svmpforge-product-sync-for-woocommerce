<?php
/**
 * Hub intake of store events (canonical spec §6 step 2, api-specification §6.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Intake;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Db\Transaction;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Conflicts\ConflictService;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\ProductState\StateMerger;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Hub\Rules\FieldCatalog;
use Svmpforge\ProductSync\Hub\Rules\RuleService;
use Svmpforge\ProductSync\Logging\Metrics;

/**
 * One transaction per event: insert the event (`event_id` unique), resolve or assign the GPID/GVID,
 * merge canonical state, assign `stock_seq`, and create one delivery per destination.
 */
final class EventIntake {

	public const TYPES = array(
		'product.created',
		'product.updated',
		'product.trashed',
		'product.restored',
		'product.deleted',
		'variation.created',
		'variation.updated',
		'variation.deleted',
		'stock.adjusted',
		'stock.set',
	);

	/** Payloads above this size are stored gzip-compressed (data-model §4.2). */
	private const GZIP_ABOVE = 2048;

	public const HEAL_HOOK = 'svmp_heal_snapshot';

	/** Fields a price rule changes on the way to a copy. */
	private const PRICE_FIELDS = array( 'regular_price', 'sale_price' );

	/**
	 * Constructor.
	 *
	 * @param IdentityMap            $map           Identity.
	 * @param ProductStateRepository $states        Canonical state.
	 * @param RelationshipRepository $relationships Routing.
	 * @param Clock                  $clock         Time.
	 * @param Ulid                   $ulid          IDs.
	 * @param Metrics|null           $metrics       Hourly metrics.
	 * @param ConflictService|null   $conflicts     Two-way conflict detection.
	 * @param RuleService|null       $rules         Rules (price rules guard incoming prices).
	 */
	public function __construct(
		private readonly IdentityMap $map,
		private readonly ProductStateRepository $states,
		private readonly RelationshipRepository $relationships,
		private readonly Clock $clock,
		private readonly Ulid $ulid,
		private readonly ?Metrics $metrics = null,
		private readonly ?ConflictService $conflicts = null,
		private readonly ?RuleService $rules = null
	) {
	}

	/**
	 * Process a batch from one store.
	 *
	 * @param list<array<string, mixed>> $events Envelopes.
	 * @param string                     $sender Authenticated store (X-Svmp-Site).
	 * @return list<array<string, mixed>> One result per event.
	 */
	public function accept( array $events, string $sender ): array {
		$results = array();
		foreach ( $events as $event ) {
			$results[] = $this->one( is_array( $event ) ? $event : array(), $sender );
		}
		return $results;
	}

	/**
	 * Process one event.
	 *
	 * @param array<string, mixed> $e      Envelope.
	 * @param string               $sender Authenticated store.
	 * @return array<string, mixed> Result.
	 * @throws SyncException Caught inside: becomes a `rejected` result.
	 */
	private function one( array $e, string $sender ): array {
		$event_id = (string) ( $e['event_id'] ?? '' );
		try {
			$this->validate( $e );
			if ( strlen( (string) gzencode( (string) wp_json_encode( $e ) ) ) > 1048576 ) {
				throw new SyncException( ErrorCode::EventTooLarge, 'The event is larger than 1 MB after compression.' );
			}
			if ( ( $e['emitting_site'] ?? '' ) !== $sender ) {
				throw new SyncException( ErrorCode::PermissionDenied, 'emitting_site is not the authenticated sender.' );
			}

			$duplicate = $this->existing( $event_id );
			if ( null !== $duplicate ) {
				return array(
					'event_id' => $event_id,
					'result'   => 'duplicate',
					'gpid'     => $duplicate,
				);
			}

			$result = Transaction::run( fn () => $this->intake( $e, $sender ) );
		} catch ( SyncException $ex ) {
			$this->recordRejected( $e, $sender, $ex->error );
			if ( ErrorCode::ModeNotAllowed === $ex->error && isset( $ex->details['gid'] ) ) {
				// Outside the rolled-back transaction: the rejection itself is what marks the copy.
				$this->markDrift( (string) $ex->details['gid'], $sender, array_values( array_map( 'strval', (array) ( $ex->details['dropped_fields'] ?? array() ) ) ) );
			}
			$this->metrics?->count( ErrorCode::ModeNotAllowed === $ex->error ? 'events_dropped_e2010' : 'events_rejected', $sender );
			return array(
				'event_id'  => $event_id,
				'result'    => 'rejected',
				'svmp_code' => $ex->error->value,
				'retryable' => false,
				'message'   => $ex->getMessage(),
			) + ( isset( $ex->details['dropped_fields'] ) ? array( 'dropped_fields' => $ex->details['dropped_fields'] ) : array() );
		}

		if ( ! empty( $result['heal'] ) && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HEAL_HOOK, array( $result['heal'] ), Deactivator::GROUP, true );
		}

		/**
		 * Fires after intake committed an event.
		 *
		 * @param array<string, mixed> $envelope Envelope.
		 * @param string               $result   `accepted`.
		 * @param string|null          $code     SVMP code (null when accepted).
		 */
		do_action( 'svmp_event_received', $e, 'accepted', null );
		$this->metrics?->count( 'events_received', $sender );

		unset( $result['heal'] );
		return array(
			'event_id' => $event_id,
			'result'   => 'accepted',
		) + $result;
	}

	/**
	 * The transactional part.
	 *
	 * @param array<string, mixed> $e      Envelope.
	 * @param string               $sender Store.
	 * @return array<string, mixed> Result fields plus `heal` (GID needing a snapshot, or '').
	 * @throws SyncException With E2010 for a copy's change the relationship does not allow.
	 */
	private function intake( array $e, string $sender ): array {
		$type   = (string) $e['type'];
		$family = strstr( $type, '.', true );
		$out    = array( 'heal' => '' );

		if ( 'stock' === $family ) {
			return $this->stock( $e, $sender );
		}

		$is_variation = 'variation' === $family;
		$parent_local = $is_variation ? (int) ( $e['parent_source_id'] ?? 0 ) : (int) $e['source_id'];
		$product_type = $is_variation ? 'variable' : (string) ( $e['product_type'] ?? '' );

		// A product event from a store that is not the product's source: a two-way proposal for the
		// relationship's incoming fields, else the spec §5.3 rule 4b backstop (E2010). Either the
		// envelope names a GPID owned by another store, or the sender holds the product as a copy.
		foreach ( array( $this->claimedGpid( $e ), $this->map->find( $sender, 'product', $parent_local ) ) as $known ) {
			$source = null === $known ? null : $this->map->source( $known );
			if ( null !== $source && $source['site_id'] !== $sender ) {
				return $this->proposal( $e, $sender, (string) $known, (string) $source['site_id'] );
			}
		}

		$parent = $this->map->assign( $sender, 'product', $parent_local, '', $product_type );
		$gpid   = $parent['gid'];
		$gid    = $gpid;
		if ( $is_variation ) {
			$gid         = $this->map->assign( $sender, 'variation', (int) $e['source_id'], $gpid, 'variation' )['gid'];
			$out['gvid'] = $gid;
		}
		$out['gpid'] = $gpid;

		if ( in_array( $type, array( 'product.created', 'product.updated', 'variation.created', 'variation.updated' ), true ) ) {
			$out['heal'] = $this->mergeState( $gid, $is_variation ? $gpid : '', $sender, $is_variation ? 'variation' : $product_type, $e );
			$fields      = (array) ( $e['fields'] ?? array() );
			$touch       = array_filter(
				array(
					'product_type' => $is_variation ? 'variation' : $product_type,
					'sku'          => isset( $fields['sku'] ) ? substr( (string) $fields['sku'], 0, 100 ) : null,
					'gtin'         => isset( $fields['global_unique_id'] ) ? substr( (string) $fields['global_unique_id'], 0, 64 ) : null,
				),
				static fn ( $v ) => null !== $v
			);
			$this->map->touch( $gid, $sender, $touch );
			if ( str_ends_with( $type, '.updated' ) ) {
				// A source change can overtake a proposal that waits for this source (spec §8).
				$this->conflicts?->sourceChange( $e, $gid );
			}
		}

		$event_row = $this->insertEvent( $e, $sender, $sender, $gid, $gpid, 0 );
		$this->route( $event_row, $e, $sender, $gid, $gpid, 0 );
		return $out;
	}

	/**
	 * A change made on a copy (sync-modes-and-field-rules §3.4). Fields in the two-way relationship's
	 * `incoming_fields` become a proposed change, delivered to the source as a `resolve` apply; the
	 * source saves it and emits the next version, which reaches every copy. Canonical state is not
	 * changed here. Other fields are dropped (E2010 when nothing is left) and the copy shows Drift.
	 *
	 * @param array<string, mixed> $e           Envelope.
	 * @param string               $sender      Store holding the copy.
	 * @param string               $gpid        Product.
	 * @param string               $source_site Product source.
	 * @return array<string, mixed>
	 * @throws SyncException With E2010 when the relationship allows none of the changed fields.
	 */
	private function proposal( array $e, string $sender, string $gpid, string $source_site ): array {
		$type    = (string) $e['type'];
		$changed = array_values( array_map( 'strval', (array) ( $e['changed_fields'] ?? array() ) ) );
		$gid     = 'variation' === strstr( $type, '.', true ) ? $this->map->find( $sender, 'variation', (int) $e['source_id'] ) : $gpid;
		$rel     = $this->relationships->between( $source_site, $sender );
		$allowed = array();
		if ( null !== $gid && null !== $rel && 'active' === $rel['status'] && 'two_way' === $rel['mode'] && in_array( $type, array( 'product.updated', 'variation.updated' ), true ) ) {
			$allowed = array_values( array_filter( array_intersect( $changed, RelationshipRepository::incoming( $rel ) ), array( FieldCatalog::class, 'canComeBack' ) ) );
			if ( null !== $this->rules && array() !== array_intersect( $allowed, self::PRICE_FIELDS ) && null !== $this->rules->effective( $rel, $sender )->priceRule() ) {
				// The copy's prices are the source's after a price rule: they cannot be sent back as they are.
				$allowed = array_values( array_diff( $allowed, self::PRICE_FIELDS ) );
			}
		}
		$dropped = array_values( array_diff( $changed, $allowed ) );
		if ( array() === $allowed ) {
			throw new SyncException(
				ErrorCode::ModeNotAllowed,
				'Changes to a copy are not sent back to the source.',
				array(
					'dropped_fields' => $changed,
					'gid'            => (string) ( $gid ?? $gpid ),
				)
			);
		}

		$source   = $this->map->source( (string) $gid );
		$fields   = array_intersect_key( (array) ( $e['fields'] ?? array() ), array_flip( $allowed ) );
		$checked  = null === $this->conflicts ? array(
			'fields' => $fields,
			'held'   => array(),
			'lost'   => array(),
		) : $this->conflicts->proposal( $e, $sender, (string) $gid, $rel, $fields );
		$fields   = $checked['fields'];
		$proposal = array(
			'changed_fields' => array_keys( $fields ),
			'fields'         => $fields,
			'field_hashes'   => null,
		) + $e;
		$row      = $this->insertEvent( $proposal, $sender, $source_site, (string) $gid, $gpid, 0, 'proposal', (int) ( $source['local_id'] ?? 0 ) );
		$now      = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$conflict = array_filter(
			array(
				'held' => $checked['held'],
				'lost' => $checked['lost'],
			)
		);
		if ( array() === $fields ) {
			// Every field lost to, or waits on, a conflict with a source change.
			$this->finalize( $row, 0 );
			return array(
				'gpid'      => $gpid,
				'proposal'  => true,
				'conflicts' => $conflict,
				'heal'      => '',
			) + ( (string) $gid !== $gpid ? array( 'gvid' => (string) $gid ) : array() );
		}
		Formats::insert(
			$this->table( 'deliveries' ),
			array(
				'delivery_id'     => $this->ulid->prefixed( 'dlv' ),
				'event_id'        => $row['event_id'],
				'site_id'         => $source_site,
				'relationship_id' => (string) $rel['relationship_id'],
				'type'            => $type,
				'gpid'            => (string) $gid,
				'ordering_gpid'   => $gpid,
				'version'         => (int) ( $e['version'] ?? 0 ),
				'priority'        => 0,
				'status'          => 'pending',
				'reason'          => 'proposal',
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
		$this->finalize( $row, 1 );
		$this->metrics?->count( 'proposals_received', $sender );
		Dispatcher::schedule();
		if ( array() !== $dropped ) {
			$this->markDrift( (string) $gid, $sender, $dropped );
		}

		$out = array(
			'gpid'     => $gpid,
			'proposal' => true,
			'heal'     => '',
		) + ( array() === $conflict ? array() : array( 'conflicts' => $conflict ) );
		if ( (string) $gid !== $gpid ) {
			$out['gvid'] = (string) $gid;
		}
		return $out + ( array() === $dropped ? array() : array( 'dropped_fields' => $dropped ) );
	}

	/**
	 * Mark a copy as drifted for fields it may not send (sync-modes-and-field-rules §3.2 step 3).
	 *
	 * @param string   $gid    GPID or GVID.
	 * @param string   $site   Store holding the copy.
	 * @param string[] $fields Fields.
	 */
	private function markDrift( string $gid, string $site, array $fields ): void {
		$row = $this->map->row( $gid, $site );
		if ( null === $row || 'copy' !== $row['role'] ) {
			return;
		}
		$known = json_decode( (string) ( $row['drift_fields'] ?? '' ), true );
		$all   = array_values( array_unique( array_merge( is_array( $known ) ? array_map( 'strval', $known ) : array(), $fields ) ) );
		sort( $all );
		$this->map->touch(
			$gid,
			$site,
			array(
				'drift'        => 1,
				'drift_fields' => (string) wp_json_encode( $all ),
				'copy_state'   => 'drift',
			)
		);
	}

	/**
	 * Stock events: any store holding the product may send them (spec §5.3 rule 3).
	 *
	 * @param array<string, mixed> $e      Envelope.
	 * @param string               $sender Store.
	 * @return array<string, mixed>
	 */
	private function stock( array $e, string $sender ): array {
		$stock  = (array) ( $e['stock'] ?? array() );
		$target = (string) ( $stock['target'] ?? $e['gpid'] ?? '' );
		$local  = (int) $e['source_id'];

		if ( '' === $target || null === $this->map->row( $target, $sender ) ) {
			$target = (string) ( $this->map->find( $sender, 'product', $local ) ?? $this->map->find( $sender, 'variation', $local ) ?? '' );
		}
		if ( '' === $target ) {
			// Not a synced product yet: recorded, nothing to route.
			$row = $this->insertEvent( $e, $sender, $sender, '', '', 0 );
			$this->finalize( $row, 0 );
			return array(
				'gpid' => null,
				'heal' => '',
			);
		}

		$source      = $this->map->source( $target );
		$source_site = null !== $source ? (string) $source['site_id'] : $sender;
		$seq         = $this->states->nextStockSeq( $target, $source_site );
		$ordering    = null !== $source && '' !== (string) $source['parent_gpid'] ? (string) $source['parent_gpid'] : $target;

		$event_row = $this->insertEvent( $e, $sender, $source_site, $target, $ordering, $seq );

		$this->route( $event_row, $e, $source_site, $target, $ordering, $seq );

		return array(
			'gpid'      => $target,
			'stock_seq' => $seq,
			'heal'      => '',
		);
	}

	/**
	 * Merge an event into canonical state.
	 *
	 * @param string               $gid          `gp_` or `gv_`.
	 * @param string               $parent_gpid  Parent for variations.
	 * @param string               $source_site  Source.
	 * @param string               $product_type Type.
	 * @param array<string, mixed> $e            Envelope.
	 * @return string The GID when a full snapshot is needed, else ''.
	 */
	private function mergeState( string $gid, string $parent_gpid, string $source_site, string $product_type, array $e ): string {
		$state  = $this->states->get( $gid, true );
		$hashes = isset( $e['field_hashes'] ) && is_array( $e['field_hashes'] ) ? $e['field_hashes'] : null;
		$merged = StateMerger::merge(
			$state['fields'] ?? array(),
			$state['field_versions'] ?? array(),
			$state['field_changed'] ?? array(),
			$state['version'] ?? 0,
			(array) ( $e['fields'] ?? array() ),
			$hashes,
			(int) ( $e['version'] ?? 0 ),
			(string) ( $e['occurred_at'] ?? $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ) )
		);
		$needs  = ! $merged['consistent'] || ( null !== $state && $state['needs_snapshot'] && ! $merged['merged'] );

		$this->states->save(
			$gid,
			$parent_gpid,
			$source_site,
			$product_type,
			$merged['version'],
			$merged['fields'],
			$merged['field_versions'],
			$merged['field_changed'],
			$merged['field_hashes'],
			$needs
		);
		return $needs ? $gid : '';
	}

	/**
	 * Create one pending delivery per destination (rules arrive in Phase 8: every destination is eligible).
	 *
	 * @param array{id: int, event_id: string} $event_row   Stored event.
	 * @param array<string, mixed>             $e           Envelope.
	 * @param string                           $source_site Product source.
	 * @param string                           $gid         Object.
	 * @param string                           $ordering    Ordering key (parent GPID).
	 * @param int                              $seq         Stock sequence.
	 */
	private function route( array $event_row, array $e, string $source_site, string $gid, string $ordering, int $seq ): void {
		$sender       = (string) $e['emitting_site'];
		$destinations = array();
		foreach ( $this->relationships->activeFrom( $source_site ) as $rel ) {
			$destinations[ (string) $rel['destination_site'] ] = (string) $rel['relationship_id'];
		}
		// Stock is shared in both directions: a sale on a copy also reaches the source (spec §5.3 rule 3, §15).
		if ( str_starts_with( (string) $e['type'], 'stock.' ) ) {
			$destinations[ $source_site ] = $destinations[ $source_site ] ?? '';
		}
		// Never back to the store that sent it (spec §5.3 rule 4c).
		unset( $destinations[ $sender ] );

		$now = $this->clock->now()->format( 'Y-m-d H:i:s' );
		foreach ( $destinations as $site => $relationship_id ) {
			Formats::insert(
				$this->table( 'deliveries' ),
				array(
					'delivery_id'     => $this->ulid->prefixed( 'dlv' ),
					'event_id'        => $event_row['event_id'],
					'site_id'         => $site,
					'relationship_id' => $relationship_id,
					'type'            => (string) $e['type'],
					'gpid'            => $gid,
					'ordering_gpid'   => $ordering,
					'version'         => (int) ( $e['version'] ?? 0 ),
					'stock_target'    => $seq > 0 ? $gid : '',
					'stock_seq'       => $seq,
					'priority'        => 0,
					'status'          => 'pending',
					'reason'          => 'event',
					'created_at'      => $now,
					'updated_at'      => $now,
				)
			);
		}
		$this->finalize( $event_row, count( $destinations ) );
		foreach ( array_keys( $destinations ) as $site ) {
			$this->metrics?->count( 'deliveries_created', (string) $site );
		}
		if ( array() !== $destinations ) {
			Dispatcher::schedule();
		}
	}

	/**
	 * Record the delivery count; an event without destinations is final at once.
	 *
	 * @param array{id: int, event_id: string} $event_row Stored event.
	 * @param int                              $count     Deliveries created.
	 */
	private function finalize( array $event_row, int $count ): void {
		$now  = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$data = array(
			'deliveries_total' => $count,
			'deliveries_open'  => $count,
		);
		if ( 0 === $count ) {
			$data['state']    = 'final';
			$data['final_at'] = $now;
		}
		Formats::update( $this->table( 'events' ), $data, array( 'id' => $event_row['id'] ) );
	}

	/**
	 * Insert the event row.
	 *
	 * @param array<string, mixed> $e           Envelope.
	 * @param string               $sender      Emitting store.
	 * @param string               $source_site Product source.
	 * @param string               $gid         Object global ID.
	 * @param string               $ordering    Ordering key.
	 * @param int                  $seq         Stock sequence.
	 * @param string               $origin      `event` or `proposal`.
	 * @param int                  $source_id   Source product ID (default: the envelope's).
	 * @return array{id: int, event_id: string}
	 * @throws SyncException With E1006 when a concurrent request stored the same event first.
	 */
	private function insertEvent( array $e, string $sender, string $source_site, string $gid, string $ordering, int $seq, string $origin = 'event', int $source_id = 0 ): array {
		$stock   = (array) ( $e['stock'] ?? array() );
		$actor   = (array) ( $e['actor'] ?? array() );
		$payload = (string) wp_json_encode(
			array(
				'fields'       => $e['fields'] ?? array(),
				'field_hashes' => $e['field_hashes'] ?? null,
				'meta_deleted' => $e['meta_deleted'] ?? array(),
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		$gzip    = strlen( $payload ) > self::GZIP_ABOVE;
		$id      = Formats::insert(
			$this->table( 'events' ),
			array(
				'event_id'         => (string) $e['event_id'],
				'type'             => (string) $e['type'],
				'origin'           => $origin,
				'emitting_site'    => $sender,
				'source_site'      => $source_site,
				'source_id'        => $source_id > 0 ? $source_id : (int) $e['source_id'],
				'gpid'             => $gid,
				'ordering_gpid'    => '' === $ordering ? $gid : $ordering,
				'version'          => (int) ( $e['version'] ?? 0 ),
				'base_version'     => (int) ( $e['base_version'] ?? 0 ),
				'occurred_at'      => self::mysqlTime( (string) ( $e['occurred_at'] ?? '' ) ),
				'received_at'      => $this->clock->now()->format( 'Y-m-d H:i:s' ),
				'actor_type'       => substr( (string) ( $actor['type'] ?? 'system' ), 0, 12 ),
				'actor_id'         => (int) ( $actor['id'] ?? 0 ),
				'actor_order_id'   => (int) ( $actor['order_id'] ?? 0 ),
				'changed_fields'   => (string) wp_json_encode( array_values( (array) ( $e['changed_fields'] ?? array() ) ) ),
				'stock_target'     => $seq > 0 ? $gid : '',
				'stock_seq'        => $seq,
				'stock_delta'      => isset( $stock['delta'] ) ? (int) $stock['delta'] : null,
				'stock_set'        => isset( $stock['set'] ) ? (int) $stock['set'] : null,
				'base_stock_seq'   => (int) ( $stock['base_stock_seq'] ?? 0 ),
				'stock_reason'     => substr( (string) ( $stock['reason'] ?? '' ), 0, 8 ),
				'event_schema'     => (int) ( $e['schema'] ?? 1 ),
				'payload_encoding' => $gzip ? 'gzip' : 'json',
				'payload'          => $gzip ? (string) gzdeflate( $payload ) : $payload,
				'payload_sha256'   => hash( 'sha256', $payload ),
				'state'            => 'routed',
			)
		);
		if ( false === $id ) {
			// The unique event_id lost a race with a concurrent delivery of the same batch.
			throw new SyncException( ErrorCode::InProgress, 'Event is being processed.' );
		}
		return array(
			'id'       => (int) $id,
			'event_id' => (string) $e['event_id'],
		);
	}

	/**
	 * Keep rejected events for diagnostics (data-model §4.2).
	 *
	 * @param array<string, mixed> $e      Envelope.
	 * @param string               $sender Store.
	 * @param ErrorCode            $code   Reason.
	 */
	private function recordRejected( array $e, string $sender, ErrorCode $code ): void {
		$event_id = (string) ( $e['event_id'] ?? '' );
		if ( ! preg_match( '/^evt_[0-9A-HJKMNP-TV-Z]{26}$/', $event_id ) || null !== $this->existing( $event_id ) ) {
			return;
		}
		Formats::insert(
			$this->table( 'events' ),
			array(
				'event_id'       => $event_id,
				'type'           => substr( (string) ( $e['type'] ?? '' ), 0, 32 ),
				'emitting_site'  => $sender,
				'source_site'    => $sender,
				'source_id'      => (int) ( $e['source_id'] ?? 0 ),
				'version'        => (int) ( $e['version'] ?? 0 ),
				'occurred_at'    => self::mysqlTime( (string) ( $e['occurred_at'] ?? '' ) ),
				'received_at'    => $this->clock->now()->format( 'Y-m-d H:i:s' ),
				'changed_fields' => (string) wp_json_encode( array_values( (array) ( $e['changed_fields'] ?? array() ) ) ),
				'state'          => 'rejected',
				'reject_code'    => $code->value,
			)
		);
	}

	/**
	 * GPID of an already stored event, or null.
	 *
	 * @param string $event_id Event ID.
	 */
	private function existing( string $event_id ): ?string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT gpid, state FROM %i WHERE event_id = %s",$this->table( 'events' ), $event_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( ! is_array( $row ) || 'rejected' === $row['state'] ) {
			return null;
		}
		return (string) $row['gpid'];
	}

	/**
	 * The product GPID an envelope claims, if any.
	 *
	 * Variation envelopes carry their parent's GPID in `gpid`.
	 *
	 * @param array<string, mixed> $e Envelope.
	 */
	private function claimedGpid( array $e ): ?string {
		$gid = (string) ( $e['gpid'] ?? '' );
		return preg_match( '/^gp_[0-9A-HJKMNP-TV-Z]{26}$/', $gid ) ? $gid : null;
	}

	/**
	 * Envelope checks (E3101 / E3102).
	 *
	 * @param array<string, mixed> $e Envelope.
	 * @throws SyncException When malformed.
	 */
	private function validate( array $e ): void {
		if ( ! preg_match( '/^evt_[0-9A-HJKMNP-TV-Z]{26}$/', (string) ( $e['event_id'] ?? '' ) ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Invalid event_id.' );
		}
		if ( ! in_array( $e['type'] ?? '', self::TYPES, true ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Unsupported event type.' );
		}
		if ( 1 !== (int) ( $e['schema'] ?? 0 ) ) {
			throw new SyncException( ErrorCode::SchemaMismatch, 'Unsupported event schema.' );
		}
		if ( (int) ( $e['source_id'] ?? 0 ) <= 0 ) {
			throw new SyncException( ErrorCode::MissingField, 'source_id is required.' );
		}
		if ( str_starts_with( (string) $e['type'], 'variation.' ) && (int) ( $e['parent_source_id'] ?? 0 ) <= 0 ) {
			throw new SyncException( ErrorCode::MissingField, 'parent_source_id is required for variation events.' );
		}
		if ( str_starts_with( (string) $e['type'], 'stock.' ) && ! is_array( $e['stock'] ?? null ) ) {
			throw new SyncException( ErrorCode::MissingField, 'stock is required for stock events.' );
		}
	}

	/**
	 * ISO-8601 to MySQL UTC datetime.
	 *
	 * @param string $iso Time.
	 */
	private static function mysqlTime( string $iso ): string {
		$ts = strtotime( $iso );
		return gmdate( 'Y-m-d H:i:s', false === $ts ? time() : $ts );
	}

	/**
	 * Hub table name.
	 *
	 * @param string $name Short name.
	 */
	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_' . $name;
	}
}
