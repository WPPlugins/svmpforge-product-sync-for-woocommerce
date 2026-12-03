<?php
/**
 * Creating and controlling jobs (canonical spec §17.3 "Controls", api-specification §7.9).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Db\Query;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Logging\Logger;

/**
 * Shared by WP-CLI and the admin REST API. Every control is audited.
 */
final class JobService {

	/** Job types this release runs. */
	public const RUNS = array( 'initial_sync', 'resync', 'reconcile', 'apply_rules' );

	/** Product filter keys a job accepts (the store's ExportService::mismatch() applies them). */
	public const FILTER_KEYS = array( 'types', 'status', 'categories', 'tags', 'sku', 'ids', 'exclude_categories', 'exclude_tags', 'exclude_brands', 'exclude_ids', 'exclude_sku' );

	/**
	 * Constructor.
	 *
	 * @param JobRepository          $jobs          Jobs.
	 * @param RelationshipRepository $relationships Relationships.
	 * @param Logger                 $logger        Audit.
	 */
	public function __construct(
		private readonly JobRepository $jobs,
		private readonly RelationshipRepository $relationships,
		private readonly Logger $logger
	) {
	}

	/**
	 * Create and queue a job.
	 *
	 * @param string               $type         Type.
	 * @param string               $source       Source store.
	 * @param string[]             $destinations Destinations.
	 * @param array<string, mixed> $filter       Filter `{ types, status, categories, tags, sku, ids }`.
	 * @param array<string, mixed> $options      `link_existing` (default true), `dry_run`, `verify` (default true).
	 * @param int                  $user_id      Creator.
	 * @return string `job_` ID.
	 * @throws \InvalidArgumentException For invalid input (422).
	 * @throws \RuntimeException With code 409 and the existing job ID when one is already active.
	 */
	public function create( string $type, string $source, array $destinations, array $filter, array $options, int $user_id ): string {
		if ( ! in_array( $type, self::RUNS, true ) ) {
			throw new \InvalidArgumentException( 'type must be one of ' . implode( ', ', self::RUNS ) . ' in this release.' );
		}
		$destinations = array_values( array_unique( array_map( 'strval', $destinations ) ) );
		if ( array() === $destinations ) {
			throw new \InvalidArgumentException( 'At least one destination is required.' );
		}
		$filter  = array_intersect_key( $filter, array_flip( self::FILTER_KEYS ) );
		$targets = array();
		foreach ( $destinations as $site ) {
			$rel = $this->relationships->between( $source, $site );
			// A dry run may preview a relationship that is not switched on yet: it writes nothing.
			$usable = null !== $rel && ( 'active' === $rel['status'] || ( ! empty( $options['dry_run'] ) && 'draft' === $rel['status'] ) );
			if ( ! $usable ) {
				throw new \InvalidArgumentException( sprintf( 'There is no active relationship %s → %s.', $source, $site ) );
			}
			$active = empty( $options['dry_run'] ) ? $this->activeFor( $type, $source, $site ) : null;
			if ( null !== $active ) {
				throw new \RuntimeException( $active, 409 );
			}
			$targets[ $site ] = (string) $rel['relationship_id'];
		}
		$options = array_intersect_key( $options, array_flip( array( 'link_existing', 'dry_run', 'verify', 'preview_job_id', 'plan', 'start_after', 'repair' ) ) );
		if ( isset( $options['start_after'] ) && false === strtotime( (string) $options['start_after'] ) ) {
			throw new \InvalidArgumentException( 'start_after must be a date and time.' );
		}
		$id = $this->jobs->create( $type, $source, $targets, $filter, $options + array( 'link_existing' => 'initial_sync' === $type ), $user_id );
		$this->logger->audit(
			'job.create',
			array(
				'type'         => $type,
				'source_site'  => $source,
				'destinations' => $destinations,
				'dry_run'      => ! empty( $options['dry_run'] ),
				'start_after'  => $options['start_after'] ?? null,
			),
			'job',
			$id,
			'job'
		);
		JobRunner::schedule();
		return $id;
	}

	/**
	 * Pause: no new pulls, the job's queued deliveries wait; in-flight items finish.
	 *
	 * @param string $job_id Job.
	 * @param string $reason Reason (`admin`, …).
	 * @param string $note   What the admin wrote (kept in the job history).
	 */
	public function pause( string $job_id, string $reason = 'admin', string $note = '' ): bool {
		return $this->transition(
			$job_id,
			array( 'queued', 'running', 'retrying', 'stalled' ),
			'paused',
			array( 'pause_reason' => $reason ),
			static fn ( JobRepository $jobs ) => $jobs->moveDeliveries( $job_id, array( 'pending', 'retry_scheduled', 'held' ), 'paused' ),
			$note
		);
	}

	/**
	 * Resume a paused job.
	 *
	 * @param string $job_id Job.
	 */
	public function resume( string $job_id ): bool {
		return $this->transition(
			$job_id,
			array( 'paused' ),
			'queued',
			array( 'pause_reason' => '' ),
			static fn ( JobRepository $jobs ) => $jobs->moveDeliveries( $job_id, array( 'paused' ), 'pending' )
		);
	}

	/**
	 * Cancel: no new work; queued items are cancelled; created copies stay.
	 *
	 * @param string $job_id Job.
	 * @param string $note   What the admin wrote (kept in the job history).
	 */
	public function cancel( string $job_id, string $note = '' ): bool {
		return $this->transition(
			$job_id,
			JobRepository::ACTIVE,
			'cancelled',
			array( 'finished_at' => gmdate( 'Y-m-d H:i:s' ) ),
			static fn ( JobRepository $jobs ) => $jobs->moveDeliveries( $job_id, array( 'pending', 'retry_scheduled', 'held', 'paused' ), 'cancelled' ),
			$note
		);
	}

	/**
	 * Restart from the checkpoints, or from scratch (Discover again; never duplicates: identity is per GPID).
	 *
	 * @param string $job_id       Job.
	 * @param bool   $from_scratch Re-run Discover.
	 */
	public function restart( string $job_id, bool $from_scratch ): bool {
		$changes = array(
			'finished_at'   => null,
			'error_summary' => null,
		);
		if ( $from_scratch ) {
			$changes += array(
				'phase'         => 'discover',
				'source_cursor' => '',
				'discovered'    => 0,
			);
		}
		// Products that failed because the store already had them (E3001/E3002) only succeed once
		// they are linked: an initial sync past its link step runs it again (already linked
		// products are skipped, transfer then finds every delivery already there).
		$job    = $this->jobs->find( $job_id );
		$relink = ! $from_scratch && null !== $job && 'initial_sync' === (string) $job['type'] && false !== ( $job['options']['link_existing'] ?? true ) && in_array( (string) $job['phase'], array( 'transfer', 'wait', 'verify' ), true );
		if ( $relink ) {
			$changes += array(
				'phase'         => 'link',
				'source_cursor' => '',
			);
		}
		$done = $this->transition(
			$job_id,
			array( 'failed', 'cancelled', 'completed_with_errors', 'stalled' ),
			'queued',
			$changes,
			static fn ( JobRepository $jobs ) => $jobs->moveDeliveries( $job_id, array( 'needs_admin', 'partial', 'cancelled' ), 'pending' )
		);
		if ( $done && $relink ) {
			foreach ( $this->jobs->targets( $job_id ) as $site => $target ) {
				$checkpoint = (array) $target['checkpoint'];
				unset( $checkpoint['link'] );
				$this->jobs->updateTarget( $job_id, (string) $site, array( 'checkpoint' => $checkpoint ) );
			}
		}
		if ( $done && $from_scratch ) {
			foreach ( array_keys( $this->jobs->targets( $job_id ) ) as $site ) {
				$this->jobs->updateTarget(
					$job_id,
					(string) $site,
					array(
						'discovered'        => 0,
						'eligible'          => 0,
						'skipped_by_reason' => array(),
						'checkpoint'        => array(),
						'state'             => 'queued',
					)
				);
			}
		}
		return $done;
	}

	/**
	 * Create the real job from a completed dry run (same filter and destinations).
	 *
	 * @param string               $job_id  Dry-run job.
	 * @param int                  $user_id Creator.
	 * @param array<string, mixed> $extra   Options for the real job (`start_after`, `verify`).
	 * @return string New job ID.
	 * @throws \RuntimeException With code 409 when the job is not a completed dry run.
	 */
	public function run( string $job_id, int $user_id, array $extra = array() ): string {
		$job = $this->jobs->find( $job_id );
		if ( null === $job || empty( $job['options']['dry_run'] ) || 'completed' !== $job['state'] ) {
			throw new \RuntimeException( 'Only a completed dry run can be run.', 409 );
		}
		$options                   = array_intersect_key( $extra, array_flip( array( 'start_after', 'verify' ) ) ) + $job['options'];
		$options['dry_run']        = false;
		$options['preview_job_id'] = $job_id;
		return $this->create( (string) $job['type'], (string) $job['source_site'], array_keys( $this->jobs->targets( $job_id ) ), (array) $job['filter'], $options, $user_id );
	}

	/**
	 * Start a job that waits for the quiet hours right away.
	 *
	 * @param string $job_id Job.
	 */
	public function startNow( string $job_id ): bool {
		$job = $this->jobs->find( $job_id );
		if ( null === $job || 'queued' !== $job['state'] || empty( $job['options']['start_after'] ) ) {
			return false;
		}
		$options = (array) $job['options'];
		unset( $options['start_after'] );
		$this->jobs->update( $job_id, array( 'options_json' => $options ) );
		$this->logger->audit( 'job.start_now', array(), 'job', $job_id, 'job' );
		JobRunner::schedule();
		return true;
	}

	/**
	 * Re-queue a stalled job at once instead of waiting for the next watchdog tick.
	 *
	 * @param string $job_id Job.
	 */
	public function recover( string $job_id ): bool {
		$job = $this->jobs->find( $job_id );
		if ( null === $job || 'stalled' !== $job['state'] || ( null !== $job['lease_until'] && strtotime( $job['lease_until'] . ' UTC' ) > time() ) ) {
			return false;
		}
		return $this->transition( $job_id, array( 'stalled' ), 'queued', array(), static fn () => 0 );
	}

	/**
	 * Recompute every counter from the deliveries (`wp svmp jobs recount`).
	 *
	 * @param string $job_id Job.
	 */
	public function recount( string $job_id ): bool {
		return $this->jobs->refreshCounters( $job_id );
	}

	/**
	 * State change with its delivery side effect.
	 *
	 * @param string               $job_id  Job.
	 * @param string[]             $from    Allowed states.
	 * @param string               $to      New state.
	 * @param array<string, mixed> $columns Extra columns.
	 * @param callable             $effect  Delivery changes.
	 * @param string               $note    What the admin wrote, if anything.
	 */
	private function transition( string $job_id, array $from, string $to, array $columns, callable $effect, string $note = '' ): bool {
		$job = $this->jobs->find( $job_id );
		if ( null === $job || ! in_array( $job['state'], $from, true ) ) {
			return false;
		}
		$this->jobs->update( $job_id, array( 'state' => $to ) + $columns );
		$effect( $this->jobs );
		$this->jobs->refreshCounters( $job_id );
		$this->logger->audit(
			'job.' . $to,
			array(
				'from' => $job['state'],
				'to'   => $to,
			) + ( '' !== $note ? array( 'note' => substr( sanitize_text_field( $note ), 0, 200 ) ) : array() ),
			'job',
			$job_id,
			'job'
		);
		if ( 'queued' === $to ) {
			JobRunner::schedule();
		}
		return true;
	}

	/**
	 * Message naming an active job of the same type for a (source, destination), or null.
	 *
	 * @param string $type   Type.
	 * @param string $source Source.
	 * @param string $site   Destination.
	 */
	private function activeFor( string $type, string $source, string $site ): ?string {
		global $wpdb;
		$in = Query::in( JobRepository::ACTIVE );
		$id = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT j.job_id FROM %i j JOIN %i t ON t.job_id = j.job_id WHERE j.type = %s AND j.source_site = %s AND t.site_id = %s AND j.state IN (' . $in . ') LIMIT 1', array_merge( array( $wpdb->prefix . 'svmp_jobs', $wpdb->prefix . 'svmp_job_targets', $type, $source, $site ), JobRepository::ACTIVE ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; IN placeholders from Query::in().
		return '' === $id ? null : sprintf( 'Job %s is already active for %s → %s.', $id, $source, $site );
	}
}
