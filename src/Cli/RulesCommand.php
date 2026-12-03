<?php
/**
 * `wp svmp rules` (hooks-and-filters §3): per-destination field and product rules on the Hub.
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
 * Network defaults, destination-store defaults and relationship overrides (canonical spec §16).
 */
final class RulesCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Show the rules of a scope.
	 *
	 * ## OPTIONS
	 *
	 * [--site=<site_id>]
	 * : Destination-store defaults.
	 *
	 * [--relationship=<rel_id>]
	 * : Relationship overrides.
	 *
	 * Without either: network defaults.
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function get( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		list( $scope, $id ) = $this->scope( $assoc_args );
		$doc                = $this->plugin->rule_repo->active( $scope, $id );
		WP_CLI::line( sprintf( '%s %s, version %d', $scope, $id, (int) ( $doc['version'] ?? 0 ) ) );
		WP_CLI::line( (string) wp_json_encode( $doc['definition'] ?? array( 'schema' => 1 ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	}

	/**
	 * Replace the rules of a scope (a new version; older versions are kept).
	 *
	 * ## OPTIONS
	 *
	 * --definition=<json>
	 * : The rule document (api-specification §7.8).
	 *
	 * [--site=<site_id>]
	 * : Destination-store defaults.
	 *
	 * [--relationship=<rel_id>]
	 * : Relationship overrides.
	 *
	 * [--comment=<text>]
	 * : Why.
	 *
	 * ## EXAMPLES
	 *
	 *     # Store B writes its own descriptions and gets no gallery images
	 *     wp svmp rules set --site=site_abcdefgh --definition='{"exclude":["description"],"fields":{"images":{"mode":"main"}}}'
	 *
	 *     # Prices on this relationship are 10% higher, ending in .99
	 *     wp svmp rules set --relationship=rel_... --definition='{"fields":{"regular_price":{"price_rule":{"multiplier":"1.10","rounding":"0.99"}}}}'
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function set( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		list( $scope, $id ) = $this->scope( $assoc_args );
		$definition         = json_decode( (string) ( $assoc_args['definition'] ?? '' ), true );
		if ( ! is_array( $definition ) ) {
			WP_CLI::error( '--definition must be a JSON object.' );
		}
		$current = $this->plugin->rule_repo->active( $scope, $id );
		try {
			$saved = $this->plugin->rules->save( $scope, $id, $definition, (int) ( $current['version'] ?? 0 ), (string) ( $assoc_args['comment'] ?? '' ), get_current_user_id() );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		$this->plugin->logger->audit(
			'rules.save',
			array(
				'scope'    => $scope,
				'scope_id' => $id,
				'version'  => $saved['version'],
			),
			'rules',
			$saved['rule_id']
		);
		foreach ( $saved['fields_newly_synced'] as $rel => $fields ) {
			WP_CLI::log( sprintf( '%s: %s synced again from the next change (existing copies are not back-filled).', $rel, implode( ', ', $fields ) ) );
		}
		WP_CLI::success( sprintf( 'Rules saved as version %d. They apply to changes not yet sent.', $saved['version'] ) );
	}

	/**
	 * Show what a relationship does with each field.
	 *
	 * ## OPTIONS
	 *
	 * <rel_id>
	 * : Relationship.
	 *
	 * [--gpid=<gpid>]
	 * : For one product (includes its product-level settings).
	 *
	 * [--type=<product_type>]
	 * : Only fields of this product type.
	 * ---
	 * default: simple
	 * ---
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function effective( array $args, array $assoc_args ): void {
		$rel = $this->plugin->relationships->find( (string) ( $args[0] ?? '' ) );
		if ( null === $rel ) {
			WP_CLI::error( 'Unknown relationship.' );
		}
		$state = isset( $assoc_args['gpid'] ) ? $this->plugin->states->get( (string) $assoc_args['gpid'] ) : null;
		$prod  = is_array( $state['fields']['svmp_rules'] ?? null ) ? $state['fields']['svmp_rules'] : null;
		$rules = $this->plugin->rules->effective( $rel, (string) $rel['destination_site'], $prod );
		$rows  = array();
		foreach ( $rules->describe( null === $state ? (string) $assoc_args['type'] : (string) $state['product_type'] ) as $f ) {
			$rows[] = array(
				'field'  => $f['field'],
				'synced' => is_bool( $f['synced'] ) ? ( $f['synced'] ? 'yes' : 'no' ) : (string) $f['synced'],
				'state'  => $f['state'],
				'from'   => $f['origin']['scope'],
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'field', 'synced', 'state', 'from' ) );
		WP_CLI::log( sprintf( 'Images: %s. Categories: %s. Inventory: %s.', $rules->group( 'images' )['mode'], $rules->group( 'categories' )['mode'], (string) $rules->setting( 'inventory_model', 'shared' ) ) );
	}

	/**
	 * Scope from options.
	 *
	 * @param array<string, string> $assoc_args Options.
	 * @return array{0: string, 1: string}
	 */
	private function scope( array $assoc_args ): array {
		if ( ! $this->plugin->roles->role()->isHub() ) {
			WP_CLI::error( 'Rules live on the Hub.' );
		}
		if ( isset( $assoc_args['relationship'] ) ) {
			if ( null === $this->plugin->relationships->find( (string) $assoc_args['relationship'] ) ) {
				WP_CLI::error( 'Unknown relationship.' );
			}
			return array( 'relationship', (string) $assoc_args['relationship'] );
		}
		if ( isset( $assoc_args['site'] ) ) {
			if ( null === $this->plugin->sites->get( (string) $assoc_args['site'] ) ) {
				WP_CLI::error( 'Unknown store.' );
			}
			return array( 'site', (string) $assoc_args['site'] );
		}
		return array( 'network', '' );
	}
}
