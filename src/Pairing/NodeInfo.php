<?php
/**
 * Facts a Node shares about itself during pairing and in health responses.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Pairing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Roles\RoleManager;

/**
 * Builds the `node` object of api-specification §5.1. No personal data.
 */
final class NodeInfo {

	/**
	 * Collect store facts.
	 *
	 * @param RoleManager $roles Identity.
	 * @return array<string, mixed>
	 */
	public static function collect( RoleManager $roles ): array {
		global $wp_version;
		return array(
			'url'            => home_url(),
			'rest_base'      => rest_url(),
			'name'           => get_bloginfo( 'name' ),
			'plugin_version' => defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev',
			'schema_min'     => 1,
			'schema_max'     => 1,
			'wp_version'     => (string) $wp_version,
			'wc_version'     => defined( 'WC_VERSION' ) ? (string) WC_VERSION : '',
			'php_version'    => PHP_VERSION,
			'install_id'     => $roles->installId(),
			'home_url_hash'  => RoleManager::hashHomeUrl( home_url() ),
			'currency'       => function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : '',
			'weight_unit'    => (string) get_option( 'woocommerce_weight_unit', '' ),
			'dimension_unit' => (string) get_option( 'woocommerce_dimension_unit', '' ),
			'compression'    => function_exists( 'gzdecode' ) ? array( 'gzip' ) : array(),
			'capabilities'   => array(
				'fields'        => array( 'gtin' ),
				'product_types' => array( 'simple', 'variable', 'grouped', 'external' ),
			),
		);
	}
}
