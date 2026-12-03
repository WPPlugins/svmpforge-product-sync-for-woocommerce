<?php
/**
 * `wp svmp product-rules`: product-level sync settings on a source store (canonical spec §16 level 1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Cli;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Detection\SnapshotBuilder;
use Svmpforge\ProductSync\Hub\Rules\RuleDocument;
use Svmpforge\ProductSync\Plugin;
use WC_Product;
use WC_Product_Variation;
use WP_CLI;

/**
 * The settings travel to the Hub with the product's next event; the product edit screen will
 * write the same meta (UI track).
 */
final class ProductRulesCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Show, set or clear a product's sync settings.
	 *
	 * ## OPTIONS
	 *
	 * <product_id>
	 * : Product on this (source) store.
	 *
	 * [--set=<json>]
	 * : Settings, for example '{"exclude":["description"],"destinations":{"site_abcdefgh":{"excluded":true}}}'.
	 *
	 * [--clear]
	 * : Remove the product's settings (the store and network rules apply again).
	 *
	 * ## EXAMPLES
	 *
	 *     # Never send this product to one store
	 *     wp svmp product-rules 123 --set='{"destinations":{"site_abcdefgh":{"excluded":true}}}'
	 *
	 *     # Always sync the description of this product, whatever the store rules say
	 *     wp svmp product-rules 123 --set='{"fields":{"description":{"sync":true}}}'
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function __invoke( array $args, array $assoc_args ): void {
		$product = wc_get_product( (int) ( $args[0] ?? 0 ) );
		if ( ! $product instanceof WC_Product || $product instanceof WC_Product_Variation ) {
			WP_CLI::error( 'Give the ID of a product (not a variation).' );
		}
		if ( isset( $assoc_args['clear'] ) ) {
			$product->delete_meta_data( SnapshotBuilder::META_PRODUCT_RULES );
			$product->save();
			WP_CLI::success( 'Settings removed. The change reaches the Hub with the product.' );
			return;
		}
		if ( ! isset( $assoc_args['set'] ) ) {
			$raw = (string) $product->get_meta( SnapshotBuilder::META_PRODUCT_RULES, true, 'edit' );
			WP_CLI::line( '' === $raw ? '{}' : (string) wp_json_encode( json_decode( $raw, true ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$doc = json_decode( (string) $assoc_args['set'], true );
		if ( ! is_array( $doc ) ) {
			WP_CLI::error( '--set must be a JSON object.' );
		}
		try {
			$doc = RuleDocument::normalize( $doc, true );
		} catch ( \InvalidArgumentException $e ) {
			WP_CLI::error( $e->getMessage() );
		}
		unset( $doc['schema'] );
		$product->update_meta_data( SnapshotBuilder::META_PRODUCT_RULES, (string) wp_json_encode( $doc, JSON_UNESCAPED_SLASHES ) );
		// Saving through WooCommerce emits the change like any other edit.
		$product->save();
		WP_CLI::success( 'Settings saved. They reach the Hub with the product.' );
	}
}
