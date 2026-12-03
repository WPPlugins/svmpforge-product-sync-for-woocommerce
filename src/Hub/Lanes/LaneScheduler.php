<?php
/**
 * Lane claim: candidates per class, ordering and stock-sequence constraints, grouping into
 * requests (data-model §4.3.1, canonical spec §6.3, §18.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Lanes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads due deliveries of one lane and decides which go out in this tick, grouped into requests.
 * Claiming (the conditional status update) is the caller's job.
 */
final class LaneScheduler {

	/** Priority of each class (canonical §18.3). Media is any delivery in the media phase. */
	public const PRIORITY = array(
		'realtime'  => 0,
		'bulk'      => 5,
		'reconcile' => 9,
	);

	/** Items per media request: downloads are slow, so media batches stay small [P]. */
	public const MEDIA_BATCH = 5;

	/**
	 * Items per apply-batch request (canonical §17.3). A lane batch size above it (the VPS preset's
	 * 50) is sent as several requests.
	 */
	public const MAX_ITEMS = 25;

	public const OPEN = array( 'pending', 'retry_scheduled', 'processing' );

	/**
	 * Due candidates of a lane by class, oldest first.
	 *
	 * @param string $site  Destination.
	 * @param int    $batch Lane batch size.
	 * @param string $now   Now (MySQL datetime).
	 * @return array<string, list<array<string, mixed>>>
	 */
	public function candidates( string $site, int $batch, string $now ): array {
		global $wpdb;
		$window = max( 20, 4 * $batch );
		$table  = $wpdb->prefix . 'svmp_deliveries';
		$out    = array_fill_keys( SlotPlanner::CLASSES, array() );
		// A variation whose parent waits for its retry (or is held) cannot go yet: it is left out
		// here, so a large variable product does not fill the window and stop the whole lane.
		$ready = $wpdb->prepare( "NOT EXISTS (SELECT 1 FROM %i p WHERE p.gpid = d.ordering_gpid AND p.site_id = d.site_id AND p.phase = 'fields' AND ( p.status = 'held' OR ( p.status = 'retry_scheduled' AND p.next_attempt_at > %s ) ))",$table, $now ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		foreach ( self::PRIORITY as $priority ) {
			$pending = $wpdb->get_results( $wpdb->prepare( "SELECT d.* FROM %i d WHERE d.site_id = %s AND d.status = 'pending' AND d.priority = %d AND ( d.ordering_gpid = '' OR d.ordering_gpid = d.gpid OR " . $ready . " ) ORDER BY d.created_at, d.id LIMIT %d",$table, $site, $priority, $window ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, lane_claim index; $ready prepared above.
			$retries = $wpdb->get_results( $wpdb->prepare( "SELECT d.* FROM %i d WHERE d.site_id = %s AND d.status = 'retry_scheduled' AND d.priority = %d AND d.next_attempt_at <= %s AND ( d.ordering_gpid = '' OR d.ordering_gpid = d.gpid OR " . $ready . " ) ORDER BY d.created_at, d.id LIMIT %d",$table, $site, $priority, $now, $window ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, lane_retry index; $ready prepared above.
			$rows    = array_merge( is_array( $pending ) ? $pending : array(), is_array( $retries ) ? $retries : array() );
			usort( $rows, static fn ( array $a, array $b ): int => array( $a['created_at'], (int) $a['id'] ) <=> array( $b['created_at'], (int) $b['id'] ) );
			foreach ( $rows as $row ) {
				$out[ self::classOf( $row ) ][] = $row;
			}
		}
		return $out;
	}

	/**
	 * Class of a delivery row.
	 *
	 * @param array<string, mixed> $row Delivery.
	 */
	public static function classOf( array $row ): string {
		if ( 'media' === ( $row['phase'] ?? 'fields' ) ) {
			return 'media';
		}
		$priority = (int) ( $row['priority'] ?? 0 );
		return $priority >= self::PRIORITY['reconcile'] ? 'reconcile' : ( $priority >= self::PRIORITY['bulk'] ? 'bulk' : 'realtime' );
	}

	/**
	 * Requests waiting per class, for the slot planner.
	 *
	 * @param array<string, list<array<string, mixed>>> $candidates Candidates.
	 * @param int                                       $batch      Batch size.
	 * @return array<string, int>
	 */
	public static function waiting( array $candidates, int $batch ): array {
		$out = array();
		foreach ( $candidates as $class => $rows ) {
			$size          = 'media' === $class ? min( self::MEDIA_BATCH, $batch ) : min( self::MAX_ITEMS, $batch );
			$out[ $class ] = (int) ceil( count( $rows ) / max( 1, $size ) );
		}
		return $out;
	}

	/**
	 * Group candidates into at most `$plan[class]` requests per class.
	 *
	 * - One ordering key (the parent GPID) is never in flight twice: keys with a `processing`
	 *   delivery are skipped, and all of a key's rows in this tick go into the same request, in order.
	 * - A stock row goes out only when every older open `stock_seq` for its target on this lane is
	 *   ahead of it in the same request.
	 *
	 * @param array<string, list<array<string, mixed>>> $candidates Candidates.
	 * @param array<string, int>                        $plan       Requests per class.
	 * @param int                                       $batch      Batch size.
	 * @param string                                    $site       Destination.
	 * @return list<array{class: string, phase: string, rows: list<array<string, mixed>>}>
	 */
	public function group( array $candidates, array $plan, int $batch, string $site ): array {
		$all     = array_merge( ...array_values( $candidates ) );
		$busy    = $this->busyKeys( $site, $all );
		$stock   = $this->openStock( $site, $all );
		$taken   = array();
		$key_of  = array();
		$groups  = array();
		$blocked = $busy;

		foreach ( array( 'realtime', 'media', 'bulk', 'reconcile' ) as $class ) {
			$limit = (int) ( $plan[ $class ] ?? 0 );
			if ( $limit <= 0 ) {
				continue;
			}
			$size  = 'media' === $class ? min( self::MEDIA_BATCH, $batch ) : min( self::MAX_ITEMS, $batch );
			$first = count( $groups );
			foreach ( $candidates[ $class ] ?? array() as $row ) {
				$key = '' !== (string) $row['ordering_gpid'] ? (string) $row['ordering_gpid'] : (string) $row['gpid'];
				if ( isset( $blocked[ $key ] ) ) {
					continue;
				}
				$g = $key_of[ $key ] ?? null;
				if ( null !== $g && $groups[ $g ]['class'] !== $class ) {
					// A key already goes out in another class this tick: the rest waits for the next tick.
					$blocked[ $key ] = true;
					continue;
				}
				if ( null === $g ) {
					$last = count( $groups ) - 1;
					if ( $last >= $first && count( $groups[ $last ]['rows'] ) < $size ) {
						$g = $last;
					} elseif ( count( $groups ) - $first < $limit ) {
						$groups[] = array(
							'class' => $class,
							'phase' => 'media' === $class ? 'media' : 'fields',
							'rows'  => array(),
						);
						$g        = count( $groups ) - 1;
					} else {
						continue;
					}
				}
				if ( count( $groups[ $g ]['rows'] ) >= $size || ! $this->stockReady( $row, $stock, $taken ) ) {
					$blocked[ $key ] = true;
					continue;
				}
				$groups[ $g ]['rows'][]    = $row;
				$key_of[ $key ]            = $g;
				$taken[ (int) $row['id'] ] = true;
			}
		}
		return array_values( array_filter( $groups, static fn ( array $g ): bool => array() !== $g['rows'] ) );
	}

	/**
	 * Ordering keys with a delivery in flight on this lane.
	 *
	 * @param string                     $site Destination.
	 * @param list<array<string, mixed>> $rows Candidates.
	 * @return array<string, true>
	 */
	private function busyKeys( string $site, array $rows ): array {
		$keys = array();
		foreach ( $rows as $row ) {
			if ( '' !== (string) $row['ordering_gpid'] ) {
				$keys[ (string) $row['ordering_gpid'] ] = true;
			}
		}
		if ( array() === $keys ) {
			return array();
		}
		global $wpdb;
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$busy = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ordering_gpid FROM %i WHERE site_id = %s AND status = 'processing' AND ordering_gpid IN (" . $in . ")",array_merge( array( $wpdb->prefix . 'svmp_deliveries' ), array_merge( array( $site ), array_keys( $keys ) ) )) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table, ordering index; placeholders built above.
		return array_fill_keys( array_map( 'strval', (array) $busy ), true );
	}

	/**
	 * Open stock sequences per target on this lane, up to the newest candidate.
	 *
	 * @param string                     $site Destination.
	 * @param list<array<string, mixed>> $rows Candidates.
	 * @return array<string, list<array{id: int, seq: int}>>
	 */
	private function openStock( string $site, array $rows ): array {
		$max = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['stock_seq'] > 0 ) {
				$max[ (string) $row['stock_target'] ] = max( $max[ (string) $row['stock_target'] ] ?? 0, (int) $row['stock_seq'] );
			}
		}
		$out = array();
		global $wpdb;
		foreach ( $max as $target => $seq ) {
			$open = $wpdb->get_results( $wpdb->prepare( "SELECT id, stock_seq FROM %i WHERE gpid = %s AND site_id = %s AND stock_seq > 0 AND stock_seq <= %d AND status IN ('pending','retry_scheduled','processing') ORDER BY stock_seq",$wpdb->prefix . 'svmp_deliveries', $target, $site, $seq ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_site index.
			foreach ( is_array( $open ) ? $open : array() as $o ) {
				$out[ $target ][] = array(
					'id'  => (int) $o['id'],
					'seq' => (int) $o['stock_seq'],
				);
			}
		}
		return $out;
	}

	/**
	 * Whether every older open sequence of this row's target is already in this tick.
	 *
	 * @param array<string, mixed>                          $row   Candidate.
	 * @param array<string, list<array{id: int, seq: int}>> $stock Open sequences.
	 * @param array<int, true>                              $taken Rows already grouped.
	 */
	private function stockReady( array $row, array $stock, array $taken ): bool {
		$seq = (int) $row['stock_seq'];
		if ( $seq <= 0 ) {
			return true;
		}
		foreach ( $stock[ (string) $row['stock_target'] ] ?? array() as $open ) {
			if ( $open['seq'] < $seq && ! isset( $taken[ $open['id'] ] ) ) {
				return false;
			}
		}
		return true;
	}
}
