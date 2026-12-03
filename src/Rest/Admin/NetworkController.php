<?php
/**
 * Hub admin routes for the Websites and Health screens (api-specification §7.6, §7.11).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\Registry\NetworkView;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registered only when the Hub role is enabled.
 */
final class NetworkController {

	/**
	 * Constructor.
	 *
	 * @param NetworkView $view Read model.
	 */
	public function __construct( private readonly NetworkView $view ) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view = static fn (): bool => current_user_can( Capabilities::VIEW );
		register_rest_route(
			'svmp/v1',
			'/admin/websites',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => fn (): WP_REST_Response => new WP_REST_Response( $this->view->websites() + array( 'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ) ), 200 ),
				'permission_callback' => $view,
			)
		);
		register_rest_route(
			'svmp/v1',
			'/admin/health',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'health' ),
				'permission_callback' => $view,
			)
		);
	}

	/**
	 * `GET admin/health?window=15m|1h|24h`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function health( WP_REST_Request $request ): WP_REST_Response {
		$window = (string) ( $request->get_param( 'window' ) ?? '15m' );
		$window = isset( NetworkView::WINDOWS[ $window ] ) ? $window : '15m';
		return new WP_REST_Response(
			array(
				'window'      => $window,
				'sites'       => $this->view->health( $window ),
				'server_time' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			),
			200
		);
	}
}
