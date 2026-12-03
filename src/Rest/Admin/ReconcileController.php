<?php
/**
 * Hub admin routes for the Reconciliation screen.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\Jobs\JobService;
use Svmpforge\ProductSync\Hub\ReconcileView;
use Svmpforge\ProductSync\Hub\Reconciler;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET admin/reconcile`, `POST admin/reconcile/run` and `POST admin/reconcile/fix`.
 */
final class ReconcileController {

	/** Job states that are still working. */
	private const ACTIVE = array( 'queued', 'running', 'retrying', 'paused', 'stalled' );

	/**
	 * Constructor.
	 *
	 * @param ReconcileView          $view          Read model.
	 * @param Reconciler             $reconciler    Repairs.
	 * @param JobService             $jobs          Reconcile jobs.
	 * @param RelationshipRepository $relationships Which store receives from which.
	 * @param Logger                 $logger        Audit.
	 */
	public function __construct(
		private readonly ReconcileView $view,
		private readonly Reconciler $reconciler,
		private readonly JobService $jobs,
		private readonly RelationshipRepository $relationships,
		private readonly Logger $logger
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		foreach ( array(
			array( '/admin/reconcile', WP_REST_Server::READABLE, 'show', $view ),
			array( '/admin/reconcile/run', WP_REST_Server::CREATABLE, 'run', $operate ),
			array( '/admin/reconcile/fix', WP_REST_Server::CREATABLE, 'fix', $operate ),
		) as $r ) {
			register_rest_route(
				'svmp/v1',
				$r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( $this, $r[2] ),
					'permission_callback' => $r[3],
				)
			);
		}
	}

	/**
	 * `GET admin/reconcile?view=&site=&page=&per_page=`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response {
		$view = (string) ( $request->get_param( 'view' ) ?? 'all' );
		$view = in_array( $view, ReconcileView::VIEWS, true ) ? $view : 'all';
		$data = $this->view->page(
			$view,
			sanitize_text_field( (string) ( $request->get_param( 'site' ) ?? '' ) ),
			max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) ),
			max( 1, min( 200, (int) ( $request->get_param( 'per_page' ) ?? 25 ) ) )
		);
		$next = function_exists( 'as_next_scheduled_action' ) ? as_next_scheduled_action( Reconciler::HOOK ) : false;
		return new WP_REST_Response(
			$data + array(
				'view'        => $view,
				'jobs'        => $this->running(),
				'nightly_at'  => is_int( $next ) ? gmdate( 'Y-m-d\TH:i:s\Z', $next ) : null,
				'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	/**
	 * `POST admin/reconcile/run` with `{site, repair}`: one reconcile job per source, covering each
	 * receiving store once (a reconcile job checks every copy on its stores).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body   = (array) $request->get_json_params();
		$only   = sanitize_text_field( (string) ( $body['site'] ?? '' ) );
		$repair = ! empty( $body['repair'] );
		$by     = array();
		$cover  = array();
		foreach ( $this->relationships->all() as $rel ) {
			$dest = (string) $rel['destination_site'];
			if ( 'active' !== $rel['status'] || isset( $cover[ $dest ] ) || ( '' !== $only && $dest !== $only ) ) {
				continue;
			}
			$cover[ $dest ]                       = true;
			$by[ (string) $rel['source_site'] ][] = $dest;
		}
		if ( array() === $by ) {
			return new WP_Error( 'svmp_nothing_to_check', __( 'No store receives products yet, so there is nothing to compare.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 409 ) );
		}
		$created = array();
		$skipped = array();
		foreach ( $by as $source => $destinations ) {
			try {
				$created[] = $this->jobs->create( 'reconcile', (string) $source, $destinations, array(), array( 'repair' => $repair ), get_current_user_id() );
			} catch ( \RuntimeException | \InvalidArgumentException $e ) {
				foreach ( $destinations as $dest ) {
					$skipped[] = array(
						'site_id' => $dest,
						'reason'  => 409 === $e->getCode() ? 'running' : 'unavailable',
					);
				}
			}
		}
		if ( array() === $created ) {
			return new WP_Error( 'svmp_reconcile_running', __( 'A reconciliation is already running for these stores.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 409 ) );
		}
		return new WP_REST_Response(
			array(
				'jobs'    => $created,
				'skipped' => $skipped,
				'repair'  => $repair,
			),
			202
		);
	}

	/**
	 * `POST admin/reconcile/fix` with `{action: send|ignore, items: [{kind, gid, site_id}]}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function fix( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body   = (array) $request->get_json_params();
		$action = (string) ( $body['action'] ?? '' );
		$items  = array_slice( (array) ( $body['items'] ?? array() ), 0, 200 );
		if ( ! in_array( $action, array( 'send', 'ignore' ), true ) || array() === $items ) {
			return new WP_Error( 'svmp_invalid_param', 'action must be send or ignore, with items.', array( 'status' => 400 ) );
		}
		$done   = 0;
		$failed = 0;
		foreach ( $items as $item ) {
			$item = (array) $item;
			$kind = (string) ( $item['kind'] ?? '' );
			$gid  = (string) ( $item['gid'] ?? '' );
			$site = (string) ( $item['site_id'] ?? '' );
			if ( ! in_array( $kind, ReconcileView::VIEWS, true ) || 1 !== preg_match( '/^g[pv]_[0-9A-HJKMNP-TV-Z]{26}$/', $gid ) || 1 !== preg_match( '/^site_[a-z2-7]{8}$/', $site ) ) {
				++$failed;
				continue;
			}
			$ok = 'send' === $action ? $this->reconciler->repair( $gid, $site ) : $this->reconciler->ignore( $kind, $gid, $site );
			$ok ? ++$done : ++$failed;
		}
		$this->logger->audit(
			'reconcile.' . $action,
			array(
				'done'   => $done,
				'failed' => $failed,
			),
			'reconcile'
		);
		return new WP_REST_Response(
			array(
				'done'   => $done,
				'failed' => $failed,
			),
			200
		);
	}

	/**
	 * Reconcile jobs still working.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function running(): array {
		global $wpdb;
		$states = self::ACTIVE;
		$marks  = implode( ',', array_fill( 0, count( $states ), '%s' ) );
		$out    = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, job_id, state, created_at FROM %i WHERE type = %s AND state IN (' . $marks . ') ORDER BY id DESC LIMIT 10', array_merge( array( $wpdb->prefix . 'svmp_jobs', 'reconcile' ), $states ) ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; IN placeholders built above.
			$out[] = array(
				'job_id' => (string) $row['job_id'],
				'number' => (int) $row['id'],
				'state'  => (string) $row['state'],
			);
		}
		return $out;
	}
}
