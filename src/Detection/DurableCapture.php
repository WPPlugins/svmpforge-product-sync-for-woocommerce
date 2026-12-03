<?php
/**
 * Durable change capture on a store (canonical spec §5.3 rules 1, 2 and 5).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\ApplyContext;
use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Outbox\OutboxRepository;
use Svmpforge\ProductSync\Roles\RoleManager;
use WC_Product;
use WC_Product_Variation;

/**
 * The change hook writes `_svmp_dirty` and a `collecting` outbox row in the same request. At
 * `shutdown` (or in the 5-minute sweep after a fatal error) the row becomes `ready` with the changed
 * fields, their values and the hashes of every field. A save that changed nothing is dropped.
 */
final class DurableCapture {

	public const META_DIRTY    = '_svmp_dirty';
	public const META_VERSION  = '_svmp_version';
	public const META_HASHES   = '_svmp_field_hashes';
	public const META_HASH     = '_svmp_hash';
	public const META_ROLE     = '_svmp_role';
	public const META_GPID     = '_svmp_gpid';
	public const META_EXCLUDE  = '_svmp_exclude';
	public const META_BASELINE = '_svmp_stock_baseline';
	public const META_SEQ      = '_svmp_stock_seq';

	public const SWEEP_HOOK = 'svmp_outbox_sweep';

	/** Recurring safety net (every minute). */
	public const PUSH_HOOK = 'svmp_push_outbox';

	/** "Send now", queued as soon as a change is ready. A separate hook, so the pending recurring action does not hide it. */
	public const PUSH_NOW_HOOK = 'svmp_push_outbox_now';

	/** Envelope schema (spec §5.2). */
	public const SCHEMA = 1;

	/**
	 * Rows collected in this request.
	 *
	 * @var array<int, true>
	 */
	private array $pending = array();

	/**
	 * Whether the shutdown flush is registered.
	 *
	 * @var bool
	 */
	private bool $hooked = false;

	/** Whether this request is already pushing, so a push cannot start another. */
	private static bool $pushing = false;

	/**
	 * Constructor.
	 *
	 * @param OutboxRepository $outbox  Queue.
	 * @param SnapshotBuilder  $builder Field reader.
	 * @param RoleManager      $roles   Own site ID.
	 * @param Clock            $clock   Time.
	 * @param CopyEdits|null   $edits   Local edits on copies (null: copies are ignored).
	 */
	public function __construct(
		private readonly OutboxRepository $outbox,
		private readonly SnapshotBuilder $builder,
		private readonly RoleManager $roles,
		private readonly Clock $clock,
		private readonly ?CopyEdits $edits = null
	) {
	}

	/**
	 * Record that a product or variation changed. Cheap: no snapshot is built here.
	 *
	 * @param string $type      `product.created`, `product.updated`, `variation.created` or `variation.updated`.
	 * @param int    $object_id Product or variation ID.
	 * @param int    $parent_id Parent for variations.
	 * @return string Event ID of the collecting outbox row ('' when nothing is recorded).
	 */
	public function touch( string $type, int $object_id, int $parent_id = 0 ): string {
		if ( ApplyContext::active() || $object_id <= 0 ) {
			return '';
		}
		update_post_meta( $object_id, self::META_DIRTY, $this->clock->now()->getTimestamp() );
		$id                   = $this->outbox->collect( $type, $object_id, $parent_id );
		$this->pending[ $id ] = true;

		if ( ! $this->hooked ) {
			$this->hooked = true;
			// After WooCommerce's deferred variable-product sync (shutdown, priority 10), which re-saves parents.
			add_action( 'shutdown', array( $this, 'flush' ), 20 );
		} elseif ( doing_action( 'shutdown' ) && did_action( 'shutdown' ) && ! has_action( 'shutdown', array( $this, 'lateFlush' ) ) ) {
			// Touched by something running after our flush: one more pass at the very end.
			add_action( 'shutdown', array( $this, 'lateFlush' ), 99 );
		}
		return (string) ( $this->outbox->find( $id )['event_id'] ?? '' );
	}

	/**
	 * Build every row collected in this request (`shutdown`).
	 */
	public function flush(): void {
		$built = 0;
		// Building one row can touch another (a variation's build re-saves its parent, which reopens
		// the parent's row), so repeat until nothing is pending. Bounded, in case of a save loop.
		for ( $pass = 0; $pass < 5 && array() !== $this->pending; $pass++ ) {
			$ids           = array_keys( $this->pending );
			$this->pending = array();
			sort( $ids );
			foreach ( $ids as $id ) {
				$built += $this->build( $id ) ? 1 : 0;
			}
		}
		if ( $built > 0 ) {
			self::sendNow();
		}
	}

	/**
	 * Final flush for rows touched after the regular one.
	 */
	public function lateFlush(): void {
		$this->flush();
	}

	/**
	 * Promote rows left `collecting` for 5 minutes (a fatal error stopped the request).
	 */
	public function sweep(): void {
		$before = $this->clock->now()->modify( '-5 minutes' )->format( 'Y-m-d H:i:s' );
		$built  = 0;
		foreach ( $this->outbox->staleCollecting( $before ) as $id ) {
			$built += $this->build( $id ) ? 1 : 0;
		}
		if ( $built > 0 ) {
			self::sendNow();
		}
	}

	/**
	 * Turn a `collecting` row into a `ready` event, or drop it.
	 *
	 * @param int $id Outbox row ID.
	 * @return bool Whether an event is now ready.
	 */
	public function build( int $id ): bool {
		$row = $this->outbox->find( $id );
		if ( null === $row || 'collecting' !== $row['status'] ) {
			return false;
		}
		$object_id = (int) $row['object_id'];
		$product   = wc_get_product( $object_id );

		if ( $product instanceof WC_Product && null !== $this->edits && $this->isCopy( $product ) ) {
			return $this->copyEdit( $id, $row, $product );
		}
		if ( ! $product instanceof WC_Product || ! $this->emits( $product ) ) {
			$this->outbox->delete( $id );
			delete_post_meta( $object_id, self::META_DIRTY );
			return false;
		}

		$fields   = $this->builder->fields( $product );
		$hashes   = FieldHasher::hashAll( $fields );
		$previous = json_decode( (string) get_post_meta( $object_id, self::META_HASHES, true ), true );
		$type     = (string) $row['type'];
		$first    = ! is_array( $previous ) || array() === $previous;

		// A reopened row was built before but not sent: its earlier changes must stay in the event.
		$prior   = json_decode( (string) $row['changed_fields'], true );
		$prior   = is_array( $prior ) ? $prior : array();
		$changed = array();
		foreach ( $hashes as $field => $hash ) {
			if ( $first || str_ends_with( $type, '.created' ) || ( $previous[ $field ] ?? null ) !== $hash || in_array( $field, $prior, true ) ) {
				$changed[] = $field;
			}
		}

		if ( array() === $changed ) {
			// Saved without a change to any synced field: no event (no-op suppression at the source).
			$this->outbox->delete( $id );
			delete_post_meta( $object_id, self::META_DIRTY );
			return false;
		}
		// Every change carries the current status, so a published product stays published on the
		// other websites and a draft stays a draft.
		if ( isset( $hashes['status'] ) && ! in_array( 'status', $changed, true ) ) {
			$changed[] = 'status';
		}

		$version              = (int) get_post_meta( $object_id, self::META_VERSION, true ) + 1;
		$envelope             = $this->envelope( $type, $product, $version ) + array(
			'changed_fields' => $changed,
			'fields'         => array_intersect_key( $fields, array_flip( $changed ) ),
			'field_hashes'   => $hashes,
			'stock'          => null,
		);
		$envelope['event_id'] = (string) $row['event_id'];

		update_post_meta( $object_id, self::META_VERSION, $version );
		update_post_meta( $object_id, self::META_HASHES, (string) wp_json_encode( $hashes ) );
		update_post_meta( $object_id, self::META_HASH, FieldHasher::stateHash( $hashes ) );
		if ( '' === (string) get_post_meta( $object_id, self::META_ROLE, true ) ) {
			update_post_meta( $object_id, self::META_ROLE, 'source' );
		}
		if ( $product->managing_stock() && '' === (string) get_post_meta( $object_id, self::META_BASELINE, true ) ) {
			update_post_meta( $object_id, self::META_BASELINE, (int) $product->get_stock_quantity() );
		}
		delete_post_meta( $object_id, self::META_DIRTY );

		$this->outbox->markReady( $id, $envelope );
		return true;
	}

	/**
	 * A save on a copy (sync-modes-and-field-rules §3.2). Synced fields changed here are either a
	 * proposal to the source (two-way `incoming_fields`, spec §15) or a local edit recorded in
	 * `_svmp_modified_fields` and reported as Drift; local edits never leave this store.
	 *
	 * @param int                  $id      Outbox row ID.
	 * @param array<string, mixed> $row     Outbox row.
	 * @param WC_Product           $product Copy.
	 * @return bool Whether a proposal is now ready.
	 */
	private function copyEdit( int $id, array $row, WC_Product $product ): bool {
		$object_id = $product->get_id();
		$changed   = $this->edits->changed( $product );
		$incoming  = CopyEdits::incoming( $object_id );
		$proposed  = array_intersect_key( $changed, array_flip( $incoming ) );
		$local     = array_diff_key( $changed, $proposed );
		// A reopened row was built before but not sent: its earlier proposal stays in the event.
		$prior = array_intersect( (array) json_decode( (string) $row['changed_fields'], true ), $incoming );
		if ( array() !== array_diff( $prior, array_keys( $proposed ) ) ) {
			$proposed += array_intersect_key( $this->builder->fields( $product ), array_flip( $prior ) );
		}

		if ( array() !== $local ) {
			$now      = $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' );
			$modified = CopyEdits::modified( $object_id );
			foreach ( array_keys( $local ) as $field ) {
				$modified[ $field ] = $modified[ $field ] ?? $now;
			}
			CopyEdits::setModified( $object_id, $modified );
		}
		// Later edits are compared with what this store holds now.
		$this->edits->baseline( $object_id );
		delete_post_meta( $object_id, self::META_DIRTY );

		$gid = self::gid( $object_id );
		if ( array() === $proposed || null === $gid || '' === (string) get_post_meta( $object_id, self::META_VERSION, true ) ) {
			$this->outbox->delete( $id );
			return false;
		}

		// The proposal is based on the version this copy holds; the source emits the next one.
		$applied                  = (int) get_post_meta( $object_id, self::META_VERSION, true );
		$type                     = $product instanceof WC_Product_Variation ? 'variation.updated' : 'product.updated';
		$envelope                 = $this->envelope( $type, $product, $applied ) + array(
			'changed_fields' => array_keys( $proposed ),
			'fields'         => $proposed,
			'field_hashes'   => null,
			'stock'          => null,
		);
		$envelope['event_id']     = (string) $row['event_id'];
		$envelope['base_version'] = $applied;
		$this->outbox->markReady( $id, $envelope );
		return true;
	}

	/**
	 * Whether an object is (part of) a copy of another store's product.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	private function isCopy( WC_Product $product ): bool {
		$check = $product instanceof WC_Product_Variation ? $product->get_parent_id() : $product->get_id();
		return 'copy' === (string) get_post_meta( $check, self::META_ROLE, true );
	}

	/**
	 * Record a lifecycle event (trash, restore, delete). Never coalesced.
	 *
	 * @param string     $type    `product.trashed`, `product.restored`, `product.deleted` or `variation.deleted`.
	 * @param WC_Product $product Product.
	 */
	public function lifecycle( string $type, WC_Product $product ): void {
		if ( ApplyContext::active() || ! $this->emits( $product ) ) {
			return;
		}
		// Only products the Hub already knows about have anything to trash or delete.
		if ( '' === (string) get_post_meta( $product->get_id(), self::META_VERSION, true ) ) {
			return;
		}
		$version  = (int) get_post_meta( $product->get_id(), self::META_VERSION, true ) + 1;
		$envelope = $this->envelope( $type, $product, $version ) + array(
			'changed_fields' => array(),
			'fields'         => array(),
			'field_hashes'   => null,
			'stock'          => null,
		);
		if ( 'product.deleted' !== $type && 'variation.deleted' !== $type ) {
			update_post_meta( $product->get_id(), self::META_VERSION, $version );
		}
		$this->outbox->insertReady( $envelope, $product->get_id(), $product->get_parent_id() );
		self::sendNow();
	}

	/**
	 * Envelope common to every event of an object (spec §5.2).
	 *
	 * @param string     $type    Event type.
	 * @param WC_Product $product Product or variation.
	 * @param int        $version Version.
	 * @return array<string, mixed>
	 */
	public function envelope( string $type, WC_Product $product, int $version ): array {
		$is_variation = $product instanceof WC_Product_Variation;
		$parent_id    = $is_variation ? $product->get_parent_id() : 0;
		return array(
			'event_id'         => '',
			'type'             => $type,
			'schema'           => self::SCHEMA,
			'emitting_site'    => $this->roles->siteId(),
			'source_id'        => $product->get_id(),
			'parent_source_id' => $is_variation ? $parent_id : null,
			'product_type'     => $product->get_type(),
			'gpid'             => self::gid( $is_variation ? $parent_id : $product->get_id() ),
			'gvid'             => $is_variation ? self::gid( $product->get_id() ) : null,
			'version'          => $version,
			'base_version'     => max( 0, $version - 1 ),
			'occurred_at'      => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
			'actor'            => self::actor(),
		);
	}

	/**
	 * Whether this store emits product events for an object (spec §5.3 rules 4b and 6).
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function emits( WC_Product $product ): bool {
		if ( ! SnapshotBuilder::supports( $product ) ) {
			return false;
		}
		$check = $product instanceof WC_Product_Variation ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( ! $check instanceof WC_Product || ! SnapshotBuilder::supports( $check ) ) {
			return false;
		}
		// Copies never emit product events for fields they do not control; detached products are local.
		$role = (string) get_post_meta( $check->get_id(), self::META_ROLE, true );
		if ( in_array( $role, array( 'copy', 'detached' ), true ) ) {
			return false;
		}
		return 'too_large' !== get_post_meta( $product->get_id(), self::META_EXCLUDE, true );
	}

	/**
	 * Global ID stored on a post, or null.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function gid( int $post_id ): ?string {
		if ( $post_id <= 0 ) {
			return null;
		}
		$gid = (string) get_post_meta( $post_id, self::META_GPID, true );
		return '' === $gid ? null : $gid;
	}

	/**
	 * Who made the change; internal IDs only (spec §5.2).
	 *
	 * @param int|null $order_id Order, for stock changes.
	 * @return array{type: string, id: int|null, order_id: int|null}
	 */
	public static function actor( ?int $order_id = null ): array {
		$type = 'system';
		if ( null !== $order_id ) {
			$type = 'order';
		} elseif ( defined( 'WP_CLI' ) && WP_CLI ) {
			$type = 'cli';
		} elseif ( defined( 'WP_IMPORTING' ) && WP_IMPORTING ) {
			$type = 'import';
		} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$type = 'rest';
		} elseif ( get_current_user_id() > 0 ) {
			$type = 'user';
		}
		$user = get_current_user_id();
		return array(
			'type'     => $type,
			'id'       => $user > 0 ? $user : null,
			'order_id' => $order_id,
		);
	}

	/**
	 * Send ready events in this request, and keep a queued run as a backup when this one stops early.
	 */
	public static function sendNow(): void {
		self::schedulePush();
		if ( self::$pushing ) {
			return;
		}
		self::$pushing = true;
		try {
			do_action( self::PUSH_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- The plugin's own svmp_push_outbox action.
		} finally {
			self::$pushing = false;
		}
	}

	/**
	 * Ask Action Scheduler to push the outbox soon (one pending action at most).
	 */
	public static function schedulePush(): void {
		if ( function_exists( 'as_enqueue_async_action' ) && ! as_has_scheduled_action( self::PUSH_NOW_HOOK, array(), Deactivator::GROUP ) ) {
			as_enqueue_async_action( self::PUSH_NOW_HOOK, array(), Deactivator::GROUP, true );
		}
	}
}
