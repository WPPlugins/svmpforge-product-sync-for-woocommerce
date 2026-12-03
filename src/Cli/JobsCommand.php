<?php
/**
 * `wp svmp jobs` (hooks-and-filters §3): initial sync and resync of whole catalogues.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Plugin;
use WP_CLI;

/**
 * Jobs run in the background worker; these commands only create, inspect and control them.
 */
final class JobsCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Start a job.
	 *
	 * ## OPTIONS
	 *
	 * <type>
	 * : initial_sync (copy a catalogue, linking existing products by SKU), resync (send every
	 * synced field again), apply_rules (re-apply the current rules to existing copies, for
	 * example after including a field again) or reconcile (compare and repair).
	 *
	 * --source=<site_id>
	 * : Source store.
	 *
	 * --to=<site_ids>
	 * : Comma-separated destinations (each needs an active relationship from the source).
	 *
	 * [--filter=<json>]
	 * : Products to include: {"types":["simple"],"status":["publish"],"categories":["shirts"],"tags":[],"sku":"TS-*","ids":[]}.
	 *
	 * [--no-link]
	 * : initial_sync: do not link existing products on the destinations by SKU/GTIN (they would
	 * then fail with E3001 "SKU exists").
	 *
	 * [--dry-run]
	 * : Discover and link only, then report what the job would create, link, overwrite and skip.
	 * Start the real job with `wp svmp jobs run <job_id>`.
	 *
	 * [--no-verify]
	 * : Skip the digest comparison at the end.
	 *
	 * ## EXAMPLES
	 *
	 *     wp svmp jobs start initial_sync --source=site_aaaaaaaa --to=site_bbbbbbbb
	 *     wp svmp jobs start initial_sync --source=site_aaaaaaaa --to=site_bbbbbbbb --filter='{"status":["publish"]}'
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function start( array $args, array $assoc_args ): void {
		$this->hub();
		$filter = isset( $assoc_args['filter'] ) ? json_decode( (string) $assoc_args['filter'], true ) : array();
		if ( ! is_array( $filter ) ) {
			WP_CLI::error( '--filter must be a JSON object.' );
		}
		try {
			$id = $this->plugin->job_service->create(
				(string) ( $args[0] ?? '' ),
				(string) ( $assoc_args['source'] ?? '' ),
				array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args['to'] ?? '' ) ) ) ),
				$filter,
				array(
					'link_existing' => ! isset( $assoc_args['no-link'] ) && ( $assoc_args['link'] ?? true ) !== false,
					'dry_run'       => isset( $assoc_args['dry-run'] ),
					'verify'        => ! isset( $assoc_args['no-verify'] ) && ( $assoc_args['verify'] ?? true ) !== false,
				),
				get_current_user_id()
			);
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( sprintf( 'Job %s queued. It runs in the background worker; follow it with `wp svmp jobs get %s`.', $id, $id ) );
	}

	/**
	 * List jobs.
	 *
	 * ## OPTIONS
	 *
	 * [--state=<group>]
	 * : active, final or all.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter, Universal.NamingConventions.NoReservedKeywordParameterNames -- WP-CLI command signature.
		$this->hub();
		$rows = array();
		foreach ( $this->plugin->jobs->all( (string) ( $assoc_args['state'] ?? 'all' ) ) as $job ) {
			$t      = $this->totals( (string) $job['job_id'] );
			$rows[] = array(
				'job_id'    => $job['job_id'],
				'type'      => $job['type'],
				'source'    => $job['source_site'],
				'state'     => $job['state'],
				'phase'     => $job['phase'],
				'eligible'  => $t['eligible'],
				'succeeded' => $t['succeeded'],
				'failed'    => $t['failed_perm'],
				'skipped'   => $t['skipped'],
				'open'      => $t['pending'] + $t['processing'] + $t['retrying'],
				'percent'   => $t['percent'],
			);
		}
		WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'job_id', 'type', 'source', 'state', 'phase', 'eligible', 'succeeded', 'failed', 'skipped', 'open', 'percent' ) );
	}

	/**
	 * Show one job with its destinations.
	 *
	 * ## OPTIONS
	 *
	 * <job_id>
	 * : `job_` ID.
	 *
	 * [--format=<format>]
	 * : table or json.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function get( array $args, array $assoc_args ): void {
		$this->hub();
		$job = $this->plugin->jobs->find( (string) ( $args[0] ?? '' ) );
		if ( null === $job ) {
			WP_CLI::error( 'Unknown job.' );
		}
		$targets = $this->plugin->jobs->targets( (string) $job['job_id'] );
		if ( 'json' === ( $assoc_args['format'] ?? '' ) ) {
			WP_CLI::line( (string) wp_json_encode( $job + array( 'targets' => array_values( $targets ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		WP_CLI::log( sprintf( '%s  %s from %s  state %s, phase %s, discovered %d', $job['job_id'], $job['type'], $job['source_site'], $job['state'], $job['phase'], $job['discovered'] ) );
		if ( ! empty( $job['error_summary'] ) ) {
			WP_CLI::warning( (string) ( $job['error_summary']['code'] ?? '' ) . ': ' . (string) ( $job['error_summary']['message'] ?? '' ) );
		}
		$rows = array();
		foreach ( $targets as $site => $t ) {
			$rows[] = array(
				'site'         => $site,
				'eligible'     => $t['eligible'],
				'pending'      => $t['pending'],
				'processing'   => $t['processing'],
				'retrying'     => $t['retrying'],
				'succeeded'    => $t['succeeded'],
				'skipped'      => $t['skipped'],
				'failed'       => $t['failed_perm'],
				'linked'       => (int) ( $t['checkpoint']['link']['linked'] ?? 0 ),
				'needs_review' => (int) ( $t['checkpoint']['link']['needs_review'] ?? 0 ),
				'not_eligible' => (string) wp_json_encode( (object) $t['skipped_by_reason'] ),
			);
			if ( ! empty( $job['options']['dry_run'] ) ) {
				$would = (int) ( $t['checkpoint']['link']['would_link'] ?? 0 );
				WP_CLI::log( sprintf( '%s dry run: would create %d, link %d, overwrite %d, needs review %d.', $site, max( 0, (int) ( $t['checkpoint']['dry']['new'] ?? 0 ) - $would ), $would, (int) ( $t['checkpoint']['dry']['existing'] ?? 0 ) + $would, (int) ( $t['checkpoint']['link']['needs_review'] ?? 0 ) ) );
			}
			if ( isset( $t['checkpoint']['verify'] ) ) {
				$v = (array) $t['checkpoint']['verify'];
				WP_CLI::log( sprintf( '%s verify: checked %d, behind %d, missing %d, queued again %d, errors %d.', $site, (int) ( $v['checked'] ?? 0 ), (int) ( $v['behind'] ?? 0 ), (int) ( $v['missing'] ?? 0 ), (int) ( $v['queued'] ?? 0 ), (int) ( $v['errors'] ?? 0 ) ) );
			}
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'site', 'eligible', 'pending', 'processing', 'retrying', 'succeeded', 'skipped', 'failed', 'linked', 'needs_review', 'not_eligible' ) );
	}

	/**
	 * Start the real job from a completed dry run.
	 *
	 * <job_id>
	 * : Dry-run `job_` ID.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function run( array $args ): void {
		$this->hub();
		try {
			$id = $this->plugin->job_service->run( (string) ( $args[0] ?? '' ), get_current_user_id() );
		} catch ( \RuntimeException | \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		WP_CLI::success( sprintf( 'Job %s queued.', $id ) );
	}

	/**
	 * Show progress: percent, rate and ETA (as the admin UI shows it).
	 *
	 * ## OPTIONS
	 *
	 * <job_id>
	 * : `job_` ID.
	 *
	 * [--watch]
	 * : Refresh every 5 seconds until the job is final.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function progress( array $args, array $assoc_args ): void {
		$this->hub();
		$view = new \Svmpforge\ProductSync\Hub\Jobs\JobView( $this->plugin->jobs );
		do {
			$job = $this->plugin->jobs->find( (string) ( $args[0] ?? '' ) );
			if ( null === $job ) {
				WP_CLI::error( 'Unknown job.' );
			}
			$p = $view->progress( $job );
			WP_CLI::log(
				sprintf(
					'%s  %s/%s  %.1f %%  %d of %d done, %d open, %d failed  rate %s/min  ETA %s',
					gmdate( 'H:i:s' ),
					$p['state'],
					$p['phase'],
					$p['percent'],
					$p['totals']['succeeded'] + $p['totals']['skipped'],
					$p['totals']['eligible'],
					$p['totals']['pending'] + $p['totals']['processing'] + $p['totals']['retrying'],
					$p['totals']['failed_perm'],
					null === $p['rate_per_min'] ? '-' : (string) $p['rate_per_min'],
					null === $p['eta_s'] ? 'Calculating…' : gmdate( 'H:i:s', (int) $p['eta_s'] )
				)
			);
			$final = in_array( $p['state'], \Svmpforge\ProductSync\Hub\Jobs\JobRepository::FINAL, true );
			if ( isset( $assoc_args['watch'] ) && ! $final ) {
				sleep( 5 );
			}
		} while ( isset( $assoc_args['watch'] ) && ! $final );
	}

	/**
	 * Pause a job (queued deliveries wait; in-flight items finish).
	 *
	 * <job_id>
	 * : `job_` ID.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function pause( array $args ): void {
		$this->control( $args, fn ( string $id ): bool => $this->plugin->job_service->pause( $id ), 'Paused.' );
	}

	/**
	 * Resume a paused job.
	 *
	 * <job_id>
	 * : `job_` ID.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function resume( array $args ): void {
		$this->control( $args, fn ( string $id ): bool => $this->plugin->job_service->resume( $id ), 'Resumed.' );
	}

	/**
	 * Cancel a job (created copies stay).
	 *
	 * ## OPTIONS
	 *
	 * <job_id>
	 * : `job_` ID.
	 *
	 * [--yes]
	 * : Do not ask.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function cancel( array $args, array $assoc_args ): void {
		WP_CLI::confirm( 'Cancel this job? Copies already created stay.', $assoc_args );
		$this->control( $args, fn ( string $id ): bool => $this->plugin->job_service->cancel( $id ), 'Cancelled.' );
	}

	/**
	 * Restart a failed, cancelled, stalled or partly failed job.
	 *
	 * ## OPTIONS
	 *
	 * <job_id>
	 * : `job_` ID.
	 *
	 * [--from-scratch]
	 * : Discover again (never duplicates products).
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function restart( array $args, array $assoc_args ): void {
		$this->control( $args, fn ( string $id ): bool => $this->plugin->job_service->restart( $id, isset( $assoc_args['from-scratch'] ) ), 'Queued again.' );
	}

	/**
	 * Recompute a job's counters from its deliveries.
	 *
	 * <job_id>
	 * : `job_` ID.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function recount( array $args ): void {
		$this->hub();
		$changed = $this->plugin->job_service->recount( (string) ( $args[0] ?? '' ) );
		WP_CLI::success( $changed ? 'Counters corrected.' : 'Counters were already exact.' );
	}

	/**
	 * Sum of a job's targets.
	 *
	 * @param string $job_id Job.
	 * @return array<string, int|float>
	 */
	private function totals( string $job_id ): array {
		$sum = array_fill_keys( array( 'eligible', 'pending', 'processing', 'retrying', 'succeeded', 'skipped', 'failed_perm' ), 0 );
		foreach ( $this->plugin->jobs->targets( $job_id ) as $t ) {
			foreach ( array_keys( $sum ) as $key ) {
				$sum[ $key ] += (int) $t[ $key ];
			}
		}
		$sum['percent'] = \Svmpforge\ProductSync\Hub\Jobs\JobProgress::percent( $sum );
		return $sum;
	}

	/**
	 * Run a control.
	 *
	 * @param string[] $args    Positional arguments.
	 * @param callable $control Control.
	 * @param string   $message Success message.
	 */
	private function control( array $args, callable $control, string $message ): void {
		$this->hub();
		if ( ! $control( (string) ( $args[0] ?? '' ) ) ) {
			WP_CLI::error( 'Unknown job, or not possible in its current state.' );
		}
		WP_CLI::success( $message );
	}

	/**
	 * Hub only.
	 */
	private function hub(): void {
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'Jobs run on the Hub.' );
		}
	}
}
