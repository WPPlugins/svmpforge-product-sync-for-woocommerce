<?php
/**
 * `wp svmp sites` (Hub side).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Plugin;
use WP_CLI;

/**
 * Manage the stores connected to this Hub.
 */
final class SitesCommand {

	private const FIELDS = array( 'site_id', 'name', 'host', 'status', 'identity_state', 'last_heartbeat_at', 'plugin_version' );

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * List connected stores.
	 *
	 * ## OPTIONS
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * @subcommand list
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list_( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$this->requireHub();
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $this->plugin->sites->all(), $this->fields( $assoc_args ) );
	}

	/**
	 * Show one store.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Store site ID.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function get( array $args, array $assoc_args ): void {
		$this->requireHub();
		$site = $this->plugin->sites->get( (string) $args[0] );
		if ( null === $site ) {
			WP_CLI::error( 'Unknown site.' );
		}
		$rows = array();
		foreach ( $site as $key => $value ) {
			$rows[] = array(
				'field' => $key,
				'value' => is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) $value,
			);
		}
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', $rows, array( 'field', 'value' ) );
	}

	/**
	 * Connect a store with the code created on it.
	 *
	 * ## OPTIONS
	 *
	 * <url>
	 * : Store address.
	 *
	 * --code=<code>
	 * : Connection code from `wp svmp pair code` on the store.
	 *
	 * [--re-adopt]
	 * : Reconnect a store that keeps its site ID (Hub rebuild).
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function add( array $args, array $assoc_args ): void {
		$this->requireHub();
		try {
			$site = $this->plugin->hub_pairing->start( (string) $args[0], (string) $assoc_args['code'], isset( $assoc_args['re-adopt'] ) ? 're_adopt' : 'new' );
		} catch ( SyncException $e ) {
			WP_CLI::error( $e->error->value . ': ' . $e->getMessage() );
		}
		WP_CLI::success( sprintf( 'Store %1$s (%2$s) is pending; it confirms within a minute.', $site['name'], $site['site_id'] ) );
	}

	/**
	 * Signed health probe of a store.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Store site ID.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function test( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$this->requireHub();
		$site_id = (string) $args[0];
		try {
			$key      = $this->plugin->sites->currentKey( $site_id );
			$base     = $this->plugin->sites->restBase( $site_id );
			$response = $this->plugin->signed_client->send( $key, $site_id, 'GET', $base, '/svmp/v1/node/health', array(), null, 10 );
		} catch ( SyncException $e ) {
			WP_CLI::error( $e->error->value . ': ' . $e->getMessage() );
		}
		if ( ! $response->ok() ) {
			WP_CLI::error( sprintf( 'HTTP %d %s', $response->status, (string) $response->svmpCode() ) );
		}
		WP_CLI::success( sprintf( 'Store answered in %d ms.', $response->duration_ms ) );
	}

	/**
	 * Disconnect a store. Keys are revoked at once; products stay on the store.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Store site ID.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function disconnect( array $args, array $assoc_args ): void {
		$this->requireHub();
		WP_CLI::confirm( sprintf( 'Disconnect %s now? Its keys are revoked immediately.', $args[0] ), $assoc_args );
		try {
			$this->plugin->hub_pairing->disconnect( $this->plugin->sites, (string) $args[0] );
		} catch ( SyncException $e ) {
			WP_CLI::error( $e->error->value . ': ' . $e->getMessage() );
		}
		WP_CLI::success( 'Disconnected.' );
	}

	/**
	 * Clear a "suspected copy" state after verifying that the store moved.
	 *
	 * ## OPTIONS
	 *
	 * <site_id>
	 * : Store site ID.
	 *
	 * @subcommand confirm-identity
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function confirm_identity( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$this->requireHub();
		$this->plugin->sites->require( (string) $args[0] );
		$this->plugin->sites->setIdentityState( (string) $args[0], 'ok' );
		$this->plugin->logger->audit( 'site.confirm_identity', array(), 'site', (string) $args[0] );
		WP_CLI::success( 'Identity confirmed.' );
	}

	/**
	 * Fields to show.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return string[]
	 */
	private function fields( array $assoc_args ): array {
		return isset( $assoc_args['fields'] ) ? array_map( 'trim', explode( ',', $assoc_args['fields'] ) ) : self::FIELDS;
	}

	/**
	 * Stop unless this site is a Hub.
	 */
	private function requireHub(): void {
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'This site is not a Hub. Run "wp svmp role hub" first.' );
		}
	}
}
