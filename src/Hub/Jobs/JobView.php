<?php
/**
 * API shapes of jobs (api-specification §7.9).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\Lanes\Preset;
use Svmpforge\ProductSync\Hub\ProductState\ProductNames;
use Svmpforge\ProductSync\Hub\Registry\SiteNames;

/**
 * Built from `svmp_jobs`, `svmp_job_targets` and `svmp_job_samples` (indexed reads), plus the
 * job's history from the audit log and the destinations' lanes for the detail page.
 */
final class JobView {

	/**
	 * Site names, loaded once per view.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $names = null;

	/**
	 * Lanes by site, loaded once per view.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $lanes = null;

	/**
	 * Constructor.
	 *
	 * @param JobRepository $jobs Jobs.
	 */
	public function __construct( private readonly JobRepository $jobs ) {
	}

	/**
	 * Compact progress of a job (list and progress endpoints).
	 *
	 * @param array<string, mixed> $job          Job.
	 * @param bool                 $with_samples Whether to add the last 60 samples.
	 * @return array<string, mixed>
	 */
	public function progress( array $job, bool $with_samples = false ): array {
		$targets = $this->jobs->targets( (string) $job['job_id'] );
		$totals  = JobProgress::totals( $targets );
		$samples = $this->samples( (string) $job['job_id'] );
		$rate    = JobProgress::rate( $samples );
		if ( null === $rate['rate'] && in_array( $job['state'], array( 'running', 'retrying' ), true ) && ! empty( $job['started_at'] ) ) {
			// Until two minute samples exist: the average since the start, not "0 per minute".
			$rate['rate'] = JobProgress::average( $totals['succeeded'] + $totals['skipped'], time() - (int) strtotime( $job['started_at'] . ' UTC' ) );
		}
		$eta    = in_array( $job['state'], array( 'running', 'retrying' ), true ) ? JobProgress::eta( $totals, $samples ) : array(
			'eta_s'     => null,
			'eta_state' => in_array( $job['state'], JobRepository::FINAL, true ) ? 'done' : 'calculating',
		);
		$names  = $this->names();
		$source = (string) $job['source_site'];
		$out    = array(
			'job_id'           => (string) $job['job_id'],
			'number'           => (int) ( $job['id'] ?? 0 ),
			'type'             => (string) $job['type'],
			'source_site'      => $source,
			'source_name'      => $names[ $source ] ?? $source,
			'state'            => (string) $job['state'],
			'phase'            => (string) $job['phase'],
			'pause_reason'     => '' === (string) $job['pause_reason'] ? null : (string) $job['pause_reason'],
			'dry_run'          => ! empty( $job['options']['dry_run'] ),
			'discovered'       => (int) $job['discovered'],
			'totals'           => $totals,
			'percent'          => JobProgress::percent( $totals ),
			'rate_per_min'     => $rate['rate'],
			'targets'          => array(),
			'created_at'       => self::iso( $job['created_at'] ?? null ),
			'started_at'       => self::iso( $job['started_at'] ?? null ),
			'finished_at'      => self::iso( $job['finished_at'] ?? null ),
			'start_after'      => isset( $job['options']['start_after'] ) ? (string) $job['options']['start_after'] : null,
			'created_by'       => (int) ( $job['created_by'] ?? 0 ),
			'created_by_name'  => self::userName( (int) ( $job['created_by'] ?? 0 ) ),
			'error'            => array() === (array) ( $job['error_summary'] ?? array() ) ? null : $job['error_summary'],
			'note'             => in_array( $job['state'], array( 'paused', 'cancelled' ), true ) ? $this->note( (string) $job['job_id'], (string) $job['state'] ) : null,
			'last_progress_at' => self::iso( $job['last_progress_at'] ),
			'progress_rev'     => (int) $job['progress_rev'],
		) + $eta;
		if ( 'stalled' === $job['state'] ) {
			$out['stall_reason'] = 'background_runner_not_running';
		}
		$slowed = array();
		foreach ( $targets as $site => $t ) {
			$lane = $this->lane( (string) $site );
			if ( ! empty( $lane['slowed'] ) && in_array( $job['state'], array( 'running', 'retrying' ), true ) ) {
				$slowed[] = $names[ (string) $site ] ?? (string) $site;
			}
			$out['targets'][] = array(
				'site_id'     => (string) $site,
				'name'        => $names[ (string) $site ] ?? (string) $site,
				'state'       => (string) $t['state'],
				'percent'     => JobProgress::percent( $t ),
				'eligible'    => (int) $t['eligible'],
				'succeeded'   => (int) $t['succeeded'],
				'failed_perm' => (int) $t['failed_perm'],
				'retrying'    => (int) $t['retrying'],
			);
		}
		$out['slowed'] = $slowed;
		if ( $with_samples ) {
			$out['samples'] = array_map(
				static fn ( array $s ): array => array(
					't'          => gmdate( 'Y-m-d\TH:i:s\Z', $s['t'] ),
					'succeeded'  => $s['succeeded'],
					'failed'     => $s['failed'],
					'processing' => $s['processing'],
				),
				array_slice( $samples, -60 )
			);
		}
		return $out;
	}

	/**
	 * Full detail of a job.
	 *
	 * @param array<string, mixed> $job Job.
	 * @return array<string, mixed>
	 */
	public function detail( array $job ): array {
		global $wpdb;
		$out            = $this->progress( $job, true );
		$out['filter']  = (object) $job['filter'];
		$out['options'] = (object) array_diff_key( (array) $job['options'], array( 'plan' => true ) );
		$out['targets'] = array();
		$names          = $this->names();
		$rels           = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT r.relationship_id, r.mode, r.incoming_fields, r.status FROM %i r JOIN %i t ON t.relationship_id = r.relationship_id WHERE t.job_id = %s",$wpdb->prefix . 'svmp_relationships',$wpdb->prefix . 'svmp_job_targets', $job['job_id'] ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables, job_site index.
			$rels[ (string) $r['relationship_id'] ] = $r;
		}
		foreach ( $this->jobs->targets( (string) $job['job_id'] ) as $site => $t ) {
			$cp       = (array) $t['checkpoint'];
			$rel      = $rels[ (string) $t['relationship_id'] ] ?? array();
			$incoming = json_decode( (string) ( $rel['incoming_fields'] ?? '' ), true );
			$samples  = array_values( (array) ( $cp['samples'] ?? array() ) );
			$target   = array(
				'site_id'           => (string) $site,
				'name'              => $names[ (string) $site ] ?? (string) $site,
				'relationship_id'   => (string) $t['relationship_id'],
				'mode'              => (string) ( $rel['mode'] ?? 'one_way' ),
				'incoming_fields'   => is_array( $incoming ) ? array_values( $incoming ) : array(),
				'relationship'      => (string) ( $rel['status'] ?? '' ),
				'state'             => (string) $t['state'],
				'percent'           => JobProgress::percent( $t ),
				'discovered'        => (int) $t['discovered'],
				'skipped_by_reason' => (object) $t['skipped_by_reason'],
				'linked'            => (int) ( $cp['link']['linked'] ?? 0 ),
				'needs_review'      => (int) ( $cp['link']['needs_review'] ?? 0 ),
				'review'            => array_values( (array) ( $cp['link']['review'] ?? array() ) ),
				'verify'            => isset( $cp['verify'] ) ? array_diff_key( (array) $cp['verify'], array( 'cursor' => true ) ) : null,
				'rate_per_min'      => self::targetRate( $samples ),
				'throughput'        => self::perMinute( $samples ),
				'lane'              => $this->lane( (string) $site ),
			);
			foreach ( JobProgress::TOTALS as $key ) {
				$target[ $key ] = (int) $t[ $key ];
			}
			if ( ! empty( $job['options']['dry_run'] ) ) {
				$would_link        = (int) ( $cp['link']['would_link'] ?? 0 );
				$target['dry_run'] = array(
					'would_create'    => max( 0, (int) ( $cp['dry']['new'] ?? 0 ) - $would_link ),
					'would_link'      => $would_link,
					'would_overwrite' => (int) ( $cp['dry']['existing'] ?? 0 ) + $would_link,
					'existing_copies' => (int) ( $cp['dry']['existing'] ?? 0 ),
					'needs_review'    => (int) ( $cp['link']['needs_review'] ?? 0 ),
					'skipped'         => (object) $t['skipped_by_reason'],
					'link_list'       => array_values( (array) ( $cp['link']['would_link_list'] ?? array() ) ),
				);
			}
			$out['targets'][] = $target;
		}
		$cursor               = (array) $job['cursor'];
		$out['position']      = isset( $cursor['c'] ) && is_numeric( $cursor['c'] ) ? (int) $cursor['c'] : null;
		$out['lease']         = array(
			'owner' => '' === (string) ( $job['lease_owner'] ?? '' ) ? null : (string) $job['lease_owner'],
			'until' => self::iso( $job['lease_until'] ?? null ),
		);
		$out['error_summary'] = array() === $job['error_summary'] ? null : $job['error_summary'];
		$out['history']       = $this->history( (string) $job['job_id'] );
		$out['recent_errors'] = $this->recentErrors( (string) $job['job_id'] );
		$out['open_errors']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %s AND status IN ('needs_admin','partial','retry_scheduled','held')",$wpdb->prefix . 'svmp_deliveries', $job['job_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site_status index.
		$out['next_retry_at'] = self::iso( $wpdb->get_var( $wpdb->prepare( "SELECT MIN(next_attempt_at) FROM %i WHERE job_id = %s AND status = 'retry_scheduled'",$wpdb->prefix . 'svmp_deliveries', $job['job_id'] ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site_status index.
		// Items queued or being sent now, fields or images: none means the job only waits for retries.
		$out['sending'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE job_id = %s AND status IN ('pending','processing')",$wpdb->prefix . 'svmp_deliveries', $job['job_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site_status index.
		return $out;
	}

	/**
	 * Samples, oldest first.
	 *
	 * @param string $job_id Job.
	 * @return list<array{t: int, succeeded: int, failed: int, processing: int}>
	 */
	public function samples( string $job_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT sampled_at, succeeded, failed, processing FROM %i WHERE job_id = %s ORDER BY sampled_at DESC LIMIT 60",$wpdb->prefix . 'svmp_job_samples', $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_minute index.
		$out  = array();
		foreach ( array_reverse( is_array( $rows ) ? $rows : array() ) as $r ) {
			$out[] = array(
				't'          => (int) strtotime( $r['sampled_at'] . ' UTC' ),
				'succeeded'  => (int) $r['succeeded'],
				'failed'     => (int) $r['failed'],
				'processing' => (int) $r['processing'],
			);
		}
		return $out;
	}

	/**
	 * The job's history: admin actions and the steps the worker reached, oldest first. The latest
	 * 500 entries are read, so the newest steps are always there; watchdog notices in a row (an
	 * earlier version wrote one a minute) show once, with how often and until when.
	 *
	 * @param string $job_id Job.
	 * @return list<array<string, mixed>>
	 */
	public function history( string $job_id ): array {
		global $wpdb;
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT a.occurred_at, a.action, a.user_id, a.context, u.display_name FROM %i a LEFT JOIN %i u ON u.ID = a.user_id WHERE a.object_type = 'job' AND a.object_id = %s ORDER BY a.id DESC LIMIT 500",$wpdb->prefix . 'svmp_audit_log',$wpdb->users, $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, object index.
		$out  = array();
		foreach ( array_reverse( $rows ) as $r ) {
			$context = json_decode( (string) $r['context'], true );
			$context = is_array( $context ) ? $context : array();
			$system  = 'system' === ( $context['actor'] ?? '' );
			unset( $context['actor'] );
			$last = end( $out );
			if ( $system && 'job.stalled' === $r['action'] && is_array( $last ) && 'job.stalled' === $last['action'] ) {
				$out[ array_key_last( $out ) ]['repeats'] = (int) ( $last['repeats'] ?? 1 ) + 1;
				$out[ array_key_last( $out ) ]['last_at'] = self::iso( $r['occurred_at'] );
				continue;
			}
			$out[] = array(
				'action'  => (string) $r['action'],
				'at'      => self::iso( $r['occurred_at'] ),
				'user'    => $system ? null : ( '' !== (string) $r['display_name'] ? (string) $r['display_name'] : null ),
				'details' => (object) $context,
			);
		}
		return array_slice( $out, -200 );
	}

	/**
	 * Latest failed or retrying items of the job (an item that succeeded on a later try keeps its
	 * last error, but is not listed: it is no problem any more).
	 *
	 * @param string $job_id Job.
	 * @return list<array<string, mixed>>
	 */
	private function recentErrors( string $job_id ): array {
		global $wpdb;
		$rows  = (array) $wpdb->get_results( $wpdb->prepare( "SELECT delivery_id, site_id, gpid, status, attempts, max_attempts, next_attempt_at, last_error_code, last_error_message, last_http_status, updated_at FROM %i WHERE job_id = %s AND last_error_code <> '' AND status NOT IN ('succeeded','skipped_stale','excluded','cancelled') ORDER BY updated_at DESC, id DESC LIMIT 5",$wpdb->prefix . 'svmp_deliveries', $job_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, job_site_status index.
		$names = $this->names();
		$info  = ProductNames::lookup( array_map( static fn ( array $r ): string => (string) $r['gpid'], $rows ) );
		$out   = array();
		foreach ( $rows as $r ) {
			$gpid  = (string) $r['gpid'];
			$out[] = array(
				'delivery_id'  => (string) $r['delivery_id'],
				'site_id'      => (string) $r['site_id'],
				'site_name'    => $names[ (string) $r['site_id'] ] ?? (string) $r['site_id'],
				'gpid'         => $gpid,
				'product'      => (string) ( $info[ $gpid ]['name'] ?? '' ),
				'sku'          => (string) ( $info[ $gpid ]['sku'] ?? '' ),
				'status'       => (string) $r['status'],
				'attempts'     => (int) $r['attempts'],
				'max_attempts' => (int) $r['max_attempts'],
				'next_at'      => self::iso( $r['next_attempt_at'] ),
				'error_code'   => (string) $r['last_error_code'],
				'message'      => (string) $r['last_error_message'],
				'http'         => (int) $r['last_http_status'],
				'at'           => self::iso( $r['updated_at'] ),
			);
		}
		return $out;
	}

	/**
	 * The admin's note on the latest pause or cancel, with who and when.
	 *
	 * @param string $job_id Job.
	 * @param string $state  `paused` or `cancelled`.
	 * @return array{note: string, user: string|null, at: string|null}|null
	 */
	private function note( string $job_id, string $state ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT a.occurred_at, a.context, u.display_name FROM %i a LEFT JOIN %i u ON u.ID = a.user_id WHERE a.object_type = 'job' AND a.object_id = %s AND a.action = %s ORDER BY a.id DESC LIMIT 1",$wpdb->prefix . 'svmp_audit_log',$wpdb->users, $job_id, 'job.' . $state ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, object index.
		if ( ! is_array( $row ) ) {
			return null;
		}
		$context = json_decode( (string) $row['context'], true );
		return array(
			'note' => is_array( $context ) ? (string) ( $context['note'] ?? '' ) : '',
			'user' => '' !== (string) $row['display_name'] ? (string) $row['display_name'] : null,
			'at'   => self::iso( $row['occurred_at'] ),
		);
	}

	/**
	 * A destination's lane: capacity now, its preset's capacity, and whether it is slowed down.
	 *
	 * @param string $site Site.
	 * @return array<string, mixed>
	 */
	private function lane( string $site ): array {
		if ( null === $this->lanes ) {
			global $wpdb;
			$this->lanes = array();
			foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, state, hold_reason, preset, concurrency, max_concurrency, batch_size, max_batch, rpm_limit, latency_p95_ms, error_rate, backoff_until, last_load_hint, updated_at FROM %i",$wpdb->prefix . 'svmp_lanes'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table; one row per website.
				$this->lanes[ (string) $row['site_id'] ] = $row;
			}
		}
		$row = $this->lanes[ $site ] ?? null;
		if ( null === $row ) {
			return array( 'state' => 'open' );
		}
		$preset  = Preset::valid( (string) $row['preset'] ) && 'custom' !== $row['preset'] ? Preset::values( (string) $row['preset'] ) : null;
		$full_c  = null === $preset ? (int) $row['max_concurrency'] : (int) $preset['concurrency'];
		$full_b  = null === $preset ? (int) $row['max_batch'] : (int) $preset['batch_size'];
		$backoff = ! empty( $row['backoff_until'] ) && strtotime( $row['backoff_until'] . ' UTC' ) > time();
		return array(
			'state'            => (string) $row['state'],
			'hold_reason'      => (string) $row['hold_reason'],
			'preset'           => (string) $row['preset'],
			'concurrency'      => (int) $row['concurrency'],
			'batch_size'       => (int) $row['batch_size'],
			'full_concurrency' => $full_c,
			'full_batch'       => $full_b,
			'rpm_limit'        => (int) $row['rpm_limit'],
			'latency_p95_ms'   => (int) $row['latency_p95_ms'],
			'error_rate'       => (float) $row['error_rate'],
			'load_hint'        => (string) $row['last_load_hint'],
			'backoff_until'    => $backoff ? self::iso( $row['backoff_until'] ) : null,
			'slowed'           => $backoff || (int) $row['concurrency'] < $full_c || (int) $row['batch_size'] < $full_b,
			'changed_at'       => self::iso( $row['updated_at'] ),
		);
	}

	/**
	 * Items per minute over the last five minute samples of one destination.
	 *
	 * @param list<array{0: int, 1: int}> $samples Minute, cumulative done.
	 */
	private static function targetRate( array $samples ): ?float {
		$last = array_slice( $samples, -6 );
		if ( count( $last ) < 2 ) {
			return null;
		}
		$first   = $last[0];
		$end     = end( $last );
		$minutes = max( 1, ( (int) $end[0] - (int) $first[0] ) / 60 );
		return round( max( 0, (int) $end[1] - (int) $first[1] ) / $minutes, 1 );
	}

	/**
	 * Items done in each minute (the throughput chart), oldest first.
	 *
	 * @param list<array{0: int, 1: int}> $samples Minute, cumulative done.
	 * @return list<array{t: string, n: int}>
	 */
	private static function perMinute( array $samples ): array {
		$out = array();
		$n   = count( $samples );
		for ( $i = 1; $i < $n; $i++ ) {
			$out[] = array(
				't' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $samples[ $i ][0] ),
				'n' => max( 0, (int) $samples[ $i ][1] - (int) $samples[ $i - 1 ][1] ),
			);
		}
		return $out;
	}

	/**
	 * Site names (cached for this view).
	 *
	 * @return array<string, string>
	 */
	private function names(): array {
		if ( null === $this->names ) {
			$this->names = SiteNames::all();
		}
		return $this->names;
	}

	/**
	 * A user's display name.
	 *
	 * @param int $user_id User.
	 */
	private static function userName( int $user_id ): ?string {
		if ( $user_id <= 0 ) {
			return null;
		}
		$user = get_userdata( $user_id );
		return $user instanceof \WP_User ? (string) $user->display_name : null;
	}

	/**
	 * MySQL UTC to ISO 8601.
	 *
	 * @param mixed $value Datetime or null.
	 */
	private static function iso( $value ): ?string {
		return empty( $value ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $value . ' UTC' ) );
	}
}
