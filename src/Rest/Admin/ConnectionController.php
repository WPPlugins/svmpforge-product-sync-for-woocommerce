<?php
/**
 * Store (Node) admin routes for its Hub connection (api-specification §7.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\NodeHeartbeat;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Pairing\NodePairing;
use Svmpforge\ProductSync\Pairing\PairingStore;
use Svmpforge\ProductSync\Rest\ErrorResponse;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use Svmpforge\ProductSync\Security\KeyRotation;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Transport\SignedClient;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `admin/connection` routes. Available on stores and on unconfigured sites (so they can pair).
 */
final class ConnectionController {

	private const NS = 'svmp/v1';

	/**
	 * Constructor.
	 *
	 * @param NodePairing     $pairing     Codes and disconnect.
	 * @param NodeCredentials $credentials Hub connection.
	 * @param RoleManager     $roles       Identity.
	 * @param KeyRotation     $rotation    Key rotation.
	 * @param NodeHeartbeat   $heartbeat   Connection test.
	 * @param Logger          $logger      Audit.
	 * @param SignedClient    $client      Signed transport, so the connection poll can finish a pending pairing.
	 */
	public function __construct(
		private readonly NodePairing $pairing,
		private readonly NodeCredentials $credentials,
		private readonly RoleManager $roles,
		private readonly KeyRotation $rotation,
		private readonly NodeHeartbeat $heartbeat,
		private readonly Logger $logger,
		private readonly ?SignedClient $client = null
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		$manage  = static fn (): bool => current_user_can( Capabilities::MANAGE_CONNECTIONS );

		register_rest_route(
			self::NS,
			'/admin/connection',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'show' ),
				'permission_callback' => $view,
			)
		);
		register_rest_route(
			self::NS,
			'/admin/connection/code',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'createCode' ),
					'permission_callback' => $manage,
					'args'                => array(
						'expected_hub_url' => array(
							'type'    => array( 'string', 'null' ),
							'default' => null,
						),
						'allow_re_adopt'   => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancelCode' ),
					'permission_callback' => $manage,
				),
			)
		);
		register_rest_route(
			self::NS,
			'/admin/connection/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => $operate,
			)
		);
		register_rest_route(
			self::NS,
			'/admin/connection/rotate-key',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rotate' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/admin/connection/disconnect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'disconnect' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			'/admin/connection/identity',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'identity' ),
				'permission_callback' => $manage,
				'args'                => array(
					'action' => array(
						'type'     => 'string',
						'enum'     => array( 'confirm_move', 'repair' ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * `GET admin/connection`.
	 */
	public function show(): WP_REST_Response {
		if ( null !== $this->client ) {
			// The admin is watching the connect screen: finish a pending pairing right away
			// instead of waiting for the scheduled action (slow hosts, blocked loopbacks). This
			// includes a reconnect, which re-adopts a store that is still paired.
			$this->pairing->confirmPendingNow( $this->client );
		}
		$hub = $this->credentials->isPaired() ? $this->credentials->hub() : null;
		return new WP_REST_Response(
			array(
				'paired'         => null !== $hub,
				'role'           => $this->roles->role()->value,
				'site_id'        => $this->roles->siteId(),
				'identity_state' => $this->roles->identityState(),
				'code'           => $this->pairing->codeState(),
				'hub'            => null === $hub ? null : array(
					'site_id'   => $hub['hub_site_id'],
					'url'       => $hub['hub_url'],
					'key_id'    => $hub['key_id'],
					'paired_at' => $hub['paired_at'],
				),
			),
			200
		);
	}

	/**
	 * `POST admin/connection/code`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function createCode( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$hub_url = $request['expected_hub_url'];
		$host    = is_string( $hub_url ) && '' !== $hub_url ? strtolower( (string) wp_parse_url( $hub_url, PHP_URL_HOST ) ) : '';
		try {
			$code = $this->pairing->createCode( $request['allow_re_adopt'] ? 're_adopt' : 'new', $host, get_current_user_id() );
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
		$response = new WP_REST_Response( $code, 201 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * `DELETE admin/connection/code`.
	 */
	public function cancelCode(): WP_REST_Response {
		( new PairingStore() )->cancelActive();
		$this->logger->audit( 'pairing.code_cancelled' );
		return new WP_REST_Response( null, 204 );
	}

	/**
	 * `POST admin/connection/test`: a signed heartbeat to the Hub.
	 */
	public function test(): WP_REST_Response {
		if ( ! $this->credentials->isPaired() ) {
			return new WP_REST_Response(
				array(
					'ok'        => false,
					'svmp_code' => ErrorCode::UnknownSite->value,
				),
				200
			);
		}
		$start = microtime( true );
		$ok    = $this->heartbeat->send();
		return new WP_REST_Response(
			array(
				'ok'         => $ok,
				'latency_ms' => (int) round( ( microtime( true ) - $start ) * 1000 ),
			),
			200
		);
	}

	/**
	 * `POST admin/connection/rotate-key`.
	 */
	public function rotate(): WP_REST_Response|WP_Error {
		try {
			$key_id = $this->rotation->rotateFromNode();
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
		return new WP_REST_Response( array( 'key_id' => $key_id ), 200 );
	}

	/**
	 * `POST admin/connection/disconnect`.
	 */
	public function disconnect(): WP_REST_Response|WP_Error {
		try {
			$this->pairing->disconnect();
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
		return $this->show();
	}

	/**
	 * `POST admin/connection/identity` with `confirm_move` or `repair`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function identity( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( 'confirm_move' === $request['action'] ) {
			$this->roles->recordFingerprint();
			$this->logger->audit( 'site.confirm_move', array( 'home_url' => home_url() ), 'site', $this->roles->siteId() );
			return $this->show();
		}
		// Repair: forget the old key so the store can be paired again in re_adopt mode.
		if ( $this->credentials->isPaired() ) {
			try {
				$this->pairing->disconnect();
			} catch ( SyncException $e ) {
				return ErrorResponse::fromException( $e );
			}
		}
		return $this->show();
	}
}
