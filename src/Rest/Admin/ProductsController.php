<?php
/**
 * Products on the Hub: admin routes for the Products screens, and signed routes the stores use
 * on their own Products list and product edit screen.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\Dispatcher\DeliveryOps;
use Svmpforge\ProductSync\Hub\ProductCompare;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\ProductView;
use Svmpforge\ProductSync\Hub\Reconciler;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Hub\Rules\RuleRepository;
use Svmpforge\ProductSync\Hub\Rules\RuleService;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Rest\SignedRoutes;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `admin/products…` for the console, `hub/products/…` (signed) for the stores.
 */
final class ProductsController {

	private const NS = 'svmp/v1';

	private const PRODUCT = '/admin/products/(?P<gid>gp_[0-9A-HJKMNP-TV-Z]{26})';

	/** Exclusion that collects products excluded one by one from a relationship. */
	public const EXCLUDED_ID = 'exc_products';

	/**
	 * Constructor.
	 *
	 * @param ProductView            $view          Read model.
	 * @param ProductCompare         $compare       Live comparison.
	 * @param Reconciler             $reconciler    Sends products again.
	 * @param DeliveryOps            $ops           Retries failed deliveries.
	 * @param IdentityMap            $map           Copies.
	 * @param ProductStateRepository $states        Canonical state.
	 * @param RelationshipRepository $relationships Who sends to whom.
	 * @param RuleRepository         $rule_repo     Rule documents.
	 * @param RuleService            $rules         Saves rule documents.
	 * @param SignedRoutes|null      $signed        Store authentication (null: no store routes).
	 * @param Logger                 $logger        Audit.
	 */
	public function __construct(
		private readonly ProductView $view,
		private readonly ProductCompare $compare,
		private readonly Reconciler $reconciler,
		private readonly DeliveryOps $ops,
		private readonly IdentityMap $map,
		private readonly ProductStateRepository $states,
		private readonly RelationshipRepository $relationships,
		private readonly RuleRepository $rule_repo,
		private readonly RuleService $rules,
		private readonly ?SignedRoutes $signed,
		private readonly Logger $logger
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		$rules   = static fn (): bool => current_user_can( Capabilities::MANAGE_RULES );
		foreach ( array(
			array( '/admin/products', WP_REST_Server::READABLE, 'index', $view ),
			array( self::PRODUCT, WP_REST_Server::READABLE, 'show', $view ),
			array( self::PRODUCT . '/compare', WP_REST_Server::CREATABLE, 'compareNow', $operate ),
			array( self::PRODUCT . '/resync', WP_REST_Server::CREATABLE, 'resync', $operate ),
			array( self::PRODUCT . '/keep', WP_REST_Server::CREATABLE, 'keep', $operate ),
			array( self::PRODUCT . '/exclude', WP_REST_Server::CREATABLE, 'exclude', $rules ),
		) as $r ) {
			register_rest_route(
				self::NS,
				$r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( $this, $r[2] ),
					'permission_callback' => $r[3],
				)
			);
		}
		if ( null === $this->signed ) {
			return;
		}
		foreach ( array(
			array( '/hub/products/status', WP_REST_Server::READABLE, 'storeStatus' ),
			array( '/hub/products/resync', WP_REST_Server::CREATABLE, 'storeResync' ),
			array( '/hub/products/unlink', WP_REST_Server::CREATABLE, 'storeUnlink' ),
			array( '/hub/products/attention', WP_REST_Server::READABLE, 'storeAttention' ),
		) as $r ) {
			register_rest_route(
				self::NS,
				$r[0],
				array(
					'methods'             => $r[1],
					'callback'            => array( $this, $r[2] ),
					'permission_callback' => array( $this->signed, 'authenticate' ),
				)
			);
		}
	}

	/**
	 * `GET admin/products?q=&view=&site=&page=&per_page=`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$view = (string) ( $request->get_param( 'view' ) ?? 'all' );
		return new WP_REST_Response(
			$this->view->page(
				sanitize_text_field( (string) ( $request->get_param( 'q' ) ?? '' ) ),
				in_array( $view, ProductView::VIEWS, true ) ? $view : 'all',
				sanitize_text_field( (string) ( $request->get_param( 'site' ) ?? '' ) ),
				max( 1, (int) ( $request->get_param( 'page' ) ?? 1 ) ),
				max( 1, min( 100, (int) ( $request->get_param( 'per_page' ) ?? 20 ) ) )
			) + array( 'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ) ),
			200
		);
	}

	/**
	 * `GET admin/products/{gid}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$out = $this->view->product( (string) $request['gid'] );
		return null === $out ? self::notFound() : new WP_REST_Response( $out + array( 'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ) ), 200 );
	}

	/**
	 * `POST admin/products/{gid}/compare` with `{fresh}`: read the product on every store.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function compareNow( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$out = $this->compare->compare( (string) $request['gid'], ! empty( ( (array) $request->get_json_params() )['fresh'] ) );
		return null === $out ? self::notFound() : new WP_REST_Response( $out, 200 );
	}

	/**
	 * `POST admin/products/{gid}/resync` with `{site}` ('' for every store): failed deliveries are
	 * retried and the current version is sent again.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function resync( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$gpid  = (string) $request['gid'];
		$state = $this->states->get( $gpid );
		if ( null === $state ) {
			return self::notFound();
		}
		$only = sanitize_text_field( (string) ( ( (array) $request->get_json_params() )['site'] ?? '' ) );
		$out  = $this->resend( $gpid, (string) $state['source_site'], '' === $only ? null : $only );
		$this->logger->audit( 'product.resync', $out + array( 'site' => $only ), 'product', $gpid );
		return new WP_REST_Response( $out, 202 );
	}

	/**
	 * `POST admin/products/{gid}/keep` with `{site}`: accept a copy's changed values as they are.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function keep( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$gpid = (string) $request['gid'];
		$site = sanitize_text_field( (string) ( ( (array) $request->get_json_params() )['site'] ?? '' ) );
		if ( ! $this->reconciler->ignore( 'drift', $gpid, $site ) ) {
			return self::notFound();
		}
		$this->logger->audit( 'product.keep_local', array( 'site' => $site ), 'product', $gpid );
		return new WP_REST_Response( array( 'kept' => true ), 200 );
	}

	/**
	 * `POST admin/products/{gid}/exclude` with `{site}`: stop sending this product to a store. Its
	 * source product ID joins the relationship's "Products excluded one by one" exclusion.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function exclude( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$gpid   = (string) $request['gid'];
		$site   = sanitize_text_field( (string) ( ( (array) $request->get_json_params() )['site'] ?? '' ) );
		$state  = $this->states->get( $gpid );
		$source = $this->map->source( $gpid );
		$rel    = null === $state ? null : $this->relationships->between( (string) $state['source_site'], $site );
		if ( null === $state || null === $source || null === $rel ) {
			return self::notFound();
		}
		$id         = (string) $rel['relationship_id'];
		$current    = $this->rule_repo->active( 'relationship', $id );
		$doc        = (array) ( $current['definition'] ?? array( 'schema' => 1 ) );
		$exclusions = (array) ( $doc['exclusions'] ?? array() );
		$local      = (string) (int) $source['local_id'];
		$found      = false;
		foreach ( $exclusions as $i => $x ) {
			if ( self::EXCLUDED_ID === ( $x['id'] ?? '' ) ) {
				$values                      = array_values( array_unique( array_merge( array_map( 'strval', (array) ( $x['when']['value'] ?? array() ) ), array( $local ) ) ) );
				$exclusions[ $i ]['when']    = array(
					'attr'  => 'product_id',
					'op'    => 'in',
					'value' => $values,
				);
				$exclusions[ $i ]['enabled'] = true;
				$exclusions[ $i ]['action']  = 'skip';
				$found                       = true;
			}
		}
		if ( ! $found ) {
			$exclusions[] = array(
				'id'      => self::EXCLUDED_ID,
				'name'    => __( 'Products excluded one by one', 'svmpforge-product-sync-for-woocommerce' ),
				'enabled' => true,
				'when'    => array(
					'attr'  => 'product_id',
					'op'    => 'in',
					'value' => array( $local ),
				),
				'action'  => 'skip',
			);
		}
		$doc['exclusions'] = array_values( $exclusions );
		try {
			$saved = $this->rules->save( 'relationship', $id, $doc, (int) ( $current['version'] ?? 0 ), 'Excluded product ' . $local . ' from the product page', get_current_user_id() );
		} catch ( \InvalidArgumentException | \RuntimeException $e ) {
			return new WP_Error( 'svmp_invalid_rules', $e->getMessage(), array( 'status' => 409 ) );
		}
		do_action( 'svmp_rules_saved', $saved['rule_id'], $saved['version'], 'relationship', $id, get_current_user_id() );
		$this->logger->audit( 'product.exclude', array( 'site' => $site ), 'product', $gpid );
		return new WP_REST_Response(
			array(
				'excluded'        => true,
				'relationship_id' => $id,
				'version'         => (int) $saved['version'],
			),
			200
		);
	}

	/**
	 * Signed `GET hub/products/status?gpids=a,b&detail=1`: how the products of the calling store
	 * are doing on the network. Only products the caller is the source of or holds a copy of.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function storeStatus( WP_REST_Request $request ): WP_REST_Response {
		$peer   = $this->signed?->peer();
		$site   = null === $peer ? '' : $peer->site_id;
		$gpids  = array_slice( array_values( array_filter( explode( ',', (string) $request->get_param( 'gpids' ) ), static fn ( string $g ): bool => 1 === preg_match( '/^gp_[0-9A-HJKMNP-TV-Z]{26}$/', $g ) ) ), 0, 100 );
		$names  = $this->view->names();
		$detail = '1' === (string) $request->get_param( 'detail' );
		$out    = array();
		$own    = array();
		foreach ( $gpids as $gpid ) {
			$source = $this->map->source( $gpid );
			$row    = $this->map->row( $gpid, $site );
			if ( null === $source || null === $row ) {
				continue;
			}
			if ( 'source' === $row['role'] ) {
				$own[] = $gpid;
				continue;
			}
			$state        = $this->states->get( $gpid );
			$out[ $gpid ] = array(
				'role'            => 'copy',
				'source'          => array(
					'site_id'  => (string) $source['site_id'],
					'name'     => $names[ (string) $source['site_id'] ] ?? (string) $source['site_id'],
					'local_id' => (int) $source['local_id'],
					'edit_url' => $this->view->editUrl( (string) $source['site_id'], (int) $source['local_id'] ),
				),
				'version'         => (int) ( $state['version'] ?? 0 ),
				'applied_version' => (int) $row['applied_version'],
				'copy_state'      => (string) $row['copy_state'],
				'drift'           => (bool) (int) $row['drift'],
				'last_synced_at'  => empty( $row['last_synced_at'] ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['last_synced_at'] . ' UTC' ) ),
				'failing'         => $this->failing( $gpid, $site ),
				'hub_url'         => admin_url( 'admin.php?page=svmp-product-sync#/products/' . $gpid ),
			);
			if ( $detail && null !== $state ) {
				$out[ $gpid ]['stock'] = $this->stockModel( $state, $site );
			}
			if ( $detail ) {
				$out[ $gpid ]['log'] = $this->activity( $gpid, $names );
			}
		}
		foreach ( $this->view->summaries( $own ) as $gpid => $summary ) {
			$state = $this->states->get( $gpid );
			$entry = array(
				'role'    => 'source',
				'version' => (int) ( $state['version'] ?? 0 ),
				'summary' => array(
					'copies'   => $summary['copies'],
					'in_sync'  => $summary['in_sync'],
					'modified' => $summary['modified'],
					'behind'   => $summary['behind'],
					'retrying' => array_map( static fn ( string $s ): string => $names[ $s ] ?? $s, $summary['retrying'] ),
					'failing'  => array_map( static fn ( string $s ): string => $names[ $s ] ?? $s, $summary['failing'] ),
					'pending'  => array_map( static fn ( string $s ): string => $names[ $s ] ?? $s, $summary['pending'] ),
				),
				'hub_url' => admin_url( 'admin.php?page=svmp-product-sync#/products/' . $gpid ),
			);
			if ( $detail && null !== $state ) {
				$source          = $this->map->source( $gpid );
				$entry['stock']  = $this->stockModel( $state, null );
				$entry['stores'] = array_map(
					static fn ( array $d ): array => array(
						'site_id' => $d['site_id'],
						'name'    => $d['name'],
						'key'     => $d['key'],
						'cls'     => $d['cls'],
						'attempt' => null === $d['failure'] ? null : array( $d['failure']['attempts'], $d['failure']['max_attempts'] ),
					),
					$this->view->destinations( $gpid, $state, (int) ( $source['local_id'] ?? 0 ), $names )
				);
				$entry['log'] = $this->activity( $gpid, $names );
			}
			$out[ $gpid ] = $entry;
		}
		return new WP_REST_Response(
			array(
				'products' => (object) $out,
				'stores'   => $this->destinationsOf( $site, $names ),
			),
			200
		);
	}

	/**
	 * Signed `POST hub/products/resync` with `{gpids}`: the source sends its products to every
	 * store again; a store with a copy gets its own copy again.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function storeResync( WP_REST_Request $request ): WP_REST_Response {
		$peer   = $this->signed?->peer();
		$site   = null === $peer ? '' : $peer->site_id;
		$queued = 0;
		foreach ( array_slice( (array) ( ( (array) $request->get_json_params() )['gpids'] ?? array() ), 0, 100 ) as $gpid ) {
			$gpid  = (string) $gpid;
			$state = 1 === preg_match( '/^gp_[0-9A-HJKMNP-TV-Z]{26}$/', $gpid ) ? $this->states->get( $gpid ) : null;
			$row   = null === $state ? null : $this->map->row( $gpid, $site );
			if ( null === $row ) {
				continue;
			}
			$queued += $this->resend( $gpid, (string) $state['source_site'], 'source' === $row['role'] ? null : $site )['queued'];
		}
		$this->logger->audit(
			'product.resync',
			array(
				'from_store' => $site,
				'queued'     => $queued,
			),
			'product',
			''
		);
		if ( $queued > 0 ) {
			do_action( 'svmp_dispatch_live' );
		}
		return new WP_REST_Response( array( 'queued' => $queued ), 202 );
	}

	/**
	 * Signed `POST hub/products/unlink` with `{gpid}`: the calling store keeps its copy as a normal
	 * product; the Hub stops sending it updates.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function storeUnlink( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$peer = $this->signed?->peer();
		$site = null === $peer ? '' : $peer->site_id;
		$gpid = (string) ( ( (array) $request->get_json_params() )['gpid'] ?? '' );
		$row  = $this->map->row( $gpid, $site );
		if ( null === $row || 'copy' !== $row['role'] ) {
			return self::notFound();
		}
		$this->map->touch( $gpid, $site, array( 'copy_state' => 'detached' ) );
		$open = array();
		foreach ( array( 'pending', 'retry_scheduled', 'held', 'needs_admin', 'paused' ) as $status ) {
			foreach ( $this->ops->find(
				array(),
				array(
					'gpid'    => $gpid,
					'site_id' => $site,
					'status'  => $status,
				)
			) as $d ) {
				$open[] = $d;
			}
		}
		if ( array() !== $open ) {
			$this->ops->cancel( $open );
		}
		$this->logger->audit( 'copy.unlink', array( 'site_id' => $site ), 'map', $gpid );
		return new WP_REST_Response( array( 'unlinked' => true ), 200 );
	}

	/**
	 * Signed `GET hub/products/attention`: the calling store's products that need attention — its
	 * own products failing on another store, and its copies failing or changed on the store.
	 */
	public function storeAttention(): WP_REST_Response {
		global $wpdb;
		$peer   = $this->signed?->peer();
		$site   = null === $peer ? '' : $peer->site_id;
		$p      = $wpdb->prefix;
		$own    = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT d.ordering_gpid FROM %i d JOIN %i m ON m.gpid = d.ordering_gpid AND m.role = 'source' AND m.site_id = %s WHERE d.status IN ('retry_scheduled','needs_admin','held') LIMIT 500",$p . 'svmp_deliveries',$p . 'svmp_map', $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin tables.
		$copies = (array) $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT ordering_gpid FROM %i WHERE site_id = %s AND status IN ('retry_scheduled','needs_admin','held') LIMIT 500",$p . 'svmp_deliveries', $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, site index.
		$drift  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT gpid FROM %i WHERE site_id = %s AND role = 'copy' AND kind = 'product' AND drift = 1 LIMIT 500",$p . 'svmp_map', $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, site_state index.
		$gpids  = array_values( array_unique( array_filter( array_map( 'strval', array_merge( $own, $copies, $drift ) ), static fn ( string $g ): bool => str_starts_with( $g, 'gp_' ) ) ) );
		return new WP_REST_Response(
			array(
				'gpids'   => array_slice( $gpids, 0, 500 ),
				'hub_url' => admin_url( 'admin.php?page=svmp-product-sync#/products/attention' ),
			),
			200
		);
	}

	/**
	 * How stock is kept between a product's source and one store, or all stores it is sent to:
	 * `shared`, `source_authoritative`, `independent`, or `mixed`.
	 *
	 * @param array<string, mixed> $state Canonical state.
	 * @param string|null          $site  One store, or null for every store.
	 */
	private function stockModel( array $state, ?string $site ): string {
		$prod   = is_array( $state['fields']['svmp_rules'] ?? null ) ? $state['fields']['svmp_rules'] : null;
		$models = array();
		foreach ( $this->relationships->activeFrom( (string) $state['source_site'] ) as $rel ) {
			$dest = (string) $rel['destination_site'];
			if ( null === $site || $dest === $site ) {
				$models[] = (string) $this->rules->effective( $rel, $dest, $prod )->setting( 'inventory_model', 'shared' );
			}
		}
		$models = array_values( array_unique( $models ) );
		return 1 === count( $models ) ? $models[0] : ( array() === $models ? 'shared' : 'mixed' );
	}

	/**
	 * Recent push and receive rows for one product, newest first.
	 *
	 * @param string                $gpid  Product.
	 * @param array<string, string> $names Site ID => name.
	 * @return list<array<string, mixed>>
	 */
	private function activity( string $gpid, array $names ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT d.type, d.status, d.site_id, d.last_error_message, d.updated_at, e.emitting_site FROM %i d LEFT JOIN %i e ON e.event_id = d.event_id WHERE d.ordering_gpid = %s OR d.gpid = %s ORDER BY d.id DESC LIMIT 8",$wpdb->prefix . 'svmp_deliveries',$wpdb->prefix . 'svmp_events', $gpid, $gpid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin tables, newest rows of one product.
		$out  = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$type   = (string) $row['type'];
			$action = 'updated';
			if ( str_contains( $type, 'created' ) ) {
				$action = 'created';
			} elseif ( str_contains( $type, 'deleted' ) ) {
				$action = 'deleted';
			} elseif ( str_contains( $type, 'trashed' ) ) {
				$action = 'trashed';
			} elseif ( str_contains( $type, 'restored' ) ) {
				$action = 'restored';
			} elseif ( str_starts_with( $type, 'stock.' ) ) {
				$action = 'stock';
			}
			$status = (string) $row['status'];
			$state  = 'sending';
			if ( in_array( $status, array( 'succeeded', 'partial', 'skipped_stale' ), true ) ) {
				$state = 'received';
			} elseif ( in_array( $status, array( 'needs_admin', 'held' ), true ) ) {
				$state = 'failed';
			} elseif ( 'retry_scheduled' === $status ) {
				$state = 'retrying';
			}
			$from  = (string) ( $row['emitting_site'] ?? '' );
			$to    = (string) $row['site_id'];
			$out[] = array(
				'action' => $action,
				'from'   => '' !== $from ? ( $names[ $from ] ?? $from ) : '',
				'to'     => $names[ $to ] ?? $to,
				'state'  => $state,
				'error'  => 'failed' === $state ? (string) $row['last_error_message'] : '',
				'at'     => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( (string) $row['updated_at'] . ' UTC' ) ),
			);
		}
		return $out;
	}

	/**
	 * A failing delivery of a product to a store: status, attempts and error code, or null.
	 *
	 * @param string $gpid Product.
	 * @param string $site Store.
	 * @return array{status: string, code: string, attempts: int, max_attempts: int}|null
	 */
	private function failing( string $gpid, string $site ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, last_error_code, attempts, max_attempts FROM %i WHERE ordering_gpid = %s AND site_id = %s AND status IN ('retry_scheduled','needs_admin','held') ORDER BY id DESC LIMIT 1",$wpdb->prefix . 'svmp_deliveries', $gpid, $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, gpid_site index.
		return is_array( $row ) ? array(
			'status'       => (string) $row['status'],
			'code'         => (string) $row['last_error_code'],
			'attempts'     => (int) $row['attempts'],
			'max_attempts' => (int) $row['max_attempts'],
		) : null;
	}

	/**
	 * Retry failed deliveries of a product and send its current version again.
	 *
	 * @param string      $gpid   Product.
	 * @param string      $source Source store.
	 * @param string|null $only   One store, or null for every store the source sends to.
	 * @return array{queued: int, retried: int, skipped: list<string>}
	 */
	private function resend( string $gpid, string $source, ?string $only ): array {
		$out = array(
			'queued'  => 0,
			'retried' => 0,
			'skipped' => array(),
		);
		foreach ( $this->relationships->all() as $rel ) {
			$site = (string) $rel['destination_site'];
			if ( (string) $rel['source_site'] !== $source || ( null !== $only && $site !== $only ) ) {
				continue;
			}
			$failed = array();
			foreach ( array( 'retry_scheduled', 'needs_admin', 'held' ) as $status ) {
				foreach ( $this->ops->find(
					array(),
					array(
						'gpid'    => $gpid,
						'site_id' => $site,
						'status'  => $status,
					)
				) as $d ) {
					$failed[] = $d;
				}
			}
			if ( array() !== $failed ) {
				$out['retried'] += count( $this->ops->retry( $failed )['retried'] );
			}
			if ( $this->reconciler->send( $gpid, $site ) ) {
				++$out['queued'];
			} else {
				$out['skipped'][] = $site;
			}
		}
		return $out;
	}

	/**
	 * Stores a site sends products to (for "Only to selected stores").
	 *
	 * @param string                $site  Store.
	 * @param array<string, string> $names Store names.
	 * @return list<array{site_id: string, name: string}>
	 */
	private function destinationsOf( string $site, array $names ): array {
		$out = array();
		foreach ( $this->relationships->all() as $rel ) {
			if ( (string) $rel['source_site'] === $site ) {
				$out[] = array(
					'site_id' => (string) $rel['destination_site'],
					'name'    => $names[ (string) $rel['destination_site'] ] ?? (string) $rel['destination_site'],
				);
			}
		}
		return $out;
	}

	/**
	 * 404 for an unknown product.
	 */
	private static function notFound(): WP_Error {
		return new WP_Error( 'svmp_not_found', __( 'The Hub does not know this product.', 'svmpforge-product-sync-for-woocommerce' ), array( 'status' => 404 ) );
	}
}
