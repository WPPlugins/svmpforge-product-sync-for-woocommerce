<?php
/**
 * `wp svmp conflicts` (canonical spec §8): two-way changes that met a source change.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Plugin;
use WP_CLI;

/**
 * Open conflicts wait for a decision; resolved ones keep the losing value (180 days).
 */
final class ConflictsCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * List conflicts, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : open, resolved or dismissed.
	 *
	 * [--gpid=<gpid>]
	 * : One product.
	 *
	 * [--format=<format>]
	 * : table, json or csv.
	 * ---
	 * default: table
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function list( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter, Universal.NamingConventions.NoReservedKeywordParameterNames -- WP-CLI command signature.
		$this->hub();
		$rows = array();
		foreach ( $this->plugin->conflicts->all(
			array(
				'status' => $assoc_args['status'] ?? '',
				'gpid'   => $assoc_args['gpid'] ?? '',
				'limit'  => 200,
			)
		) as $c ) {
			$rows[] = array(
				'conflict_id' => $c['conflict_id'],
				'gpid'        => $c['gpid'],
				'field'       => $c['field'],
				'policy'      => $c['policy'],
				'status'      => $c['status'],
				'source'      => $c['site_a'] . '=' . wp_json_encode( $c['value_a'] ),
				'copy'        => $c['site_b'] . '=' . wp_json_encode( $c['value_b'] ),
				'resolution'  => $c['resolution'],
				'created_at'  => $c['created_at'],
			);
		}
		WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'conflict_id', 'gpid', 'field', 'policy', 'status', 'source', 'copy', 'resolution', 'created_at' ) );
	}

	/**
	 * Resolve an open conflict. The chosen value is applied on the source, which emits the next version.
	 *
	 * ## OPTIONS
	 *
	 * <conflict_id>
	 * : `cfl_` ID.
	 *
	 * --choice=<choice>
	 * : source, copy or custom.
	 *
	 * [--value=<json>]
	 * : With --choice=custom: the value as JSON (for example '"19.99"').
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function resolve( array $args, array $assoc_args ): void {
		$this->hub();
		$custom = isset( $assoc_args['value'] ) ? json_decode( (string) $assoc_args['value'], true ) : null;
		try {
			$out = $this->plugin->conflicts->resolve( (string) ( $args[0] ?? '' ), (string) ( $assoc_args['choice'] ?? '' ), $custom, get_current_user_id() );
		} catch ( \RuntimeException | \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$this->plugin->logger->audit( 'conflict.resolve', array( 'choice' => $assoc_args['choice'] ), 'conflict', (string) $args[0] );
		WP_CLI::success( null === $out['resolve_delivery_id'] ? 'Resolved; the source already holds that value.' : 'Resolved; sent to the source as ' . $out['resolve_delivery_id'] . '.' );
	}

	/**
	 * Dismiss an open conflict: every store keeps what it has now.
	 *
	 * ## OPTIONS
	 *
	 * <conflict_id>
	 * : `cfl_` ID.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function dismiss( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$this->hub();
		if ( ! $this->plugin->conflicts->dismiss( (string) ( $args[0] ?? '' ), get_current_user_id() ) ) {
			WP_CLI::error( 'No open conflict with this ID.' );
		}
		$this->plugin->logger->audit( 'conflict.dismiss', array(), 'conflict', (string) $args[0] );
		WP_CLI::success( 'Dismissed.' );
	}

	/**
	 * Hub only.
	 */
	private function hub(): void {
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'Conflicts live on the Hub.' );
		}
	}
}
