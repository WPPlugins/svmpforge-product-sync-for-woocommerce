<?php
/**
 * What the Reconciliation screen shows: per store what should be there and what differs.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Hub\Registry\SiteNames;

/**
 * Reads the copy map (`missing`, drift, applied version against the canonical version), the stock
 * mismatches and runs the Reconciler recorded, and open deliveries blocked by an unlinked product
 * with the same SKU. Checks never change products; repairs go through the Reconciler.
 */
final class ReconcileView {

	public const VIEWS = array( 'missing', 'outdated', 'drift', 'stock', 'lookalike' );

	/** Most findings listed per kind. */
	private const LIST_MAX = 1000;

	private const OPEN = "'pending','processing','retry_scheduled','held','paused'";

	/**
	 * Summary, stores and one page of findings.
	 *
	 * @param string $view     `all` or one of VIEWS.
	 * @param string $site     Store ('' for all).
	 * @param int    $page     Page (1-based).
	 * @param int    $per_page Items per page.
	 * @return array<string, mixed>
	 */
	public function page( string $view, string $site, int $page, int $per_page ): array {
		$names   = SiteNames::all();
		$stores  = $this->stores( $names );
		$ignored = (array) get_option( Reconciler::IGNORED_OPTION, array() );
		$items   = array();
		$counts  = array_fill_keys( self::VIEWS, 0 );
		foreach ( self::VIEWS as $kind ) {
			$found           = $this->findings( $kind, $site, $names, $ignored, $stores );
			$counts[ $kind ] = count( $found );
			if ( 'all' === $view || $kind === $view ) {
				$items = array_merge( $items, $found );
			}
		}
		$counts['all'] = array_sum( $counts );
		$total         = count( $items );
		$pages         = max( 1, (int) ceil( $total / $per_page ) );
		$page          = max( 1, min( $pages, $page ) );

		$expected = array_sum( array_column( $stores, 'expected' ) );
		$current  = array_sum( array_column( $stores, 'current' ) );
		$runs     = array_filter( array_column( $stores, 'run' ) );
		return array(
			'summary'  => array(
				'checked'   => $expected,
				'stores'    => count( $stores ),
				'match'     => $current,
				'match_pct' => $expected > 0 ? round( 100 * $current / $expected, 1 ) : null,
				'missing'   => array_sum( array_column( $stores, 'missing' ) ),
				'outdated'  => array_sum( array_column( $stores, 'outdated' ) ),
				'drift'     => array_sum( array_column( $stores, 'drift' ) ),
				'stock'     => array_sum( array_column( $stores, 'stock' ) ),
				'lookalike' => array_sum( array_column( $stores, 'lookalike' ) ),
			),
			'stores'   => $stores,
			'last_run' => array() === $runs ? null : array(
				'started_at'  => min( array_column( $runs, 'started_at' ) ),
				'finished_at' => in_array( null, array_column( $runs, 'finished_at' ), true ) ? null : max( array_column( $runs, 'finished_at' ) ),
				'running'     => in_array( 'running', array_column( $runs, 'state' ), true ),
			),
			'counts'   => $counts,
			'items'    => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
			'total'    => $total,
			'page'     => $page,
			'pages'    => $pages,
		);
	}

	/**
	 * One row per store that receives copies or was checked.
	 *
	 * @param array<string, string> $names Site names.
	 * @return list<array<string, mixed>>
	 */
	private function stores( array $names ): array {
		global $wpdb;
		$p     = $wpdb->prefix;
		$sites = (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, status, circuit_state FROM %i WHERE status IN ('active','offline','paused','pending')",$p . 'svmp_sites'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, one row per site.
		$lanes = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, state, hold_reason FROM %i",$p . 'svmp_lanes'), ARRAY_A ) as $l ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, one row per site.
			$lanes[ (string) $l['site_id'] ] = $l;
		}
		$by = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT m.site_id, COUNT(*) expected, SUM(m.copy_state = 'missing') missing, SUM(m.drift = 1 AND m.copy_state <> 'missing') drift, SUM(m.copy_state <> 'missing' AND m.drift = 0 AND s.version IS NOT NULL AND m.applied_version < s.version) outdated FROM %i m LEFT JOIN %i s ON s.gpid = m.gpid WHERE m.role = 'copy' AND m.kind = 'product' AND m.copy_state <> 'detached' GROUP BY m.site_id",$p . 'svmp_map',$p . 'svmp_product_state'), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables, site_state index.
			$by[ (string) $r['site_id'] ] = $r;
		}
		$look = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, COUNT(*) n FROM %i WHERE last_error_code = %s AND status IN ('needs_admin','retry_scheduled','held') GROUP BY site_id",$p . 'svmp_deliveries', ErrorCode::SkuExists->value ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, status index.
			$look[ (string) $r['site_id'] ] = (int) $r['n'];
		}
		$stock  = Reconciler::stockFindings();
		$runs   = Reconciler::runs();
		$hidden = $this->hidden();
		$out    = array();
		foreach ( $sites as $s ) {
			$id   = (string) $s['site_id'];
			$r    = $by[ $id ] ?? array();
			$lane = $lanes[ $id ] ?? array();
			if ( array() === $r && ! isset( $runs[ $id ] ) ) {
				continue;
			}
			$expected = (int) ( $r['expected'] ?? 0 );
			$missing  = max( 0, (int) ( $r['missing'] ?? 0 ) - ( $hidden[ $id ]['missing'] ?? 0 ) );
			$issues   = $missing + (int) ( $r['drift'] ?? 0 ) + (int) ( $r['outdated'] ?? 0 );
			$skip     = null;
			if ( 'held' === ( $lane['state'] ?? '' ) && 'auth' === ( $lane['hold_reason'] ?? '' ) ) {
				$skip = 'auth';
			} elseif ( 'offline' === $s['status'] || 'open' === $s['circuit_state'] ) {
				$skip = 'offline';
			} elseif ( 'paused' === ( $lane['state'] ?? '' ) ) {
				$skip = 'paused';
			}
			$out[] = array(
				'site_id'   => $id,
				'name'      => $names[ $id ] ?? $id,
				'expected'  => $expected,
				'current'   => max( 0, $expected - $issues ),
				'missing'   => $missing,
				'outdated'  => (int) ( $r['outdated'] ?? 0 ),
				'drift'     => (int) ( $r['drift'] ?? 0 ),
				'stock'     => count( (array) ( $stock[ $id ] ?? array() ) ),
				'lookalike' => max( 0, ( $look[ $id ] ?? 0 ) - ( $hidden[ $id ]['lookalike'] ?? 0 ) ),
				'run'       => $runs[ $id ] ?? null,
				'skipped'   => $skip,
			);
		}
		usort( $out, static fn ( array $a, array $b ): int => strcasecmp( (string) $a['name'], (string) $b['name'] ) );
		return $out;
	}

	/**
	 * Ignored findings still in force, per store and kind (they leave the counts too).
	 *
	 * @return array<string, array<string, int>>
	 */
	private function hidden(): array {
		$ignored = (array) get_option( Reconciler::IGNORED_OPTION, array() );
		$gids    = array();
		foreach ( array_keys( $ignored ) as $key ) {
			$parts = explode( '|', (string) $key, 3 );
			if ( 3 === count( $parts ) && in_array( $parts[0], array( 'missing', 'lookalike' ), true ) ) {
				$gids[] = $parts[2];
			}
		}
		$versions = array_map( static fn ( array $t ): int => (int) $t['version'], $this->titles( $gids ) );
		$out      = array();
		foreach ( $ignored as $key => $version ) {
			$parts = explode( '|', (string) $key, 3 );
			if ( 3 !== count( $parts ) || ! in_array( $parts[0], array( 'missing', 'lookalike' ), true ) ) {
				continue;
			}
			if ( (int) $version >= ( $versions[ $parts[2] ] ?? PHP_INT_MAX ) ) {
				$out[ $parts[1] ][ $parts[0] ] = ( $out[ $parts[1] ][ $parts[0] ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * Findings of one kind, newest first.
	 *
	 * @param string                     $kind    Kind.
	 * @param string                     $site    Store ('' for all).
	 * @param array<string, string>      $names   Site names.
	 * @param array<string, int>         $ignored Ignored findings.
	 * @param list<array<string, mixed>> $stores  Store rows (for the skip reason).
	 * @return list<array<string, mixed>>
	 */
	private function findings( string $kind, string $site, array $names, array $ignored, array $stores ): array {
		global $wpdb;
		$p     = $wpdb->prefix;
		$skip  = array_column( $stores, 'skipped', 'site_id' );
		$where = '' === $site ? '' : $wpdb->prepare( ' AND m.site_id = %s', $site );
		$rows  = array();
		$out   = array();
		switch ( $kind ) {
			case 'missing':
				$rows = (array) $wpdb->get_results($wpdb->prepare( "SELECT m.gpid, m.site_id, m.local_id, m.applied_version, s.version, s.title, s.sku FROM %i m LEFT JOIN %i s ON s.gpid = m.gpid WHERE m.role = 'copy' AND m.kind = 'product' AND m.copy_state = 'missing'" . $where . " ORDER BY m.updated_at DESC LIMIT " . self::LIST_MAX,$p . 'svmp_map',$p . 'svmp_product_state'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables, site_state index; clause prepared above.
				foreach ( $rows as $r ) {
					if ( Reconciler::isIgnored( $ignored, 'missing', (string) $r['site_id'], (string) $r['gpid'], (int) $r['version'] ) ) {
						continue;
					}
					$blocked = 'auth' === ( $skip[ (string) $r['site_id'] ] ?? null );
					$out[]   = $this->item( 'missing', $r, $names ) + array(
						'expected' => array( 'version' => (int) $r['version'] ),
						'actual'   => array(
							'found'   => false,
							'blocked' => $blocked,
						),
						'fix'      => $blocked ? 'reconnect' : 'send',
					);
				}
				break;

			case 'outdated':
				$rows = (array) $wpdb->get_results($wpdb->prepare( "SELECT m.gpid, m.site_id, m.local_id, m.applied_version, s.version, s.title, s.sku FROM %i m JOIN %i s ON s.gpid = m.gpid WHERE m.role = 'copy' AND m.kind = 'product' AND m.copy_state NOT IN ('missing','detached') AND m.drift = 0 AND m.applied_version < s.version" . $where . " ORDER BY m.updated_at DESC LIMIT " . self::LIST_MAX,$p . 'svmp_map',$p . 'svmp_product_state'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; clause prepared above.
				$open = $this->open( $rows );
				foreach ( $rows as $r ) {
					$queued = $open[ $r['gpid'] . '|' . $r['site_id'] ] ?? null;
					$out[]  = $this->item( 'outdated', $r, $names ) + array(
						'expected' => array( 'version' => (int) $r['version'] ),
						'actual'   => array(
							'version' => (int) $r['applied_version'],
							'queued'  => $queued,
						),
						'fix'      => null === $queued ? 'send' : 'none',
					);
				}
				break;

			case 'drift':
				$rows = (array) $wpdb->get_results($wpdb->prepare( "SELECT m.gpid, m.site_id, m.local_id, m.applied_version, m.drift_fields, s.version, s.title, s.sku FROM %i m LEFT JOIN %i s ON s.gpid = m.gpid WHERE m.role = 'copy' AND m.drift = 1 AND m.copy_state <> 'missing'" . $where . " ORDER BY m.updated_at DESC LIMIT " . self::LIST_MAX,$p . 'svmp_map',$p . 'svmp_product_state'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin tables; clause prepared above.
				foreach ( $rows as $r ) {
					$fields = json_decode( (string) $r['drift_fields'], true );
					$out[]  = $this->item( 'drift', $r, $names ) + array(
						'expected' => array( 'fields' => is_array( $fields ) ? array_values( $fields ) : array() ),
						'actual'   => array( 'fields' => is_array( $fields ) ? array_values( $fields ) : array() ),
						'fix'      => 'send',
					);
				}
				break;

			case 'stock':
				$found = Reconciler::stockFindings();
				$gids  = array();
				foreach ( $found as $sid => $list ) {
					if ( '' !== $site && $sid !== $site ) {
						continue;
					}
					foreach ( array_keys( (array) $list ) as $gid ) {
						$gids[] = (string) $gid;
					}
				}
				$titles = $this->titles( $gids );
				foreach ( $found as $sid => $list ) {
					if ( '' !== $site && $sid !== $site ) {
						continue;
					}
					foreach ( (array) $list as $gid => $f ) {
						$t = $titles[ $gid ] ?? array();
						if ( Reconciler::isIgnored( $ignored, 'stock', (string) $sid, (string) $gid, (int) ( $t['version'] ?? 0 ) ) ) {
							continue;
						}
						$out[] = $this->item(
							'stock',
							array(
								'gpid'    => (string) $gid,
								'site_id' => (string) $sid,
								'title'   => $t['title'] ?? '',
								'sku'     => $t['sku'] ?? '',
							),
							$names
						) + array(
							'expected' => array( 'stock' => (int) $f['expected'] ),
							'actual'   => array(
								'stock' => (int) $f['actual'],
								'at'    => (string) $f['at'],
							),
							'fix'      => empty( $f['queued'] ) ? 'send' : 'none',
						);
					}
				}
				break;

			case 'lookalike':
				$filter = 1 === preg_match( '/^site_[a-z2-7]{8}$/', $site ) ? 1 : 0;
				$rows   = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT d.delivery_id, d.gpid, d.site_id, d.last_error_message, s.version, s.title, s.sku, s.source_site, src.local_id source_id FROM %i d LEFT JOIN %i s ON s.gpid = d.gpid LEFT JOIN %i src ON src.gpid = d.gpid AND src.role = %s WHERE d.last_error_code = %s AND d.status IN (%s,%s,%s) AND (%d = 0 OR d.site_id = %s) ORDER BY d.updated_at DESC LIMIT %d', $p . 'svmp_deliveries', $p . 'svmp_product_state', $p . 'svmp_map', 'source', ErrorCode::SkuExists->value, 'needs_admin', 'retry_scheduled', 'held', $filter, $filter ? $site : '', self::LIST_MAX ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables.
				foreach ( $rows as $r ) {
					if ( Reconciler::isIgnored( $ignored, 'lookalike', (string) $r['site_id'], (string) $r['gpid'], (int) $r['version'] ) ) {
						continue;
					}
					$holder = 1 === preg_match( '/\(product #(\d+)\)/', (string) $r['last_error_message'], $m ) ? (int) $m[1] : 0;
					$out[]  = $this->item( 'lookalike', $r, $names ) + array(
						'expected'    => array(
							'source'    => $names[ (string) $r['source_site'] ] ?? (string) $r['source_site'],
							'source_id' => (int) $r['source_id'],
						),
						'actual'      => array( 'holder_id' => $holder ),
						'fix'         => $holder > 0 && str_starts_with( (string) $r['gpid'], 'gp_' ) ? 'link' : 'none',
						'delivery_id' => (string) $r['delivery_id'],
					);
				}
				break;
		}
		return $out;
	}

	/**
	 * Fields every finding has.
	 *
	 * @param string                $kind  Kind.
	 * @param array<string, mixed>  $r     Row.
	 * @param array<string, string> $names Site names.
	 * @return array<string, mixed>
	 */
	private function item( string $kind, array $r, array $names ): array {
		$site = (string) $r['site_id'];
		return array(
			'kind'      => $kind,
			'gid'       => (string) $r['gpid'],
			'site_id'   => $site,
			'site_name' => $names[ $site ] ?? $site,
			'name'      => (string) ( $r['title'] ?? '' ),
			'sku'       => (string) ( $r['sku'] ?? '' ),
			'local_id'  => (int) ( $r['local_id'] ?? 0 ),
		);
	}

	/**
	 * Open field deliveries of these copies: `gid|site => status`.
	 *
	 * @param list<array<string, mixed>> $rows Rows with gpid and site_id.
	 * @return array<string, string>
	 */
	private function open( array $rows ): array {
		global $wpdb;
		$gids = array_values( array_unique( array_map( static fn ( array $r ): string => (string) $r['gpid'], $rows ) ) );
		if ( array() === $gids ) {
			return array();
		}
		$out = array();
		foreach ( array_chunk( $gids, 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT gpid, site_id, status FROM %i WHERE gpid IN (' . $marks . ') AND phase = %s AND stock_seq = 0 AND status IN (' . self::OPEN . ')', array_merge( array( $wpdb->prefix . 'svmp_deliveries' ), $chunk, array( 'fields' ) ) ), ARRAY_A ) as $d ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders built above.
				$out[ $d['gpid'] . '|' . $d['site_id'] ] = (string) $d['status'];
			}
		}
		return $out;
	}

	/**
	 * Title, SKU and version of objects (variations fall back to their parent's title).
	 *
	 * @param string[] $gids GPIDs or GVIDs.
	 * @return array<string, array<string, mixed>>
	 */
	private function titles( array $gids ): array {
		global $wpdb;
		$out  = array();
		$gids = array_values( array_unique( $gids ) );
		foreach ( array_chunk( $gids, 500 ) as $chunk ) {
			$marks = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT s.gpid, s.version, s.sku, COALESCE(NULLIF(s.title, \'\'), p.title) title FROM %i s LEFT JOIN %i p ON p.gpid = s.parent_gpid WHERE s.gpid IN (' . $marks . ')', array_merge( array( $wpdb->prefix . 'svmp_product_state', $wpdb->prefix . 'svmp_product_state' ), $chunk ) ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders built above.
				$out[ (string) $r['gpid'] ] = array(
					'title'   => (string) $r['title'],
					'sku'     => (string) $r['sku'],
					'version' => (int) $r['version'],
				);
			}
		}
		return $out;
	}
}
