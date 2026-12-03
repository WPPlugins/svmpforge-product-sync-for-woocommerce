<?php
/**
 * "Product Sync: connected" in a store's toolbar (design mockup Products.dc.html).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\NodeHeartbeat;
use Svmpforge\ProductSync\Security\Capabilities;
use Svmpforge\ProductSync\Security\NodeCredentials;
use WP_Admin_Bar;

/**
 * Shows in wp-admin whether the store is connected to its Hub, from the last heartbeat (no HTTP).
 */
final class AdminBarStatus {

	/**
	 * Constructor.
	 *
	 * @param NodeCredentials $credentials Whether the store is paired.
	 */
	public function __construct( private readonly NodeCredentials $credentials ) {
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'admin_bar_menu', array( $this, 'node' ), 80 );
	}

	/**
	 * The toolbar item.
	 *
	 * @param WP_Admin_Bar $bar Toolbar.
	 */
	public function node( WP_Admin_Bar $bar ): void {
		if ( ! is_admin() || ! current_user_can( Capabilities::VIEW ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen ) {
			return;
		}
		$on_products = in_array( $screen->id, array( 'edit-product', 'product' ), true );
		$on_plugin   = str_contains( (string) $screen->id, 'svmp-' );
		if ( ! $on_products && ! $on_plugin ) {
			return;
		}
		if ( ! $this->credentials->isPaired() ) {
			$state = array( '#a7aaad', __( 'Product Sync: not connected', 'svmpforge-product-sync-for-woocommerce' ) );
		} elseif ( NodeHeartbeat::reachable() ) {
			$state = array( '#00a32a', __( 'Product Sync: connected', 'svmpforge-product-sync-for-woocommerce' ) );
		} else {
			$state = array( '#d63638', __( 'Product Sync: Hub not reachable', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		$bar->add_node(
			array(
				'id'    => 'svmp-status',
				'title' => '<span style="display:inline-block;width:8px;height:8px;margin-right:6px;border-radius:50%;background:' . esc_attr( $state[0] ) . '" aria-hidden="true"></span>' . esc_html( $state[1] ),
				'href'  => admin_url( 'admin.php?page=svmp-product-sync' ),
			)
		);
	}
}
