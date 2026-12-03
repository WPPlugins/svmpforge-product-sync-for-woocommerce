<?php
/**
 * `wp svmp queue`, `wp svmp retry`, `wp svmp replay` (hooks-and-filters §3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Plugin;
use WP_CLI;

/**
 * Deliveries on the Hub; outbox counts on a store.
 */
final class QueueCommand {

	private const LIST_FIELDS = array( 'delivery_id', 'site_id', 'type', 'gpid', 'phase', 'status', 'attempts', 'last_error_code', 'updated_at' );

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Inspect and operate the delivery queue.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, stats, drain or cancel.
	 *
	 * [<delivery_id>...]
	 * : Deliveries to cancel.
	 *
	 * [--site=<site_id>]
	 * : Only this destination.
	 *
	 * [--status=<status>]
	 * : Only this status (list).
	 *
	 * [--limit=<n>]
	 * : Rows to list.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--timeout=<seconds>]
	 * : drain: stop after this many seconds.
	 * ---
	 * default: 120
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp svmp queue list --status=needs_admin
	 *     wp svmp queue drain --site=site_04k2m9qa --timeout=60
	 *     wp svmp queue cancel dlv_01JAB3...
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$action = (string) array_shift( $args );
		match ( $action ) {
			'stats'  => $this->stats( $assoc_args ),
			'list'   => $this->list( $assoc_args ),
			'drain'  => $this->drain( $assoc_args ),
			'cancel' => $this->cancel( $args ),
			default  => WP_CLI::error( 'Usage: wp svmp queue list|stats|drain|cancel' ),
		};
	}

	/**
	 * Retry deliveries now (attempt count reset; same event and delivery IDs; E3401 refused).
	 *
	 * ## OPTIONS
	 *
	 * [<delivery_id>...]
	 * : Deliveries to retry.
	 *
	 * [--status=<status>]
	 * : Instead of IDs: every delivery in this status (needs_admin, retry_scheduled, held, partial, paused).
	 *
	 * [--site=<site_id>]
	 * : With --status: only this destination.
	 *
	 * [--code=<svmp_code>]
	 * : With --status: only this last error code.
	 *
	 * [--limit=<n>]
	 * : With --status: at most this many.
	 * ---
	 * default: 500
	 * ---
	 *
	 * [--dry-run]
	 * : Show what would be retried.
	 *
	 * [--yes]
	 * : Do not ask for confirmation when retrying by filter.
	 *
	 * @param string[]              $args       Delivery IDs.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function retry( array $args, array $assoc_args ): void {
		$this->hub();
		if ( array() === $args && empty( $assoc_args['status'] ) ) {
			WP_CLI::error( 'Give delivery IDs or --status.' );
		}
		$rows = $this->plugin->delivery_ops->find(
			$args,
			array(
				'status'  => $assoc_args['status'] ?? '',
				'site_id' => $assoc_args['site'] ?? '',
				'code'    => $assoc_args['code'] ?? '',
				'limit'   => (int) ( $assoc_args['limit'] ?? 500 ),
			)
		);
		if ( isset( $assoc_args['dry-run'] ) ) {
			WP_CLI::log( sprintf( '%d delivery(ies) would be retried.', count( $rows ) ) );
			WP_CLI\Utils\format_items( 'table', $rows, self::LIST_FIELDS );
			return;
		}
		if ( array() === $args ) {
			WP_CLI::confirm( sprintf( 'Retry %d delivery(ies)?', count( $rows ) ), $assoc_args );
		}
		$out = $this->plugin->delivery_ops->retry( $rows );
		foreach ( $out['skipped'] as $id => $why ) {
			WP_CLI::warning( $id . ': ' . $why );
		}
		WP_CLI::success( sprintf( '%d delivery(ies) queued again.', count( $out['retried'] ) ) );
	}

	/**
	 * Approve deletions waiting under the `ask` deletion policy.
	 *
	 * ## OPTIONS
	 *
	 * [<delivery_id>...]
	 * : Deliveries to approve.
	 *
	 * [--all]
	 * : Every delivery awaiting approval.
	 *
	 * [--site=<site_id>]
	 * : With --all: only this destination.
	 *
	 * [--yes]
	 * : Do not ask for confirmation with --all.
	 *
	 * @param string[]              $args       Delivery IDs.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function approve( array $args, array $assoc_args ): void {
		$this->hub();
		if ( array() === $args && ! isset( $assoc_args['all'] ) ) {
			WP_CLI::error( 'Give delivery IDs or --all.' );
		}
		$rows = $this->plugin->delivery_ops->find(
			$args,
			array(
				'status'  => 'awaiting_approval',
				'site_id' => $assoc_args['site'] ?? '',
				'limit'   => 5000,
			)
		);
		if ( array() === $args ) {
			WP_CLI::confirm( sprintf( 'Approve %d deletion(s)? Copies are deleted as the source did.', count( $rows ) ), $assoc_args );
		}
		$out = $this->plugin->delivery_ops->approve( $rows );
		foreach ( $out['skipped'] as $id => $why ) {
			WP_CLI::warning( $id . ': ' . $why );
		}
		WP_CLI::success( sprintf( '%d deletion(s) approved.', count( $out['approved'] ) ) );
	}

	/**
	 * Send a processed event again (the store's version gate and inbox still apply).
	 *
	 * ## OPTIONS
	 *
	 * <event_id>
	 * : Event.
	 *
	 * [--site=<site_id>]
	 * : Only this destination.
	 *
	 * [--dry-run]
	 * : Show the deliveries that would be queued.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function replay( array $args, array $assoc_args ): void {
		$this->hub();
		$event = (string) ( $args[0] ?? '' );
		if ( isset( $assoc_args['dry-run'] ) ) {
			$rows = $this->plugin->delivery_ops->find(
				array(),
				array(
					'event_id' => $event,
					'site_id'  => $assoc_args['site'] ?? '',
				)
			);
			WP_CLI\Utils\format_items( 'table', $rows, self::LIST_FIELDS );
			return;
		}
		try {
			$ids = $this->plugin->delivery_ops->replay( $event, (string) ( $assoc_args['site'] ?? '' ) );
		} catch ( SyncException $e ) {
			WP_CLI::error( $e->getMessage() . ' (' . $e->error->value . ')' );
		}
		WP_CLI::success( sprintf( '%d delivery(ies) queued again.', count( $ids ) ) );
	}

	/**
	 * Compare stores with the Hub and repair what is behind (spec §7). Runs now, without a time limit.
	 *
	 * ## OPTIONS
	 *
	 * [--site=<site_id>]
	 * : Only this store (default: every active store).
	 *
	 * [--gpid=<gpid>]
	 * : Only this product (with --site).
	 *
	 * [--report-only]
	 * : Report differences without queueing repairs.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function reconcile( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$this->hub();
		$sites = isset( $assoc_args['site'] ) ? array( (string) $assoc_args['site'] ) : array_column( array_filter( $this->plugin->sites->all(), static fn ( array $s ): bool => 'active' === $s['status'] ), 'site_id' );
		if ( isset( $assoc_args['gpid'] ) && ! isset( $assoc_args['site'] ) ) {
			WP_CLI::error( '--gpid needs --site.' );
		}
		$rows = array();
		foreach ( $sites as $site ) {
			$report = $this->plugin->reconciler->reconcile(
				(string) $site,
				array(
					'gpids'       => isset( $assoc_args['gpid'] ) ? array( (string) $assoc_args['gpid'] ) : array(),
					'report_only' => isset( $assoc_args['report-only'] ),
				)
			);
			unset( $report['next_cursor'] );
			$rows[] = array( 'site_id' => (string) $site ) + $report;
		}
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'site_id', 'checked', 'behind', 'missing', 'drift', 'stock_fixed', 'heal', 'queued', 'errors' ) );
	}

	/**
	 * Counts per status.
	 *
	 * @param array<string, string> $assoc_args Options.
	 */
	private function stats( array $assoc_args ): void {
		global $wpdb;
		$rows = array();
		if ( $this->plugin->roles->role()->isNode() ) {
			foreach ( $this->plugin->outbox->counts() as $status => $n ) {
				$rows[] = array(
					'queue'  => 'outbox',
					'status' => $status,
					'count'  => $n,
				);
			}
		}
		if ( $this->plugin->roles->role()->isHub() ) {
			$counts = $wpdb->get_results($wpdb->prepare( "SELECT site_id, status, COUNT(*) AS n FROM %i GROUP BY site_id, status ORDER BY site_id, status",$wpdb->prefix . 'svmp_deliveries'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			foreach ( is_array( $counts ) ? $counts : array() as $c ) {
				$rows[] = array(
					'queue'  => 'deliveries ' . $c['site_id'],
					'status' => $c['status'],
					'count'  => (int) $c['n'],
				);
			}
		}
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'queue', 'status', 'count' ) );
	}

	/**
	 * List deliveries.
	 *
	 * @param array<string, string> $assoc_args Options.
	 */
	private function list( array $assoc_args ): void {
		$this->hub();
		$rows = $this->plugin->delivery_ops->find(
			array(),
			array(
				'status'  => $assoc_args['status'] ?? '',
				'site_id' => $assoc_args['site'] ?? '',
				'limit'   => (int) ( $assoc_args['limit'] ?? 50 ),
			)
		);
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, self::LIST_FIELDS );
	}

	/**
	 * Send until nothing is due (or the timeout).
	 *
	 * @param array<string, string> $assoc_args Options.
	 */
	private function drain( array $assoc_args ): void {
		$this->hub();
		$until = time() + max( 1, (int) ( $assoc_args['timeout'] ?? 120 ) );
		$site  = (string) ( $assoc_args['site'] ?? '' );
		$sent  = 0;
		do {
			$n     = '' === $site ? $this->plugin->dispatcher->run() : $this->plugin->dispatcher->tick( $site );
			$sent += $n;
		} while ( $n > 0 && time() < $until );
		WP_CLI::success( sprintf( 'Delivered %d change(s); nothing else is due now.', $sent ) );
	}

	/**
	 * Cancel deliveries.
	 *
	 * @param string[] $ids Delivery IDs.
	 */
	private function cancel( array $ids ): void {
		$this->hub();
		if ( array() === $ids ) {
			WP_CLI::error( 'Give the delivery IDs to cancel.' );
		}
		$out = $this->plugin->delivery_ops->cancel( $this->plugin->delivery_ops->find( $ids ) );
		foreach ( $out['skipped'] as $id => $why ) {
			WP_CLI::warning( $id . ': ' . $why );
		}
		WP_CLI::success( sprintf( '%d delivery(ies) cancelled.', count( $out['cancelled'] ) ) );
	}

	/**
	 * Hub only.
	 */
	private function hub(): void {
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'Deliveries exist on the Hub only.' );
		}
	}
}
