<?php
/**
 * Read-only inspection commands: `wp svmp events`, `wp svmp state`, `wp svmp queue`.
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
 * What the Hub received and holds, and what a store is waiting to send.
 */
final class InspectCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * List events received by this Hub, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--site=<site_id>]
	 * : Only events sent by this store.
	 *
	 * [--gpid=<gpid>]
	 * : Only events of this product, variation or stock target.
	 *
	 * [--limit=<n>]
	 * : Maximum rows.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp svmp events list --limit=5
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function events( array $args, array $assoc_args ): void {
		if ( 'list' !== ( $args[0] ?? 'list' ) ) {
			WP_CLI::error( 'Usage: wp svmp events list' );
		}
		global $wpdb;
		$where = array( '1=1' );
		if ( isset( $assoc_args['site'] ) ) {
			$where[] = $wpdb->prepare( 'emitting_site = %s', $assoc_args['site'] );
		}
		if ( isset( $assoc_args['gpid'] ) ) {
			$where[] = $wpdb->prepare( '(gpid = %s OR ordering_gpid = %s)', $assoc_args['gpid'], $assoc_args['gpid'] );
		}
		$limit = max( 1, min( 500, (int) ( $assoc_args['limit'] ?? 20 ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT event_id, type, emitting_site, gpid, version, stock_seq, stock_delta, state, reject_code, deliveries_total, received_at FROM %i WHERE ' . implode( ' AND ', $where ) . ' ORDER BY id DESC LIMIT %d', $wpdb->prefix . 'svmp_events', $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Conditions prepared above.
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', is_array( $rows ) ? $rows : array(), array( 'event_id', 'type', 'emitting_site', 'gpid', 'version', 'stock_seq', 'stock_delta', 'state', 'reject_code', 'deliveries_total', 'received_at' ) );
	}

	/**
	 * Show the Hub's canonical state of a product or variation.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : get
	 *
	 * <gpid>
	 * : `gp_` or `gv_` ID.
	 *
	 * [--fields]
	 * : Also print field values.
	 *
	 * ## EXAMPLES
	 *
	 *     wp svmp state get gp_01JAB3J9X1Y2Z3A4B5C6D7E8F9 --fields
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function state( array $args, array $assoc_args ): void {
		$state = 'get' === ( $args[0] ?? '' ) ? $this->plugin->states->get( (string) ( $args[1] ?? '' ) ) : null;
		if ( null === $state ) {
			WP_CLI::error( 'Usage: wp svmp state get <gpid> (and the GPID must exist on this Hub).' );
		}
		$rows = array();
		foreach ( $state['field_versions'] as $field => $version ) {
			$row = array(
				'field'      => $field,
				'version'    => $version,
				'changed_at' => $state['field_changed'][ $field ] ?? '',
			);
			if ( isset( $assoc_args['fields'] ) ) {
				$value        = $state['fields'][ $field ] ?? null;
				$row['value'] = is_scalar( $value ) || null === $value ? (string) wp_json_encode( $value ) : substr( (string) wp_json_encode( $value ), 0, 120 );
			}
			$rows[] = $row;
		}
		WP_CLI::log( sprintf( '%s  source %s  type %s  version %d  stock_seq %d  %s', $state['gpid'], $state['source_site'], $state['product_type'], $state['version'], $state['stock_seq'], $state['needs_snapshot'] ? 'NEEDS SNAPSHOT' : 'consistent' ) );
		WP_CLI\Utils\format_items( 'table', $rows, isset( $assoc_args['fields'] ) ? array( 'field', 'version', 'changed_at', 'value' ) : array( 'field', 'version', 'changed_at' ) );
	}
}
