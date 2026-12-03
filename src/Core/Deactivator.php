<?php
/**
 * Deactivation routine.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stops scheduled work. Data, tables and capabilities stay until uninstall.
 */
final class Deactivator {

	/** Action Scheduler groups owned by the plugin. */
	public const GROUP = 'svmp';

	/**
	 * Deactivation hook callback.
	 */
	public static function deactivate(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP );
		}
		delete_option( 'svmp_migration_lock' );
		// Activated again, the recurring actions are scheduled at once, not after the 10-minute check.
		delete_option( \Svmpforge\ProductSync\Plugin::SCHEDULES_CHECKED );
	}
}
