<?php
/**
 * Activation routine.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;

/**
 * Creates tables and capabilities. Safe to run repeatedly.
 */
final class Activator {

	/**
	 * Activation hook callback.
	 */
	public static function activate(): void {
		$requirements = Requirements::fromEnvironment();
		if ( ! $requirements->met() ) {
			deactivate_plugins( plugin_basename( SVMP_PLUGIN_FILE ) );
			wp_die(
				esc_html( implode( ' ', $requirements->problems() ) ),
				esc_html__( 'Svmpforge Product Sync cannot be activated', 'svmpforge-product-sync-for-woocommerce' ),
				array( 'back_link' => true )
			);
		}

		$roles    = new RoleManager();
		$role     = $roles->role();
		$migrator = new Migrator();
		$migrator->migrate( $role );
		if ( array() !== $migrator->missingTables( $role ) ) {
			deactivate_plugins( plugin_basename( SVMP_PLUGIN_FILE ) );
			wp_die(
				esc_html__( 'Svmpforge Product Sync could not create its database tables. Check that the database user can CREATE TABLE, then activate the plugin again.', 'svmpforge-product-sync-for-woocommerce' ),
				esc_html__( 'Svmpforge Product Sync cannot be activated', 'svmpforge-product-sync-for-woocommerce' ),
				array( 'back_link' => true )
			);
		}
		Capabilities::install();
		$roles->installId();

		add_option( 'svmp_activated_at', gmdate( 'Y-m-d H:i:s' ), '', false );
	}
}
