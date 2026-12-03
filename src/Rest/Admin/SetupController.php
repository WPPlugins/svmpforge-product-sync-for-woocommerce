<?php
/**
 * Setup routes: read the site's state and choose its role from the admin console
 * (api-specification §7.6, ui-specification S29).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Rest\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\ConfigWriter;
use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Rest\ErrorResponse;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Security\Secrets;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * `admin/setup` routes, registered for every role so a fresh site can be set up in the browser.
 * The same validations as `wp svmp role` apply; the response never contains key material.
 */
final class SetupController {

	private const NS = 'svmp/v1';

	/**
	 * Constructor.
	 *
	 * @param RoleManager     $roles       Role and identity.
	 * @param Secrets         $secrets     Key source check.
	 * @param Migrator        $migrator    Tables for the chosen role.
	 * @param NodeCredentials $credentials Hub connection state.
	 * @param Logger          $logger      Audit.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly Secrets $secrets,
		private readonly Migrator $migrator,
		private readonly NodeCredentials $credentials,
		private readonly Logger $logger
	) {
	}

	/**
	 * Register routes.
	 */
	public function routes(): void {
		register_rest_route(
			self::NS,
			'/admin/setup',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'state' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::VIEW ),
			)
		);
		register_rest_route(
			self::NS,
			'/info',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'info' ),
				'permission_callback' => '__return_true', // Public discovery for the connection wizard; nothing sensitive.
			)
		);
		register_rest_route(
			self::NS,
			'/admin/setup/key',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'writeKey' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::MANAGE_CONNECTIONS ),
			)
		);
		register_rest_route(
			self::NS,
			'/admin/setup/role',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'setRole' ),
				'permission_callback' => static fn (): bool => current_user_can( Capabilities::MANAGE_CONNECTIONS ),
				'args'                => array(
					'role' => array(
						'type'     => 'string',
						'enum'     => array( Role::Hub->value, Role::Node->value ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * `GET /info` (public): what another site's connection wizard needs to know about this one.
	 * Deliberately minimal; the role is already visible from this site's registered REST routes.
	 */
	public function info(): WP_REST_Response {
		$role = $this->roles->role();
		return new WP_REST_Response(
			array(
				'name'           => get_bloginfo( 'name' ),
				'url'            => home_url(),
				'role'           => $role->value,
				'paired'         => $role->isNode() ? $this->credentials->isPaired() : null,
				'plugin_version' => defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev',
				'https'          => str_starts_with( strtolower( home_url() ), 'https:' ),
			),
			200
		);
	}

	/**
	 * `POST admin/setup/key`: generate the Hub's encryption key and store it in WordPress options.
	 * The key material never appears in the response or the log. An existing `SVMP_ENCRYPTION_KEY`
	 * constant is left as it is.
	 */
	public function writeKey(): WP_REST_Response {
		if ( $this->secrets->usesDedicatedKey() || ConfigWriter::constantUsable() ) {
			$this->secrets->adoptConstant();
			return new WP_REST_Response(
				array(
					'dedicated_key' => true,
					'wrote'         => false,
					'reason'        => 'already_set',
				),
				200
			);
		}
		if ( defined( 'SVMP_ENCRYPTION_KEY' ) ) {
			// Defined but unusable (too short): never stack a second define.
			return new WP_REST_Response(
				array(
					'dedicated_key' => false,
					'wrote'         => false,
					'reason'        => 'key_invalid',
				),
				200
			);
		}

		$wrote = ConfigWriter::ensureDedicatedKey();
		if ( $wrote ) {
			$this->secrets->adoptConstant();
			$this->logger->audit( 'site.key_written', array( 'via' => 'setup' ), 'site', $this->roles->siteId() );
		}
		return new WP_REST_Response(
			array(
				'dedicated_key' => $this->secrets->usesDedicatedKey(),
				'wrote'         => $wrote,
				'reason'        => $wrote ? null : 'not_writable',
			),
			200
		);
	}

	/**
	 * `GET admin/setup`: everything the setup screen needs; no secrets.
	 */
	public function state(): WP_REST_Response {
		global $wp_version;
		$role = $this->roles->role();
		return new WP_REST_Response(
			array(
				'role'             => $role->value,
				'site_id'          => $this->roles->siteId(),
				'identity_state'   => $this->roles->identityState(),
				'paired'           => $this->credentials->isPaired(),
				'dedicated_key'    => $this->secrets->usesDedicatedKey(),
				'https'            => str_starts_with( strtolower( home_url() ), 'https:' ),
				'action_scheduler' => function_exists( 'as_enqueue_async_action' ),
				'versions'         => array(
					'plugin' => defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev',
					'wp'     => (string) $wp_version,
					'wc'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
				),
			),
			200
		);
	}

	/**
	 * `POST admin/setup/role`: choose `hub` or `node`, with the same gates as `wp svmp role`.
	 * A configured site keeps its role; disconnecting a store returns it to unconfigured first.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public function setRole( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$target  = Role::from( (string) $request['role'] );
		$current = $this->roles->role();
		if ( $current === $target ) {
			return $this->state();
		}
		if ( Role::Unconfigured !== $current ) {
			return ErrorResponse::make( ErrorCode::IdentityConflict, sprintf( 'This site is already set up as %s. Disconnect it first, or change the role with WP-CLI.', $current->value ) );
		}
		if ( $target->isHub() && ! $this->secrets->usesDedicatedKey() ) {
			if ( ! ConfigWriter::ensureDedicatedKey() ) {
				return ErrorResponse::make( ErrorCode::KeyCheckFailed, 'Product Sync could not save its encryption key on this server. WordPress needs to be able to write inside wp-content, then try again.' );
			}
			$this->secrets->adoptConstant();
		}

		$this->roles->setRole( $target );
		$this->migrator->migrate( $target );
		$this->logger->audit( 'site.role_set', array( 'role' => $target->value ), 'site', $this->roles->siteId() );

		return $this->state();
	}
}
