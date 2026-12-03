<?php
/**
 * Entry point of `POST /node/apply` (api-specification §5.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\ApplyContext;
use Svmpforge\ProductSync\Core\Runtime;
use Svmpforge\ProductSync\Db\Transaction;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Roles\RoleManager;
use WC_Product;

/**
 * Inbox claim → ApplyContext → type handler → stored result. Applies run with no user switch: the
 * signed channel is the authorization (spec §6.6).
 */
final class ApplyService {

	/** Seconds a single media request spends starting images (the Hub waits 60 s for it). */
	private const MEDIA_SECONDS = 25;

	/**
	 * End of the current batch's time budget (microtime), so a product's images stop in time too.
	 *
	 * @var float|null
	 */
	private ?float $until = null;

	/**
	 * Constructor.
	 *
	 * @param Inbox          $inbox    Idempotency.
	 * @param ProductApplier $products Product and variation applier.
	 * @param StockApplier   $stock    Stock applier.
	 * @param MediaApplier   $media    Media applier.
	 * @param RoleManager    $roles    Own site ID.
	 * @param DurableCapture $capture  Change capture (the source emits after a resolve apply).
	 * @param CopyRemoval    $removal  Deletion policies.
	 */
	public function __construct(
		private readonly Inbox $inbox,
		private readonly ProductApplier $products,
		private readonly StockApplier $stock,
		private readonly MediaApplier $media,
		private readonly RoleManager $roles,
		private readonly ?DurableCapture $capture = null,
		private readonly CopyRemoval $removal = new CopyRemoval()
	) {
	}

	/**
	 * Apply one request.
	 *
	 * @param array<string, mixed> $request Request body.
	 * @return array<string, mixed> Response body.
	 * @throws SyncException On failure (the claim is released so a retry can apply it); an error
	 *                       thrown by WordPress or another plugin becomes E5002.
	 */
	public function apply( array $request ): array {
		Runtime::forWork();
		try {
			return $this->applyItem( $request );
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * Apply one item after the request's time limit is set.
	 *
	 * @param array<string, mixed> $request Request body.
	 * @return array<string, mixed>
	 */
	private function applyItem( array $request ): array {
		$phase = (string) ( $request['phase'] ?? 'fields' );
		if ( 'media' === $phase ) {
			return $this->media( $request );
		}

		if ( 'link' === ( $request['mode'] ?? '' ) ) {
			// Link phase of a job: identity only, idempotent (spec §17.3 step 2).
			try {
				$linked = ApplyContext::run( fn () => $this->products->link( (array) ( $request['link'] ?? array() ) ) );
			} catch ( SyncException $e ) {
				throw $e;
			} catch ( \Throwable $e ) {
				throw new SyncException( ErrorCode::ApplyException, self::unexpected( $e ) );
			}
			return array(
				'delivery_id' => (string) ( $request['delivery_id'] ?? '' ),
				'phase'       => 'link',
			) + $linked;
		}
		$event = (array) ( $request['event'] ?? array() );
		$this->validate( $event, (string) ( $request['mode'] ?? 'normal' ) );
		$event_id = (string) $event['event_id'];
		$type     = (string) $event['type'];
		$base     = array(
			'delivery_id' => (string) ( $request['delivery_id'] ?? '' ),
			'event_id'    => $event_id,
			'phase'       => 'fields',
		);
		$meta     = array(
			'delivery_id' => $base['delivery_id'],
			'type'        => $type,
			'gpid'        => (string) ( $event['stock']['target'] ?? $event['gvid'] ?? $event['gpid'] ?? '' ),
			'version'     => (int) ( $event['version'] ?? 0 ),
			'stock_seq'   => (int) ( $event['stock']['stock_seq'] ?? 0 ),
			'stock_delta' => isset( $event['stock']['delta'] ) ? (int) $event['stock']['delta'] : null,
		);

		$run = function () use ( $request, $event, $event_id, $type, $meta, $base ): array {
			$stored = $this->inbox->claim( $event_id, 'fields', $meta );
			if ( null !== $stored ) {
				return $stored;
			}
			$result = ApplyContext::run( fn () => $this->handle( $type, $event, $request ) );
			if ( ! empty( $result['emit'] ) ) {
				// A two-way change saved on the source is a normal source change from here on:
				// it is captured outside ApplyContext, so the next version goes to every copy.
				$result['emitted_event_id'] = (string) $this->capture?->touch( $type, (int) $result['local_id'], (int) ( $result['parent_id'] ?? 0 ) );
				$result['new_version']      = (int) $result['applied_version'] + 1;
			}
			unset( $result['emit'], $result['parent_id'] );
			$result = $base + $result;
			$this->inbox->finish( $event_id, 'fields', $result );
			return $result;
		};

		try {
			// Stock: the change and its inbox row commit together (exactly once, spec §5.3 rule 3).
			return str_starts_with( $type, 'stock.' ) ? Transaction::run( $run ) : $run();
		} catch ( SyncException $e ) {
			if ( ErrorCode::InProgress !== $e->error ) {
				$this->inbox->release( $event_id, 'fields' );
			}
			throw $e;
		} catch ( \Throwable $e ) {
			// WooCommerce or another plugin's save hook threw: this product fails, the others go on.
			$this->inbox->release( $event_id, 'fields' );
			throw new SyncException( ErrorCode::ApplyException, self::unexpected( $e ) );
		}
	}

	/**
	 * The message of an error thrown by WordPress, WooCommerce or another plugin while saving: the
	 * product fails with it (E5002) instead of the whole request crashing.
	 *
	 * @param \Throwable $e Error.
	 */
	private static function unexpected( \Throwable $e ): string {
		$message = trim( wp_strip_all_tags( $e->getMessage() ) );
		return 'The store could not save it: ' . ( '' !== $message ? substr( $message, 0, 300 ) : get_class( $e ) );
	}

	/**
	 * `wc_product_pre_lock_on_sku`: WooCommerce's own lock for products created over the REST API
	 * refuses any SKU still in its lookup table, including one of a product in the trash, and then
	 * throws. Product Sync checks SKUs itself (trashed products may share one, as in the admin)
	 * and applies one change of a product at a time, so its saves skip that lock.
	 *
	 * @param bool|null $locked Lock result so far (null: WooCommerce decides).
	 * @return bool|null
	 */
	public static function skuLock( $locked ) {
		return ApplyContext::active() ? true : $locked;
	}

	/**
	 * `POST /node/apply-batch` (api-specification §5.3): independent, idempotent items, stopped
	 * before the time or memory budget is exceeded — never a timeout.
	 *
	 * @param array<string, mixed> $batch Request body.
	 * @return array<string, mixed> Response body.
	 */
	public function applyBatch( array $batch ): array {
		Runtime::forWork();
		try {
			return $this->applyBatchItems( $batch );
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * Apply a batch after the request's time limit is set.
	 *
	 * @param array<string, mixed> $batch Request body.
	 * @return array<string, mixed>
	 */
	private function applyBatchItems( array $batch ): array {
		$hint   = (array) ( $batch['budget'] ?? array() );
		$budget = (array) apply_filters(
			'svmp_apply_batch_budget',
			array(
				'time_ms'    => min( 20000, max( 1000, (int) ( $hint['time_ms'] ?? 20000 ) ) ),
				'memory_pct' => min( 75, max( 10, (int) ( $hint['memory_pct'] ?? 75 ) ) ),
			)
		);
		// Never longer than this request may run on this server (hosts often stop PHP after 30 s).
		$left = Runtime::msLeft();
		if ( null !== $left ) {
			$budget['time_ms'] = min( (int) $budget['time_ms'], max( 1000, $left ) );
		}
		$limit   = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$start   = microtime( true );
		$results = array();
		$done    = 0;
		$stopped = false;

		wp_defer_term_counting( true );
		$this->until = $start + (int) $budget['time_ms'] / 1000;
		$this->products->deferParents();
		try {
			$this->items( (array) ( $batch['items'] ?? array() ), $batch, $budget, $limit, $start, $results, $done, $stopped );
		} finally {
			$this->until = null;
			ApplyContext::run( fn () => $this->products->syncParents() );
		}
		wp_defer_term_counting( false );

		$elapsed           = (int) round( ( microtime( true ) - $start ) * 1000 );
		LoadHint::$item_ms = $done > 0 ? intdiv( $elapsed, $done ) : 0;
		return array(
			'batch_id'   => (string) ( $batch['batch_id'] ?? '' ),
			'incomplete' => $stopped,
			'processed'  => $done,
			'elapsed_ms' => $elapsed,
			'results'    => $results,
		);
	}

	/**
	 * The items of a batch, in order, until the budget is used.
	 *
	 * @param array<int, mixed>    $items   Items.
	 * @param array<string, mixed> $batch   Request body.
	 * @param array<string, mixed> $budget  `time_ms`, `memory_pct`.
	 * @param int                  $limit   memory_limit in bytes.
	 * @param float                $start   Start (microtime).
	 * @param list<array>          $results Results (appended).
	 * @param int                  $done    Items processed (updated).
	 * @param bool                 $stopped Whether the budget ran out (updated).
	 */
	private function items( array $items, array $batch, array $budget, int $limit, float $start, array &$results, int &$done, bool &$stopped ): void {
		foreach ( $items as $item ) {
			$item    = (array) $item;
			$elapsed = ( microtime( true ) - $start ) * 1000;
			$memory  = $limit > 0 ? memory_get_usage( true ) / $limit * 100 : 0;
			if ( $stopped || $elapsed >= (int) $budget['time_ms'] || $memory >= (int) $budget['memory_pct'] ) {
				$stopped   = true;
				$results[] = array(
					'delivery_id' => (string) ( $item['delivery_id'] ?? '' ),
					'status'      => 'not_processed',
					'svmp_code'   => ErrorCode::BatchIncomplete->value,
				);
				continue;
			}
			$request = $item + array(
				'phase'      => (string) ( $batch['phase'] ?? 'fields' ),
				'directives' => (array) ( $batch['directives'] ?? array() ),
			);
			if ( isset( $item['item_directives'] ) ) {
				$request['directives'] = (array) $item['item_directives'] + $request['directives'];
			}
			try {
				$result = $this->apply( $request );
			} catch ( SyncException $e ) {
				$result = array(
					'delivery_id' => (string) ( $item['delivery_id'] ?? '' ),
					'event_id'    => (string) ( $item['event']['event_id'] ?? '' ),
					'status'      => 'failed',
					'svmp_code'   => $e->error->value,
					'message'     => $e->getMessage(),
					// Which field and which local product caused it (an unlinked SKU holder, for example).
					'details'     => array_intersect_key( $e->details, array_flip( array( 'field', 'local_id' ) ) ),
				);
			}
			$results[] = $result;
			++$done;
			if ( function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
		}
	}

	/**
	 * Run the handler for an event type.
	 *
	 * @param string               $type    Event type.
	 * @param array<string, mixed> $event   Event.
	 * @param array<string, mixed> $request Request.
	 * @return array<string, mixed>
	 * @throws SyncException On failure.
	 */
	private function handle( string $type, array $event, array $request ): array {
		$refs       = (array) ( $request['refs'] ?? array() );
		$directives = (array) ( $request['directives'] ?? array() );
		$target     = (int) ( $request['target_local_id'] ?? 0 );

		if ( 'resolve' === ( $request['mode'] ?? 'normal' ) ) {
			if ( 'product.updated' !== $type && 'variation.updated' !== $type ) {
				throw new SyncException( ErrorCode::InvalidField, 'Only product changes can be resolved.' );
			}
			return $this->products->resolve( $event, $target );
		}

		switch ( $type ) {
			case 'product.created':
			case 'product.updated':
			case 'variation.created':
			case 'variation.updated':
				return $this->products->apply( $event, $target, $refs, $directives );

			case 'stock.adjusted':
			case 'stock.set':
				return $this->stock->apply( $this->require( $target, (string) ( $event['stock']['target'] ?? '' ) ), $event );

			case 'product.trashed':
				return $this->removal->trashed( $this->require( $target, (string) ( $event['gpid'] ?? '' ) ), (string) ( $directives['deletion_policy'] ?? 'mirror_trash' ) );

			case 'product.deleted':
				return $this->removal->deleted( $this->require( $target, (string) ( $event['gpid'] ?? '' ) ), (string) ( $directives['deletion_policy'] ?? 'mirror_trash' ) );

			case 'variation.deleted':
				return $this->removal->variationDeleted( $this->require( $target, (string) ( $event['gvid'] ?? '' ) ) );

			case 'product.restored':
				return $this->removal->restored( $this->require( $target, (string) ( $event['gpid'] ?? '' ) ), isset( $directives['restore_status'] ) ? (string) $directives['restore_status'] : null );
		}
		throw new SyncException( ErrorCode::InvalidField, 'Unsupported event type.' );
	}

	/**
	 * Media phase.
	 *
	 * @param array<string, mixed> $request Request.
	 * @return array<string, mixed>
	 * @throws SyncException On failure; an error thrown by WordPress or another plugin becomes E5002.
	 */
	private function media( array $request ): array {
		$event_id = (string) ( $request['event_id'] ?? '' );
		$base     = array(
			'delivery_id' => (string) ( $request['delivery_id'] ?? '' ),
			'event_id'    => $event_id,
			'phase'       => 'media',
		);
		$stored   = $this->inbox->claim(
			$event_id,
			'media',
			array(
				'delivery_id' => $base['delivery_id'],
				'gpid'        => (string) ( $request['gpid'] ?? '' ),
			)
		);
		if ( null !== $stored ) {
			return $stored;
		}
		$until = $this->until;
		if ( null === $until ) {
			$left  = Runtime::msLeft();
			$until = microtime( true ) + min( self::MEDIA_SECONDS, null === $left ? self::MEDIA_SECONDS : $left / 1000 );
		}
		try {
			$product = $this->require( (int) ( $request['target_local_id'] ?? 0 ), (string) ( $request['gpid'] ?? '' ) );
			$result  = ApplyContext::run( fn () => $this->media->apply( $product, (array) ( $request['media'] ?? array() ), array_map( 'strval', (array) ( $request['source_media_hosts'] ?? array() ) ), $until ) );
		} catch ( SyncException $e ) {
			$this->inbox->release( $event_id, 'media' );
			throw $e;
		} catch ( \Throwable $e ) {
			$this->inbox->release( $event_id, 'media' );
			throw new SyncException( ErrorCode::ApplyException, self::unexpected( $e ) );
		}
		$result = $base + $result + array( 'local_id' => $product->get_id() );
		if ( in_array( $result['status'], array( 'failed', 'partial', 'incomplete' ), true ) ) {
			// Failed images are retried with the next attempt, images not reached in time come
			// with the next request; nothing is stored as final.
			$this->inbox->release( $event_id, 'media' );
		} else {
			$this->inbox->finish( $event_id, 'media', $result );
		}
		return $result;
	}

	/**
	 * The local copy an event targets.
	 *
	 * @param int    $target Hub hint.
	 * @param string $gid    Global ID.
	 * @throws SyncException With E3301 when it is not on this store (yet).
	 */
	private function require( int $target, string $gid ): WC_Product {
		$id = $target;
		if ( $id <= 0 && '' !== $gid ) {
			global $wpdb;
			$id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM %i WHERE gid = %s",$wpdb->prefix . 'svmp_local_map', $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		}
		$product = $id > 0 ? wc_get_product( $id ) : null;
		if ( ! $product instanceof WC_Product ) {
			throw new SyncException( ErrorCode::ParentMissing, 'The product is not on this store yet.' );
		}
		if ( '' !== $gid && $product->get_meta( DurableCapture::META_GPID ) !== $gid ) {
			throw new SyncException( ErrorCode::IdentityConflict, 'The target product is linked to another global ID.' );
		}
		return $product;
	}

	/**
	 * Envelope checks.
	 *
	 * @param array<string, mixed> $event Event.
	 * @param string               $mode  Apply mode.
	 * @throws SyncException With E3101/E3102/E2006.
	 */
	private function validate( array $event, string $mode ): void {
		if ( ! preg_match( '/^evt_[0-9A-HJKMNP-TV-Z]{26}$/', (string) ( $event['event_id'] ?? '' ) ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Invalid event_id.' );
		}
		if ( '' === (string) ( $event['type'] ?? '' ) ) {
			throw new SyncException( ErrorCode::MissingField, 'type is required.' );
		}
		// Never apply a store's own change back to it (spec §5.3 rule 4c), except a conflict resolution.
		if ( 'resolve' !== $mode && ( $event['emitting_site'] ?? '' ) === $this->roles->siteId() && ! str_starts_with( (string) $event['type'], 'stock.' ) ) {
			throw new SyncException( ErrorCode::PermissionDenied, 'This change came from this store.' );
		}
		if ( str_starts_with( (string) $event['type'], 'variation.' ) && '' === (string) ( $event['gvid'] ?? '' ) ) {
			throw new SyncException( ErrorCode::MissingField, 'gvid is required for variation events.' );
		}
	}
}
