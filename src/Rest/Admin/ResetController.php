<?php
/**
 * Start over: reset Product Sync on this website (api-specification §7.18).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Reset;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Rest\ErrorResponse;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `GET admin/reset` says what a reset would do; `POST admin/reset` with `confirm: "RESET"` does
 * it. Only for administrators who manage connections: it disconnects every website.
 */
final class ResetController {

	/** The word typed to confirm. */
	public const CONFIRM = 'RESET';

	/**
	 * Constructor.
	 *
	 * @param Reset $reset Reset.
	 */
	public function __construct( private readonly Reset $reset ) {
	}

	/**
	 * Whether the current user may reset Product Sync.
	 */
	public static function allowed(): bool {
		return current_user_can( 'manage_options' ) && current_user_can( Capabilities::MANAGE_CONNECTIONS );
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		register_rest_route(
			'svmp/v1',
			'/admin/reset',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'preview' ),
					'permission_callback' => array( self::class, 'allowed' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'run' ),
					'permission_callback' => array( self::class, 'allowed' ),
					'args'                => array(
						'confirm' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * `GET admin/reset`.
	 */
	public function preview(): WP_REST_Response {
		return new WP_REST_Response( $this->reset->preview(), 200 );
	}

	/**
	 * `POST admin/reset`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function run( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		if ( self::CONFIRM !== trim( (string) $request['confirm'] ) ) {
			return ErrorResponse::make( ErrorCode::InvalidField, 'Type RESET to confirm.', array( 'field' => 'confirm' ) );
		}
		$user = wp_get_current_user();
		return new WP_REST_Response( $this->reset->run( '' !== $user->display_name ? $user->display_name : $user->user_login ), 200 );
	}
}
