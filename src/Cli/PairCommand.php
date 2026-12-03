<?php
/**
 * `wp svmp pair` (store side).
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
 * Connect this store to a Hub.
 */
final class PairCommand {

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Services.
	 */
	public function __construct( private readonly Plugin $plugin ) {
	}

	/**
	 * Create a one-time connection code (valid for 15 minutes, printed once).
	 *
	 * ## OPTIONS
	 *
	 * [--expected-hub=<url>]
	 * : Only accept pairing from this Hub.
	 *
	 * [--allow-re-adopt]
	 * : Keep this store's site ID (reconnect after a Hub rebuild).
	 *
	 * @param string[]              $args       Positional arguments.
	 * @param array<string, string> $assoc_args Options.
	 */
	public function code( array $args, array $assoc_args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- WP-CLI command signature.
		$hub  = (string) ( $assoc_args['expected-hub'] ?? '' );
		$host = '' === $hub ? '' : strtolower( (string) wp_parse_url( str_contains( $hub, '://' ) ? $hub : 'https://' . $hub, PHP_URL_HOST ) );
		try {
			$code = $this->plugin->node_pairing->createCode( isset( $assoc_args['allow-re-adopt'] ) ? 're_adopt' : 'new', $host, get_current_user_id() );
		} catch ( SyncException $e ) {
			WP_CLI::error( $e->error->value . ': ' . $e->getMessage() );
		}
		WP_CLI::log( $code['code'] );
		WP_CLI::log( 'Expires: ' . $code['expires_at'] );
	}
}
