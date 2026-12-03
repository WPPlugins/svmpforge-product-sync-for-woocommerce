<?php
/**
 * The admin console under its own Product Sync menu (ui-specification §2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Reset;
use Svmpforge\ProductSync\Rest\Admin\ResetController;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\Capabilities;

/**
 * A React app served without a build step: plain JavaScript on WordPress's own `wp-element`,
 * `wp-components` and `wp-api-fetch`. Registered as a classic submenu page with hash routes
 * (`#/jobs`, …) rather than inside the wc-admin app, so it works unchanged across the supported
 * WooCommerce versions [P]. The browser only reads state; every mutation is a REST call the
 * server validates again (canonical spec §18.1).
 */
final class AdminUi {

	public const SLUG = 'svmp-product-sync';

	public const SLUG_CONNECTIONS = 'svmp-connections';

	public const SLUG_SYNC = 'svmp-sync';

	/** Cache of the menu bubble (needs-admin deliveries plus open conflicts). */
	private const BUBBLE_TRANSIENT = 'svmp_admin_bubble';

	/** HEX-encode `<` so a value containing `</script>` cannot break out of the tag. */
	private const SCRIPT_JSON = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;

	/**
	 * Constructor.
	 *
	 * @param RoleManager $roles Role and identity.
	 */
	public function __construct( private readonly RoleManager $roles ) {
	}

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 60 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_action( 'admin_init', array( $this, 'forgetLegacyGrants' ) );
	}

	/**
	 * A dedicated top-level menu: Product Sync, with Dashboard and Website Connections under it
	 * (and the needs-a-human bubble on the Hub).
	 */
	public function menu(): void {
		$label = __( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' );
		$count = $this->roles->role()->isHub() ? $this->bubble() : 0;
		if ( $count > 0 ) {
			$label .= sprintf( ' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%1$d</span><span class="screen-reader-text">%2$s</span></span>', $count, esc_html( sprintf( /* translators: %d: count. */ _n( '%d item needs attention', '%d items need attention', $count, 'svmpforge-product-sync-for-woocommerce' ), $count ) ) );
		}
		add_menu_page(
			__( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' ),
			$label,
			Capabilities::VIEW,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-networking',
			'55.7'
		);
		// A store has one screen, so it gets one menu item; the Hub's console carries submenus.
		if ( $this->roles->role()->isHub() ) {
			add_submenu_page(
				self::SLUG,
				__( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' ),
				__( 'Dashboard', 'svmpforge-product-sync-for-woocommerce' ),
				Capabilities::VIEW,
				self::SLUG,
				array( $this, 'render' )
			);
			add_submenu_page(
				self::SLUG,
				__( 'Sync Products', 'svmpforge-product-sync-for-woocommerce' ),
				__( 'Sync Products', 'svmpforge-product-sync-for-woocommerce' ),
				Capabilities::VIEW,
				self::SLUG_SYNC,
				array( $this, 'render' )
			);
			add_submenu_page(
				self::SLUG,
				__( 'Website Connections', 'svmpforge-product-sync-for-woocommerce' ),
				__( 'Website Connections', 'svmpforge-product-sync-for-woocommerce' ),
				Capabilities::VIEW,
				self::SLUG_CONNECTIONS,
				array( $this, 'render' )
			);
		}
	}

	/**
	 * Drop leftover options from older plugin versions that created one-time connection passwords.
	 * Connecting no longer uses WordPress application passwords.
	 */
	public function forgetLegacyGrants(): void {
		if ( false === get_option( 'svmp_pending_grants', false ) && false === get_option( 'svmp_grant_pending', false ) ) {
			return;
		}
		delete_option( 'svmp_pending_grants' );
		delete_option( 'svmp_grant_pending' );
		wp_unschedule_hook( 'svmp_expire_grant_password' );
	}

	/**
	 * The app root.
	 */
	public function render(): void {
		echo '<div id="svmp-admin-root" class="svmp-app"><p class="svmp-loading">' . esc_html__( 'Loading Product Sync…', 'svmpforge-product-sync-for-woocommerce' ) . '</p></div>';
	}

	/**
	 * Enqueue the app on its page only.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function assets( string $hook ): void {
		$connections = str_ends_with( $hook, '_page_' . self::SLUG_CONNECTIONS );
		$sync        = str_ends_with( $hook, '_page_' . self::SLUG_SYNC );
		if ( ! str_ends_with( $hook, '_page_' . self::SLUG ) && ! $connections && ! $sync ) {
			return;
		}
		$url  = plugins_url( 'assets/admin/', SVMP_PLUGIN_FILE );
		$deps = array( 'wp-element', 'wp-api-fetch', 'wp-i18n' );
		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( 'svmp-admin-wp', $url . 'svmp-wp.css', array( 'wp-components' ), SVMP_VERSION );
		wp_enqueue_style( 'svmp-admin', $url . 'admin.css', array( 'svmp-admin-wp' ), SVMP_VERSION );
		// Tagged-template markup for the screens, so they mirror the design mockups without a build step.
		wp_enqueue_script( 'svmp-htm', $url . 'vendor/htm.js', array(), '3.1.1', true );
		wp_enqueue_script( 'svmp-admin-app', $url . 'app.js', array_merge( $deps, array( 'svmp-htm' ) ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-products', $url . 'screens-products.js', array( 'svmp-admin-app' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-overview', $url . 'screens-overview.js', array( 'svmp-admin-app' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-jobs', $url . 'screens-jobs.js', array( 'svmp-admin-app' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-queue', $url . 'screens-queue.js', array( 'svmp-admin-app' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-sites', $url . 'screens-sites.js', array( 'svmp-admin-app' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-connect', $url . 'screens-connect.js', array( 'svmp-admin-sites' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-network', $url . 'screens-network.js', array( 'svmp-admin-connect' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-reconcile', $url . 'screens-reconcile.js', array( 'svmp-admin-app' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-settings', $url . 'screens-settings.js', array( 'svmp-admin-app' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-relationships', $url . 'screens-relationships.js', array( 'svmp-admin-settings' ), SVMP_VERSION, true );
		wp_enqueue_script( 'svmp-admin-boot', $url . 'boot.js', array( 'svmp-admin-products', 'svmp-admin-overview', 'svmp-admin-jobs', 'svmp-admin-queue', 'svmp-admin-sites', 'svmp-admin-connect', 'svmp-admin-network', 'svmp-admin-reconcile', 'svmp-admin-settings', 'svmp-admin-relationships' ), SVMP_VERSION, true );
		$languages = dirname( SVMP_PLUGIN_FILE ) . '/languages';
		foreach ( array( 'svmp-admin-app', 'svmp-admin-products', 'svmp-admin-overview', 'svmp-admin-jobs', 'svmp-admin-queue', 'svmp-admin-sites', 'svmp-admin-connect', 'svmp-admin-network', 'svmp-admin-reconcile', 'svmp-admin-settings', 'svmp-admin-relationships' ) as $handle ) {
			wp_set_script_translations( $handle, 'svmpforge-product-sync-for-woocommerce', $languages );
		}
		wp_add_inline_script( 'svmp-admin-app', 'window.svmpBoot = ' . self::jsonForScript( $this->boot( $connections ? '/connections' : ( $sync ? '/jobs/new' : '' ) ) ) . ';', 'before' );
	}

	/**
	 * JSON for an inline script: HEX-encoded so `</script>` in a site name cannot close the tag.
	 *
	 * @param mixed $data Value.
	 */
	private static function jsonForScript( mixed $data ): string {
		$json = wp_json_encode( $data, self::SCRIPT_JSON );
		return is_string( $json ) ? $json : '{}';
	}

	/**
	 * Data the app starts with.
	 *
	 * @param string $initial_route Route the page opens on ('' for the default screen).
	 * @return array<string, mixed>
	 */
	private function boot( string $initial_route ): array {
		$role = $this->roles->role();
		return array(
			'initialRoute' => $initial_route,
			'role'         => $role->value,
			'isHub'        => $role->isHub(),
			'isNode'       => $role->isNode(),
			'siteId'       => $this->roles->siteId(),
			'siteName'     => get_bloginfo( 'name' ),
			'tzName'       => self::zoneName(),
			'tzOffset'     => wp_timezone()->getOffset( new \DateTimeImmutable( 'now' ) ),
			'homeUrl'      => home_url(),
			'version'      => SVMP_VERSION,
			'lastReset'    => Reset::last(),
			'caps'         => array(
				'view'      => current_user_can( Capabilities::VIEW ),
				'operate'   => current_user_can( Capabilities::OPERATE ),
				'rules'     => current_user_can( Capabilities::MANAGE_RULES ),
				'conflicts' => current_user_can( Capabilities::RESOLVE_CONFLICTS ),
				'connect'   => current_user_can( Capabilities::MANAGE_CONNECTIONS ),
				'audit'     => current_user_can( Capabilities::VIEW_AUDIT ),
				'reset'     => ResetController::allowed(),
			),
		);
	}

	/**
	 * The site time zone as people read it: "Europe/Berlin", or "UTC+02:00" for a fixed offset.
	 */
	private static function zoneName(): string {
		$zone = wp_timezone_string();
		if ( '+00:00' === $zone || '-00:00' === $zone ) {
			return 'UTC';
		}
		return 1 === preg_match( '/^[+-]\d/', $zone ) ? 'UTC' . $zone : $zone;
	}

	/**
	 * Items that need a human: needs-admin and awaiting-approval deliveries plus open conflicts.
	 * Cached for 60 seconds; never includes temporary retries (ui-specification §2.1).
	 */
	private function bubble(): int {
		$cached = get_transient( self::BUBBLE_TRANSIENT );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		global $wpdb;
		$count = (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('needs_admin','awaiting_approval')" ,$wpdb->prefix . 'svmp_deliveries')) // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status index; cached below.
			+ (int) $wpdb->get_var($wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'open'" ,$wpdb->prefix . 'svmp_conflicts')); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, status_created index; cached below.
		set_transient( self::BUBBLE_TRANSIENT, $count, MINUTE_IN_SECONDS );
		return $count;
	}
}
