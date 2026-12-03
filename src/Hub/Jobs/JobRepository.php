<?php
/**
 * Jobs and their per-destination targets (canonical spec §17.1, data-model §4.13–4.15).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Db\Query;

/**
 * Counters on `svmp_job_targets` are written by the job worker only. Delivery counters are
 * refreshed after each batch from one grouped read of the job's deliveries (`job_site_status`),
 * so they always equal a recount; the dashboard only reads them. A delivery in the media phase
 * has its product on the store already: it counts as synced, and its images separately
 * (`media_pending`, `media_done`, `media_failed`, in images), so images waiting for a retry
 * never hold the product count back.
 */
final class JobRepository {

	public const TYPES = array( 'initial_sync', 'resync', 'reconcile', 'apply_rules' );

	public const ACTIVE = array( 'queued', 'running', 'paused', 'retrying', 'stalled' );

	public const RUNNABLE = array( 'queued', 'running', 'retrying', 'stalled' );

	public const FINAL = array( 'completed', 'completed_with_errors', 'failed', 'cancelled' );

	/** Delivery status → target counter. */
	private const BUCKETS = array(
		'pending'           => 'pending',
		'paused'            => 'pending',
		'awaiting_approval' => 'pending',
		'conflict'          => 'pending',
		'processing'        => 'processing',
		'retry_scheduled'   => 'retrying',
		'held'              => 'retrying',
		'succeeded'         => 'succeeded',
		'skipped_stale'     => 'skipped',
		'excluded'          => 'skipped',
		'needs_admin'       => 'failed_perm',
		'partial'           => 'failed_perm',
		'cancelled'         => 'cancelled',
	);

	public const COUNTERS = array( 'pending', 'processing', 'retrying', 'succeeded', 'skipped', 'failed_perm', 'cancelled', 'media_pending', 'media_done', 'media_failed' );

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 * @param Ulid  $ulid  IDs.
	 */
	public function __construct( private readonly Clock $clock, private readonly Ulid $ulid ) {
	}

	/**
	 * Create a queued job with one target per destination.
	 *
	 * @param string                $type        Type.
	 * @param string                $source      Source store.
	 * @param array<string, string> $targets     Destination => relationship ID.
	 * @param array<string, mixed>  $filter      Product filter.
	 * @param array<string, mixed>  $options     Options (`link_existing`, `dry_run`, …).
	 * @param int                   $user_id     Creator.
	 * @return string `job_` ID.
	 */
	public function create( string $type, string $source, array $targets, array $filter, array $options, int $user_id ): string {
		$id  = $this->ulid->prefixed( 'job' );
		$now = $this->now();
		Formats::insert(
			$this->table( 'jobs' ),
			array(
				'job_id'       => $id,
				'type'         => $type,
				'source_site'  => $source,
				'filter_json'  => (string) wp_json_encode( (object) $filter ),
				'options_json' => (string) wp_json_encode( (object) $options ),
				'state'        => 'queued',
				'phase'        => 'discover',
				'created_by'   => $user_id,
				'created_at'   => $now,
			)
		);
		foreach ( $targets as $site => $relationship ) {
			Formats::insert(
				$this->table( 'job_targets' ),
				array(
					'job_id'          => $id,
					'site_id'         => (string) $site,
					'relationship_id' => (string) $relationship,
					'state'           => 'queued',
					'updated_at'      => $now,
				)
			);
		}
		return $id;
	}

	/**
	 * One job, decoded.
	 *
	 * @param string $job_id `job_` ID.
	 * @return array<string, mixed>|null
	 */
	public function find( string $job_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %s', $this->table( 'jobs' ), $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Jobs by state group, newest first.
	 *
	 * @param string $group `active`, `final` or `all`.
	 * @param int    $limit Max rows.
	 * @return list<array<string, mixed>>
	 */
	public function all( string $group = 'all', int $limit = 50 ): array {
		global $wpdb;
		$states = match ( $group ) {
			'active' => self::ACTIVE,
			'final'  => self::FINAL,
			default  => array_merge( self::ACTIVE, self::FINAL ),
		};
		$in   = Query::in( $states );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE state IN (' . $in . ') ORDER BY id DESC LIMIT %d', array_merge( array( $this->table( 'jobs' ) ), $states, array( max( 1, min( 200, $limit ) ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders from Query::in().
		return array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Targets of a job, decoded.
	 *
	 * @param string $job_id `job_` ID.
	 * @return array<string, array<string, mixed>> Site => target.
	 */
	public function targets( string $job_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE job_id = %s ORDER BY id', $this->table( 'job_targets' ), $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site index.
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$r['skipped_by_reason'] = json_decode( (string) $r['skipped_by_reason'], true ) ?: array();
			$r['checkpoint']        = json_decode( (string) $r['checkpoint'], true ) ?: array();
			foreach ( array_merge( self::COUNTERS, array( 'discovered', 'eligible', 'failed_temp', 'counters_rev' ) ) as $c ) {
				$r[ $c ] = (int) $r[ $c ];
			}
			$out[ (string) $r['site_id'] ] = $r;
		}
		return $out;
	}

	/**
	 * Update a job.
	 *
	 * @param string               $job_id  Job.
	 * @param array<string, mixed> $columns Columns (arrays are JSON-encoded).
	 * @param bool                 $bump    Whether progress readers must see a change.
	 */
	public function update( string $job_id, array $columns, bool $bump = true ): void {
		foreach ( array( 'source_cursor', 'error_summary', 'options_json' ) as $key ) {
			if ( isset( $columns[ $key ] ) && is_array( $columns[ $key ] ) ) {
				$columns[ $key ] = (string) wp_json_encode( $columns[ $key ] );
			}
		}
		Formats::update( $this->table( 'jobs' ), $columns, array( 'job_id' => $job_id ) );
		if ( $bump ) {
			$this->bump( $job_id );
		}
	}

	/**
	 * Update a target.
	 *
	 * @param string               $job_id  Job.
	 * @param string               $site    Destination.
	 * @param array<string, mixed> $columns Columns (arrays are JSON-encoded).
	 */
	public function updateTarget( string $job_id, string $site, array $columns ): void {
		foreach ( array( 'skipped_by_reason', 'checkpoint' ) as $key ) {
			if ( isset( $columns[ $key ] ) && is_array( $columns[ $key ] ) ) {
				$columns[ $key ] = (string) wp_json_encode( (object) $columns[ $key ] );
			}
		}
		$columns['updated_at'] = $this->now();
		Formats::update(
			$this->table( 'job_targets' ),
			$columns,
			array(
				'job_id'  => $job_id,
				'site_id' => $site,
			)
		);
	}

	/**
	 * Take the job's lease (conditional update; data-model §4.13).
	 *
	 * @param string $job_id  Job.
	 * @param string $owner   Worker identity.
	 * @param int    $seconds Lease length.
	 */
	public function lease( string $job_id, string $owner, int $seconds = 120 ): bool {
		global $wpdb;
		$now = $this->now();
		return 1 === (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET lease_owner = %s, lease_until = %s WHERE job_id = %s AND ( lease_until IS NULL OR lease_until < %s OR lease_owner = %s )', $this->table( 'jobs' ), $owner, gmdate( 'Y-m-d H:i:s', $this->clock->now()->getTimestamp() + $seconds ), $job_id, $now, $owner ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Give the lease back.
	 *
	 * @param string $job_id Job.
	 * @param string $owner  Worker identity.
	 */
	public function release( string $job_id, string $owner ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET lease_owner = %s, lease_until = NULL WHERE job_id = %s AND lease_owner = %s', $this->table( 'jobs' ), '', $job_id, $owner ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Job IDs a worker may pick up, oldest first.
	 *
	 * @return list<string>
	 */
	public function runnable(): array {
		global $wpdb;
		$in  = Query::in( self::RUNNABLE );
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT job_id FROM %i WHERE state IN (' . $in . ') ORDER BY id LIMIT 20', array_merge( array( $this->table( 'jobs' ) ), self::RUNNABLE ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders from Query::in().
		return array_map( 'strval', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Refresh the delivery counters of every target from one grouped read (`job_site_status`).
	 *
	 * @param string $job_id Job.
	 * @return bool Whether any counter changed.
	 */
	public function refreshCounters( string $job_id ): bool {
		global $wpdb;
		$rows    = $wpdb->get_results( $wpdb->prepare( 'SELECT site_id, status, phase, COUNT(*) AS n, SUM(media_total) AS images, SUM(media_done) AS copied FROM %i WHERE job_id = %s GROUP BY site_id, status, phase', $wpdb->prefix . 'svmp_deliveries', $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site_status index (worker only).
		$targets = $this->targets( $job_id );
		$counts  = array();
		foreach ( array_keys( $targets ) as $site ) {
			$counts[ $site ] = array_fill_keys( self::COUNTERS, 0 );
		}
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$site = (string) $r['site_id'];
			if ( ! isset( $counts[ $site ] ) ) {
				continue;
			}
			$bucket = self::BUCKETS[ (string) $r['status'] ] ?? 'pending';
			if ( 'media' === $r['phase'] ) {
				// Fields applied: the product is on the store; only its images are open or missing.
				$left                              = max( 0, (int) $r['images'] - (int) $r['copied'] );
				$open                              = in_array( $bucket, array( 'pending', 'processing', 'retrying' ), true );
				$counts[ $site ]['media_done']    += (int) $r['copied'];
				$counts[ $site ]['media_pending'] += $open ? $left : 0;
				$counts[ $site ]['media_failed']  += $open || 'succeeded' === $bucket ? 0 : $left;
				$bucket                            = 'succeeded';
			}
			$counts[ $site ][ $bucket ] += (int) $r['n'];
		}
		$changed = false;
		foreach ( $counts as $site => $c ) {
			$diff = array();
			foreach ( $c as $key => $value ) {
				if ( $targets[ $site ][ $key ] !== $value ) {
					$diff[ $key ] = $value;
				}
			}
			if ( array() !== $diff ) {
				$diff['counters_rev'] = $targets[ $site ]['counters_rev'] + 1;
				$this->updateTarget( $job_id, $site, $diff );
				$changed = true;
			}
		}
		if ( $changed ) {
			$this->update( $job_id, array( 'last_progress_at' => $this->now() ) );
		}
		return $changed;
	}

	/**
	 * Move a job's deliveries between statuses (pause, resume, cancel, restart).
	 *
	 * @param string   $job_id Job.
	 * @param string[] $from   Statuses.
	 * @param string   $to     Status.
	 * @return int Rows changed.
	 */
	public function moveDeliveries( string $job_id, array $from, string $to ): int {
		global $wpdb;
		$now   = $this->now();
		$from  = array_values( $from );
		$in    = Query::in( $from );
		$final = in_array( $to, array( 'cancelled' ), true ) ? 1 : 0;
		$n     = (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, is_final = %d, completed_at = IF(%d = 1, %s, NULL), attempts = IF(%s = %s, 0, attempts), next_attempt_at = NULL, updated_at = %s WHERE job_id = %s AND status IN (' . $in . ')', array_merge( array( $wpdb->prefix . 'svmp_deliveries', $to, $final, $final, $now, $to, 'pending', $now, $job_id ), $from ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders from Query::in().
		if ( $final ) {
			// Events whose deliveries are all final are final too.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i e SET e.deliveries_open = 0, e.state = %s, e.final_at = %s WHERE e.job_id = %s AND e.state = %s AND NOT EXISTS ( SELECT 1 FROM %i d WHERE d.event_id = e.event_id AND d.is_final = 0 )', $wpdb->prefix . 'svmp_events', 'final', $now, $job_id, 'routed', $wpdb->prefix . 'svmp_deliveries' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables.
		}
		return $n;
	}

	/**
	 * Make progress readers (ETag) see a change.
	 *
	 * @param string $job_id Job.
	 */
	public function bump( string $job_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET progress_rev = progress_rev + 1 WHERE job_id = %s', $this->table( 'jobs' ), $job_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Decode a job row.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array<string, mixed>
	 */
	private static function shape( array $row ): array {
		$row['filter']        = json_decode( (string) $row['filter_json'], true ) ?: array();
		$row['options']       = json_decode( (string) $row['options_json'], true ) ?: array();
		$row['cursor']        = json_decode( (string) $row['source_cursor'], true ) ?: array();
		$row['error_summary'] = json_decode( (string) $row['error_summary'], true ) ?: array();
		$row['discovered']    = (int) $row['discovered'];
		$row['progress_rev']  = (int) $row['progress_rev'];
		return $row;
	}

	/**
	 * Now.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Table.
	 *
	 * @param string $name Short name.
	 */
	private function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_' . $name;
	}
}
