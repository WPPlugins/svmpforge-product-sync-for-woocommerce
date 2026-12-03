<?php
/**
 * Notification admin routes (api-specification §7.15).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\Notifications\NotificationCenter;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * In-app notifications (V) and notification channels (C). Channel secrets are write-only.
 */
final class NotificationController {

	private const NS = 'svmp/v1';

	private const CHANNEL = '/admin/notification-channels/(?P<id>nch_[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Constructor.
	 *
	 * @param NotificationCenter $center Notifications.
	 */
	public function __construct( private readonly NotificationCenter $center ) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$operate = static fn (): bool => current_user_can( Capabilities::OPERATE );
		$manage  = static fn (): bool => current_user_can( Capabilities::MANAGE_CONNECTIONS );

		$this->route( '/admin/notifications', WP_REST_Server::READABLE, 'list', $view );
		$this->route( '/admin/notifications/read-all', WP_REST_Server::CREATABLE, 'readAll', $operate );
		$this->route( '/admin/notifications/(?P<id>ntf_[0-9A-HJKMNP-TV-Z]{26})/read', WP_REST_Server::CREATABLE, 'read', $operate );
		$this->route( '/admin/notification-channels', WP_REST_Server::READABLE, 'channels', $manage );
		$this->route( '/admin/notification-channels', WP_REST_Server::CREATABLE, 'create', $manage );
		$this->route( self::CHANNEL, 'PUT', 'update', $manage );
		$this->route( self::CHANNEL, WP_REST_Server::DELETABLE, 'delete', $manage );
		$this->route( self::CHANNEL . '/test', WP_REST_Server::CREATABLE, 'test', $manage );
	}

	/**
	 * `GET admin/notifications`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function list( WP_REST_Request $request ): WP_REST_Response {
		$items = $this->center->inbox( '1' === (string) $request->get_param( 'unread' ) );
		return new WP_REST_Response(
			array(
				'items'  => array_slice( $items, 0, 100 ),
				'unread' => count( $this->center->inbox( true ) ),
			),
			200
		);
	}

	/**
	 * `POST admin/notifications/{id}/read`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function read( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'marked' => $this->center->markRead( (string) $request['id'] ) ), 200 );
	}

	/**
	 * `POST admin/notifications/read-all`.
	 */
	public function readAll(): WP_REST_Response {
		return new WP_REST_Response( array( 'marked' => $this->center->markRead( null ) ), 200 );
	}

	/**
	 * `GET admin/notification-channels` (secrets masked).
	 */
	public function channels(): WP_REST_Response {
		return new WP_REST_Response( array( 'channels' => $this->center->publicChannels() ), 200 );
	}

	/**
	 * `POST admin/notification-channels`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function create( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->save( $request, null, 201 );
	}

	/**
	 * `PUT admin/notification-channels/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function update( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (string) $request['id'];
		if ( ! in_array( $id, array_column( $this->center->publicChannels(), 'id' ), true ) ) {
			return new WP_Error( 'svmp_not_found', 'Unknown channel.', array( 'status' => 404 ) );
		}
		return $this->save( $request, $id, 200 );
	}

	/**
	 * `DELETE admin/notification-channels/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function delete( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return $this->center->deleteChannel( (string) $request['id'] )
			? new WP_REST_Response( null, 204 )
			: new WP_Error( 'svmp_not_found', 'Unknown channel.', array( 'status' => 404 ) );
	}

	/**
	 * `POST admin/notification-channels/{id}/test`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function test( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response( array( 'delivered' => $this->center->test( (string) $request['id'] ) ), 200 );
	}

	/**
	 * Validate and store.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string|null     $id      Channel to replace.
	 * @param int             $status  Success status.
	 */
	private function save( WP_REST_Request $request, ?string $id, int $status ): WP_REST_Response|WP_Error {
		try {
			return new WP_REST_Response( $this->center->saveChannel( (array) $request->get_json_params(), $id ), $status );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'svmp_invalid_param', $e->getMessage(), array( 'status' => 400 ) );
		}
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
