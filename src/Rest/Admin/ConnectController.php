<?php
/**
 * The connection wizard's lookup: check another website before the admin pastes a connection code
 * (ui-specification S35, api-specification §7.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Rest\ErrorResponse;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Transport\HttpClient;
use Svmpforge\ProductSync\Transport\RestDiscovery;
use Svmpforge\ProductSync\Transport\SignedClient;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `admin/connect/check`: look the other site up. Pairing itself uses a one-time connection code
 * created on that site's own admin, then `POST admin/sites` or `POST admin/connection/code` on
 * this site. Neither site receives a WordPress login or application password for the other.
 */
final class ConnectController {

	private const NS = 'svmp/v1';

	/**
	 * Constructor.
	 *
	 * @param RoleManager     $roles       Role and identity.
	 * @param HttpClient      $http        SSRF-guarded transport.
	 * @param NodeCredentials $credentials Store credentials.
	 * @param SiteRegistry    $sites       Hub site registry.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly HttpClient $http,
		private readonly NodeCredentials $credentials,
		private readonly SiteRegistry $sites
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		register_rest_route(
			self::NS,
			'/admin/connect/check',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'check' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::MANAGE_CONNECTIONS ),
				'args'                => array(
					'url' => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 200,
					),
				),
			)
		);
	}

	/**
	 * `POST admin/connect/check`: look the other website up and say how a connection would run.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function check( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$url = self::normalizeUrl( (string) $request['url'] );
		if ( null === $url ) {
			return ErrorResponse::make( ErrorCode::InvalidField, 'Enter the website\'s address, like https://shop.example.com.' );
		}
		if ( self::hostPort( home_url() ) === self::hostPort( $url ) ) {
			return ErrorResponse::make( ErrorCode::InvalidField, 'That is this website\'s own address. Enter the other website\'s address.' );
		}

		try {
			$root = ( new RestDiscovery( $this->http ) )->discover( $url );
			$info = $this->fetchInfo( $root );
		} catch ( SyncException $e ) {
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'problem' => 'unreachable',
					'message' => sprintf( 'Could not reach %s. Check the address and that the site is online.', self::host( $url ) ),
				),
				200
			);
		}

		if ( null === $info ) {
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'problem' => 'no_plugin',
					'message' => sprintf( 'Svmpforge Product Sync is not active on %s. Install and activate the plugin there, then try again.', self::host( $url ) ),
				),
				200
			);
		}

		$plan = $this->reconnectPlan( $this->plan( (string) $info['role'], (bool) ( $info['paired'] ?? false ) ), $url );
		$out  = array(
			'ok'        => true,
			'url'       => $url,
			'site'      => array(
				'name'    => (string) ( $info['name'] ?? self::host( $url ) ),
				'role'    => (string) $info['role'],
				'paired'  => (bool) ( $info['paired'] ?? false ),
				'version' => (string) ( $info['plugin_version'] ?? '' ),
				'https'   => (bool) ( $info['https'] ?? false ),
			),
			'this_site' => array(
				'role'   => $this->roles->role()->value,
				'paired' => $this->roles->role()->isNode() && $this->credentials->isPaired(),
				'https'  => str_starts_with( strtolower( home_url() ), 'https:' ),
			),
			'plan'      => $plan,
		);

		if ( in_array( $plan, array( 'both_hubs', 'both_stores', 'other_store_paired', 'this_store_paired' ), true ) ) {
			$out['ok']      = false;
			$out['problem'] = $plan;
			$out['message'] = $this->planMessage( $plan, $url );
			return new WP_REST_Response( $out, 200 );
		}

		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * A store that is still paired, at the address of a store this Hub knows (disconnected here,
	 * or its key revoked): a reconnection code on it reconnects it to this Hub with its own site ID.
	 *
	 * @param string $plan Plan from the roles.
	 * @param string $url  Other site.
	 */
	private function reconnectPlan( string $plan, string $url ): string {
		if ( 'other_store_paired' !== $plan || ! $this->roles->role()->isHub() ) {
			return $plan;
		}
		foreach ( $this->sites->all() as $row ) {
			if ( empty( $row['is_self'] ) && self::hostPort( (string) $row['url'] ) === self::hostPort( $url ) ) {
				return 'reconnect';
			}
		}
		return $plan;
	}

	/**
	 * How a connection with that site would run, from the two roles.
	 *
	 * @param string $other_role   The other site's role.
	 * @param bool   $other_paired Whether the other site is a paired store.
	 */
	private function plan( string $other_role, bool $other_paired ): string {
		$mine = $this->roles->role();
		if ( 'hub' === $other_role || 'hub_node' === $other_role ) {
			return $mine->isHub() ? 'both_hubs' : 'other_hub';
		}
		if ( 'node' === $other_role ) {
			if ( $other_paired ) {
				return 'other_store_paired';
			}
			return $mine->isNode() && ! $mine->isHub() ? 'both_stores' : 'this_hub';
		}
		if ( $mine->isHub() ) {
			return 'this_hub';
		}
		if ( $mine->isNode() ) {
			return $this->credentials->isPaired() ? 'this_store_paired' : 'other_hub';
		}
		return 'choose';
	}

	/**
	 * Plain-language text for a plan that cannot run.
	 *
	 * @param string $plan Plan value.
	 * @param string $url  Other site.
	 */
	private function planMessage( string $plan, string $url ): string {
		$host = self::host( $url );
		return match ( $plan ) {
			'both_hubs'          => sprintf( 'Both this website and %s are set up as Hubs. A network has exactly one Hub; the other sites connect to it as stores.', $host ),
			'both_stores'        => sprintf( 'Both this website and %s are set up as stores. Connect each store to your Hub instead.', $host ),
			'other_store_paired' => sprintf( '%s is already connected to a Hub. Disconnect it there first, or create a reconnection code on it.', $host ),
			'this_store_paired'  => 'This store is already connected to a Hub. Disconnect it first.',
			'choose'             => 'Choose which website is the main one first.',
			default              => 'This connection cannot run.',
		};
	}

	/**
	 * `GET /svmp/v1/info` of the other site, or null when the plugin does not answer.
	 *
	 * @param string $root The site's REST root.
	 * @return array<string, mixed>|null
	 * @throws SyncException When the URL is not allowed or the site unreachable.
	 */
	private function fetchInfo( string $root ): ?array {
		$response = $this->http->request( 'GET', SignedClient::buildUrl( $root, '/svmp/v1/info', array( SignedClient::CACHE_BUSTER => bin2hex( random_bytes( 6 ) ) ) ), array( 'Accept' => 'application/json' ), '', 10 );
		if ( 0 === $response->status ) {
			throw new SyncException( ErrorCode::ConnectionError, 'Unreachable.' );
		}
		if ( 200 !== $response->status ) {
			return null;
		}
		$body = $response->json();
		return isset( $body['role'] ) ? $body : null;
	}

	/**
	 * Normalise what the admin typed into an absolute URL (https assumed when no scheme).
	 *
	 * @param string $raw Input.
	 */
	private static function normalizeUrl( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}
		if ( ! preg_match( '#^https?://#i', $raw ) ) {
			$raw = 'https://' . $raw;
		}
		$url = untrailingslashit( esc_url_raw( $raw ) );
		return '' !== $url && '' !== (string) wp_parse_url( $url, PHP_URL_HOST ) ? $url : null;
	}

	/**
	 * The host of a website address.
	 *
	 * @param string $url URL.
	 */
	private static function host( string $url ): string {
		return strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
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
}
