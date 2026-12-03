<?php
/**
 * Reconciliation: compare a store's digest with the Hub's state and repair (canonical spec §7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Detection\DigestProvider;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Intake\EventIntake;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Relationships\CopyState;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Logging\Metrics;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Pages through `GET /node/digest` and merge-joins it with `svmp_map`:
 *
 * - a copy behind the canonical version gets a `reconcile` delivery (priority 9, same pipeline);
 * - a copy missing on the store is marked `missing`; synced fields edited on the copy are recorded
 *   as drift (`svmp_map.drift_fields`), and what to do with them is the relationship's rule (Phase 8);
 * - a source ahead of the Hub's state is healed from a snapshot;
 * - shared stock that differs from the source, with no stock change in flight anywhere, gets a
 *   `stock.set` with the next `stock_seq` (spec §5.3 rule 3).
 *
 * The nightly run (`svmp_reconcile`) works through the stores within a time budget and resumes
 * where it stopped; `wp svmp reconcile` runs it on demand. With `repair` off a run only records what
 * it finds (missing, drift, outdated versions, stock mismatches) for the Reconciliation screen.
 */
final class Reconciler {

	public const HOOK = 'svmp_reconcile';

	public const CONTINUE_HOOK = 'svmp_reconcile_continue';

	public const CURSOR_OPTION = 'svmp_reconcile_cursor';

	public const BUDGET_SECONDS = 20;

	/** Latest run per store: `{site: {started_at, finished_at, checked, behind, missing, drift, stock, errors, state}}`. */
	public const RUNS_OPTION = 'svmp_reconcile_runs';

	/** Stock mismatches of the latest run per store: `{site: {gid: {expected, actual, queued, at}}}`. */
	public const STOCK_OPTION = 'svmp_reconcile_stock';

	/** Findings an admin chose to ignore: `{"kind|site|gid": version}`. */
	public const IGNORED_OPTION = 'svmp_reconcile_ignored';

	/** Most stock mismatches kept per store. */
	private const STOCK_KEEP = 500;

	/**
	 * Whether the current run queues repairs (`repair` option).
	 *
	 * @var bool
	 */
	private bool $repair = true;

	/**
	 * Whether the current run also recreates copies missing on the store (`recreate` option; a
	 * store admin may have deleted a copy on purpose, so only an admin's explicit run does it).
	 *
	 * @var bool
	 */
	private bool $recreate = false;

	private const OPEN = "'pending','processing','retry_scheduled','held','paused'";

	/**
	 * Constructor.
	 *
	 * @param SiteRegistry           $sites   Keys.
	 * @param SignedClient           $client  Transport.
	 * @param IdentityMap            $map     Identity.
	 * @param ProductStateRepository $states  Canonical state.
	 * @param Clock                  $clock   Time.
	 * @param Ulid                   $ulid    IDs.
	 * @param Logger                 $logger  Log.
	 * @param Metrics|null           $metrics Metrics.
	 */
	public function __construct(
		private readonly SiteRegistry $sites,
		private readonly SignedClient $client,
		private readonly IdentityMap $map,
		private readonly ProductStateRepository $states,
		private readonly Clock $clock,
		private readonly Ulid $ulid,
		private readonly Logger $logger,
		private readonly ?Metrics $metrics = null
	) {
	}

	/**
	 * Nightly run over every active store, resuming from the stored cursor.
	 *
	 * @return array<string, array<string, int>> Report per store.
	 */
	public function nightly(): array {
		$until  = microtime( true ) + self::BUDGET_SECONDS;
		$state  = (array) get_option( self::CURSOR_OPTION, array() );
		$report = array();
		foreach ( $this->sites->all() as $site ) {
			if ( 'active' !== $site['status'] ) {
				continue;
			}
			$id = (string) $site['site_id'];
			if ( 'done' === ( $state[ $id ] ?? '' ) ) {
				continue;
			}
			$result        = $this->reconcile( $id, array( 'cursor' => (string) ( $state[ $id ] ?? '' ) ), $until );
			$report[ $id ] = $result;
			$state[ $id ]  = '' === (string) ( $result['next_cursor'] ?? '' ) ? 'done' : (string) $result['next_cursor'];
			update_option( self::CURSOR_OPTION, $state, false );
			if ( microtime( true ) >= $until ) {
				if ( function_exists( 'as_schedule_single_action' ) ) {
					as_schedule_single_action( time() + 60, self::CONTINUE_HOOK, array(), Deactivator::GROUP, true );
				}
				return $report;
			}
		}
		delete_option( self::CURSOR_OPTION );
		return $report;
	}

	/**
	 * Reconcile one store.
	 *
	 * @param string               $site  Store.
	 * @param array<string, mixed> $opts  `cursor`, `gpids` (list), `report_only` (bool: write nothing),
	 *                                    `repair` (bool, default true: queue repairs), `recreate`
	 *                                    (bool: also recreate missing copies), `drift` (bool).
	 * @param float|null           $until Stop time (microtime), null for no limit.
	 * @return array<string, mixed> Counts and `next_cursor` (string, '' when finished).
	 */
	public function reconcile( string $site, array $opts = array(), ?float $until = null ): array {
		$report         = array(
			'checked'     => 0,
			'behind'      => 0,
			'missing'     => 0,
			'drift'       => 0,
			'stock_fixed' => 0,
			'heal'        => 0,
			'queued'      => 0,
			'errors'      => 0,
			'next_cursor' => '',
		);
		$cursor         = (string) ( $opts['cursor'] ?? '' );
		$gpids          = array_values( array_map( 'strval', (array) ( $opts['gpids'] ?? array() ) ) );
		$write          = empty( $opts['report_only'] );
		$this->repair   = $write && false !== ( $opts['repair'] ?? true );
		$this->recreate = $this->repair && ! empty( $opts['recreate'] );
		$first          = '' === $cursor && array() === $gpids;
		$last           = $this->lastLocal( $cursor );
		if ( $write && $first ) {
			$this->forgetStock( $site );
		}

		do {
			$query = array(
				'per_page' => 100,
				'drift'    => ! isset( $opts['drift'] ) || $opts['drift'] ? '1' : '0',
			);
			if ( array() !== $gpids ) {
				$query['gpids'] = implode( ',', $gpids );
			} elseif ( '' !== $cursor ) {
				$query['cursor'] = $cursor;
			}
			$page = $this->digest( $site, $query );
			if ( null === $page ) {
				++$report['errors'];
				$report['next_cursor'] = $cursor;
				break;
			}
			$items = (array) ( $page['items'] ?? array() );
			$this->page( $site, $items, $write, $report );
			$next = (string) ( $page['next_cursor'] ?? '' );
			if ( array() === $gpids ) {
				$this->missing( $site, $items, $last, '' === $next, $write, $report );
			}
			$last   = array() === $items ? $last : (int) end( $items )['local_id'];
			$cursor = $next;
			if ( array() !== $gpids || '' === $cursor ) {
				break;
			}
			if ( null !== $until && microtime( true ) >= $until ) {
				$report['next_cursor'] = $cursor;
				break;
			}
		} while ( true );

		if ( $write && array() === $gpids ) {
			$this->recordRun( $site, $first, $report );
		}
		if ( $write ) {
			foreach ( array( 'behind', 'missing', 'drift', 'stock_fixed' ) as $metric ) {
				if ( $report[ $metric ] > 0 ) {
					$this->metrics?->count( 'reconcile_' . $metric, $site, $report[ $metric ] );
				}
			}
			if ( $report['queued'] > 0 ) {
				Dispatcher::schedule();
			}
			/**
			 * Fires after a reconciliation pass over a store.
			 *
			 * @param string $site_id Store.
			 * @param array  $report  Counts.
			 */
			do_action( 'svmp_reconcile_finished', $site, $report );
		}
		return $report;
	}

	/**
	 * Compare one page.
	 *
	 * @param string                     $site   Store.
	 * @param list<array<string, mixed>> $items  Digest items.
	 * @param bool                       $write  Whether to repair.
	 * @param array<string, mixed>       $report Counts (updated).
	 */
	private function page( string $site, array $items, bool $write, array &$report ): void {
		$stock = array();
		foreach ( $items as $item ) {
			++$report['checked'];
			$gpid = (string) $item['gpid'];
			if ( 'source' === $item['role'] ) {
				$this->source( $gpid, $item, $write, $report );
				foreach ( (array) ( $item['variations'] ?? array() ) as $v ) {
					$this->source( (string) $v['gvid'], $v, $write, $report );
				}
				continue;
			}
			$this->copy( $site, $gpid, '', $item, $write, $report, $stock );
			foreach ( (array) ( $item['variations'] ?? array() ) as $v ) {
				$this->copy( $site, (string) $v['gvid'], $gpid, $v, $write, $report, $stock );
			}
		}
		if ( array() !== $stock ) {
			$this->stock( $site, $stock, $write, $report );
		}
	}

	/**
	 * A copy (product or variation).
	 *
	 * @param string                              $site   Store.
	 * @param string                              $gid    GPID or GVID.
	 * @param string                              $parent_gpid Parent GPID for variations.
	 * @param array<string, mixed>                $item   Digest entry.
	 * @param bool                                $write  Whether to repair.
	 * @param array<string, mixed>                $report Counts.
	 * @param array<string, array<string, mixed>> $stock  Stock candidates (updated).
	 */
	private function copy( string $site, string $gid, string $parent_gpid, array $item, bool $write, array &$report, array &$stock ): void {
		$state = $this->states->get( $gid );
		$row   = $this->map->row( $gid, $site );
		if ( null === $state || null === $row ) {
			return;
		}
		$drift    = array_values( array_map( 'strval', (array) ( $item['drift_fields'] ?? array() ) ) );
		$modified = array_values( array_map( 'strval', (array) ( $item['modified_fields'] ?? array() ) ) );
		$behind   = (int) $item['version'] < (int) $state['version'];
		if ( array() !== $drift ) {
			++$report['drift'];
		}
		if ( array() !== $drift || $behind ) {
			/**
			 * Fires for each copy whose digest differs from the Hub (spec §7).
			 *
			 * @param string $gpid    GPID or GVID.
			 * @param string $site_id Store.
			 * @param array  $diff    {drift_fields, copy_version, hub_version}.
			 */
			do_action(
				'svmp_reconcile_mismatch',
				$gid,
				$site,
				array(
					'drift_fields' => $drift,
					'copy_version' => (int) $item['version'],
					'hub_version'  => (int) $state['version'],
				)
			);
		}
		$recorded = json_decode( (string) ( $row['modified_fields'] ?? '' ), true );
		$recorded = is_array( $recorded ) ? $recorded : array();
		if ( $write && (int) $item['version'] !== (int) $row['applied_version'] && (int) $item['version'] <= (int) $state['version'] ) {
			// Record the version really on the store (a restored backup, a lost acknowledgement):
			// the next delivery then carries every field changed since that version.
			$this->map->touch( $gid, $site, array( 'applied_version' => (int) $item['version'] ) );
		}
		if ( $write && 'missing' === (string) $row['copy_state'] ) {
			// Listed again: the copy is back on the store.
			$this->map->touch( $gid, $site, array( 'copy_state' => CopyState::of( $drift, $modified, (string) $state['source_site'], $site ) ) );
		}
		if ( $write && ( array() !== $drift || (int) $row['drift'] || $recorded !== $modified ) ) {
			$this->map->touch(
				$gid,
				$site,
				array(
					'drift'           => array() === $drift ? 0 : 1,
					'drift_fields'    => array() === $drift ? null : (string) wp_json_encode( $drift ),
					'modified_fields' => array() === $modified ? null : (string) wp_json_encode( $modified ),
					'copy_state'      => CopyState::of( $drift, $modified, (string) $state['source_site'], $site ),
				)
			);
		}

		if ( $behind && ! $this->open( $gid, $site, false ) ) {
			++$report['behind'];
			if ( $this->repair ) {
				$this->queue( $site, $gid, '' === $parent_gpid ? $gid : $parent_gpid, str_starts_with( $gid, 'gv_' ) ? 'variation.updated' : 'product.updated', (int) $state['version'], (string) $state['source_site'], array() );
				++$report['queued'];
			}
		}

		if ( ! empty( $item['manage_stock'] ) && null !== ( $item['stock'] ?? null ) ) {
			$stock[ $gid ] = $item + array(
				'parent'      => '' === $parent_gpid ? $gid : $parent_gpid,
				'source_site' => (string) $state['source_site'],
			);
		}
	}

	/**
	 * A source object ahead of the Hub's state is healed from a snapshot.
	 *
	 * @param string               $gid    GPID or GVID.
	 * @param array<string, mixed> $item   Digest entry.
	 * @param bool                 $write  Whether to repair.
	 * @param array<string, mixed> $report Counts.
	 */
	private function source( string $gid, array $item, bool $write, array &$report ): void {
		$state = $this->states->get( $gid );
		if ( null === $state || (int) $item['version'] <= (int) $state['version'] ) {
			return;
		}
		++$report['heal'];
		if ( $write ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET needs_snapshot = 1 WHERE gpid = %s",$wpdb->prefix . 'svmp_product_state', $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( EventIntake::HEAL_HOOK, array( $gid ), Deactivator::GROUP, true );
			}
		}
	}

	/**
	 * Shared stock that differs from the source, with nothing in flight, gets a `stock.set`.
	 *
	 * @param string                              $site       Store with the copies.
	 * @param array<string, array<string, mixed>> $candidates Copy entries by GID.
	 * @param bool                                $write      Whether to repair.
	 * @param array<string, mixed>                $report     Counts.
	 */
	private function stock( string $site, array $candidates, bool $write, array &$report ): void {
		$by_source = array();
		foreach ( $candidates as $gid => $c ) {
			$by_source[ (string) $c['source_site'] ][ (string) $c['parent'] ] = true;
		}
		foreach ( $by_source as $source => $parents ) {
			$page = $this->digest( $source, array( 'gpids' => implode( ',', array_keys( $parents ) ) ) );
			if ( null === $page ) {
				++$report['errors'];
				continue;
			}
			$truth = array();
			foreach ( (array) ( $page['items'] ?? array() ) as $item ) {
				$truth[ (string) $item['gpid'] ] = $item;
				foreach ( (array) ( $item['variations'] ?? array() ) as $v ) {
					$truth[ (string) $v['gvid'] ] = $v;
				}
			}
			foreach ( $candidates as $gid => $copy ) {
				$src = $truth[ $gid ] ?? null;
				if ( (string) $copy['source_site'] !== $source || null === $src || empty( $src['manage_stock'] ) || null === ( $src['stock'] ?? null ) ) {
					continue;
				}
				if ( (int) $src['stock'] === (int) $copy['stock'] || ! empty( $src['stock_pending'] ) || ! empty( $copy['stock_pending'] ) || $this->open( $gid, '', true ) ) {
					continue;
				}
				++$report['stock_fixed'];
				if ( $write ) {
					$this->rememberStock( $site, $gid, (int) $src['stock'], (int) $copy['stock'], $this->repair );
				}
				if ( $this->repair ) {
					$seq = $this->states->nextStockSeq( $gid, $source );
					$this->queue(
						$site,
						$gid,
						(string) $copy['parent'],
						'stock.set',
						0,
						$source,
						array(
							'stock_target'   => $gid,
							'stock_seq'      => $seq,
							'stock_set'      => (int) $src['stock'],
							'base_stock_seq' => $seq - 1,
							'stock_reason'   => 'reconcil',
						)
					);
					++$report['queued'];
				}
			}
		}
	}

	/**
	 * Copies the Hub knows on this store that the digest page did not list.
	 *
	 * @param string                     $site   Store.
	 * @param list<array<string, mixed>> $items  Page items.
	 * @param int                        $after  Last local ID before this page.
	 * @param bool                       $last_page Whether this is the last page.
	 * @param bool                       $write  Whether to mark them.
	 * @param array<string, mixed>       $report Counts.
	 */
	private function missing( string $site, array $items, int $after, bool $last_page, bool $write, array &$report ): void {
		global $wpdb;
		$seen = array();
		foreach ( $items as $item ) {
			$seen[ (int) $item['local_id'] ] = true;
		}
		$upto = $last_page || array() === $items ? PHP_INT_MAX : (int) end( $items )['local_id'];
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gpid, local_id FROM %i WHERE site_id = %s AND kind = 'product' AND role = 'copy' AND local_id > %d AND local_id <= %d AND copy_state <> 'missing' ORDER BY local_id LIMIT 1000",$wpdb->prefix . 'svmp_map', $site, $after, $upto ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_local index.
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( isset( $seen[ (int) $row['local_id'] ] ) ) {
				continue;
			}
			++$report['missing'];
			if ( $this->recreate ) {
				// Recreated from the full current state, at reconcile priority.
				$state = $this->states->get( (string) $row['gpid'] );
				if ( null !== $state && ! $this->open( (string) $row['gpid'], $site, false ) ) {
					$this->queue( $site, (string) $row['gpid'], (string) $row['gpid'], 'product.updated', (int) $state['version'], (string) $state['source_site'], array(), 'resync' );
					++$report['queued'];
				}
			}
			if ( $write ) {
				$this->map->touch( (string) $row['gpid'], $site, array( 'copy_state' => 'missing' ) );
				$this->logger->warning(
					'A synced copy is missing on its store.',
					array(
						'gpid'    => $row['gpid'],
						'site_id' => $site,
					),
					'sync'
				);
			}
		}
	}

	/**
	 * Fix one finding from the Reconciliation screen: a missing or drifted copy receives every
	 * synced field again (it is created again when it is gone); an outdated copy or a stock
	 * mismatch is compared again and repaired when it still differs.
	 *
	 * @param string $gid  GPID or GVID.
	 * @param string $site Store holding the copy.
	 * @return bool Whether a repair was queued.
	 */
	public function repair( string $gid, string $site ): bool {
		$row = $this->map->row( $gid, $site );
		if ( null === $row || 'copy' !== $row['role'] ) {
			return false;
		}
		if ( 'missing' === (string) $row['copy_state'] || (int) $row['drift'] ) {
			return $this->reset( $gid, $site );
		}
		$state  = $this->states->get( $gid );
		$parent = (string) ( $state['parent_gpid'] ?? '' );
		$report = $this->reconcile( $site, array( 'gpids' => array( '' === $parent ? $gid : $parent ) ) );
		return (int) $report['queued'] > 0;
	}

	/**
	 * Send a product to one store again: every synced field of its current version, creating the
	 * copy when the store has none. Unlike reset(), local edits are kept as the relationship's edit
	 * policy says.
	 *
	 * @param string $gpid Product.
	 * @param string $site Store.
	 * @return bool Whether the product is (now) on its way to the store.
	 */
	public function send( string $gpid, string $site ): bool {
		global $wpdb;
		$state = $this->states->get( $gpid );
		if ( null === $state || '' !== (string) $state['parent_gpid'] ) {
			return false;
		}
		$row = $this->map->row( $gpid, $site );
		if ( null !== $row && ( 'copy' !== $row['role'] || 'detached' === (string) $row['copy_state'] ) ) {
			return false;
		}
		$status = (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM %i WHERE source_site = %s AND destination_site = %s",$wpdb->prefix . 'svmp_relationships', (string) $state['source_site'], $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, unique pair.
		if ( 'active' !== $status ) {
			return false;
		}
		if ( ! $this->open( $gpid, $site, false ) ) {
			$this->queue( $site, $gpid, $gpid, 'product.updated', (int) $state['version'], (string) $state['source_site'], array(), 'resync' );
			Dispatcher::schedule();
		}
		return true;
	}

	/**
	 * Ignore one finding: drift is accepted as it is (the flag is cleared; the next source change
	 * still updates the field); anything else is hidden until the product changes again.
	 *
	 * @param string $kind `missing`, `drift`, `stock` or `lookalike`.
	 * @param string $gid  GPID or GVID.
	 * @param string $site Store.
	 */
	public function ignore( string $kind, string $gid, string $site ): bool {
		$row = $this->map->row( $gid, $site );
		if ( 'drift' === $kind ) {
			if ( null === $row ) {
				return false;
			}
			$modified = json_decode( (string) ( $row['modified_fields'] ?? '' ), true );
			$modified = is_array( $modified ) ? $modified : array();
			$state    = $this->states->get( $gid );
			$this->map->touch(
				$gid,
				$site,
				array(
					'drift'        => 0,
					'drift_fields' => null,
					'copy_state'   => CopyState::of( array(), $modified, (string) ( $state['source_site'] ?? '' ), $site ),
				)
			);
			return true;
		}
		$state                                       = $this->states->get( $gid );
		$ignored                                     = (array) get_option( self::IGNORED_OPTION, array() );
		$ignored[ $kind . '|' . $site . '|' . $gid ] = (int) ( $state['version'] ?? 0 );
		if ( count( $ignored ) > 5000 ) {
			$ignored = array_slice( $ignored, -5000, null, true );
		}
		update_option( self::IGNORED_OPTION, $ignored, false );
		if ( 'stock' === $kind ) {
			$this->forgetStock( $site, $gid );
		}
		return true;
	}

	/**
	 * Whether a finding is ignored (until the product's version changes).
	 *
	 * @param array<string, int> $ignored Ignored findings (IGNORED_OPTION).
	 * @param string             $kind    Kind.
	 * @param string             $site    Store.
	 * @param string             $gid     GPID or GVID.
	 * @param int                $version Current version.
	 */
	public static function isIgnored( array $ignored, string $kind, string $site, string $gid, int $version ): bool {
		$key = $kind . '|' . $site . '|' . $gid;
		return isset( $ignored[ $key ] ) && (int) $ignored[ $key ] >= $version;
	}

	/**
	 * Latest run per store.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function runs(): array {
		return (array) get_option( self::RUNS_OPTION, array() );
	}

	/**
	 * Stock mismatches found by the latest runs.
	 *
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	public static function stockFindings(): array {
		return (array) get_option( self::STOCK_OPTION, array() );
	}

	/**
	 * Add one pass to the store's latest run (a run spans passes until the digest ends).
	 *
	 * @param string               $site   Store.
	 * @param bool                 $first  Whether this pass started the run.
	 * @param array<string, mixed> $report Pass counts.
	 */
	private function recordRun( string $site, bool $first, array $report ): void {
		$now  = $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' );
		$runs = self::runs();
		$run  = (array) ( $runs[ $site ] ?? array() );
		if ( $first || array() === $run || 'running' !== ( $run['state'] ?? '' ) ) {
			$run = array(
				'started_at'  => $now,
				'finished_at' => null,
				'checked'     => 0,
				'behind'      => 0,
				'missing'     => 0,
				'drift'       => 0,
				'stock'       => 0,
				'errors'      => 0,
				'repair'      => $this->repair,
			);
		}
		foreach ( array(
			'checked' => 'checked',
			'behind'  => 'behind',
			'missing' => 'missing',
			'drift'   => 'drift',
			'stock'   => 'stock_fixed',
			'errors'  => 'errors',
		) as $key => $from ) {
			$run[ $key ] = (int) ( $run[ $key ] ?? 0 ) + (int) ( $report[ $from ] ?? 0 );
		}
		if ( (int) ( $report['errors'] ?? 0 ) > 0 ) {
			$run['state']       = 'error';
			$run['finished_at'] = $now;
		} elseif ( '' === (string) $report['next_cursor'] ) {
			$run['state']       = 'done';
			$run['finished_at'] = $now;
		} else {
			$run['state'] = 'running';
		}
		$runs[ $site ] = $run;
		update_option( self::RUNS_OPTION, $runs, false );
	}

	/**
	 * Remember a stock mismatch for the Reconciliation screen.
	 *
	 * @param string $site     Store with the copy.
	 * @param string $gid      Object.
	 * @param int    $expected Network value.
	 * @param int    $actual   Value on the store.
	 * @param bool   $queued   Whether a fix was queued.
	 */
	private function rememberStock( string $site, string $gid, int $expected, int $actual, bool $queued ): void {
		$all = self::stockFindings();
		$own = (array) ( $all[ $site ] ?? array() );
		if ( count( $own ) >= self::STOCK_KEEP && ! isset( $own[ $gid ] ) ) {
			return;
		}
		$own[ $gid ]  = array(
			'expected' => $expected,
			'actual'   => $actual,
			'queued'   => $queued,
			'at'       => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
		);
		$all[ $site ] = $own;
		update_option( self::STOCK_OPTION, $all, false );
	}

	/**
	 * Forget a store's stock mismatches (a new run starts), or one of them.
	 *
	 * @param string $site Store.
	 * @param string $gid  One object ('' for all).
	 */
	private function forgetStock( string $site, string $gid = '' ): void {
		$all = self::stockFindings();
		if ( '' === $gid ) {
			unset( $all[ $site ] );
		} else {
			unset( $all[ $site ][ $gid ] );
		}
		update_option( self::STOCK_OPTION, $all, false );
	}

	/**
	 * "Reset to source" on a copy (sync-modes-and-field-rules §3.3): the copy forgets its local
	 * edits and receives every synced field again with the current source values.
	 *
	 * @param string $gid  GPID or GVID.
	 * @param string $site Store holding the copy.
	 * @return bool Whether a delivery was queued (false: no such copy, or no canonical state).
	 */
	public function reset( string $gid, string $site ): bool {
		$state = $this->states->get( $gid );
		$row   = $this->map->row( $gid, $site );
		if ( null === $state || null === $row || 'copy' !== $row['role'] ) {
			return false;
		}
		$parent = (string) ( $state['parent_gpid'] ?? '' );
		$this->queue( $site, $gid, '' === $parent ? $gid : $parent, str_starts_with( $gid, 'gv_' ) ? 'variation.updated' : 'product.updated', (int) $state['version'], (string) $state['source_site'], array(), 'reset' );
		Dispatcher::schedule();
		return true;
	}

	/**
	 * Whether an open delivery exists for an object (on one store, or anywhere for stock).
	 *
	 * @param string $gid   GPID or GVID.
	 * @param string $site  Store ('' for any).
	 * @param bool   $stock Stock deliveries (true) or field deliveries.
	 */
	private function open( string $gid, string $site, bool $stock ): bool {
		global $wpdb;
		$kind = $stock ? 'stock_seq > 0' : "phase = 'fields' AND stock_seq = 0";
		if ( '' === $site ) {
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE gpid = %s AND ' . $kind . ' AND status IN (' . self::OPEN . ') LIMIT 1', $wpdb->prefix . 'svmp_deliveries', $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; $kind is a constant clause.
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE gpid = %s AND site_id = %s AND ' . $kind . ' AND status IN (' . self::OPEN . ') LIMIT 1', $wpdb->prefix . 'svmp_deliveries', $gid, $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; $kind is a constant clause.
	}

	/**
	 * A reconcile event and its single delivery (priority 9).
	 *
	 * @param string               $site     Destination.
	 * @param string               $gid      Object.
	 * @param string               $ordering Ordering key (parent GPID).
	 * @param string               $type     Event type.
	 * @param int                  $version  Version.
	 * @param string               $source   Source store.
	 * @param array<string, mixed> $stock    Stock columns for `stock.set`.
	 * @param string               $reason   `reconcile`, `resync` (every synced field, recreating a
	 *                                       missing copy) or `reset` (also forgets local edits; urgent).
	 */
	private function queue( string $site, string $gid, string $ordering, string $type, int $version, string $source, array $stock, string $reason = 'reconcile' ): void {
		global $wpdb;
		// The relationship's own rules and edit policy apply to repairs too.
		$relationship = (string) $wpdb->get_var( $wpdb->prepare( "SELECT relationship_id FROM %i WHERE source_site = %s AND destination_site = %s",$wpdb->prefix . 'svmp_relationships', $source, $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, unique pair.
		$now          = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$event_id     = $this->ulid->prefixed( 'evt' );
		$src          = $this->map->source( $gid );
		Formats::insert(
			$wpdb->prefix . 'svmp_events',
			array(
				'event_id'         => $event_id,
				'type'             => $type,
				'origin'           => 'reconcile',
				'emitting_site'    => $source,
				'source_site'      => $source,
				'source_id'        => (int) ( $src['local_id'] ?? 0 ),
				'gpid'             => $gid,
				'ordering_gpid'    => $ordering,
				'version'          => $version,
				'occurred_at'      => $now,
				'received_at'      => $now,
				'actor_type'       => 'system',
				'payload_encoding' => 'json',
				'state'            => 'routed',
				'deliveries_total' => 1,
				'deliveries_open'  => 1,
			) + $stock
		);
		Formats::insert(
			$wpdb->prefix . 'svmp_deliveries',
			array(
				'delivery_id'     => $this->ulid->prefixed( 'dlv' ),
				'event_id'        => $event_id,
				'site_id'         => $site,
				'relationship_id' => $relationship,
				'type'            => $type,
				'gpid'            => $gid,
				'ordering_gpid'   => $ordering,
				'version'         => $version,
				'stock_target'    => (string) ( $stock['stock_target'] ?? '' ),
				'stock_seq'       => (int) ( $stock['stock_seq'] ?? 0 ),
				'priority'        => 'reset' === $reason ? 0 : 9,
				'status'          => 'pending',
				'reason'          => $reason,
				'created_at'      => $now,
				'updated_at'      => $now,
			)
		);
	}

	/**
	 * One signed digest page, or null.
	 *
	 * @param string                $site  Store.
	 * @param array<string, string> $query Query.
	 * @return array<string, mixed>|null
	 */
	private function digest( string $site, array $query ): ?array {
		try {
			$key      = $this->sites->currentKey( $site );
			$base     = $this->sites->restBase( $site );
			$response = $this->client->send( $key, $site, 'GET', $base, '/svmp/v1/node/digest', $query, null, 20 );
		} catch ( SyncException $e ) {
			$this->logger->warning( 'Could not read a store digest.', array( 'site_id' => $site ), 'sync', $e->error->value );
			return null;
		}
		if ( ! $response->ok() ) {
			$this->logger->warning(
				'A store did not return its digest.',
				array(
					'site_id'     => $site,
					'http_status' => $response->status,
				),
				'sync',
				(string) $response->svmpCode()
			);
			return null;
		}
		return $response->json();
	}

	/**
	 * Local ID encoded in a digest cursor.
	 *
	 * @param string $cursor Cursor.
	 */
	private function lastLocal( string $cursor ): int {
		return DigestProvider::decode( $cursor );
	}
}
