<?php
/**
 * Hub admin routes for conflicts (api-specification §7.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Hub\Conflicts\ConflictService;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Security\Capabilities;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Registered only when the Hub role is enabled.
 */
final class ConflictController {

	private const NS = 'svmp/v1';

	private const CONFLICT = '/admin/conflicts/(?P<conflict_id>cfl_[0-9A-HJKMNP-TV-Z]{26})';

	/**
	 * Constructor.
	 *
	 * @param ConflictService $conflicts Conflicts.
	 * @param Logger          $logger    Audit.
	 */
	public function __construct( private readonly ConflictService $conflicts, private readonly Logger $logger ) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		$view    = static fn (): bool => current_user_can( Capabilities::VIEW );
		$resolve = static fn (): bool => current_user_can( Capabilities::RESOLVE_CONFLICTS );
		register_rest_route(
			self::NS,
			'/admin/conflicts',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => $view,
			)
		);
		register_rest_route(
			self::NS,
			self::CONFLICT,
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'show' ),
				'permission_callback' => $view,
			)
		);
		foreach ( array( 'resolve', 'dismiss' ) as $action ) {
			register_rest_route(
				self::NS,
				self::CONFLICT . '/' . $action,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, $action ),
					'permission_callback' => $resolve,
				)
			);
		}
	}

	/**
	 * `GET admin/conflicts?status=&gpid=&relationship_id=&cursor=&per_page=`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function index( WP_REST_Request $request ): WP_REST_Response {
		$per  = max( 1, min( 200, (int) ( $request->get_param( 'per_page' ) ?? 50 ) ) );
		$rows = $this->conflicts->all(
			array(
				'status'          => sanitize_key( (string) $request->get_param( 'status' ) ),
				'gpid'            => sanitize_text_field( (string) $request->get_param( 'gpid' ) ),
				'relationship_id' => sanitize_text_field( (string) $request->get_param( 'relationship_id' ) ),
				'cursor'          => (int) $request->get_param( 'cursor' ),
				'limit'           => $per + 1,
			)
		);
		$more = count( $rows ) > $per;
		$rows = array_slice( $rows, 0, $per );
		return new WP_REST_Response(
			array(
				'items'       => array_map( array( self::class, 'item' ), $rows ),
				'next_cursor' => $more ? (string) end( $rows )['id'] : null,
			),
			200
		);
	}

	/**
	 * `GET admin/conflicts/{id}`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function show( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$c = $this->conflicts->find( (string) $request['conflict_id'] );
		return null === $c ? new WP_Error( 'svmp_not_found', 'Unknown conflict.', array( 'status' => 404 ) ) : new WP_REST_Response( self::item( $c ), 200 );
	}

	/**
	 * `POST admin/conflicts/{id}/resolve` body `{ "choice": "source"|"copy"|"custom", "custom_value", "note" }`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function resolve( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$body = (array) $request->get_json_params();
		$id   = (string) $request['conflict_id'];
		try {
			$out = $this->conflicts->resolve( $id, (string) ( $body['choice'] ?? '' ), $body['custom_value'] ?? null, get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			return new WP_Error( 'svmp_invalid_param', $e->getMessage(), array( 'status' => 400 ) );
		} catch ( \RuntimeException $e ) {
			return new WP_Error( 404 === $e->getCode() ? 'svmp_not_found' : 'svmp_conflict_changed', $e->getMessage(), array( 'status' => 404 === $e->getCode() ? 404 : 409 ) );
		}
		$this->logger->audit(
			'conflict.resolve',
			array(
				'choice' => (string) $body['choice'],
				'note'   => substr( sanitize_text_field( (string) ( $body['note'] ?? '' ) ), 0, 200 ),
			),
			'conflict',
			$id
		);
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * `POST admin/conflicts/{id}/dismiss`.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function dismiss( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$id = (string) $request['conflict_id'];
		if ( ! $this->conflicts->dismiss( $id, get_current_user_id() ) ) {
			return new WP_Error( 'svmp_conflict_changed', 'No open conflict with this ID.', array( 'status' => 409 ) );
		}
		$this->logger->audit( 'conflict.dismiss', array(), 'conflict', $id );
		return new WP_REST_Response(
			array(
				'conflict_id' => $id,
				'state'       => 'dismissed',
			),
			200
		);
	}

	/**
	 * API shape (api-specification §7.4).
	 *
	 * @param array<string, mixed> $c Conflict.
	 * @return array<string, mixed>
	 */
	private static function item( array $c ): array {
		return array(
			'conflict_id'     => $c['conflict_id'],
			'gpid'            => $c['gpid'],
			'relationship_id' => $c['relationship_id'],
			'state'           => $c['status'],
			'policy'          => $c['policy'],
			'field'           => $c['field'],
			'detected_at'     => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $c['created_at'] . ' UTC' ) ),
			'window_s'        => ConflictService::window(),
			'candidates'      => array(
				array(
					'site_id'  => $c['site_a'],
					'role'     => 'source',
					'event_id' => $c['event_id_a'],
					'version'  => $c['version_a'],
					'value'    => $c['value_a'],
				),
				array(
					'site_id'      => $c['site_b'],
					'role'         => 'copy',
					'event_id'     => $c['event_id_b'],
					'base_version' => $c['base_version_b'],
					'value'        => $c['value_b'],
				),
			),
			'resolution'      => '' === $c['resolution'] ? null : $c['resolution'],
			'resolved_value'  => $c['resolved_value'],
			'resolved_at'     => empty( $c['resolved_at'] ) ? null : gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $c['resolved_at'] . ' UTC' ) ),
			'result_version'  => $c['result_version'] > 0 ? $c['result_version'] : null,
		);
	}
}
