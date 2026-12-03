<?php
/**
 * Display names for site IDs in admin lists.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Roles\RoleManager;

/**
 * Every site the Hub has known (disconnected ones still name their history) and the Hub itself.
 */
final class SiteNames {

	/**
	 * Site ID => name, falling back to the host.
	 *
	 * @return array<string, string>
	 */
	public static function all(): array {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results($wpdb->prepare( "SELECT site_id, name, host, is_self FROM %i",$wpdb->prefix . 'svmp_sites'), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table; one row per website.
			$name                            = (int) $row['is_self'] ? (string) get_bloginfo( 'name' ) : (string) $row['name'];
			$out[ (string) $row['site_id'] ] = '' !== $name ? $name : ( '' !== (string) $row['host'] ? (string) $row['host'] : (string) $row['site_id'] );
		}
		$own = get_option( RoleManager::OPTION_SITE_ID, '' );
		if ( is_string( $own ) && '' !== $own && ! isset( $out[ $own ] ) ) {
			$out[ $own ] = (string) get_bloginfo( 'name' );
		}
		return $out;
	}
}
