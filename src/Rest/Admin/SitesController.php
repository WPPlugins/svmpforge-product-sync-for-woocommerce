<?php
/**
 * Hub admin routes for connected stores (api-specification §7.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Dispatcher\DeliveryOps;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Pairing\HubPairing;
use Svmpforge\ProductSync\Rest\ErrorResponse;
use Svmpforge\ProductSync\Security\Capabilities;
use Svmpforge\ProductSync\Security\KeyRotation;
use Svmpforge\ProductSync\Transport\SignedClient;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `admin/sites` routes. Registered only when the Hub role is enabled.
 */
final class SitesController {

	private const NS = 'svmp/v1';

	private const SITE = '/admin/sites/(?P<site_id>site_[a-z2-7]{8})';

	/**
	 * Constructor.
	 *
	 * @param SiteRegistry     $sites    Registry.
	 * @param HubPairing       $pairing  Connect flow.
	 * @param KeyRotation      $rotation Key rotation.
	 * @param SignedClient     $client   Signed transport for the connection test.
	 * @param Logger           $logger   Audit.
	 * @param DeliveryOps|null $ops      Cancels a disconnected store's open changes.
	 */
	public function __construct(
		private readonly SiteRegistry $sites,
		private readonly HubPairing $pairing,
		private readonly KeyRotation $rotation,
		private readonly SignedClient $client,
		private readonly Logger $logger,
		private readonly ?DeliveryOps $ops = null
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = self::can( Capabilities::VIEW );
		$operate = self::can( Capabilities::OPERATE );
		$manage  = self::can( Capabilities::MANAGE_CONNECTIONS );

		register_rest_route(
			self::NS,
			'/admin/sites',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => fn (): WP_REST_Response => new WP_REST_Response( array( 'sites' => $this->sites->all() ), 200 ),
					'permission_callback' => $view,
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'connect' ),
					'permission_callback' => $manage,
					'args'                => array(
						'url'  => array(
							'type'     => 'string',
							'format'   => 'uri',
							'required' => true,
						),
						'code' => array(
							'type'      => 'string',
							'required'  => true,
							'maxLength' => 64,
						),
						'mode' => array(
							'type'    => 'string',
							'enum'    => array( 'new', 're_adopt' ),
							'default' => 'new',
						),
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			self::SITE,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'show' ),
				'permission_callback' => $view,
			)
		);
		register_rest_route(
			self::NS,
			self::SITE . '/test',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => $operate,
			)
		);
		register_rest_route(
			self::NS,
			self::SITE . '/disconnect',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'disconnect' ),
				'permission_callback' => $manage,
				'args'                => array(
					'confirm_name' => array(
						'type'     => 'string',
						'required' => true,
					),
					'products'     => array(
						'type'    => 'string',
						'enum'    => array( 'keep', 'draft' ),
						'default' => 'keep',
					),
				),
			)
		);
		register_rest_route(
			self::NS,
			self::SITE . '/rotate-key',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rotate' ),
				'permission_callback' => $manage,
			)
		);
		register_rest_route(
			self::NS,
			self::SITE . '/confirm-identity',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'confirmIdentity' ),
				'permission_callback' => $manage,
			)
		);
	}

	/**
	 * `POST admin/sites`: connect a store with its one-time code.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function connect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$url = (string) $request['url'];
		try {
			$site = $this->pairing->start( $url, (string) $request['code'], (string) $request['mode'] );
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
		$this->retireReplacedRows( $url, (string) $site['site_id'] );
		return new WP_REST_Response( $site, 201 );
	}

	/**
	 * After a store at this address reconnects under a new identity, retire old rows for the same
	 * address so the list never shows a dead duplicate.
	 *
	 * @param string $url     The address that just connected.
	 * @param string $site_id Its new site ID.
	 */
	private function retireReplacedRows( string $url, string $site_id ): void {
		foreach ( $this->sites->all() as $row ) {
			if ( (string) $row['site_id'] === $site_id || 'revoked' === (string) $row['status'] || ! empty( $row['is_self'] ) ) {
				continue;
			}
			if ( self::hostPort( (string) $row['url'] ) !== self::hostPort( $url ) ) {
				continue;
			}
			try {
				$this->pairing->disconnect( $this->sites, (string) $row['site_id'] );
				$this->logger->audit( 'site.replaced', array( 'by' => $site_id ), 'site', (string) $row['site_id'] );
			} catch ( SyncException $e ) {
				continue;
			}
		}
	}

	/**
	 * Host with its effective port, so two sites on one host but different ports stay distinct.
	 *
	 * @param string $url URL.
	 */
	private static function hostPort( string $url ): string {
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$port   = (int) ( $parts['port'] ?? ( 'http' === $scheme ? 80 : 443 ) );
		return strtolower( (string) ( $parts['host'] ?? '' ) ) . ':' . $port;
	}

	/**
	 * `GET admin/sites/{site_id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site = $this->sites->get( (string) $request['site_id'] );
		return null === $site ? ErrorResponse::make( ErrorCode::UnknownSite, 'Unknown site.' ) : new WP_REST_Response( $site, 200 );
	}

	/**
	 * `POST admin/sites/{site_id}/test`: signed health probe, reported as checks (reachable, signature,
	 * clock difference, WooCommerce, background runner).
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function test( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site_id = (string) $request['site_id'];
		try {
			$site     = $this->sites->require( $site_id );
			$key      = $this->sites->currentKey( $site_id );
			$response = $this->client->send( $key, $site_id, 'GET', $this->restBase( $site_id ), '/svmp/v1/node/health', array(), null, 10 );
		} catch ( SyncException $e ) {
			return new WP_REST_Response(
				array(
					'ok'        => false,
					'svmp_code' => $e->error->value,
					'message'   => $e->getMessage(),
					'checks'    => array( self::check( 'reach', __( 'Reachable', 'svmpforge-product-sync-for-woocommerce' ), 'fail', $e->getMessage() ) ),
					'tested_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
				),
				200
			);
		}
		$body   = $response->json();
		$code   = ErrorCode::fromAny( (string) ( $response->svmpCode() ?? '' ) );
		$env    = is_array( $body['environment'] ?? null ) ? $body['environment'] : array();
		$https  = str_starts_with( strtolower( (string) $site['url'] ), 'https:' );
		$checks = array();
		if ( 0 === $response->status || $response->status >= 500 ) {
			$checks[] = self::check( 'reach', $https ? __( 'Reachable over HTTPS', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Reachable', 'svmpforge-product-sync-for-woocommerce' ), 'fail', 0 === $response->status ? __( 'No answer', 'svmpforge-product-sync-for-woocommerce' ) : $response->status . ' ' . get_status_header_desc( $response->status ) );
			foreach ( array(
				'signature' => __( 'Signature', 'svmpforge-product-sync-for-woocommerce' ),
				'clock'     => __( 'Clock difference', 'svmpforge-product-sync-for-woocommerce' ),
				'wc'        => __( 'WooCommerce', 'svmpforge-product-sync-for-woocommerce' ),
				'runner'    => __( 'Background runner', 'svmpforge-product-sync-for-woocommerce' ),
			) as $name => $label ) {
				$checks[] = self::check( $name, $label, 'paus', __( 'Not checked', 'svmpforge-product-sync-for-woocommerce' ) );
			}
		} else {
			/* translators: %d: milliseconds. */
			$ms       = sprintf( __( '%d ms', 'svmpforge-product-sync-for-woocommerce' ), $response->duration_ms );
			$checks[] = $https
				? self::check( 'reach', __( 'Reachable over HTTPS', 'svmpforge-product-sync-for-woocommerce' ), 'ok', $ms )
				: self::check( 'reach', __( 'Reachable (not HTTPS)', 'svmpforge-product-sync-for-woocommerce' ), 'pend', $ms );
			$checks[] = $response->ok()
				? self::check( 'signature', __( 'Signature', 'svmpforge-product-sync-for-woocommerce' ), 'ok', __( 'Valid', 'svmpforge-product-sync-for-woocommerce' ) )
				: self::check( 'signature', __( 'Signature', 'svmpforge-product-sync-for-woocommerce' ), 'fail', $response->status . ' ' . self::refusal( $code ) );
			$skew     = null;
			if ( $response->ok() && is_string( $body['server_time'] ?? null ) && false !== strtotime( $body['server_time'] ) ) {
				$skew = (int) strtotime( $body['server_time'] ) - ( time() - intdiv( $response->duration_ms, 2000 ) );
			}
			if ( null === $skew ) {
				$checks[] = self::check( 'clock', __( 'Clock difference', 'svmpforge-product-sync-for-woocommerce' ), 'paus', __( 'Not checked', 'svmpforge-product-sync-for-woocommerce' ) );
			} else {
				/* translators: %d: seconds. */
				$secs     = 0 === $skew ? __( 'under 1 s', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%d s', 'svmpforge-product-sync-for-woocommerce' ), abs( $skew ) );
				$checks[] = self::check( 'clock', __( 'Clock difference', 'svmpforge-product-sync-for-woocommerce' ), abs( $skew ) < 60 ? 'ok' : ( abs( $skew ) < 300 ? 'pend' : 'fail' ), $secs );
			}
			$wc = (string) ( $env['wc'] ?? '' );
			if ( '' === $wc ) {
				$checks[] = self::check( 'wc', __( 'WooCommerce', 'svmpforge-product-sync-for-woocommerce' ), 'paus', $response->ok() ? __( 'Not reported (update Product Sync there)', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Not checked', 'svmpforge-product-sync-for-woocommerce' ) );
			} else {
				$hpos     = null === ( $env['hpos'] ?? null ) ? '' : ' · ' . ( $env['hpos'] ? __( 'HPOS on', 'svmpforge-product-sync-for-woocommerce' ) : __( 'HPOS off', 'svmpforge-product-sync-for-woocommerce' ) );
				$checks[] = self::check( 'wc', __( 'WooCommerce', 'svmpforge-product-sync-for-woocommerce' ), 'ok', $wc . $hpos );
			}
			$mode = (string) ( $body['runner']['mode'] ?? '' );
			if ( in_array( $mode, array( 'cron_loop', 'daemon' ), true ) && ! empty( $body['runner']['healthy'] ) ) {
				$checks[] = self::check( 'runner', __( 'Background runner', 'svmpforge-product-sync-for-woocommerce' ), 'ok', __( 'Server cron', 'svmpforge-product-sync-for-woocommerce' ) );
			} elseif ( in_array( $mode, array( 'cron_loop', 'daemon' ), true ) ) {
				$checks[] = self::check( 'runner', __( 'Background runner', 'svmpforge-product-sync-for-woocommerce' ), 'pend', __( 'Server cron not running now; WP-Cron covers it', 'svmpforge-product-sync-for-woocommerce' ) );
			} elseif ( 'wp_cron' === $mode ) {
				$checks[] = self::check( 'runner', __( 'Background runner', 'svmpforge-product-sync-for-woocommerce' ), 'pend', __( 'WP-Cron only', 'svmpforge-product-sync-for-woocommerce' ) );
			} else {
				$checks[] = self::check( 'runner', __( 'Background runner', 'svmpforge-product-sync-for-woocommerce' ), 'paus', $response->ok() ? __( 'Unknown', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Not checked', 'svmpforge-product-sync-for-woocommerce' ) );
			}
			if ( $response->ok() ) {
				$this->sites->setEnv( $site_id, array_intersect_key( $env, array_flip( array( 'wp', 'wc', 'php', 'hpos' ) ) ) + array( 'clock_skew' => $skew ) );
			}
		}
		return new WP_REST_Response(
			array(
				'ok'             => $response->ok(),
				'http_status'    => $response->status,
				'svmp_code'      => $response->svmpCode(),
				'latency_ms'     => $response->duration_ms,
				'identity_state' => $body['identity_state'] ?? null,
				'runner'         => $body['runner'] ?? null,
				'plugin_version' => $body['plugin_version'] ?? null,
				'checks'         => $checks,
				'tested_at'      => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}

	/**
	 * One line of the connection test.
	 *
	 * @param string $key   Check.
	 * @param string $label Label.
	 * @param string $state `ok`, `pend` (warning), `fail` or `paus` (not checked).
	 * @param string $value Result.
	 * @return array{key: string, label: string, state: string, value: string}
	 */
	private static function check( string $key, string $label, string $state, string $value ): array {
		return array(
			'key'   => $key,
			'label' => $label,
			'state' => $state,
			'value' => $value,
		);
	}

	/**
	 * Why a store refused a signed request, in a few words.
	 *
	 * @param ErrorCode|null $code Code from the store.
	 */
	private static function refusal( ?ErrorCode $code ): string {
		return match ( $code ) {
			ErrorCode::KeyRevoked       => __( 'key revoked', 'svmpforge-product-sync-for-woocommerce' ),
			ErrorCode::BadSignature     => __( 'signature not accepted', 'svmpforge-product-sync-for-woocommerce' ),
			ErrorCode::ClockSkew        => __( 'clocks too far apart', 'svmpforge-product-sync-for-woocommerce' ),
			ErrorCode::UnknownSite      => __( 'this Hub is not recognised', 'svmpforge-product-sync-for-woocommerce' ),
			ErrorCode::IdentityMismatch => __( 'website identity changed', 'svmpforge-product-sync-for-woocommerce' ),
			ErrorCode::SiteDisabled     => __( 'website disabled', 'svmpforge-product-sync-for-woocommerce' ),
			default                     => __( 'refused', 'svmpforge-product-sync-for-woocommerce' ),
		};
	}

	/**
	 * Remove a store from the network: what still waits for it would never be sent, so it is
	 * cancelled (and audited), then its keys are revoked at once.
	 *
	 * @param string $site_id   Store.
	 * @param string $initiator `hub` (an admin here) or `node` (the store reset itself).
	 * @return int Deliveries cancelled.
	 */
	public function remove( string $site_id, string $initiator ): int {
		$cancelled = 0;
		if ( null !== $this->ops ) {
			foreach ( DeliveryOps::CANCELLABLE as $status ) {
				$rows       = $this->ops->find(
					array(),
					array(
						'site_id' => $site_id,
						'status'  => $status,
						'limit'   => 5000,
					)
				);
				$cancelled += count( $this->ops->cancel( $rows )['cancelled'] );
			}
		}
		$this->pairing->disconnect( $this->sites, $site_id, $initiator );
		return $cancelled;
	}

	/**
	 * `POST admin/sites/{site_id}/disconnect` with `{ confirm_name }`: keys revoked at once.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function disconnect( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site_id = (string) $request['site_id'];
		$site    = $this->sites->get( $site_id );
		if ( null === $site ) {
			return ErrorResponse::make( ErrorCode::UnknownSite, 'Unknown site.' );
		}
		$expected = '' !== (string) $site['name'] ? (string) $site['name'] : (string) $site['host'];
		if ( trim( (string) $request['confirm_name'] ) !== $expected ) {
			return ErrorResponse::make( ErrorCode::InvalidField, 'Type the store name exactly to confirm.', array( 'field' => 'confirm_name' ) );
		}

		// Ask the store to unpublish what it received while the Hub can still sign requests to it.
		$unpublish = null;
		if ( 'draft' === (string) $request['products'] ) {
			try {
				$response  = $this->client->send( $this->sites->currentKey( $site_id ), $site_id, 'POST', $this->restBase( $site_id ), '/svmp/v1/node/copies/unpublish', array(), array(), 15 );
				$unpublish = array(
					'ok'    => $response->ok(),
					'count' => (int) ( $response->json()['scheduled'] ?? 0 ),
				);
			} catch ( SyncException $e ) {
				$unpublish = array(
					'ok'    => false,
					'count' => 0,
				);
			}
		}

		$cancelled = $this->remove( $site_id, 'hub' );
		$this->logger->audit(
			'site.disconnect_options',
			array(
				'products'  => (string) $request['products'],
				'unpublish' => $unpublish,
				'cancelled' => $cancelled,
			),
			'site',
			$site_id
		);

		return new WP_REST_Response(
			(array) $this->sites->get( $site_id ) + array(
				'unpublish' => $unpublish,
				'cancelled' => $cancelled,
			),
			200
		);
	}

	/**
	 * `POST admin/sites/{site_id}/rotate-key`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function rotate( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		try {
			$key_id = $this->rotation->rotateFromHub( (string) $request['site_id'] );
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}
		return new WP_REST_Response( array( 'key_id' => $key_id ), 200 );
	}

	/**
	 * `POST admin/sites/{site_id}/confirm-identity`: the admin verified a store move.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function confirmIdentity( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$site_id = (string) $request['site_id'];
		if ( null === $this->sites->get( $site_id ) ) {
			return ErrorResponse::make( ErrorCode::UnknownSite, 'Unknown site.' );
		}
		$this->sites->setIdentityState( $site_id, 'ok' );
		$this->logger->audit( 'site.confirm_identity', array(), 'site', $site_id );
		return new WP_REST_Response( $this->sites->get( $site_id ), 200 );
	}

	/**
	 * Store REST base.
	 *
	 * @param string $site_id Site ID.
	 */
	private function restBase( string $site_id ): string {
		return $this->sites->restBase( $site_id );
	}

	/**
	 * Permission callback for a capability.
	 *
	 * @param string $cap Capability.
	 */
	private static function can( string $cap ): callable {
		return static fn (): bool => current_user_can( $cap );
	}
}
