<?php
/**
 * WooCommerce feature compatibility declarations (canonical spec §3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declares HPOS and cart/checkout blocks compatibility on `before_woocommerce_init`.
 */
final class FeatureCompatibility {

	/**
	 * Declare compatibility. The plugin reads orders only through WooCommerce APIs and adds no
	 * storefront output.
	 */
	public static function declare(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SVMP_PLUGIN_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SVMP_PLUGIN_FILE, true );
	}
}
