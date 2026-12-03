<?php
/**
 * Registers REST routes under `svmp/v1` (api-specification §5–§7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Apply\ApplyService;
use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Reset;
use Svmpforge\ProductSync\Detection\CatalogSummary;
use Svmpforge\ProductSync\Detection\DigestProvider;
use Svmpforge\ProductSync\Detection\ExportService;
use Svmpforge\ProductSync\Detection\SnapshotProvider;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Dispatcher\Dispatcher;
use Svmpforge\ProductSync\Hub\Intake\EventIntake;
use Svmpforge\ProductSync\Hub\Intake\IntakeLimiter;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Pairing\HubPairing;
use Svmpforge\ProductSync\Pairing\NodeInfo;
use Svmpforge\ProductSync\Pairing\NodePairing;
use Svmpforge\ProductSync\Rest\Admin\ConnectController;
use Svmpforge\ProductSync\Rest\Admin\ConnectionController;
use Svmpforge\ProductSync\Rest\Admin\SetupController;
use Svmpforge\ProductSync\Rest\Admin\SitesController;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use Svmpforge\ProductSync\Security\KeyRotation;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Route registration. Routes of a role that is not enabled are not registered (404).
 */
final class RestApi {

	public const NAMESPACE = 'svmp/v1';

	/**
	 * Constructor.
	 *
	 * @param RoleManager          $roles      Role and identity.
	 * @param SignedRoutes         $signed     Signed-route authentication.
	 * @param Clock                $clock      Time.
	 * @param NodePairing          $node       Node pairing.
	 * @param HubPairing           $hub        Hub pairing.
	 * @param KeyRotation          $rotation   Key rotation.
	 * @param SiteRegistry         $sites      Hub site registry.
	 * @param SitesController      $admin_hub  Hub admin routes.
	 * @param ConnectionController $admin_node Store admin routes.
	 * @param SetupController      $admin_setup Setup routes (every role).
	 * @param ConnectController    $admin_connect Connection-check routes (every role).
	 * @param EventIntake          $intake     Hub event intake.
	 * @param SnapshotProvider     $snapshots  Store snapshots.
	 * @param ApplyService         $applier    Store applier.
	 * @param DigestProvider       $digest     Store digest.
	 * @param ExportService|null   $export     Store export for jobs.
	 * @param IntakeLimiter|null   $limiter    Incoming events per store (Hub).
	 * @param Reset|null           $reset      Start over (a store told by its Hub).
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly SignedRoutes $signed,
		private readonly Clock $clock,
		private readonly NodePairing $node,
		private readonly HubPairing $hub,
		private readonly KeyRotation $rotation,
		private readonly SiteRegistry $sites,
		private readonly SitesController $admin_hub,
		private readonly ConnectionController $admin_node,
		private readonly SetupController $admin_setup,
		private readonly ConnectController $admin_connect,
		private readonly EventIntake $intake,
		private readonly SnapshotProvider $snapshots,
		private readonly ApplyService $applier,
		private readonly DigestProvider $digest,
		private readonly ?ExportService $export = null,
		private readonly ?IntakeLimiter $limiter = null,
		private readonly ?Reset $reset = null
	) {
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'noCache' ), 0, 3 );
		$this->signed->register();
	}

	/**
	 * Every answer under `svmp/v1` is for one request only. Page caches that also store REST
	 * answers of visitors (LiteSpeed Cache's "Cache REST API" is on by default, and a signed
	 * request has no login cookie) would otherwise hand the next request a stored copy: an old
	 * site role to the connection wizard, a health check signed for another request.
	 *
	 * @param mixed           $result  Short-circuit result (passed through).
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function noCache( $result, $server, $request ) {
		unset( $server );
		if ( $request instanceof WP_REST_Request && str_starts_with( $request->get_route(), '/' . self::NAMESPACE . '/' ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The page caches' shared constant (LiteSpeed Cache, W3 Total Cache, WP Super Cache).
			}
			do_action( 'litespeed_control_set_nocache', 'Product Sync REST request' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache's own API.
			if ( ! headers_sent() ) {
				header( 'X-LiteSpeed-Cache-Control: no-cache' );
				header( 'Cache-Control: no-store, private' );
			}
		}
		return $result;
	}

	/**
	 * Register routes for the enabled roles. Routes of a disabled role do not exist (404).
	 */
	public function routes(): void {
		$role = $this->roles->role();

		// Pairing is allowed before the role is chosen (a fresh store joins) and on a Hub (its own
		// shop joins its network as a store). Without an active one-time code it refuses.
		register_rest_route(
			self::NAMESPACE,
			'/node/pair',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'nodePair' ),
				'permission_callback' => '__return_true', // Authenticated by the pairing MAC inside the callback (api-specification §2, scheme P).
				'args'                => self::pairArgs(),
			)
		);
		if ( $role->isNode() || Role::Unconfigured === $role ) {
			$this->admin_node->routes();
		}

		if ( $role->isNode() ) {
			$this->signedRoute( '/node/health', WP_REST_Server::READABLE, 'nodeHealth' );
			$this->signedRoute( '/node/rotate-key', WP_REST_Server::CREATABLE, 'nodeRotateKey' );
			$this->signedRoute( '/node/product/(?P<id>\d+)/snapshot', WP_REST_Server::READABLE, 'nodeSnapshot' );
			$this->signedRoute( '/node/apply', WP_REST_Server::CREATABLE, 'nodeApply' );
			$this->signedRoute( '/node/apply-batch', WP_REST_Server::CREATABLE, 'nodeApplyBatch' );
			$this->signedRoute( '/node/digest', WP_REST_Server::READABLE, 'nodeDigest' );
			$this->signedRoute( '/node/export', WP_REST_Server::READABLE, 'nodeExport' );
			$this->signedRoute( '/node/export/assign', WP_REST_Server::CREATABLE, 'nodeExportAssign' );
			$this->signedRoute( '/node/catalog', WP_REST_Server::READABLE, 'nodeCatalog' );
			$this->signedRoute( '/node/copies/unpublish', WP_REST_Server::CREATABLE, 'nodeUnpublishCopies' );
			$this->signedRoute( '/node/reset', WP_REST_Server::CREATABLE, 'nodeReset' );
		}

		if ( $role->isHub() ) {
			$this->signedRoute( '/hub/pair/complete', WP_REST_Server::CREATABLE, 'hubPairComplete' );
			$this->signedRoute( '/hub/heartbeat', WP_REST_Server::CREATABLE, 'hubHeartbeat' );
			$this->signedRoute( '/hub/rotate-key', WP_REST_Server::CREATABLE, 'hubRotateKey' );
			$this->signedRoute( '/hub/events', WP_REST_Server::CREATABLE, 'hubEvents' );
			$this->signedRoute( '/hub/disconnect', WP_REST_Server::CREATABLE, 'hubDisconnect' );
			$this->admin_hub->routes();
		}

		$this->admin_setup->routes();
		$this->admin_connect->routes();

		register_rest_route(
			self::NAMESPACE,
			'/admin/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'adminStatus' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::VIEW ),
			)
		);
	}

	/**
	 * Register a Hub ↔ Node route authenticated by request signature.
	 *
	 * @param string $route    Route under the namespace.
	 * @param string $methods  HTTP methods.
	 * @param string $callback Method of this class.
	 */
	private function signedRoute( string $route, string $methods, string $callback ): void {
		register_rest_route(
			self::NAMESPACE,
			$route,
			array(
				'methods'             => $methods,
				'callback'            => array( $this, $callback ),
				'permission_callback' => array( $this->signed, 'authenticate' ),
			)
		);
	}

	/**
	 * `POST /node/pair`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodePair( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( ! $this->allowPairAttempt() ) {
			return ErrorResponse::make( ErrorCode::RateLimited, 'Too many pairing attempts. Try again later.' );
		}
		try {
			$host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$result = $this->node->handlePairRequest( $request->get_json_params(), $host );
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'svmp_pairing_confirm', array( $result['pair_id'] ), 'svmp' );
		} else {
			wp_schedule_single_event( time(), 'svmp_pairing_confirm', array( $result['pair_id'] ) );
		}

		$response = new WP_REST_Response( $result, 200 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * `GET /node/health` (signed probe, spec §7).
	 */
	public function nodeHealth(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'status'         => 'ok',
				'site_id'        => $this->roles->siteId(),
				'identity_state' => $this->roles->identityState(),
				'server_time'    => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
				'plugin_version' => defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev',
				'schema_min'     => 1,
				'schema_max'     => 1,
				'runner'         => \Svmpforge\ProductSync\Core\RunnerHeartbeat::state(),
				'environment'    => \Svmpforge\ProductSync\Core\Environment::facts(),
			),
			200
		);
	}

	/**
	 * `POST /node/copies/unpublish` (signed): the Hub is disconnecting this store and the admin chose
	 * to set the products it received to draft. Runs in the background on this store.
	 */
	public function nodeUnpublishCopies(): WP_REST_Response {
		return new WP_REST_Response( array( 'scheduled' => ( new \Svmpforge\ProductSync\Apply\CopyUnpublisher() )->schedule() ), 202 );
	}

	/**
	 * `POST /node/reset` (signed): the Hub resets its network, so this store resets Product Sync
	 * too and can be connected again from scratch. Products stay. The answer is still signed with
	 * the key the request came with.
	 */
	public function nodeReset(): WP_REST_Response {
		$this->reset?->fromHub();
		return new WP_REST_Response( array( 'reset' => true ), 200 );
	}

	/**
	 * `POST /hub/disconnect` (signed): a store resets Product Sync and asks to be removed. Its
	 * keys are revoked at once and what still waits for it is cancelled, as when an admin
	 * disconnects it here.
	 */
	public function hubDisconnect(): WP_REST_Response {
		$peer = $this->signed->peer();
		if ( null !== $peer ) {
			$this->admin_hub->remove( $peer->site_id, 'node' );
		}
		return new WP_REST_Response( array( 'disconnected' => true ), 200 );
	}

	/**
	 * `POST /hub/pair/complete`.
	 */
	public function hubPairComplete(): WP_REST_Response {
		$peer = $this->signed->peer();
		$this->hub->complete( $peer ? $peer->site_id : '' );
		return new WP_REST_Response( array( 'status' => 'active' ), 200 );
	}

	/**
	 * `POST /hub/heartbeat` (spec §7). Any signed request also counts as contact.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function hubHeartbeat( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;
		$peer   = $this->signed->peer();
		$params = $request->get_json_params();
		$now    = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$runner = in_array( $params['runner'] ?? '', array( 'cron_loop', 'daemon', 'wp_cron', 'unknown' ), true ) ? (string) $params['runner'] : 'unknown';

		if ( null !== $peer ) {
			$version = substr( sanitize_text_field( (string) ( $params['plugin_version'] ?? '' ) ), 0, 20 );
			$before  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT plugin_version FROM %i WHERE site_id = %s",$wpdb->prefix . 'svmp_sites', $peer->site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
			Formats::update(
				$wpdb->prefix . 'svmp_sites',
				array(
					'last_heartbeat_at' => $now,
					'last_contact_at'   => $now,
					'runner_state'      => $runner,
					'plugin_version'    => $version,
					'updated_at'        => $now,
				),
				array( 'site_id' => $peer->site_id )
			);
			if ( '' !== $before && '' !== $version && $before !== $version ) {
				// The store was updated: what waits there for its next try may work now (an update
				// often is the fix), so it goes at once instead of after its back-off. Attempts stay.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET next_attempt_at = %s, updated_at = %s WHERE site_id = %s AND status = 'retry_scheduled' AND next_attempt_at > %s",$wpdb->prefix . 'svmp_deliveries', $now, $now, $peer->site_id, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, lane_claim index.
				Dispatcher::schedule();
			}
			// A store that suspects it is a copy reports it; the Hub shows it until an admin confirms (spec §9.5).
			if ( 'suspect' === ( $params['identity_state'] ?? '' ) ) {
				$this->sites->setIdentityState( $peer->site_id, 'suspect' );
			}
			// Versions for the Websites screen, and the clock difference seen in the signed timestamp.
			$env  = is_array( $params['environment'] ?? null ) ? $params['environment'] : array();
			$sent = strtotime( (string) $request->get_header( 'X-Svmp-Timestamp' ) );
			$this->sites->setEnv(
				$peer->site_id,
				array_intersect_key( $env, array_flip( array( 'wp', 'wc', 'php', 'hpos' ) ) ) + array( 'clock_skew' => false === $sent ? null : $sent - $this->clock->now()->getTimestamp() )
			);
			/**
			 * Fires when the Hub receives a store's heartbeat.
			 *
			 * @param string $site_id The store.
			 */
			do_action( 'svmp_heartbeat_received', $peer->site_id );
		}

		return new WP_REST_Response(
			array(
				'server_time' => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
				'interval'    => 60,
			),
			200
		);
	}

	/**
	 * `POST /node/rotate-key` (api-specification §5.8).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeRotateKey( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$peer = $this->signed->peer();
		if ( null === $peer ) {
			return ErrorResponse::make( ErrorCode::BadSignature, 'Not authenticated.' );
		}
		try {
			return new WP_REST_Response( $this->rotation->answerOnNode( (array) $request->get_json_params(), $peer ), 200 );
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
	}

	/**
	 * `POST /hub/rotate-key` (api-specification §6.4).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function hubRotateKey( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$peer = $this->signed->peer();
		if ( null === $peer ) {
			return ErrorResponse::make( ErrorCode::BadSignature, 'Not authenticated.' );
		}
		try {
			return new WP_REST_Response( $this->rotation->answerOnHub( (array) $request->get_json_params(), $peer ), 200 );
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
	}

	/**
	 * `POST /hub/events` (api-specification §6.1): ≤ 20 events and ≤ 1 MB per batch.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function hubEvents( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$peer   = $this->signed->peer();
		$events = $request->get_json_params()['events'] ?? null;
		if ( null === $peer ) {
			return ErrorResponse::make( ErrorCode::BadSignature, 'Not authenticated.' );
		}
		if ( ! is_array( $events ) || array() === $events ) {
			return ErrorResponse::make( ErrorCode::MissingField, 'events is required.' );
		}
		if ( count( $events ) > 20 || strlen( (string) $request->get_body() ) > 1048576 ) {
			return new WP_Error( 'svmp_batch_too_large', 'At most 20 events and 1 MB per batch.', array( 'status' => 413 ) );
		}
		$wait = null === $this->limiter ? 0 : $this->limiter->take( $peer->site_id, count( $events ) );
		if ( $wait > 0 ) {
			// Over the store's incoming-events limit: it keeps the events and sends them again later.
			$busy = new WP_REST_Response(
				array(
					'code'    => ErrorCode::RateLimited->restCode(),
					'message' => 'Too many changes at once. Send them again after the Retry-After time.',
					'data'    => array(
						'status'    => 429,
						'svmp_code' => ErrorCode::RateLimited->value,
						'retryable' => true,
					),
				),
				429
			);
			$busy->header( 'Retry-After', (string) $wait );
			return $busy;
		}
		$results = $this->intake->accept( array_values( $events ), $peer->site_id );
		foreach ( $results as $result ) {
			if ( 'accepted' === ( $result['result'] ?? '' ) ) {
				// Send the new deliveries before answering, so the other websites update with this save.
				do_action( 'svmp_dispatch_live' );
				break;
			}
		}
		return new WP_REST_Response(
			array(
				'results'     => $results,
				'server_time' => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	/**
	 * `POST /node/apply` (api-specification §5.2).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeApply( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = $request->get_json_params();
		if ( ! is_array( $body ) ) {
			return ErrorResponse::make( ErrorCode::InvalidField, 'The body must be JSON.' );
		}
		if ( strlen( (string) $request->get_body() ) > 1572864 ) {
			return new WP_Error( 'svmp_apply_too_large', 'An apply request is limited to 1.5 MiB.', array( 'status' => 413 ) );
		}
		try {
			return new WP_REST_Response( $this->applier->apply( $body ), 200 );
		} catch ( SyncException $e ) {
			$error = ErrorResponse::fromException( $e );
			if ( ErrorCode::InProgress === $e->error ) {
				$error->add_data( array_merge( (array) $error->get_error_data(), array( 'retry_after' => 5 ) ) );
			}
			return $error;
		}
	}

	/**
	 * `POST /node/apply-batch` (api-specification §5.3): ≤ 25 items, ≤ 2 MB.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeApplyBatch( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body  = $request->get_json_params();
		$items = is_array( $body ) ? ( $body['items'] ?? null ) : null;
		if ( ! is_array( $items ) || array() === $items ) {
			return ErrorResponse::make( ErrorCode::MissingField, 'items is required.' );
		}
		if ( count( $items ) > 25 || strlen( (string) $request->get_body() ) > 2097152 ) {
			return new WP_Error( 'svmp_batch_too_large', 'At most 25 items and 2 MB per batch.', array( 'status' => 413 ) );
		}
		return new WP_REST_Response( $this->applier->applyBatch( $body ), 200 );
	}

	/**
	 * `GET /node/digest` (api-specification §5.4).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeDigest( WP_REST_Request $request ): WP_REST_Response {
		$role  = (string) $request->get_param( 'role' );
		$gpids = (string) $request->get_param( 'gpids' );
		return new WP_REST_Response(
			$this->digest->page(
				(string) $request->get_param( 'cursor' ),
				(int) ( $request->get_param( 'per_page' ) ?? 500 ),
				in_array( $role, array( 'source', 'copy' ), true ) ? $role : 'all',
				'1' === (string) $request->get_param( 'drift' ),
				'' === $gpids ? array() : explode( ',', $gpids )
			),
			200
		);
	}

	/**
	 * `GET /node/export` (api-specification §5.6): one keyset page for a job.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeExport( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( null === $this->export ) {
			return new WP_Error( 'svmp_not_available', 'Export is not available.', array( 'status' => 404 ) );
		}
		$query = array_map( 'strval', array_intersect_key( (array) $request->get_query_params(), array_flip( array( 'job_id', 'mode', 'cursor', 'page_seq', 'filter', 'filter_hash', 'parent' ) ) ) );
		try {
			return new WP_REST_Response( $this->export->page( $query ), 200 );
		} catch ( SyncException $e ) {
			$reason = (string) ( $e->details['reason'] ?? '' );
			if ( in_array( $reason, array( 'export_filter_mismatch', 'export_page_gap' ), true ) ) {
				return new WP_Error( 'svmp_' . $reason, $e->getMessage(), array( 'status' => 409 ) );
			}
			return ErrorResponse::fromException( $e );
		}
	}

	/**
	 * `GET /node/catalog?filter=<base64url JSON>&terms=1` (api-specification §5.9): product counts
	 * and how a job filter splits them, for the Hub's sync wizard.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeCatalog( WP_REST_Request $request ): WP_REST_Response {
		$raw    = (string) $request->get_param( 'filter' );
		$filter = '' === $raw ? array() : json_decode( (string) base64_decode( strtr( $raw, '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- base64url transport encoding.
		return new WP_REST_Response( CatalogSummary::build( is_array( $filter ) ? $filter : array(), '1' === (string) $request->get_param( 'terms' ) ), 200 );
	}

	/**
	 * `POST /node/export/assign` (api-specification §5.6).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeExportAssign( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = $request->get_json_params();
		if ( null === $this->export || ! is_array( $body ) || ! is_array( $body['assignments'] ?? null ) ) {
			return ErrorResponse::make( ErrorCode::MissingField, 'assignments is required.' );
		}
		return new WP_REST_Response( $this->export->assign( $body['assignments'] ), 200 );
	}

	/**
	 * `GET /node/product/{id}/snapshot` (api-specification §5.5).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function nodeSnapshot( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$claimed = (string) $request->get_param( 'gpid' );
			if ( ! preg_match( '/^gp_[0-9A-HJKMNP-TV-Z]{26}$/', $claimed ) ) {
				$claimed = '';
			}
			return new WP_REST_Response( $this->snapshots->get( (int) $request['id'], $claimed ), 200 );
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
	}

	/**
	 * `GET /admin/status`: role, identity and node facts for the admin UI.
	 */
	public function adminStatus(): WP_REST_Response {
		return new WP_REST_Response(
			array(
				'role'           => $this->roles->role()->value,
				'site_id'        => $this->roles->siteId(),
				'identity_state' => $this->roles->identityState(),
				'node'           => NodeInfo::collect( $this->roles ),
			),
			200
		);
	}

	/**
	 * Arguments of `POST /node/pair`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private static function pairArgs(): array {
		$b64 = array(
			'type'      => 'string',
			'required'  => true,
			'minLength' => 44,
			'maxLength' => 44,
		);
		return array(
			'pair_id'        => array(
				'type'     => 'string',
				'required' => true,
				'pattern'  => '^pr_[0-9A-HJKMNP-TV-Z]{26}$',
			),
			'mode'           => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array( 'new', 're_adopt' ),
			),
			'site_id'        => array(
				'type' => array( 'string', 'null' ),
			),
			'key_id'         => array(
				'type'     => 'string',
				'required' => true,
				'pattern'  => '^k_[0-9A-HJKMNP-TV-Z]{26}$',
			),
			'hub'            => array(
				'type'     => 'object',
				'required' => true,
			),
			'hub_public_key' => $b64,
			'hub_nonce'      => $b64,
			'hub_mac'        => $b64,
		);
	}

	/**
	 * At most 10 pairing attempts per hour per IP (api-specification §5.1).
	 */
	private function allowPairAttempt(): bool {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		$key = 'svmp_pair_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 10 ) {
			return false;
		}
		set_transient( $key, $n + 1, HOUR_IN_SECONDS );
		return true;
	}
}
