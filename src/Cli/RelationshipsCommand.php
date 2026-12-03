<?php
/**
 * `wp svmp relationships` (hooks-and-filters §3; minimal until Phase 8).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\SystemClock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Hub\Relationships\ImpactPreview;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Plugin;
use WP_CLI;

/**
 * Which store's products go to which store (canonical spec §15).
 */
final class RelationshipsCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * List relationships.
	 *
	 * ## OPTIONS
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
		WP_CLI\Utils\format_items( $assoc_args['format'] ?? 'table', ( new RelationshipRepository() )->all(), array( 'relationship_id', 'source_site', 'destination_site', 'mode', 'status', 'created_at' ) );
	}

	/**
	 * Create a relationship. It starts as `draft`; activate it with `set <id> --status=active`.
	 *
	 * ## OPTIONS
	 *
	 * --source=<site_id>
	 * : Store whose products are copied.
	 *
	 * --to=<site_id>
	 * : Store that receives the copies.
	 *
	 * [--mode=<mode>]
	 * : one_way or two_way.
	 * ---
	 * default: one_way
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function create( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'This site is not a Hub.' );
		}
		foreach ( array( 'source', 'to' ) as $key ) {
			if ( null === $this->plugin->sites->get( (string) $assoc_args[ $key ] ) ) {
				WP_CLI::error( sprintf( 'Unknown site %s.', $assoc_args[ $key ] ) );
			}
		}
		$id = ( new Ulid( new SystemClock() ) )->prefixed( 'rel' );
		try {
			( new RelationshipRepository() )->create( $id, (string) $assoc_args['source'], (string) $assoc_args['to'], (string) ( $assoc_args['mode'] ?? 'one_way' ), get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$this->plugin->logger->audit(
			'relationship.create',
			array(
				'source_site'      => $assoc_args['source'],
				'destination_site' => $assoc_args['to'],
			),
			'relationship',
			$id
		);
		WP_CLI::log( $id );
		WP_CLI::success( 'Relationship created as draft.' );
	}

	/**
	 * Show what a change would do, with counts, without changing anything.
	 *
	 * ## OPTIONS
	 *
	 * <relationship_id>
	 * : `rel_` ID.
	 *
	 * [--status=<status>]
	 * : draft, active or paused.
	 *
	 * [--mode=<mode>]
	 * : one_way or two_way.
	 *
	 * [--incoming-fields=<fields>]
	 * : Comma-separated fields.
	 *
	 * [--local-edit-policy=<policy>]
	 * : protect_excluded_only, allow_and_keep or allow_until_next_change.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function preview( array $args, array $assoc_args ): void {
		$rel = ( new RelationshipRepository() )->find( (string) ( $args[0] ?? '' ) );
		if ( null === $rel ) {
			WP_CLI::error( 'Unknown relationship.' );
		}
		$this->show( ( new ImpactPreview() )->relationship( $rel, self::changes( $assoc_args ) + array_intersect_key( $assoc_args, array( 'status' => true ) ) ) );
	}

	/**
	 * Print preview effects.
	 *
	 * @param array<string, mixed> $effects Effects.
	 */
	private function show( array $effects ): void {
		$rows = array();
		foreach ( $effects as $key => $value ) {
			$rows[] = array(
				'effect' => $key,
				'value'  => is_scalar( $value ) || null === $value ? (string) ( is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : ( $value ?? '-' ) ) : (string) wp_json_encode( $value ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'effect', 'value' ) );
	}

	/**
	 * Changes from command options.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return array<string, mixed>
	 */
	private static function changes( array $assoc_args ): array {
		$changes = array();
		foreach ( array(
			'mode'              => 'mode',
			'local-edit-policy' => 'local_edit_policy',
			'conflict-policy'   => 'conflict_policy',
		) as $option => $key ) {
			if ( isset( $assoc_args[ $option ] ) ) {
				$changes[ $key ] = (string) $assoc_args[ $option ];
			}
		}
		if ( isset( $assoc_args['incoming-fields'] ) ) {
			$changes['incoming_fields'] = array_values( array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['incoming-fields'] ) ) ) );
		} elseif ( 'one_way' === ( $changes['mode'] ?? '' ) ) {
			$changes['incoming_fields'] = array();
		}
		return $changes;
	}

	/**
	 * Change a relationship's status, mode, incoming fields or policies.
	 *
	 * ## OPTIONS
	 *
	 * <relationship_id>
	 * : `rel_` ID.
	 *
	 * [--status=<status>]
	 * : draft, active or paused.
	 *
	 * [--mode=<mode>]
	 * : one_way or two_way.
	 *
	 * [--incoming-fields=<fields>]
	 * : Two-way only: comma-separated fields the destination may change for the whole network
	 * (for example regular_price,sale_price). Empty to clear.
	 *
	 * [--local-edit-policy=<policy>]
	 * : protect_excluded_only, allow_and_keep or allow_until_next_change.
	 *
	 * [--conflict-policy=<policy>]
	 * : source_wins, master_wins, latest_wins or manual.
	 *
	 * [--yes]
	 * : Apply a change that can overwrite store data without asking (the preview is still shown).
	 *
	 * ## EXAMPLES
	 *
	 *     # The outlet may change prices for the whole network
	 *     wp svmp relationships set rel_... --mode=two_way --incoming-fields=regular_price,sale_price
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void {
		$id   = (string) ( $args[0] ?? '' );
		$repo = new RelationshipRepository();
		$rel  = $repo->find( $id );
		if ( null === $rel ) {
			WP_CLI::error( 'Unknown relationship.' );
		}
		$changes = self::changes( $assoc_args );
		$preview = new ImpactPreview();
		$patch   = $changes + array_intersect_key( $assoc_args, array( 'status' => true ) );
		if ( $preview->risky( $rel, $patch ) ) {
			$this->show( $preview->relationship( $rel, $patch ) );
			WP_CLI::confirm( 'This change can overwrite data on the destination. Apply it?', $assoc_args );
		}
		if ( array() !== $changes ) {
			try {
				$repo->update( $id, $changes, (int) $rel['revision'], get_current_user_id() );
			} catch ( \InvalidArgumentException | \RuntimeException $e ) {
				WP_CLI::error( $e->getMessage() );
			}
			$this->plugin->logger->audit( 'relationship.update', $changes, 'relationship', $id );
		}
		if ( isset( $assoc_args['status'] ) ) {
			if ( ! $repo->setStatus( $id, (string) $assoc_args['status'] ) ) {
				WP_CLI::error( 'Invalid status.' );
			}
			$this->plugin->logger->audit( 'relationship.status', array( 'status' => $assoc_args['status'] ), 'relationship', $id );
		}
		if ( array() === $changes && ! isset( $assoc_args['status'] ) ) {
			WP_CLI::error( 'Nothing to change.' );
		}
		WP_CLI::success( 'Relationship updated. Copies pick up the change with their next delivery.' );
	}
}
