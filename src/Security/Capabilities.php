<?php
/**
 * Plugin capabilities (canonical spec §9.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds and removes the six svmp_* capabilities.
 */
final class Capabilities {

	public const VIEW               = 'svmp_view';
	public const OPERATE            = 'svmp_operate';
	public const RESOLVE_CONFLICTS  = 'svmp_resolve_conflicts';
	public const MANAGE_RULES       = 'svmp_manage_rules';
	public const MANAGE_CONNECTIONS = 'svmp_manage_connections';
	public const VIEW_AUDIT         = 'svmp_view_audit';

	/**
	 * Default holders of each capability, filterable through `svmp_capabilities_map`.
	 *
	 * @return array<string, list<string>> Capability => role names.
	 */
	public static function map(): array {
		$map = array(
			self::VIEW               => array( 'administrator', 'shop_manager' ),
			self::OPERATE            => array( 'administrator', 'shop_manager' ),
			self::RESOLVE_CONFLICTS  => array( 'administrator', 'shop_manager' ),
			self::MANAGE_RULES       => array( 'administrator' ),
			self::MANAGE_CONNECTIONS => array( 'administrator' ),
			self::VIEW_AUDIT         => array( 'administrator' ),
		);

		/**
		 * Filters which roles receive each Product Sync capability on activation.
		 *
		 * @param array<string, list<string>> $map Capability => role names.
		 */
		$filtered = apply_filters( 'svmp_capabilities_map', $map );

		return is_array( $filtered ) ? self::sanitizeMap( $filtered ) : $map;
	}

	/**
	 * All capability names.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array( self::VIEW, self::OPERATE, self::RESOLVE_CONFLICTS, self::MANAGE_RULES, self::MANAGE_CONNECTIONS, self::VIEW_AUDIT );
	}

	/**
	 * Grant capabilities to roles. Safe to run repeatedly.
	 */
	public static function install(): void {
		foreach ( self::map() as $cap => $roles ) {
			foreach ( $roles as $role_name ) {
				$role = get_role( $role_name );
				if ( $role instanceof \WP_Role ) {
					$role->add_cap( $cap );
				}
			}
		}
	}

	/**
	 * Remove the capabilities from every role (uninstall).
	 */
	public static function uninstall(): void {
		$roles = wp_roles();
		foreach ( array_keys( $roles->roles ) as $role_name ) {
			$role = get_role( $role_name );
			if ( ! $role instanceof \WP_Role ) {
				continue;
			}
			foreach ( self::all() as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}

	/**
	 * Keep only known capabilities and string role names.
	 *
	 * @param array<mixed> $map Filtered map.
	 * @return array<string, list<string>>
	 */
	private static function sanitizeMap( array $map ): array {
		$clean = array();
		foreach ( self::all() as $cap ) {
			$roles         = isset( $map[ $cap ] ) && is_array( $map[ $cap ] ) ? $map[ $cap ] : array();
			$clean[ $cap ] = array_values( array_filter( array_map( 'strval', $roles ), static fn ( string $r ): bool => '' !== $r ) );
		}
		return $clean;
	}
}
