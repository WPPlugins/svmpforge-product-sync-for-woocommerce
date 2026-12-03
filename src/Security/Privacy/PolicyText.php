<?php
/**
 * Suggested privacy policy text (canonical spec §9.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a section to Settings → Privacy → Policy Guide.
 */
final class PolicyText {

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add' ) );
	}

	/**
	 * Register the text.
	 */
	public function add(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'Svmpforge Product Sync copies product data (names, prices, stock, images and other catalogue fields) between your stores. It never copies customers, orders or other personal data.', 'svmpforge-product-sync-for-woocommerce' ) . '</p>'
			. '<p>' . esc_html__( 'When staff connect stores, change sync settings or retry changes, the plugin records the user account, the time and the IP address in an audit log so administrators can see who changed what. Audit entries are kept for 365 days and are included in personal data exports and erasure requests.', 'svmpforge-product-sync-for-woocommerce' ) . '</p>';
		wp_add_privacy_policy_content( __( 'Svmpforge Product Sync', 'svmpforge-product-sync-for-woocommerce' ), wp_kses_post( $text ) );
	}
}
