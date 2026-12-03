<?php
/**
 * Start over: Product Sync back to a fresh install on this website, products kept.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Db\Schema;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * The connected websites are told first, while this website can still sign requests: a Hub has
 * each store reset itself (`/node/reset`), a store asks its Hub to remove it (`/hub/disconnect`).
 * A website that does not answer is reported; nothing waits for it. Then every plugin table is
 * emptied and the plugin's options, scheduled actions and sync IDs on products, terms and users
 * are removed: the website opens on the first-run screen with a new identity. Products, images
 * and categories themselves are never touched, so a new sync links them again by SKU.
 */
final class Reset {

	/** When and by whom this website was last reset; written after the wipe, shown on setup. */
	public const OPTION_LAST = 'svmp_last_reset';

	/** Options a reset keeps: the schema of the tables that stay, and the activation date. */
	private const KEEP = array( Migrator::OPTION_VERSION, 'svmp_activated_at', self::OPTION_LAST );

	/**
	 * Constructor.
	 *
	 * @param RoleManager     $roles       Role and identity.
	 * @param SiteRegistry    $sites       Store keys (Hub).
	 * @param NodeCredentials $credentials Hub key (store).
	 * @param SignedClient    $client      Signed requests.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly SiteRegistry $sites,
		private readonly NodeCredentials $credentials,
		private readonly SignedClient $client
	) {
	}

	/**
	 * What a reset would do on this website.
	 *
	 * @return array{role: string, websites: list<array{name: string, url: string}>, hub: string|null, has_data: bool, last_reset: array<string, string>|null}
	 */
	public function preview(): array {
		$hub = $this->hub();
		return array(
			'role'       => $this->roles->role()->value,
			'websites'   => array_map(
				static fn ( array $r ): array => array(
					'name' => (string) $r['name'],
					'url'  => (string) $r['url'],
				),
				$this->stores()
			),
			'hub'        => null === $hub ? null : $hub['hub_url'],
			'has_data'   => self::hasData(),
			'last_reset' => self::last(),
		);
	}

	/**
	 * Reset this website; on a Hub, its stores first.
	 *
	 * @param string $by Who asked (a user's name, or "WP-CLI").
	 * @return array{websites: list<array{name: string, url: string, reset: bool}>, hub: array{url: string, told: bool}|null}
	 */
	public function run( string $by ): array {
		Runtime::forWork();
		try {
			$report = array(
				'websites' => $this->roles->role()->isHub() ? $this->resetStores() : array(),
				'hub'      => null,
			);
			$hub    = $this->hub();
			if ( null !== $hub ) {
				$report['hub'] = array(
					'url'  => $hub['hub_url'],
					'told' => $this->leave( $hub ),
				);
			}
			self::wipe();
			self::remember( array( 'by' => $by ) );
			return $report;
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * The Hub reset its network (`/node/reset`): a store resets itself. A website that is a Hub
	 * too only drops this connection: its own network is not the caller's to wipe.
	 */
	public function fromHub(): void {
		$hub = $this->credentials->hub();
		if ( $this->roles->role()->isHub() ) {
			$this->credentials->clear();
			$this->roles->setRole( Role::Hub );
			return;
		}
		Runtime::forWork();
		try {
			self::wipe();
			self::remember(
				array(
					'by'  => 'hub',
					'hub' => $hub['hub_url'],
				)
			);
		} finally {
			Runtime::endWork();
		}
	}

	/**
	 * Empty every plugin table and remove the plugin's options, scheduled actions and sync IDs.
	 * Options go first, so work still running in another request finds no role and no keys.
	 */
	public static function wipe(): void {
		global $wpdb;
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), Deactivator::GROUP );
		}

		$options = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM %i WHERE option_name LIKE %s",$wpdb->options, $wpdb->esc_like( 'svmp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own options; delete_option() below keeps the caches right.
		foreach ( array_diff( $options, self::KEEP ) as $option ) {
			delete_option( (string) $option );
		}
		$transients = (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM %i WHERE option_name LIKE %s",$wpdb->options, $wpdb->esc_like( '_transient_svmp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own transients.
		foreach ( $transients as $transient ) {
			delete_transient( substr( (string) $transient, strlen( '_transient_' ) ) );
		}

		foreach ( Schema::tablesFor( Role::HubNode ) as $table ) {
			$name = $wpdb->prefix . $table;
			if ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Existence check.
				// A database user without the DROP privilege cannot TRUNCATE: delete the rows instead.
				&& false === $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Emptying own table.
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Emptying own table.
			}
		}

		foreach ( array(
			'post' => array( $wpdb->postmeta, 'post_id', '_svmp_' ),
			'term' => array( $wpdb->termmeta, 'term_id', '_svmp_' ),
			'user' => array( $wpdb->usermeta, 'user_id', 'svmp_' ),
		) as $type => [ $table, $column, $prefix ] ) {
			$ids = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT %i FROM %i WHERE meta_key LIKE %s', $column, $table, $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core meta tables; meta_key index.
			if ( array() === $ids ) {
				continue;
			}
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key LIKE %s', $table, $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removing own meta.
			self::forgetCached( $type . '_meta', $ids );
		}
		if ( function_exists( 'wp_cache_flush_group' ) && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( Deactivator::GROUP );
		}
	}

	/**
	 * The last reset of this website, if any.
	 *
	 * @return array<string, string>|null
	 */
	public static function last(): ?array {
		$last = get_option( self::OPTION_LAST );
		return is_array( $last ) ? array_map( 'strval', $last ) : null;
	}

	/**
	 * Whether this website holds Product Sync data: a role, rows, or sync IDs on products.
	 */
	public static function hasData(): bool {
		global $wpdb;
		if ( Role::Unconfigured !== ( new RoleManager() )->role() ) {
			return true;
		}
		foreach ( Schema::tablesFor( Role::HubNode ) as $table ) {
			$name = $wpdb->prefix . $table;
			if ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) && $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $name ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Own table.
				return true;
			}
		}
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM %i WHERE meta_key LIKE %s LIMIT 1",$wpdb->postmeta, $wpdb->esc_like( '_svmp_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- meta_key index.
	}

	/**
	 * Have every connected store reset itself, in parallel.
	 *
	 * @return list<array{name: string, url: string, reset: bool}>
	 */
	private function resetStores(): array {
		$out      = array();
		$prepared = array();
		foreach ( $this->stores() as $i => $store ) {
			$out[ $i ] = array(
				'name'  => (string) $store['name'],
				'url'   => (string) $store['url'],
				'reset' => false,
			);
			try {
				$prepared[ $i ] = $this->client->prepare( $this->sites->currentKey( (string) $store['site_id'] ), (string) $store['site_id'], 'POST', $this->sites->restBase( (string) $store['site_id'] ), '/svmp/v1/node/reset', array(), array(), 10 );
			} catch ( SyncException $e ) {
				continue; // No usable key: the store is reported as not reset.
			}
		}
		if ( array() !== $prepared ) {
			$responses = $this->client->sendMany( array_values( $prepared ) );
			foreach ( array_keys( $prepared ) as $n => $i ) {
				$out[ $i ]['reset'] = $responses[ $n ]->ok();
			}
		}
		return array_values( $out );
	}

	/**
	 * Ask the Hub to remove this store.
	 *
	 * @param array<string, string> $hub Hub identity.
	 * @return bool Whether the Hub confirmed.
	 */
	private function leave( array $hub ): bool {
		try {
			return $this->client->send( $this->credentials->currentKey(), $this->roles->siteId(), 'POST', SiteRegistry::resolveRestBase( (string) $hub['rest_base'], (string) $hub['hub_url'] ), '/svmp/v1/hub/disconnect', array(), array(), 10 )->ok();
		} catch ( SyncException $e ) {
			return false;
		}
	}

	/**
	 * Connected stores of this Hub (its own shop is part of this reset, not told).
	 *
	 * @return list<array<string, mixed>>
	 */
	private function stores(): array {
		if ( ! $this->roles->role()->isHub() ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results($wpdb->prepare( "SELECT site_id, name, url, host, rest_base FROM %i WHERE is_self = 0 AND status IN ('pending','active','offline') ORDER BY id",$wpdb->prefix . 'svmp_sites'), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, one row per website.
		return array_map(
			static fn ( array $r ): array => array( 'name' => '' !== (string) $r['name'] ? (string) $r['name'] : (string) $r['host'] ) + $r,
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * This store's Hub, unless the Hub is this website itself (its own shop).
	 *
	 * @return array<string, string>|null
	 */
	private function hub(): ?array {
		if ( ! $this->credentials->isPaired() ) {
			return null;
		}
		$hub = $this->credentials->hub();
		return $hub['hub_site_id'] === $this->roles->siteId() ? null : $hub;
	}

	/**
	 * Write the reset note the setup screen shows.
	 *
	 * @param array<string, string> $note `by`, and `hub` when the Hub asked.
	 */
	private static function remember( array $note ): void {
		update_option( self::OPTION_LAST, array( 'at' => gmdate( 'Y-m-d\TH:i:s\Z' ) ) + $note, false );
	}

	/**
	 * Drop cached meta of objects whose sync IDs were removed (a persistent object cache would
	 * otherwise keep serving them).
	 *
	 * @param string                 $group Cache group, for example `post_meta`.
	 * @param array<int, int|string> $ids   Object IDs.
	 */
	private static function forgetCached( string $group, array $ids ): void {
		if ( function_exists( 'wp_cache_flush_group' ) && function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( $group );
			return;
		}
		foreach ( $ids as $id ) {
			wp_cache_delete( (int) $id, $group );
		}
	}
}
