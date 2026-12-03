<?php
/**
 * `wp svmp copies` (sync-modes-and-field-rules §3): copies with local edits, and "Reset to source".
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Plugin;
use WP_CLI;

/**
 * On the Hub: what each store reported. On a store: the local edits of its own copies.
 */
final class CopiesCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * List copies with local edits or drift.
	 *
	 * ## OPTIONS
	 *
	 * [--site=<site_id>]
	 * : Hub only: one store.
	 *
	 * [--state=<state>]
	 * : Hub only: `drift`, `modified` or `in_sync` (default: drift and modified).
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
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( $this->plugin->roles->role()->isHub() ) {
			global $wpdb;
			$state = (string) ( $assoc_args['state'] ?? '' );
			$where = in_array( $state, array( 'drift', 'modified', 'in_sync' ), true ) ? $wpdb->prepare( 'copy_state = %s', $state ) : "copy_state IN ('drift','modified')";
			if ( isset( $assoc_args['site'] ) ) {
				$where .= $wpdb->prepare( ' AND site_id = %s', (string) $assoc_args['site'] );
			}
			$rows = $wpdb->get_results($wpdb->prepare( "SELECT gpid, site_id, local_id, copy_state, drift_fields, modified_fields FROM %i WHERE role = 'copy' AND " . $where . " ORDER BY id LIMIT 500",$wpdb->prefix . 'svmp_map'), ARRAY_A ); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; clauses prepared above.
			$out  = array();
			foreach ( is_array( $rows ) ? $rows : array() as $r ) {
				$out[] = array(
					'gid'      => $r['gpid'],
					'site'     => $r['site_id'],
					'local_id' => (int) $r['local_id'],
					'state'    => $r['copy_state'],
					'drift'    => implode( ',', (array) json_decode( (string) $r['drift_fields'], true ) ),
					'modified' => implode( ',', (array) json_decode( (string) $r['modified_fields'], true ) ),
				);
			}
			WP_CLI\Utils\format_items( $format, $out, array( 'gid', 'site', 'local_id', 'state', 'drift', 'modified' ) );
			return;
		}
		$ids = get_posts(
			array(
				'post_type'      => array( 'product', 'product_variation' ),
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 100,
				'meta_key'       => CopyEdits::META_MODIFIED, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin command, bounded.
			)
		);
		$out = array();
		foreach ( $ids as $id ) {
			$out[] = array(
				'local_id' => (int) $id,
				'gid'      => (string) get_post_meta( (int) $id, '_svmp_gpid', true ),
				'policy'   => CopyEdits::policy( (int) $id ),
				'modified' => implode( ',', array_keys( CopyEdits::modified( (int) $id ) ) ),
			);
		}
		WP_CLI\Utils\format_items( $format, $out, array( 'local_id', 'gid', 'policy', 'modified' ) );
	}

	/**
	 * Reset a copy to the source: local edits are discarded and every synced field is sent again.
	 *
	 * ## OPTIONS
	 *
	 * <gid>
	 * : GPID or GVID.
	 *
	 * --site=<site_id>
	 * : Store holding the copy.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function reset( array $args, array $assoc_args ): void {
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'Run this on the Hub.' );
		}
		$gid  = (string) ( $args[0] ?? '' );
		$site = (string) ( $assoc_args['site'] ?? '' );
		if ( ! $this->plugin->reconciler->reset( $gid, $site ) ) {
			WP_CLI::error( 'No copy of this product on that store.' );
		}
		$this->plugin->logger->audit(
			'copy.reset',
			array(
				'gid'     => $gid,
				'site_id' => $site,
			),
			'map',
			$gid
		);
		WP_CLI::success( 'Queued. The copy receives the source values with the next dispatch.' );
	}
}
