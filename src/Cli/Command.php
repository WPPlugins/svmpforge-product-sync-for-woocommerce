<?php
/**
 * `wp svmp` commands (operations runbook §3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\ConfigWriter;
use Svmpforge\ProductSync\Core\RunnerHeartbeat;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Plugin;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_CLI;

/**
 * Manage Svmpforge Product Sync.
 */
final class Command {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Show role, identity, runner and schema state.
	 *
	 * ## OPTIONS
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
	public function status( array $args, array $assoc_args ): void {
		$runner = RunnerHeartbeat::state();
		$rows   = array(
			array(
				'key'   => 'role',
				'value' => $this->plugin->roles->role()->value,
			),
			array(
				'key'   => 'site_id',
				'value' => $this->plugin->roles->siteId(),
			),
			array(
				'key'   => 'identity_state',
				'value' => $this->plugin->roles->identityState(),
			),
			array(
				'key'   => 'paired_with_hub',
				'value' => $this->plugin->node_credentials->isPaired() ? $this->plugin->node_credentials->hub()['hub_site_id'] : '-',
			),
			array(
				'key'   => 'key_source',
				'value' => $this->plugin->secrets->usesDedicatedKey() ? 'SVMP_ENCRYPTION_KEY' : 'salts',
			),
			array(
				'key'   => 'runner',
				'value' => $runner['mode'] . ' ' . ( $runner['last_seen'] ?? 'never' ),
			),
			array(
				'key'   => 'db_version',
				'value' => (string) get_option( 'svmp_db_version', '' ),
			),
		);
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Check the installation and repair what is safe to repair (tables, capabilities).
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function doctor( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$problems = 0;
		$role     = $this->plugin->roles->role();

		$missing = $this->plugin->migrator->missingTables( $role );
		if ( array() !== $missing ) {
			WP_CLI::log( 'Creating missing tables: ' . implode( ', ', $missing ) );
			$this->plugin->migrator->migrate( $role );
			$missing = $this->plugin->migrator->missingTables( $role );
			if ( array() !== $missing ) {
				WP_CLI::warning( 'Still missing: ' . implode( ', ', $missing ) );
				++$problems;
			}
		}

		Capabilities::install();

		if ( ! str_starts_with( home_url(), 'https://' ) ) {
			WP_CLI::warning( 'The site address does not use HTTPS.' );
			++$problems;
		}
		if ( $role->isHub() && ! $this->plugin->secrets->usesDedicatedKey() ) {
			WP_CLI::warning( 'This Hub has no encryption key yet. Connect a website from Product Sync so the key is created.' );
			++$problems;
		}
		if ( ! RunnerHeartbeat::state()['healthy'] ) {
			WP_CLI::warning( 'No runner seen in the last 3 minutes. Add "* * * * * flock -n /tmp/svmp-worker.lock wp svmp worker --max-runtime=55" to the system crontab.' );
			if ( $role->isHub() ) {
				++$problems;
			}
		}
		if ( 'suspect' === $this->plugin->roles->identityState() ) {
			WP_CLI::warning( 'The site address changed since pairing (SVMP-E2008). Sync is paused.' );
			++$problems;
		}

		if ( $problems > 0 ) {
			WP_CLI::error( sprintf( '%d problem(s) found.', $problems ) );
		}
		WP_CLI::success( 'No problems found.' );
	}

	/**
	 * Set the site role.
	 *
	 * ## OPTIONS
	 *
	 * <role>
	 * : node, hub or hub_node.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function role( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$role = Role::tryFrom( (string) ( $args[0] ?? '' ) );
		if ( null === $role || Role::Unconfigured === $role ) {
			WP_CLI::error( 'Role must be node, hub or hub_node.' );
		}
		if ( $role->isHub() && ! $this->plugin->secrets->usesDedicatedKey() ) {
			if ( ! ConfigWriter::ensureDedicatedKey() ) {
				WP_CLI::error( 'Product Sync could not save its encryption key. WordPress must be able to write inside wp-content.' );
			}
			$this->plugin->secrets->adoptConstant();
		}
		$this->plugin->roles->setRole( $role );
		$this->plugin->migrator->migrate( $role );
		WP_CLI::success( 'Role set to ' . $role->value . '.' );
	}

	/**
	 * Rotate a connection key. On a Hub, pass the store's site ID; on a store, run it without arguments.
	 *
	 * ## OPTIONS
	 *
	 * [<site_id>]
	 * : Store to rotate (Hub only).
	 *
	 * [--all]
	 * : Rotate every active store (Hub only).
	 *
	 * [--yes]
	 * : Do not ask for confirmation with --all.
	 *
	 * @subcommand rotate-key
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function rotate_key( array $args, array $assoc_args ): void {
		if ( isset( $assoc_args['all'] ) ) {
			WP_CLI::confirm( 'Rotate the keys of every active store?', $assoc_args );
			$failed = 0;
			foreach ( $this->plugin->sites->all() as $site ) {
				if ( 'active' !== $site['status'] ) {
					continue;
				}
				try {
					$this->plugin->rotation->rotateFromHub( (string) $site['site_id'] );
					WP_CLI::log( 'Rotated ' . $site['site_id'] );
				} catch ( SyncException $e ) {
					++$failed;
					WP_CLI::warning( $site['site_id'] . ': ' . $e->error->value . ' ' . $e->getMessage() );
				}
			}
			if ( $failed > 0 ) {
				WP_CLI::halt( 2 );
			}
			WP_CLI::success( 'All active stores rotated.' );
			return;
		}
		try {
			$key_id = isset( $args[0] ) ? $this->plugin->rotation->rotateFromHub( (string) $args[0] ) : $this->plugin->rotation->rotateFromNode();
		} catch ( SyncException $e ) {
			WP_CLI::error( $e->error->value . ': ' . $e->getMessage() );
		}
		WP_CLI::success( 'New key ' . $key_id . ' is active. The previous key is accepted for 10 more minutes.' );
	}

	/**
	 * Disconnect this store from its Hub. Keys are forgotten at once; products stay on the store.
	 *
	 * On a Hub, use `wp svmp sites disconnect <site_id>`.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function disconnect( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		WP_CLI::confirm( 'Disconnect this store from its Hub now?', $assoc_args );
		try {
			$this->plugin->node_pairing->disconnect();
		} catch ( SyncException $e ) {
			WP_CLI::error( $e->error->value . ': ' . $e->getMessage() );
		}
		WP_CLI::success( 'Disconnected.' );
	}

	/**
	 * Reset Product Sync on this website and start over. Products, images and categories stay.
	 *
	 * A Hub has every connected store reset itself first; a store asks its Hub to remove it. Then
	 * every connection, key, job, queued change, log, rule and setting of Product Sync is deleted,
	 * and the sync IDs on products are removed, so a new sync links them again by SKU.
	 *
	 * ## OPTIONS
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function reset( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		WP_CLI::confirm( 'Reset Product Sync on this website? Every connection, job, log and setting is deleted; products stay.', $assoc_args );
		$report = $this->plugin->reset()->run( 'WP-CLI' );
		foreach ( $report['websites'] as $site ) {
			WP_CLI::log( sprintf( '%s %s (%s)', $site['reset'] ? 'Reset:' : 'Did not answer, reset it there too:', $site['name'], $site['url'] ) );
		}
		if ( null !== $report['hub'] ) {
			WP_CLI::log( sprintf( '%s %s', $report['hub']['told'] ? 'The Hub removed this website:' : 'The Hub did not answer, disconnect this website there too:', $report['hub']['url'] ) );
		}
		WP_CLI::success( 'Product Sync was reset. Products were kept.' );
	}

	/**
	 * Run queued background work until a time or memory limit, then exit (canonical spec §18.1).
	 *
	 * Cron loop mode: `* * * * * flock -n /tmp/svmp-worker.lock wp svmp worker --max-runtime=55`.
	 * Long-running mode: `wp svmp worker --max-runtime=300 --memory-limit=256M` under systemd.
	 *
	 * ## OPTIONS
	 *
	 * [--max-runtime=<seconds>]
	 * : Stop after this many seconds. With --once or 60 or less the runner is reported as a cron loop, otherwise as a daemon.
	 * ---
	 * default: 300
	 * ---
	 *
	 * [--memory-limit=<size>]
	 * : Stop at 80% of this memory use, for example 256M.
	 * ---
	 * default: 256M
	 * ---
	 *
	 * [--once]
	 * : Process one round of due work and exit.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function worker( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		if ( ! class_exists( 'ActionScheduler_QueueRunner' ) ) {
			WP_CLI::error( 'Action Scheduler is not available. Is WooCommerce active?' );
		}

		$max    = max( 5, min( 3600, (int) ( $assoc_args['max-runtime'] ?? 300 ) ) );
		$memory = (int) ( wp_convert_hr_to_bytes( (string) ( $assoc_args['memory-limit'] ?? '256M' ) ) * 0.8 );
		$mode   = isset( $assoc_args['once'] ) || $max <= 60 ? 'cron_loop' : 'daemon';
		$until  = time() + $max;
		$hub    = $this->plugin->roles->role()->isHub();
		$total  = 0;
		$sent   = 0;

		// SIGTERM (systemd stop, deploys): finish the current iteration, then exit (background-processing §3.4).
		$stop = false;
		if ( function_exists( 'pcntl_async_signals' ) && function_exists( 'pcntl_signal' ) ) {
			pcntl_async_signals( true );
			pcntl_signal(
				SIGTERM,
				static function () use ( &$stop ): void {
					$stop = true;
				}
			);
		}

		do {
			RunnerHeartbeat::touch( $mode );
			$work = 0;
			if ( $hub ) {
				$this->plugin->watchdog->runIfDue( true );
				$work += $this->plugin->job_runner->run( 10 );
				$lanes = $this->plugin->dispatcher->run();
				$sent += $lanes;
				$work += $lanes;
				if ( $lanes > 0 ) {
					$this->plugin->job_runner->refresh();
				}
			}
			$done   = (int) \ActionScheduler_QueueRunner::instance()->run( 'WP CLI' );
			$total += $done;
			$work  += $done;
			if ( function_exists( 'wp_cache_flush_runtime' ) ) {
				wp_cache_flush_runtime();
			}
			if ( $stop || isset( $assoc_args['once'] ) || memory_get_usage( true ) >= $memory ) {
				break;
			}
			if ( 0 === $work ) {
				sleep( 1 );
			}
		} while ( time() < $until );

		RunnerHeartbeat::touch( $mode );
		WP_CLI::log( sprintf( 'Processed %d action(s).', $total ) . ( $hub ? sprintf( ' Delivered %d change(s).', $sent ) : '' ) );
	}
}
