<?php
/**
 * Plugin Name:          Svmpforge Product Sync for WooCommerce
 * Description:          Synchronizes WooCommerce products, stock and media across multiple stores through a WordPress Hub.
 * Version:              0.16.19
 * Requires at least:    6.9
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Svmpforge
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          svmpforge-product-sync-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 10.8
 * WC tested up to:      11.2
 *
 * @package Svmpforge\ProductSync
 */

// This file must stay parsable by old PHP versions so the version guard below can run.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SVMP_VERSION', '0.16.19' );
define( 'SVMP_PLUGIN_FILE', __FILE__ );
define( 'SVMP_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SVMP_MIN_PHP', '8.1' );

if ( version_compare( PHP_VERSION, SVMP_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: current PHP version. */
						__( 'Svmpforge Product Sync requires PHP %1$s or newer. This site runs PHP %2$s, so the plugin is inactive.', 'svmpforge-product-sync-for-woocommerce' ),
						SVMP_MIN_PHP,
						PHP_VERSION
					)
				)
			);
		}
	);
	return;
}

// Dedicated key: the options table, or a constant from wp-config.php. An older install may still
// have wp-content/svmp-encryption.php; that file is copied into the option and removed.
if ( ! defined( 'SVMP_ENCRYPTION_KEY' ) ) {
	$svmp_stored_key = get_option( 'svmp_encryption_key', '' );
	if ( is_string( $svmp_stored_key ) && strlen( $svmp_stored_key ) >= 32 ) {
		define( 'SVMP_ENCRYPTION_KEY', $svmp_stored_key );
	}
}
$svmp_key_file = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : dirname( __DIR__, 2 ) ) . '/svmp-encryption.php';
if ( ! defined( 'SVMP_ENCRYPTION_KEY' ) && is_readable( $svmp_key_file ) ) {
	// Read the legacy file as text. Do not execute PHP that lives outside this plugin.
	$svmp_key_src = file_get_contents( $svmp_key_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local legacy key file, not a remote request.
	if ( is_string( $svmp_key_src ) && preg_match( "/define\\(\\s*'SVMP_ENCRYPTION_KEY'\\s*,\\s*'([A-Za-z0-9+\\/=]{32,})'\\s*\\)/", $svmp_key_src, $svmp_key_match ) ) {
		define( 'SVMP_ENCRYPTION_KEY', $svmp_key_match[1] );
	}
}
if ( defined( 'SVMP_ENCRYPTION_KEY' ) && is_string( SVMP_ENCRYPTION_KEY ) && strlen( SVMP_ENCRYPTION_KEY ) >= 32 ) {
	$svmp_saved_key = get_option( 'svmp_encryption_key', '' );
	if ( ! is_string( $svmp_saved_key ) || strlen( $svmp_saved_key ) < 32 ) {
		update_option( 'svmp_encryption_key', SVMP_ENCRYPTION_KEY, false );
		$svmp_saved_key = get_option( 'svmp_encryption_key', '' );
	}
	$svmp_saved_ok = is_string( $svmp_saved_key )
		&& strlen( $svmp_saved_key ) === strlen( SVMP_ENCRYPTION_KEY )
		&& hash_equals( $svmp_saved_key, SVMP_ENCRYPTION_KEY );
	if ( $svmp_saved_ok && is_file( $svmp_key_file ) ) {
		wp_delete_file( $svmp_key_file );
	}
}

require_once SVMP_PLUGIN_DIR . 'src/autoload.php';

register_activation_hook( __FILE__, array( 'Svmpforge\\ProductSync\\Core\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Svmpforge\\ProductSync\\Core\\Deactivator', 'deactivate' ) );

add_action( 'before_woocommerce_init', array( 'Svmpforge\\ProductSync\\Core\\FeatureCompatibility', 'declare' ) );
add_action( 'plugins_loaded', array( 'Svmpforge\\ProductSync\\Plugin', 'boot' ), 20 );
