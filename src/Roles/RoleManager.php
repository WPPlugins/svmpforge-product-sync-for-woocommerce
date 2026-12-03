<?php
/**
 * Stores and reports this site's role and identity.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Roles;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Ulid;

/**
 * Role, site ID and install fingerprint (canonical spec §2, §4, §9.5).
 */
final class RoleManager {

	public const OPTION_ROLE       = 'svmp_role';
	public const OPTION_SITE_ID    = 'svmp_site_id';
	public const OPTION_INSTALL_ID = 'svmp_install_id';
	public const OPTION_URL_HASH   = 'svmp_home_url_hash';
	public const OPTION_IDENTITY   = 'svmp_identity_state';

	/**
	 * Current role.
	 */
	public function role(): Role {
		$value = get_option( self::OPTION_ROLE, Role::Unconfigured->value );
		return Role::tryFrom( is_string( $value ) ? $value : '' ) ?? Role::Unconfigured;
	}

	/**
	 * Change the role. Callers audit this action.
	 *
	 * @param Role $role New role.
	 */
	public function setRole( Role $role ): void {
		update_option( self::OPTION_ROLE, $role->value, true );
	}

	/**
	 * This site's ID; created on first use. A Node's ID may later be assigned by its Hub.
	 */
	public function siteId(): string {
		$id = get_option( self::OPTION_SITE_ID, '' );
		if ( is_string( $id ) && Ulid::isValidSiteId( $id ) ) {
			return $id;
		}
		$id = Ulid::siteId();
		update_option( self::OPTION_SITE_ID, $id, true );
		return $id;
	}

	/**
	 * Store a site ID assigned during pairing.
	 *
	 * @param string $site_id Valid site ID.
	 * @throws \InvalidArgumentException When malformed.
	 */
	public function setSiteId( string $site_id ): void {
		if ( ! Ulid::isValidSiteId( $site_id ) ) {
			throw new \InvalidArgumentException( 'Malformed site ID.' );
		}
		update_option( self::OPTION_SITE_ID, $site_id, true );
	}

	/**
	 * Random install ID, created on first use; never copied meaningfully between installs.
	 */
	public function installId(): string {
		$id = get_option( self::OPTION_INSTALL_ID, '' );
		if ( is_string( $id ) && '' !== $id ) {
			return $id;
		}
		$id = 'inst_' . bin2hex( random_bytes( 13 ) );
		update_option( self::OPTION_INSTALL_ID, $id, false );
		return $id;
	}

	/**
	 * SHA-256 of the normalised home URL.
	 *
	 * @param string $home_url Home URL.
	 */
	public static function hashHomeUrl( string $home_url ): string {
		$normalized = strtolower( rtrim( preg_replace( '#^https?://#i', '', trim( $home_url ) ) ?? '', '/' ) );
		return hash( 'sha256', $normalized );
	}

	/**
	 * Record the fingerprint at pairing time.
	 */
	public function recordFingerprint(): void {
		update_option( self::OPTION_URL_HASH, self::hashHomeUrl( home_url() ), false );
		update_option( self::OPTION_IDENTITY, 'ok', false );
	}

	/**
	 * Clone detection (spec §9.5): the stored fingerprint no longer matches this install's home URL.
	 *
	 * Returns 'ok', 'suspect' (sync must pause) or 'unpaired' (no fingerprint stored yet).
	 */
	public function identityState(): string {
		$stored = get_option( self::OPTION_URL_HASH, '' );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return 'unpaired';
		}
		if ( ! hash_equals( $stored, self::hashHomeUrl( home_url() ) ) ) {
			update_option( self::OPTION_IDENTITY, 'suspect', false );
			return 'suspect';
		}
		$state = get_option( self::OPTION_IDENTITY, 'ok' );
		return 'suspect' === $state ? 'suspect' : 'ok';
	}
}
