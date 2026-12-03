<?php
/**
 * Uninstall: removes data only when the admin opted in (operations runbook, "Uninstall").
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'svmp_expire_grant_password' );

// Keep sync history unless the admin chose "Delete all data on uninstall" or the constant is set.
$svmp_delete = (bool) get_option( 'svmp_delete_data_on_uninstall', false ) || ( defined( 'SVMP_DELETE_DATA_ON_UNINSTALL' ) && SVMP_DELETE_DATA_ON_UNINSTALL );
if ( ! $svmp_delete ) {
	return;
}

require_once __DIR__ . '/src/autoload.php';

global $wpdb;

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'svmp' );
}

foreach ( Svmpforge\ProductSync\Db\Schema::tablesFor( Svmpforge\ProductSync\Roles\Role::HubNode ) as $svmp_table ) {
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $svmp_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Dropping own tables.
}

$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",$wpdb->options, $wpdb->esc_like( 'svmp_' ) . '%', $wpdb->esc_like( '_transient_svmp_' ) . '%', $wpdb->esc_like( '_transient_timeout_svmp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removing own options.

$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key LIKE %s",$wpdb->postmeta, $wpdb->esc_like( '_svmp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Removing own meta.

Svmpforge\ProductSync\Security\Capabilities::uninstall();

$svmp_key = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : dirname( __DIR__, 2 ) ) . '/svmp-encryption.php';
if ( is_file( $svmp_key ) ) {
	wp_delete_file( $svmp_key );
}
