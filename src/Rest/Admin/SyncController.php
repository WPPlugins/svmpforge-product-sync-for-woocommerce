<?php
/**
 * "Sync products": pick a source and a destination website, confirm, and the Hub sets up
 * everything the sync needs (ui-specification S23 implementation, api-specification §7.9).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Jobs\JobService;
use Svmpforge\ProductSync\Hub\Lanes\LaneRepository;
use Svmpforge\ProductSync\Hub\Jobs\SyncPlanner;
use Svmpforge\ProductSync\Hub\Registry\SelfStore;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `admin/sync` routes (Hub). One call does what used to take three screens: it adds the Hub's own
 * shop when it is chosen, creates and activates the relationship through the regular relationship
 * routes (same validation, audit and hooks), and starts an initial sync job.
 */
final class SyncController {

	private const NS = 'svmp/v1';

	/**
	 * Constructor.
	 *
	 * @param RoleManager            $roles         Identity.
	 * @param SiteRegistry           $sites         Connected websites.
	 * @param RelationshipRepository $relationships Relationships.
	 * @param JobService             $jobs          Jobs.
	 * @param SelfStore              $self_store    The Hub's own shop.
	 * @param SyncPlanner|null       $planner       The setup wizard's planner.
	 * @param LaneRepository|null    $lanes         Lanes (a store that rejects the Hub is not available).
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly SiteRegistry $sites,
		private readonly RelationshipRepository $relationships,
		private readonly JobService $jobs,
		private readonly SelfStore $self_store,
		private readonly ?SyncPlanner $planner = null,
		private readonly ?LaneRepository $lanes = null
	) {
	}

	/** User meta holding the wizard's draft. */
	public const DRAFT_META = 'svmp_sync_draft';

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$this->wizardRoutes();
		register_rest_route(
			self::NS,
			'/admin/sync/sites',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'websites' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::VIEW ),
			)
		);
		register_rest_route(
			self::NS,
			'/admin/sync/start',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'start' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::OPERATE ),
				'args'                => array(
					'source_site'      => array(
						'type'     => 'string',
						'required' => true,
					),
					'destination_site' => array(
						'type'     => 'string',
						'required' => true,
					),
					'published_only'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
	}

	/**
	 * The setup wizard's routes (Hub).
	 */
	private function wizardRoutes(): void {
		$view  = static fn (): bool => current_user_can( Capabilities::VIEW );
		$rules = static fn (): bool => current_user_can( Capabilities::MANAGE_RULES );
		foreach ( array(
			array( '/admin/sync/catalog', WP_REST_Server::READABLE, 'catalog', $view ),
			array( '/admin/sync/destinations', WP_REST_Server::READABLE, 'destinations', $view ),
			array( '/admin/sync/draft', WP_REST_Server::READABLE, 'getDraft', $rules ),
			array( '/admin/sync/draft', 'PUT', 'putDraft', $rules ),
			array( '/admin/sync/prepare', WP_REST_Server::CREATABLE, 'prepare', $rules ),
			array( '/admin/sync/launch', WP_REST_Server::CREATABLE, 'launch', $rules ),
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
	}

	/**
	 * `GET admin/sync/catalog?site=&products=<JSON>&terms=1`: a website's products, and how the
	 * wizard's product choice splits them (eligible, and skipped by reason).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function catalog( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site     = (string) $request->get_param( 'site' );
		$products = json_decode( (string) $request->get_param( 'products' ), true );
		if ( null === $this->planner ) {
			return self::error( 'svmp_not_available', 'Not available on this site.', 404 );
		}
		try {
			$filter = is_array( $products ) ? SyncPlanner::selection( $products )['filter'] : array();
			return new WP_REST_Response( $this->planner->catalog( $site, $filter, '1' === (string) $request->get_param( 'terms' ) ), 200 );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( 'svmp_invalid_param', $e->getMessage(), 422 );
		} catch ( SyncException $e ) {
			return self::error( 'svmp_catalog_unavailable', $e->getMessage(), 502 );
		}
	}

	/**
	 * `GET admin/sync/destinations?source=&sites=a,b`: each destination's relationship, field rows
	 * (inherited and current) and speed profile.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function destinations( WP_REST_Request $request ): WP_REST_Response {
		$sites = array_filter( explode( ',', (string) $request->get_param( 'sites' ) ) );
		return new WP_REST_Response( array( 'destinations' => null === $this->planner ? array() : $this->planner->destinations( (string) $request->get_param( 'source' ), $sites ) ), 200 );
	}

	/**
	 * `GET admin/sync/draft`: the current admin's saved wizard choices.
	 */
	public function getDraft(): WP_REST_Response {
		$draft = get_user_meta( get_current_user_id(), self::DRAFT_META, true );
		return new WP_REST_Response( is_array( $draft ) ? $draft : array( 'draft' => null ), 200 );
	}

	/**
	 * `PUT admin/sync/draft` body `{draft}` (null clears it).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function putDraft( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$draft = ( (array) $request->get_json_params() )['draft'] ?? null;
		if ( null === $draft ) {
			delete_user_meta( get_current_user_id(), self::DRAFT_META );
			return new WP_REST_Response( array( 'draft' => null ), 200 );
		}
		if ( ! is_array( $draft ) || strlen( (string) wp_json_encode( $draft ) ) > 65536 ) {
			return self::error( 'svmp_invalid_param', 'The draft is too large.', 413 );
		}
		$value = array(
			'draft'    => $draft,
			'saved_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		update_user_meta( get_current_user_id(), self::DRAFT_META, $value );
		return new WP_REST_Response( $value, 200 );
	}

	/**
	 * `POST admin/sync/prepare`: drafts for new relationships and a dry run. Nothing reaches a store.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function prepare( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( null === $this->planner ) {
			return self::error( 'svmp_not_available', 'Not available on this site.', 404 );
		}
		try {
			$id = $this->planner->prepare( (array) $request->get_json_params(), get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( 'svmp_invalid_param', $e->getMessage(), 422 );
		} catch ( SyncException $e ) {
			return self::error( 'svmp_self_join_failed', $e->getMessage(), 502 );
		}
		return new WP_REST_Response( array( 'dry_job_id' => $id ), 201 );
	}

	/**
	 * `POST admin/sync/launch` body `{dry_job_id, start: now|quiet}`: apply the choices, switch the
	 * relationships on and start the job.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function launch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( null === $this->planner ) {
			return self::error( 'svmp_not_available', 'Not available on this site.', 404 );
		}
		$body = (array) $request->get_json_params();
		try {
			$out = $this->planner->launch( (string) ( $body['dry_job_id'] ?? '' ), 'quiet' === ( $body['start'] ?? 'now' ) ? 'quiet' : 'now', get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( 'svmp_invalid_param', $e->getMessage(), 422 );
		} catch ( \RuntimeException $e ) {
			return self::error( 'svmp_not_ready', $e->getMessage(), 409 );
		}
		delete_user_meta( get_current_user_id(), self::DRAFT_META );
		return new WP_REST_Response( $out, $out['already'] ? 200 : 201 );
	}

	/**
	 * `GET admin/sync/sites`: every website that can send or receive products, this one first.
	 */
	public function websites(): WP_REST_Response {
		$own  = $this->roles->siteId();
		$list = array(
			array(
				'site_id'   => $own,
				'name'      => '' !== get_bloginfo( 'name' ) ? get_bloginfo( 'name' ) : (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'url'       => home_url(),
				'host'      => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
				'this_site' => true,
				'joined'    => $this->self_store->joined(),
				'healthy'   => true,
				'status'    => 'active',
			),
		);
		foreach ( $this->sites->all() as $row ) {
			// Offline and paused websites are listed so the wizard can show them as unavailable.
			if ( ! empty( $row['is_self'] ) || $own === (string) $row['site_id'] || ! in_array( (string) $row['status'], array( 'active', 'offline', 'paused' ), true ) ) {
				continue;
			}
			$lane = null === $this->lanes ? array() : $this->lanes->get( (string) $row['site_id'] );
			$held = 'held' === (string) ( $lane['state'] ?? '' );
			$code = '';
			if ( $held ) {
				global $wpdb;
				// Why it is held (the key was revoked, the signature is refused…), as the Websites screen says it.
				$code = (string) $wpdb->get_var( $wpdb->prepare( "SELECT last_error_code FROM %i WHERE site_id = %s AND status = 'held' AND last_error_code <> '' ORDER BY updated_at DESC LIMIT 1",$wpdb->prefix . 'svmp_deliveries', (string) $row['site_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
			}
			$list[] = array(
				'site_id'           => (string) $row['site_id'],
				'name'              => '' !== (string) $row['name'] ? (string) $row['name'] : (string) $row['host'],
				'url'               => (string) $row['url'],
				'host'              => (string) $row['host'],
				'this_site'         => false,
				'joined'            => true,
				'healthy'           => 'open' !== (string) $row['circuit_state'] && ! ( $held && 'auth' === (string) ( $lane['hold_reason'] ?? '' ) ),
				'status'            => (string) $row['status'],
				'circuit_state'     => (string) $row['circuit_state'],
				'lane_state'        => (string) ( $lane['state'] ?? 'open' ),
				'hold_reason'       => (string) ( $lane['hold_reason'] ?? '' ),
				'last_error_code'   => $code,
				'last_heartbeat_at' => empty( $row['last_heartbeat_at'] ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $row['last_heartbeat_at'] . ' UTC' ) ),
			);
		}
		return new WP_REST_Response(
			array(
				'websites'      => $list,
				'relationships' => array_map(
					static fn ( array $r ): array => array(
						'relationship_id'  => (string) $r['relationship_id'],
						'source_site'      => (string) $r['source_site'],
						'destination_site' => (string) $r['destination_site'],
						'status'           => (string) $r['status'],
					),
					$this->relationships->all()
				),
			),
			200
		);
	}

	/**
	 * `POST admin/sync/start`: set up and start syncing products from one website to another.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_RULES ) ) {
			return self::error( 'rest_forbidden', 'Ask an administrator to start a sync.', 403 );
		}
		$source = (string) $request['source_site'];
		$dest   = (string) $request['destination_site'];
		if ( '' === $source || '' === $dest ) {
			return self::error( 'svmp_invalid_param', 'Choose the website to copy from and the website to copy to.', 400 );
		}
		if ( $source === $dest ) {
			return self::error( 'svmp_invalid_param', 'Choose two different websites.', 400 );
		}

		$own = $this->roles->siteId();
		foreach ( array( $source, $dest ) as $site ) {
			if ( $own === $site ) {
				if ( $this->self_store->joined() ) {
					continue;
				}
				if ( ! current_user_can( Capabilities::MANAGE_CONNECTIONS ) ) {
					return self::error( 'rest_forbidden', 'Ask an administrator to include this website\'s own products.', 403 );
				}
				try {
					$this->self_store->ensure();
				} catch ( SyncException $e ) {
					return self::error( 'svmp_self_join_failed', $e->getMessage(), 502 );
				}
				continue;
			}
			$row = $this->sites->get( $site );
			// An offline store is still connected: what is sent to it waits until it answers.
			if ( null === $row || ! in_array( (string) $row['status'], array( 'active', 'offline' ), true ) ) {
				return self::error( 'svmp_invalid_param', 'One of the websites is not connected any more. Reconnect it under Website Connections.', 400 );
			}
		}

		$ready = $this->relationship( $source, $dest );
		if ( $ready instanceof WP_Error ) {
			return $ready;
		}

		$filter = $request['published_only'] ? array( 'status' => array( 'publish' ) ) : array();
		try {
			$job_id = $this->jobs->create(
				'initial_sync',
				$source,
				array( $dest ),
				$filter,
				array(
					'link_existing' => true,
					'verify'        => true,
				),
				get_current_user_id()
			);
		} catch ( \RuntimeException $e ) {
			// The same sync is already running: take the admin to it.
			if ( 1 === preg_match( '/job_[0-9A-Za-z]+/', $e->getMessage(), $m ) ) {
				return new WP_REST_Response(
					array(
						'job_id'  => $m[0],
						'already' => true,
					),
					200
				);
			}
			return self::error( 'svmp_job_exists', $e->getMessage(), 409 );
		} catch ( \InvalidArgumentException $e ) {
			return self::error( 'svmp_invalid_param', $e->getMessage(), 422 );
		}

		return new WP_REST_Response(
			array(
				'job_id'  => $job_id,
				'already' => false,
			),
			201
		);
	}

	/**
	 * Make sure an active relationship exists, through the regular relationship routes.
	 *
	 * @param string $source Source site.
	 * @param string $dest   Destination site.
	 * @return true|WP_Error
	 */
	private function relationship( string $source, string $dest ): bool|WP_Error {
		$rel = $this->relationships->between( $source, $dest );
		if ( null !== $rel && 'active' === (string) $rel['status'] ) {
			return true;
		}
		if ( null === $rel ) {
			$created = self::internal(
				'POST',
				'/svmp/v1/admin/relationships',
				array(
					'source_site'      => $source,
					'destination_site' => $dest,
				)
			);
			if ( $created->is_error() ) {
				return self::error( 'svmp_relationship_failed', (string) ( $created->get_data()['message'] ?? 'Could not set up syncing between these websites.' ), 500 );
			}
			$rel = (array) $this->relationships->between( $source, $dest );
		}
		$path      = '/svmp/v1/admin/relationships/' . $rel['relationship_id'];
		$activated = self::internal( 'POST', $path . '/activate', array() );
		if ( 428 === $activated->get_status() ) {
			// Copies exist already; the admin confirmed in the sync dialog, so preview and confirm.
			$preview   = self::internal( 'POST', $path . '/preview', array() );
			$activated = self::internal( 'POST', $path . '/activate', array( 'confirm_token' => (string) ( $preview->get_data()['confirm_token'] ?? '' ) ) );
		}
		if ( $activated->is_error() ) {
			return self::error( 'svmp_relationship_failed', (string) ( $activated->get_data()['message'] ?? 'Could not switch syncing on.' ), 500 );
		}
		return true;
	}

	/**
	 * Dispatch an internal REST request as the current user.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   JSON body.
	 */
	private static function internal( string $method, string $route, array $body ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( (object) $body ) );
		return rest_do_request( $request );
	}

	/**
	 * Error response.
	 *
	 * @param string $code    Code.
	 * @param string $message Message for the admin.
	 * @param int    $status  HTTP status.
	 */
	private static function error( string $code, string $message, int $status ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
