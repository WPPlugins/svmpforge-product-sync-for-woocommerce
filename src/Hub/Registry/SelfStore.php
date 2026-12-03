<?php
/**
 * The Hub's own shop as a store of its network (canonical spec §2, Hub + Node).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Db\Migrator;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Pairing\HubPairing;
use Svmpforge\ProductSync\Pairing\NodePairing;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * In a two-website network the Hub usually sells too, so its own catalogue must be able to send
 * and receive products. Joining runs the regular pairing handshake with itself in re-adoption
 * mode, so the shop keeps the Hub's site ID; its `svmp_sites` row is flagged `is_self`, which
 * keeps it out of the connected-websites lists. All later traffic uses the normal signed routes.
 */
final class SelfStore {

	/** Option held while the shop joins, so two requests never run the handshake at once. */
	private const LOCK = 'svmp_self_join_lock';

	/** Seconds after which a lock is left over from a request that died. */
	private const LOCK_TTL = 120;

	/**
	 * Constructor.
	 *
	 * @param RoleManager     $roles       Role and identity.
	 * @param Migrator        $migrator    Store tables.
	 * @param NodePairing     $node        Store side of pairing.
	 * @param HubPairing      $hub         Hub side of pairing.
	 * @param NodeCredentials $credentials Store credentials.
	 * @param SiteRegistry    $sites       Registry.
	 * @param SignedClient    $client      Signed transport for the confirmation.
	 * @param Logger          $logger      Audit.
	 */
	public function __construct(
		private readonly RoleManager $roles,
		private readonly Migrator $migrator,
		private readonly NodePairing $node,
		private readonly HubPairing $hub,
		private readonly NodeCredentials $credentials,
		private readonly SiteRegistry $sites,
		private readonly SignedClient $client,
		private readonly Logger $logger
	) {
	}

	/**
	 * Whether the Hub's own shop takes part in syncing.
	 */
	public function joined(): bool {
		$role = $this->roles->role();
		if ( ! $role->isHub() || ! $role->isNode() || ! $this->credentials->isPaired() ) {
			return false;
		}
		return $this->active( $this->roles->siteId() );
	}

	/**
	 * Let the Hub's own shop join its network. Safe to call repeatedly.
	 *
	 * @return string The shop's site ID (the Hub's own).
	 * @throws SyncException When the handshake cannot complete.
	 */
	public function ensure(): string {
		$site_id = $this->roles->siteId();
		if ( $this->joined() ) {
			return $site_id;
		}
		if ( ! $this->roles->role()->isHub() ) {
			throw new SyncException( ErrorCode::InvalidField, 'Only the Hub can add its own shop to the network.' );
		}
		if ( ! $this->lock() ) {
			// Another request (a second tab, a repeated click) is adding the shop: wait for it.
			for ( $i = 0; $i < 40; $i++ ) {
				usleep( 500000 );
				self::forgetCached();
				if ( $this->joined() ) {
					return $site_id;
				}
				if ( false === get_option( self::LOCK ) ) {
					break;
				}
			}
			throw new SyncException( ErrorCode::ConnectionError, 'This website is still adding its own products. Try again in a minute.' );
		}
		try {
			return $this->join( $site_id );
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * The handshake with itself.
	 *
	 * @param string $site_id The Hub's site ID.
	 * @throws SyncException When the handshake cannot complete.
	 */
	private function join( string $site_id ): string {
		$this->migrator->migrate( Role::HubNode );
		$code = $this->node->createCode( 're_adopt', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ), get_current_user_id() );
		try {
			$this->hub->start( home_url(), $code['code'], 're_adopt' );
		} catch ( SyncException $e ) {
			throw new SyncException( $e->error, 'This website could not reach itself to include its own products (' . $e->getMessage() . '). Tools → Site Health shows whether loopback requests work on this server.' );
		}

		$confirmed = false;
		for ( $i = 0; $i < 6; $i++ ) {
			if ( $this->node->confirmPendingNow( $this->client ) || $this->active( $site_id ) ) {
				$confirmed = true;
				break;
			}
			usleep( 500000 );
		}
		if ( ! $confirmed ) {
			throw new SyncException( ErrorCode::ConnectionError, 'This website could not finish adding its own products. Try again in a minute.' );
		}

		global $wpdb;
		Formats::update( $wpdb->prefix . 'svmp_sites', array( 'is_self' => 1 ), array( 'site_id' => $site_id ) );
		$this->logger->audit( 'site.self_joined', array(), 'site', $site_id );
		return $site_id;
	}

	/**
	 * Take the join lock (add_option fails while the row exists).
	 */
	private function lock(): bool {
		$now = time();
		if ( add_option( self::LOCK, (string) $now, '', false ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK, '0' );
		if ( $held > 0 && $now - $held > self::LOCK_TTL ) {
			delete_option( self::LOCK );
			return add_option( self::LOCK, (string) $now, '', false );
		}
		return false;
	}

	/**
	 * Forget options this request read earlier, to see what another request wrote meanwhile.
	 */
	private static function forgetCached(): void {
		if ( function_exists( 'wp_cache_flush_runtime' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
			return;
		}
		wp_cache_delete( self::LOCK, 'options' );
		wp_cache_delete( NodeCredentials::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Whether a registry row is connected (active, or marked offline for a while).
	 *
	 * @param string $site_id Site.
	 */
	private function active( string $site_id ): bool {
		$row = $this->sites->get( $site_id );
		// An "offline" mark (a self-call that once timed out) does not undo the joining.
		return is_array( $row ) && in_array( (string) $row['status'], array( 'active', 'offline' ), true );
	}
}
