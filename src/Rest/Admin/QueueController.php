<?php
/**
 * Hub admin routes for the sync queue and the failures screens (api-specification §7.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Dispatcher\DeliveryOps;
use Svmpforge\ProductSync\Hub\Dispatcher\QueueView;
use Svmpforge\ProductSync\Hub\Jobs\JobRunner;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\Reconciler;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registered only when the Hub role is enabled.
 */
final class QueueController {

	private const NS = 'svmp/v1';

	private const DELIVERY = '(?P<delivery_id>dlv_[0-9A-HJKMNP-TV-Z]{26})';

	/** Bulk actions of the queue. */
	public const BULK = array( 'retry', 'resync', 'pause', 'resume', 'cancel', 'approve', 'reconcile' );

	/** Most changes one bulk action handles. */
	private const MAX_BULK = 500;

	/**
	 * Constructor.
	 *
	 * @param QueueView              $view       Read model.
	 * @param DeliveryOps            $ops        Operations.
	 * @param Reconciler             $reconciler Resync and reconcile.
	 * @param JobRunner              $runner     Linking an existing product.
	 * @param ProductStateRepository $states     Title backfill for search.
	 * @param Logger                 $logger     Audit.
	 */
	public function __construct(
		private readonly QueueView $view,
		private readonly DeliveryOps $ops,
		private readonly Reconciler $reconciler,
		private readonly JobRunner $runner,
		private readonly ProductStateRepository $states,
		private readonly Logger $logger
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		$this->route( '/admin/queue', WP_REST_Server::READABLE, 'queue', $view );
		$this->route( '/admin/queue/' . self::DELIVERY, WP_REST_Server::READABLE, 'detail', $view );
		$this->route( '/admin/queue/bulk', WP_REST_Server::CREATABLE, 'bulk', $operate );
		$this->route( '/admin/failures', WP_REST_Server::READABLE, 'failures', $view );
		$this->route( '/admin/failures/retry-all', WP_REST_Server::CREATABLE, 'retryAll', $operate );
		$this->route( '/admin/failures/' . self::DELIVERY . '/link', WP_REST_Server::CREATABLE, 'link', $operate );
	}

	/**
	 * `GET admin/queue`: a page of changes, tab counts, the destination lanes and the filter lists.
	 *
	 * @param WP_REST_Request $request Request (`tab`, `q`, `source`, `dest`, `event`, `ptype`, `page`,
	 *                                 `per_page`, `orderby`, `order`).
	 */
	public function queue( WP_REST_Request $request ): WP_REST_Response {
		$query = array();
		foreach ( array( 'tab', 'q', 'source', 'dest', 'event', 'ptype', 'page', 'per_page', 'orderby', 'order' ) as $key ) {
			$query[ $key ] = (string) ( $request->get_param( $key ) ?? '' );
		}
		if ( '' !== trim( $query['q'] ) && ProductStateRepository::titlesPending() ) {
			// Products saved before titles were kept become searchable a few thousand at a time.
			$this->states->backfillTitles( 3000 );
		}
		$names = $this->view->names();
		$sites = array();
		foreach ( $names as $id => $name ) {
			$sites[] = array(
				'site_id' => $id,
				'name'    => $name,
			);
		}
		return new WP_REST_Response(
			$this->view->page( $query ) + $this->view->lanes() + array(
				'sites'         => $sites,
				'event_types'   => QueueView::EVENT_TYPES,
				'product_types' => QueueView::PRODUCT_TYPES,
			),
			200
		);
	}

	/**
	 * `GET admin/queue/{delivery_id}`: one change with its advice, attempt history and diagnostics.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function detail( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$detail = $this->view->detail( (string) $request['delivery_id'] );
		return null === $detail ? new WP_Error( 'svmp_not_found', __( 'This change no longer exists.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 404 ) ) : new WP_REST_Response( $detail, 200 );
	}

	/**
	 * `POST admin/queue/bulk` `{ action, delivery_ids }`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function bulk( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$action = (string) $request->get_param( 'action' );
		if ( ! in_array( $action, self::BULK, true ) ) {
			return new WP_Error( 'svmp_invalid_param', __( 'Unknown bulk action.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 400 ) );
		}
		$ids  = array_slice( array_values( array_filter( array_map( 'strval', (array) $request->get_param( 'delivery_ids' ) ) ) ), 0, self::MAX_BULK );
		$rows = $this->ops->find( $ids );
		if ( array() === $rows ) {
			return new WP_Error( 'svmp_invalid_param', __( 'Select at least one change.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 400 ) );
		}
		$done    = 0;
		$skipped = array();
		$report  = null;
		switch ( $action ) {
			case 'retry':
				$out     = $this->ops->retry( $rows );
				$done    = count( $out['retried'] );
				$skipped = $out['skipped'];
				break;
			case 'pause':
			case 'resume':
				$out     = $this->ops->pause( $rows, 'pause' === $action );
				$done    = count( $out['changed'] );
				$skipped = $out['skipped'];
				break;
			case 'cancel':
				$out     = $this->ops->cancel( $rows );
				$done    = count( $out['cancelled'] );
				$skipped = $out['skipped'];
				break;
			case 'approve':
				$out     = $this->ops->approve( $rows );
				$done    = count( $out['approved'] );
				$skipped = $out['skipped'];
				break;
			case 'resync':
				$seen = array();
				foreach ( $rows as $d ) {
					$key = (string) $d['gpid'] . '|' . (string) $d['site_id'];
					if ( isset( $seen[ $key ] ) ) {
						continue;
					}
					$seen[ $key ] = true;
					if ( $this->reconciler->reset( (string) $d['gpid'], (string) $d['site_id'] ) ) {
						++$done;
					} else {
						$skipped[ (string) $d['delivery_id'] ] = __( 'There is no copy on that website yet; use Retry now instead.', 'svmpforge-product-sync-for-woocommerce' );
					}
				}
				if ( $done > 0 ) {
					$this->logger->audit( 'delivery.resync', array( 'count' => $done ), 'delivery', '' );
				}
				break;
			case 'reconcile':
				$by_site = array();
				foreach ( $rows as $d ) {
					$by_site[ (string) $d['site_id'] ][ (string) $d['gpid'] ] = true;
				}
				$report = array(
					'checked' => 0,
					'queued'  => 0,
					'errors'  => 0,
				);
				foreach ( $by_site as $site => $gids ) {
					foreach ( array_chunk( array_keys( $gids ), 100 ) as $chunk ) {
						$r                  = $this->reconciler->reconcile( $site, array( 'gpids' => $chunk ) );
						$report['checked'] += (int) $r['checked'];
						$report['queued']  += (int) $r['queued'];
						$report['errors']  += (int) $r['errors'];
					}
				}
				$done = $report['checked'];
				$this->logger->audit( 'queue.reconcile_selected', $report, 'delivery', '' );
				break;
		}
		return new WP_REST_Response(
			array(
				'action'  => $action,
				'done'    => $done,
				'skipped' => count( $skipped ),
				'reasons' => array_values( array_unique( array_map( 'strval', $skipped ) ) ),
				'report'  => $report,
			),
			200
		);
	}

	/**
	 * `GET admin/failures`: open failures, their summary and filters.
	 *
	 * @param WP_REST_Request $request Request (`kind`, `category`, `job`, `dest`, `limit`).
	 */
	public function failures( WP_REST_Request $request ): WP_REST_Response {
		$query = array();
		foreach ( array( 'kind', 'category', 'job', 'dest', 'limit' ) as $key ) {
			$query[ $key ] = (string) ( $request->get_param( $key ) ?? '' );
		}
		return new WP_REST_Response( $this->view->failures( $query ), 200 );
	}

	/**
	 * `POST admin/failures/retry-all`: every change waiting for an automatic retry goes now (with a
	 * fresh attempt budget). Changes that need an admin are left alone.
	 */
	public function retryAll(): WP_REST_Response {
		$rows    = $this->ops->find(
			array(),
			array(
				'status' => 'retry_scheduled',
				'limit'  => 5000,
			)
		);
		$out     = $this->ops->retry( $rows );
		$retried = array_flip( $out['retried'] );
		$per     = array();
		foreach ( $rows as $d ) {
			if ( isset( $retried[ (string) $d['delivery_id'] ] ) ) {
				$per[ (string) $d['site_id'] ] = ( $per[ (string) $d['site_id'] ] ?? 0 ) + 1;
			}
		}
		$lanes = $this->view->lanes()['lanes'];
		$held  = array();
		foreach ( $lanes as $lane ) {
			if ( isset( $per[ $lane['site_id'] ] ) && ( 'held' === $lane['state'] || $lane['offline'] ) ) {
				$held[] = array(
					'site_id' => $lane['site_id'],
					'name'    => $lane['name'],
					'count'   => $per[ $lane['site_id'] ],
				);
			}
		}
		return new WP_REST_Response(
			array(
				'retried' => count( $out['retried'] ),
				'skipped' => count( $out['skipped'] ),
				'held'    => $held,
			),
			200
		);
	}

	/**
	 * `POST admin/failures/{delivery_id}/link`: link the destination's existing product that holds
	 * this product's SKU as its copy, then send the change again (it now updates that product).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function link( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$rows = $this->ops->find( array( (string) $request['delivery_id'] ) );
		if ( array() === $rows ) {
			return new WP_Error( 'svmp_not_found', __( 'This change no longer exists.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 404 ) );
		}
		$d      = $rows[0];
		$holder = 1 === preg_match( '/\(product #(\d+)\)/', (string) $d['last_error_message'], $m ) ? (int) $m[1] : 0;
		if ( ErrorCode::SkuExists->value !== (string) $d['last_error_code'] || $holder <= 0 ) {
			return new WP_Error( 'svmp_invalid_transition', __( 'This change did not fail on an unlinked product with the same SKU.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 409 ) );
		}
		if ( ! str_starts_with( (string) $d['gpid'], 'gp_' ) ) {
			return new WP_Error( 'svmp_invalid_transition', __( 'Link the parent product first; its variations are matched by SKU when it is sent.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 409 ) );
		}
		global $wpdb;
		$source = $wpdb->get_row( $wpdb->prepare( "SELECT site_id, local_id FROM %i WHERE gpid = %s AND role = 'source' LIMIT 1",$wpdb->prefix . 'svmp_map', $d['gpid'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_site index.
		if ( ! is_array( $source ) ) {
			return new WP_Error( 'svmp_not_found', __( 'The source product is not known to the Hub.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 404 ) );
		}
		try {
			$linked = $this->runner->linkExisting( (string) $source['site_id'], (string) $d['site_id'], (string) $d['gpid'], $holder, (int) $source['local_id'] );
		} catch ( SyncException $e ) {
			return new WP_Error( 'svmp_unreachable', __( 'The website could not be reached. Try again in a moment.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 502 ) );
		}
		if ( ! $linked ) {
			return new WP_Error( 'svmp_invalid_transition', __( 'The website did not link that product (it may be linked to another product already).', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 409 ) );
		}
		$this->logger->audit(
			'delivery.link_existing',
			array(
				'delivery_id' => (string) $d['delivery_id'],
				'site_id'     => (string) $d['site_id'],
				'local_id'    => $holder,
			),
			'delivery',
			(string) $d['delivery_id']
		);
		$retried = $this->ops->retry( $rows );
		return new WP_REST_Response(
			array(
				'linked'   => true,
				'local_id' => $holder,
				'retried'  => array() !== $retried['retried'],
			),
			200
		);
	}

	/**
	 * Register one route.
	 *
	 * @param string   $path       Path.
	 * @param string   $methods    Methods.
	 * @param string   $callback   Method name.
	 * @param callable $permission Permission check.
	 */
	private function route( string $path, string $methods, string $callback, callable $permission ): void {
		register_rest_route(
			self::NS,
			$path,
			array(
				'methods'             => $methods,
				'callback'            => array( $this, $callback ),
				'permission_callback' => $permission,
			)
		);
	}
}
