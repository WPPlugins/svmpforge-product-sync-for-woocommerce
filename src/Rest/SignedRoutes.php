<?php
/**
 * Authentication and response signing for Hub ↔ Node routes (api-specification §2, §3.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Apply\LoadHint;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\PeerKey;
use Svmpforge\ProductSync\Security\Signer;
use Svmpforge\ProductSync\Security\SignedRequestVerifier;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Server;

/**
 * `permission_callback` for signed routes, plus exact-bytes response signing.
 */
final class SignedRoutes {

	/**
	 * Authenticated peer for the current request.
	 *
	 * @var array{key: PeerKey, nonce: string}|null
	 */
	private ?array $current = null;

	/**
	 * Constructor.
	 *
	 * A Hub + Node site holds both kinds of key, so `/node/*` routes (called by the Hub) and
	 * `/hub/*` routes (called by stores) are checked against different key sets.
	 *
	 * @param Signer                     $signer Response signatures.
	 * @param SignedRequestVerifier|null $node   Checks for `/node/*`, when the Node role is enabled.
	 * @param SignedRequestVerifier|null $hub    Checks for `/hub/*`, when the Hub role is enabled.
	 */
	public function __construct(
		private readonly Signer $signer,
		private readonly ?SignedRequestVerifier $node,
		private readonly ?SignedRequestVerifier $hub
	) {
	}

	/**
	 * Register the response-signing filter.
	 */
	public function register(): void {
		add_filter( 'rest_pre_serve_request', array( $this, 'serveSigned' ), 10, 4 );
	}

	/**
	 * Permission callback: true, or a WP_Error with the SVMP code.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function authenticate( WP_REST_Request $request ): bool|WP_Error {
		$query = $request->get_query_params();
		unset( $query['rest_route'] );

		$verifier = str_starts_with( $request->get_route(), '/svmp/v1/hub/' ) ? $this->hub : $this->node;
		if ( null === $verifier ) {
			return ErrorResponse::make( ErrorCode::UnknownSite, 'This site does not accept that route.' );
		}

		try {
			$key = $verifier->verify(
				$request->get_headers(),
				$request->get_method(),
				$request->get_route(),
				$query,
				(string) $request->get_body()
			);
		} catch ( SyncException $e ) {
			return ErrorResponse::fromException( $e );
		}

		$headers       = Signer::normalizeHeaders( $request->get_headers() );
		$this->current = array(
			'key'   => $key,
			'nonce' => $headers[ strtolower( Signer::H_NONCE ) ] ?? '',
		);
		$request->set_param( '_svmp_site', $key->site_id );

		return true;
	}

	/**
	 * Peer authenticated for the current request, if any.
	 */
	public function peer(): ?PeerKey {
		return $this->current['key'] ?? null;
	}

	/**
	 * Serve signed routes ourselves so the signature covers the exact bytes sent.
	 *
	 * @param bool             $served  Whether the request was already served.
	 * @param WP_HTTP_Response $result  Result to send.
	 * @param WP_REST_Request  $request Request.
	 * @param WP_REST_Server   $server  Server.
	 */
	public function serveSigned( $served, $result, $request, $server ): bool {
		if ( $served || null === $this->current || ! self::isSignedRoute( $request->get_route() ) ) {
			return (bool) $served;
		}

		$data = $server->response_to_data( $result, false );
		$body = (string) wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		$signature = $this->signer->signResponse( $this->current['key']->secret, $this->current['nonce'], $result->get_status(), $body );

		$server->send_header( Signer::H_RESPONSE, $signature );
		$server->send_header( 'Cache-Control', 'no-store, private' );
		$server->send_header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		$server->send_header( 'X-Svmp-Server-Time', gmdate( 'Y-m-d\TH:i:s\Z' ) );
		if ( str_starts_with( $request->get_route(), '/svmp/v1/node/' ) ) {
			$server->send_header( LoadHint::HEADER, LoadHint::value() );
		}

		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response body.

		$this->current = null;
		return true;
	}

	/**
	 * Whether a route is a Hub ↔ Node signed route (pairing excluded).
	 *
	 * @param string $route REST route.
	 */
	public static function isSignedRoute( string $route ): bool {
		if ( '/svmp/v1/node/pair' === $route ) {
			return false;
		}
		return str_starts_with( $route, '/svmp/v1/node/' ) || str_starts_with( $route, '/svmp/v1/hub/' );
	}
}
