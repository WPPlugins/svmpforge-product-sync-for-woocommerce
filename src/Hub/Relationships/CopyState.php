<?php
/**
 * Status of a copy on the Hub (sync-modes-and-field-rules §3.3 "Status shown").
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Relationships;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `in_sync`, `drift` (synced fields edited on the copy under `protect_excluded_only`, or changed
 * outside WooCommerce) or `modified` (edits the relationship allows the copy to keep).
 */
final class CopyState {

	/**
	 * State from what a store reported.
	 *
	 * @param string[] $drift       Fields that differ from the last apply.
	 * @param string[] $modified    Fields recorded as edited locally.
	 * @param string   $source_site Product source.
	 * @param string   $site        Copy's store.
	 */
	public static function of( array $drift, array $modified, string $source_site, string $site ): string {
		if ( array() === $drift && array() === $modified ) {
			return 'in_sync';
		}
		if ( array() !== array_diff( $drift, $modified ) ) {
			return 'drift';
		}
		return 'protect_excluded_only' === self::policy( $source_site, $site ) ? 'drift' : 'modified';
	}

	/**
	 * Local edit policy of a relationship (default when there is none).
	 *
	 * @param string $source_site Source.
	 * @param string $site        Destination.
	 */
	public static function policy( string $source_site, string $site ): string {
		global $wpdb;
		$policy = (string) $wpdb->get_var( $wpdb->prepare( "SELECT local_edit_policy FROM %i WHERE source_site = %s AND destination_site = %s",$wpdb->prefix . 'svmp_relationships', $source_site, $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, unique pair.
		return '' === $policy ? 'protect_excluded_only' : $policy;
	}
}
