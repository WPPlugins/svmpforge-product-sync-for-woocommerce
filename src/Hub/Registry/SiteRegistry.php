<?php
/**
 * Hub registry of connected stores (`svmp_sites`).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Security\PeerKey;
use Svmpforge\ProductSync\Security\Secrets;

/**
 * Reads and updates site rows. Secrets never leave this class except as a PeerKey.
 */
final class SiteRegistry {

	/** Grace for the previous key after a rotation (spec §9.1: 10 minutes). */
	public const ROTATION_GRACE = 600;

	/** Columns safe to show in the admin UI and REST responses. */
	private const PUBLIC_COLUMNS = 'site_id, name, url, host, status, identity_state, is_self, is_master, key_id, key_created_at, circuit_state, last_heartbeat_at, last_contact_at, last_success_at, runner_state, plugin_version, wp_version, wc_version, currency, weight_unit, dimension_unit, paired_at, created_at, updated_at';

	/**
	 * Constructor.
	 *
	 * @param Secrets $secrets Encryption.
	 * @param Clock   $clock   Time.
	 */
	public function __construct( private readonly Secrets $secrets, private readonly Clock $clock ) {
	}

	/**
	 * Every site, newest first, without secrets.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare( 'SELECT ' . self::PUBLIC_COLUMNS . " FROM %i ORDER BY id DESC",$this->table()), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table name from $wpdb->prefix.
		return array_map( array( self::class, 'shape' ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One site without secrets, or null.
	 *
	 * @param string $site_id Site ID.
	 * @return array<string, mixed>|null
	 */
	public function get( string $site_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::PUBLIC_COLUMNS . " FROM %i WHERE site_id = %s",$this->table(), $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table name from $wpdb->prefix.
		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * A site that must exist.
	 *
	 * @param string $site_id Site ID.
	 * @return array<string, mixed>
	 * @throws SyncException With E2004 when unknown.
	 */
	public function require( string $site_id ): array {
		$site = $this->get( $site_id );
		if ( null === $site ) {
			throw new SyncException( ErrorCode::UnknownSite, 'Unknown site.' );
		}
		return $site;
	}

	/**
	 * Current key for signed calls to a site.
	 *
	 * @param string $site_id Site ID.
	 * @throws SyncException When the site has no usable key.
	 */
	public function currentKey( string $site_id ): PeerKey {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT status, key_id, secret_enc FROM %i WHERE site_id = %s",$this->table(), $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( ! is_array( $row ) ) {
			throw new SyncException( ErrorCode::UnknownSite, 'Unknown site.' );
		}
		if ( 'revoked' === $row['status'] || '' === (string) $row['secret_enc'] ) {
			throw new SyncException( ErrorCode::KeyRevoked, 'This site was disconnected.' );
		}
		return new PeerKey( $site_id, (string) $row['key_id'], $this->secrets->decrypt( (string) $row['secret_enc'] ) );
	}

	/**
	 * Install a new key; the current one stays valid for the grace period.
	 *
	 * @param string $site_id    Site ID.
	 * @param string $new_key_id New key ID.
	 * @param string $secret     32 raw bytes.
	 */
	public function rotateKey( string $site_id, string $new_key_id, #[\SensitiveParameter] string $secret ): void {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT key_id, secret_enc FROM %i WHERE site_id = %s",$this->table(), $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$now = $this->clock->now();
		Formats::update(
			$this->table(),
			array(
				'prev_key_id'            => (string) ( $row['key_id'] ?? '' ),
				'prev_secret_enc'        => (string) ( $row['secret_enc'] ?? '' ),
				'prev_secret_expires_at' => $now->modify( '+' . self::ROTATION_GRACE . ' seconds' )->format( 'Y-m-d H:i:s' ),
				'key_id'                 => $new_key_id,
				'secret_enc'             => $this->secrets->encrypt( $secret ),
				'key_created_at'         => $now->format( 'Y-m-d H:i:s' ),
				'updated_at'             => $now->format( 'Y-m-d H:i:s' ),
			),
			array( 'site_id' => $site_id )
		);
	}

	/**
	 * Whether the previous key is still in its grace period (a new rotation must wait).
	 *
	 * @param string $site_id Site ID.
	 */
	public function rotationInProgress( string $site_id ): bool {
		global $wpdb;
		$until = $wpdb->get_var( $wpdb->prepare( "SELECT prev_secret_expires_at FROM %i WHERE site_id = %s",$this->table(), $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return is_string( $until ) && '' !== $until && $until > $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Revoke every key at once and mark the site `revoked` (disconnect, no grace).
	 *
	 * @param string $site_id Site ID.
	 * @return string The previous status.
	 */
	public function revoke( string $site_id ): string {
		$site = $this->require( $site_id );
		Formats::update(
			$this->table(),
			array(
				'status'                 => 'revoked',
				'secret_enc'             => null,
				'prev_key_id'            => '',
				'prev_secret_enc'        => null,
				'prev_secret_expires_at' => null,
				'updated_at'             => $this->clock->now()->format( 'Y-m-d H:i:s' ),
			),
			array( 'site_id' => $site_id )
		);
		return (string) $site['status'];
	}

	/**
	 * Set the identity state reported for a site (`ok` or `suspect`).
	 *
	 * @param string $site_id Site ID.
	 * @param string $state   `ok` or `suspect`.
	 */
	public function setIdentityState( string $site_id, string $state ): void {
		$state = 'suspect' === $state ? 'suspect' : 'ok';
		$old   = (string) ( $this->get( $site_id )['identity_state'] ?? '' );
		Formats::update(
			$this->table(),
			array(
				'identity_state' => $state,
				'updated_at'     => $this->clock->now()->format( 'Y-m-d H:i:s' ),
			),
			array( 'site_id' => $site_id )
		);
		if ( $old !== $state ) {
			/**
			 * Fires when a store's identity state changes (spec §9.5).
			 *
			 * @param string $site_id Store.
			 * @param string $state   `ok` or `suspect`.
			 */
			do_action( 'svmp_identity_state_changed', $site_id, $state );
		}
	}

	/**
	 * What the Hub last learned about a store's environment: `php`, `hpos`, `clock_skew` (seconds,
	 * store minus Hub) and `at` (Unix time), kept in the row's `settings` JSON under `env`.
	 *
	 * @param string $site_id Site ID.
	 * @return array<string, mixed>
	 */
	public function env( string $site_id ): array {
		global $wpdb;
		$raw      = $wpdb->get_var( $wpdb->prepare( "SELECT settings FROM %i WHERE site_id = %s",$this->table(), $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$settings = json_decode( (string) $raw, true );
		return is_array( $settings ) && is_array( $settings['env'] ?? null ) ? $settings['env'] : array();
	}

	/**
	 * Record environment facts reported by a store (heartbeat, connection test). WordPress and
	 * WooCommerce versions go to their columns; the rest is merged into `settings.env`.
	 *
	 * @param string               $site_id Site ID.
	 * @param array<string, mixed> $facts   `wp`, `wc`, `php`, `hpos`, `clock_skew`.
	 */
	public function setEnv( string $site_id, array $facts ): void {
		global $wpdb;
		$raw      = $wpdb->get_var( $wpdb->prepare( "SELECT settings FROM %i WHERE site_id = %s",$this->table(), $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		$settings = json_decode( (string) $raw, true );
		$settings = is_array( $settings ) ? $settings : array();
		$env      = is_array( $settings['env'] ?? null ) ? $settings['env'] : array();
		foreach ( array( 'php', 'hpos', 'clock_skew' ) as $key ) {
			if ( array_key_exists( $key, $facts ) && null !== $facts[ $key ] ) {
				$env[ $key ] = 'php' === $key ? substr( sanitize_text_field( (string) $facts[ $key ] ), 0, 20 ) : ( 'hpos' === $key ? (bool) $facts[ $key ] : (int) $facts[ $key ] );
			}
		}
		$env['at']       = $this->clock->now()->getTimestamp();
		$settings['env'] = $env;
		$row             = array( 'settings' => (string) wp_json_encode( $settings ) );
		foreach ( array(
			'wp' => 'wp_version',
			'wc' => 'wc_version',
		) as $key => $column ) {
			if ( isset( $facts[ $key ] ) && '' !== (string) $facts[ $key ] ) {
				$row[ $column ] = substr( sanitize_text_field( (string) $facts[ $key ] ), 0, 20 );
			}
		}
		Formats::update( $this->table(), $row, array( 'site_id' => $site_id ) );
	}

	/**
	 * REST root for calls to a store.
	 *
	 * Public site rows omit `rest_base` on purpose. Some paired rows also have the column empty
	 * (it was not stored). Both cases use the site URL plus `wp-json/`.
	 *
	 * @param string $site_id Site ID.
	 */
	public function restBase( string $site_id ): string {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT url, rest_base FROM %i WHERE site_id = %s",$this->table(), $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( ! is_array( $row ) ) {
			return '';
		}
		return self::resolveRestBase( (string) $row['rest_base'], (string) $row['url'] );
	}

	/**
	 * A stored REST root, or `{url}wp-json/` when the registry row has none.
	 *
	 * @param string $rest_base Stored root, possibly empty.
	 * @param string $url       Site URL.
	 */
	public static function resolveRestBase( string $rest_base, string $url ): string {
		if ( '' !== $rest_base ) {
			return $rest_base;
		}
		$url = trim( $url );
		return '' === $url ? '' : trailingslashit( $url ) . 'wp-json/';
	}

	/**
	 * Typed public view of a row.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function shape( array $row ): array {
		$row['is_master'] = (bool) (int) $row['is_master'];
		$row['is_self']   = (bool) (int) ( $row['is_self'] ?? 0 );
		return $row;
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_sites';
	}
}
