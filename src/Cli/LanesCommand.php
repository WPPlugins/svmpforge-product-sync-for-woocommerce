<?php
/**
 * `wp svmp lanes` (hooks-and-filters §3): lane capacity, presets, pause and resume.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Lanes\LaneView;
use Svmpforge\ProductSync\Hub\Lanes\Preset;
use Svmpforge\ProductSync\Plugin;
use WP_CLI;

/**
 * One lane per destination store (canonical spec §18).
 */
final class LanesCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * List lanes.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$this->hub();
		$rows = array();
		foreach ( $this->plugin->sites->all() as $site ) {
			$v      = LaneView::of( $this->plugin->lanes->get( (string) $site['site_id'] ) );
			$rows[] = array(
				'site_id'     => $v['site_id'],
				'state'       => $v['state'] . ( null !== $v['hold_reason'] ? ' (' . $v['hold_reason'] . ')' : '' ),
				'preset'      => $v['preset'],
				'concurrency' => $v['current']['concurrency'] . '/' . $v['max_concurrency'],
				'batch'       => $v['current']['batch_size'] . '/' . $v['max_batch'],
				'rpm'         => $v['rpm_limit'],
				'p95_ms'      => $v['current']['latency_p95_ms'],
				'waiting'     => $v['queue']['realtime'] + $v['queue']['bulk'] + $v['queue']['media'] + $v['queue']['reconcile'],
				'backoff'     => $v['current']['backoff_until'] ?? '',
				'circuit'     => $v['circuit']['state'],
			);
		}
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'site_id', 'state', 'preset', 'concurrency', 'batch', 'rpm', 'p95_ms', 'waiting', 'backoff', 'circuit' ) );
	}

	/**
	 * Show one lane as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Destination store.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function get( array $args ): void {
		$this->hub();
		WP_CLI::line( (string) wp_json_encode( LaneView::of( $this->plugin->lanes->get( $this->site( $args ) ) ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Apply a preset or set custom ceilings.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Destination store.
	 *
	 * [--preset=<preset>]
	 * : shared, managed or vps.
	 *
	 * [--max-concurrency=<n>]
	 * : Ceiling for parallel requests (1–8).
	 *
	 * [--max-batch=<n>]
	 * : Ceiling for items per tick and request group (5–50; one request carries at most 25).
	 *
	 * [--rpm=<n>]
	 * : Requests per minute.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		$this->hub();
		$site = $this->site( $args );
		if ( isset( $assoc_args['preset'] ) ) {
			if ( ! Preset::valid( (string) $assoc_args['preset'] ) || 'custom' === $assoc_args['preset'] ) {
				WP_CLI::error( 'Unknown preset. Use shared, managed or vps.' );
			}
			$this->plugin->lanes->setPreset( $site, (string) $assoc_args['preset'] );
		}
		if ( isset( $assoc_args['max-concurrency'] ) || isset( $assoc_args['max-batch'] ) || isset( $assoc_args['rpm'] ) ) {
			$this->plugin->lanes->setLimits(
				$site,
				isset( $assoc_args['max-batch'] ) ? (int) $assoc_args['max-batch'] : null,
				isset( $assoc_args['max-concurrency'] ) ? (int) $assoc_args['max-concurrency'] : null,
				isset( $assoc_args['rpm'] ) ? (int) $assoc_args['rpm'] : null
			);
		}
		$this->plugin->logger->audit( 'lane.set', array_intersect_key( $assoc_args, array_flip( array( 'preset', 'max-concurrency', 'max-batch', 'rpm' ) ) ), 'site', $site );
		WP_CLI::success( 'Lane updated.' );
	}

	/**
	 * Pause sending to a store (changes keep queueing).
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Destination store.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function pause( array $args ): void {
		$this->hub();
		$site = $this->site( $args );
		$this->plugin->lanes->setState( $site, 'paused', 'admin' );
		$this->plugin->logger->audit( 'lane.pause', array(), 'site', $site );
		WP_CLI::success( 'Lane paused.' );
	}

	/**
	 * Resume a paused lane (a held lane reopens only when a probe succeeds).
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Destination store.
	 *
	 * @param string[] $args Positional arguments.
	 */
	public function resume( array $args ): void {
		$this->hub();
		$site = $this->site( $args );
		$lane = $this->plugin->lanes->get( $site );
		if ( 'held' === $lane['state'] ) {
			WP_CLI::log( 'The lane is held (' . $lane['hold_reason'] . '); probing the store now.' );
			if ( ! $this->plugin->health->probe( $site ) ) {
				WP_CLI::error( 'The store still does not answer correctly; the lane stays held.' );
			}
		} else {
			$this->plugin->lanes->setState( $site, 'open' );
		}
		$this->plugin->logger->audit( 'lane.resume', array(), 'site', $site );
		Dispatcher::schedule();
		WP_CLI::success( 'Lane open.' );
	}

	/**
	 * Site argument, checked.
	 *
	 * @param string[] $args Positional arguments.
	 */
	private function site( array $args ): string {
		$site = (string) ( $args[0] ?? '' );
		if ( null === $this->plugin->sites->get( $site ) ) {
			WP_CLI::error( 'Unknown store.' );
		}
		return $site;
	}

	/**
	 * Hub only.
	 */
	private function hub(): void {
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'Lanes exist on the Hub only.' );
		}
	}
}
