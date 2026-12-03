<?php
/**
 * Sends the outbox to the Hub (canonical spec §6.1, api-specification §6.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Outbox;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\ApplyContext;
use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Runtime;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Transport\Backoff;
use Svmpforge\ProductSync\Transport\ErrorClassifier;
use Svmpforge\ProductSync\Transport\HttpResponse;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Action Scheduler handler for `svmp_push_outbox`: batches of ≤ 20 events and ≤ 1 MB, split in half
 * on 413, with exponential backoff on temporary failures.
 */
final class OutboxPusher {

	public const ROUTE = '/svmp/v1/hub/events';

	/** Largest single event after gzip (spec §11, E3106). */
	public const MAX_EVENT_BYTES = 1048576;

	/** Stop sending after this many seconds and leave the rest to the next run. */
	private const TIME_BUDGET = 20;

	/**
	 * Constructor.
	 *
	 * @param OutboxRepository $outbox      Queue.
	 * @param NodeCredentials  $credentials Hub key.
	 * @param RoleManager      $roles       Own identity.
	 * @param SignedClient     $client      Signed transport.
	 * @param Clock            $clock       Time.
	 * @param Ulid             $ulid        Batch IDs.
	 * @param Logger           $logger      Log.
	 */
	public function __construct(
		private readonly OutboxRepository $outbox,
		private readonly NodeCredentials $credentials,
		private readonly RoleManager $roles,
		private readonly SignedClient $client,
		private readonly Clock $clock,
		private readonly Ulid $ulid,
		private readonly Logger $logger
	) {
	}

	/**
	 * Send due events until the queue is empty or the time budget is used.
	 *
	 * @return int Events the Hub settled (accepted, duplicate or rejected).
	 */
	public function push(): int {
		// Sync pauses while unpaired or while this site may be a copy of another (spec §9.5).
		if ( ! $this->credentials->isPaired() || 'suspect' === $this->roles->identityState() ) {
			return 0;
		}
		Runtime::forWork();
		try {
			$start       = microtime( true );
			$settled     = 0;
			$out_of_time = false;
			while ( true ) {
				$rows = $this->outbox->claim();
				if ( array() === $rows ) {
					break;
				}
				$settled += $this->send( $rows );
				if ( microtime( true ) - $start >= self::TIME_BUDGET ) {
					$out_of_time = true;
					break;
				}
			}

			// Out of time with work possibly left: continue in a new action. Rows waiting out a backoff
			// are picked up by the recurring safety net, so an outage never turns into a busy loop.
			if ( $out_of_time ) {
				DurableCapture::schedulePush();
			}
			return $settled;
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * Send one batch of claimed rows.
	 *
	 * @param list<array<string, mixed>> $rows Claimed rows.
	 * @return int Events settled.
	 */
	private function send( array $rows ): int {
		$events = array();
		$by_id  = array();
		foreach ( $rows as $row ) {
			$envelope = json_decode( (string) $row['payload'], true );
			if ( ! is_array( $envelope ) ) {
				$this->outbox->markRejected( (int) $row['id'], ErrorCode::InvalidField->value, 'Corrupt outbox payload.' );
				continue;
			}
			if ( strlen( (string) gzencode( (string) $row['payload'] ) ) > self::MAX_EVENT_BYTES ) {
				$this->tooLarge( $row );
				continue;
			}
			$events[]                                = $envelope;
			$by_id[ (string) $envelope['event_id'] ] = $row;
		}
		if ( array() === $events ) {
			return 0;
		}

		try {
			$response = $this->client->send(
				$this->credentials->currentKey(),
				$this->roles->siteId(),
				'POST',
				$this->credentials->hubRestBase(),
				self::ROUTE,
				array(),
				array(
					'batch_id' => $this->ulid->prefixed( 'bat' ),
					'events'   => $events,
				),
				30
			);
		} catch ( SyncException $e ) {
			$this->retryAll( $by_id, $e->error->value, $e->getMessage(), null );
			return 0;
		}

		if ( 413 === $response->status ) {
			return $this->split( array_values( $by_id ) );
		}
		if ( ! $response->ok() ) {
			$code = ErrorClassifier::code( $response->status, $response->svmpCode(), $response->wp_error );
			$this->retryAll( $by_id, $code->value, 'HTTP ' . $response->status, $response );
			return 0;
		}

		$settled = 0;
		foreach ( (array) ( $response->json()['results'] ?? array() ) as $result ) {
			$event_id = (string) ( $result['event_id'] ?? '' );
			if ( ! isset( $by_id[ $event_id ] ) ) {
				continue;
			}
			$settled += $this->settle( $by_id[ $event_id ], (array) $result ) ? 1 : 0;
			unset( $by_id[ $event_id ] );
		}
		// Events the Hub did not answer for are tried again.
		$this->retryAll( $by_id, ErrorCode::BatchIncomplete->value, 'No result for this event.', null );
		return $settled;
	}

	/**
	 * Apply one per-event result.
	 *
	 * @param array<string, mixed> $row    Outbox row.
	 * @param array<string, mixed> $result Result from the Hub.
	 * @return bool Whether the event is settled.
	 */
	private function settle( array $row, array $result ): bool {
		$id = (int) $row['id'];
		switch ( $result['result'] ?? '' ) {
			case 'accepted':
			case 'duplicate':
				$this->storeIdentity( $row, $result );
				$this->outbox->markSent( $id );
				return true;

			case 'rejected':
				$code = (string) ( $result['svmp_code'] ?? ErrorCode::Unknown->value );
				if ( ErrorCode::ModeNotAllowed->value === $code ) {
					// One-way reverse edit: dropped by design and shown as Drift (spec §15, §21).
					$this->outbox->markSent( $id, $code );
					return true;
				}
				if ( ! empty( $result['retryable'] ) ) {
					$this->retry( $row, $code, (string) ( $result['message'] ?? '' ), null );
					return false;
				}
				if ( ErrorCode::EventTooLarge->value === $code ) {
					$this->tooLarge( $row );
					return true;
				}
				$this->outbox->markRejected( $id, $code, (string) ( $result['message'] ?? '' ) );
				$this->logger->error(
					'The Hub rejected a change.',
					array(
						'event_id' => $row['event_id'],
						'local_id' => (int) $row['object_id'],
					),
					'sync',
					$code
				);
				return true;
		}
		$this->retry( $row, ErrorCode::Unknown->value, 'Unknown result.', null );
		return false;
	}

	/**
	 * Store the global IDs the Hub returned, inside ApplyContext (spec §4).
	 *
	 * @param array<string, mixed> $row    Outbox row.
	 * @param array<string, mixed> $result Result.
	 */
	private function storeIdentity( array $row, array $result ): void {
		$object = (int) $row['object_id'];
		$parent = (int) $row['parent_id'];
		$type   = (string) $row['type'];
		ApplyContext::run(
			function () use ( $object, $parent, $type, $result ): void {
				$gpid = (string) ( $result['gpid'] ?? '' );
				$gvid = (string) ( $result['gvid'] ?? '' );
				if ( str_starts_with( $type, 'variation.' ) ) {
					$this->assign( $parent, $gpid, 'product', 0 );
					$this->assign( $object, $gvid, 'variation', $parent );
				} elseif ( str_starts_with( $type, 'product.' ) ) {
					$this->assign( $object, $gpid, 'product', 0 );
				} elseif ( str_starts_with( $type, 'stock.' ) ) {
					$this->assign( $object, $gpid, str_starts_with( $gpid, 'gv_' ) ? 'variation' : 'product', $parent );
					$seq = (int) ( $result['stock_seq'] ?? 0 );
					if ( $seq > (int) get_post_meta( $object, DurableCapture::META_SEQ, true ) ) {
						update_post_meta( $object, DurableCapture::META_SEQ, $seq );
					}
				}
			}
		);
	}

	/**
	 * Write `_svmp_gpid` once and cache it in `svmp_local_map`.
	 *
	 * @param int    $post_id Local ID.
	 * @param string $gid     Global ID.
	 * @param string $kind    `product` or `variation`.
	 * @param int    $parent_id Parent local ID.
	 */
	private function assign( int $post_id, string $gid, string $kind, int $parent_id ): void {
		if ( $post_id <= 0 || ! preg_match( '/^g[pv]_[0-9A-HJKMNP-TV-Z]{26}$/', $gid ) ) {
			return;
		}
		if ( (string) get_post_meta( $post_id, DurableCapture::META_GPID, true ) !== $gid ) {
			update_post_meta( $post_id, DurableCapture::META_GPID, $gid );
		}
		$role = (string) get_post_meta( $post_id, DurableCapture::META_ROLE, true );
		LocalMap::put( $gid, $kind, $post_id, $parent_id, '' === $role ? 'source' : $role );
	}

	/**
	 * Split a batch the Hub refused as too large; a single event that is still too large is rejected.
	 *
	 * @param list<array<string, mixed>> $rows Rows.
	 * @return int Events settled.
	 */
	private function split( array $rows ): int {
		if ( 1 === count( $rows ) ) {
			$this->tooLarge( $rows[0] );
			return 1;
		}
		$half = intdiv( count( $rows ), 2 );
		return $this->send( array_slice( $rows, 0, $half ) ) + $this->send( array_slice( $rows, $half ) );
	}

	/**
	 * Reject an oversized event and exclude its product (spec §11, E3106).
	 *
	 * @param array<string, mixed> $row Outbox row.
	 */
	private function tooLarge( array $row ): void {
		$this->outbox->markRejected( (int) $row['id'], ErrorCode::EventTooLarge->value, 'The change is larger than 1 MB after compression.' );
		$product_id = (int) ( (int) $row['parent_id'] > 0 ? $row['parent_id'] : $row['object_id'] );
		ApplyContext::run( static fn () => update_post_meta( $product_id, DurableCapture::META_EXCLUDE, 'too_large' ) );
		$this->logger->warning( 'Product excluded from sync: a change is larger than 1 MB.', array( 'local_id' => $product_id ), 'sync', ErrorCode::EventTooLarge->value );
	}

	/**
	 * Back off every remaining row of a batch.
	 *
	 * @param array<string, array<string, mixed>> $rows     Rows by event ID.
	 * @param string                              $code     SVMP code.
	 * @param string                              $message  Message.
	 * @param HttpResponse|null                   $response Response, for Retry-After.
	 */
	private function retryAll( array $rows, string $code, string $message, ?HttpResponse $response ): void {
		foreach ( $rows as $row ) {
			$this->retry( $row, $code, $message, $response );
		}
	}

	/**
	 * Back off one row (1, 2, 4 … 128 minutes, ±20 %; Retry-After wins when longer).
	 *
	 * @param array<string, mixed> $row      Row.
	 * @param string               $code     SVMP code.
	 * @param string               $message  Message.
	 * @param HttpResponse|null    $response Response.
	 */
	private function retry( array $row, string $code, string $message, ?HttpResponse $response ): void {
		if ( null !== $response && 429 === $response->status ) {
			// The Hub's limit for incoming events, not a failure: wait as long as it asks, no backoff.
			$after = (int) Backoff::retryAfter( $response->header( 'retry-after' ), $this->clock->now()->getTimestamp() );
			$this->outbox->retryLater( (int) $row['id'], (int) $row['attempts'], max( 5, $after ), $code, $message );
			return;
		}
		$attempts = (int) $row['attempts'] + 1;
		$delay    = Backoff::delay( $attempts );
		if ( null !== $response ) {
			$after = Backoff::retryAfter( $response->header( 'retry-after' ), $this->clock->now()->getTimestamp() );
			$delay = max( $delay, (int) $after );
		}
		$this->outbox->retryLater( (int) $row['id'], $attempts, $delay, $code, $message );
	}
}
