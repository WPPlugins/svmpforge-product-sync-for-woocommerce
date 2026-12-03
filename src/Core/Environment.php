<?php
/**
 * This site's software versions, as reported to the Hub and shown on the Websites screen.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WordPress, WooCommerce and PHP versions and whether WooCommerce stores orders in its own
 * tables (HPOS). No secrets and nothing that identifies the server.
 */
final class Environment {

	/**
	 * The facts.
	 *
	 * @return array{wp: string, wc: string, php: string, hpos: bool|null}
	 */
	public static function facts(): array {
		$hpos = null;
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) && method_exists( '\Automattic\WooCommerce\Utilities\OrderUtil', 'custom_orders_table_usage_is_enabled' ) ) {
			$hpos = (bool) \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return array(
			'wp'   => (string) get_bloginfo( 'version' ),
			'wc'   => defined( 'WC_VERSION' ) ? (string) WC_VERSION : '',
			'php'  => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'hpos' => $hpos,
		);
	}
}
