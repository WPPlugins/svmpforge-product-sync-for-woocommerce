<?php
/**
 * Hub side of pairing (canonical spec §9.1, api-specification §5.1 and §6.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Pairing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\ConfigWriter;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\PairingCrypto;
use Svmpforge\ProductSync\Security\Secrets;
use Svmpforge\ProductSync\Transport\HttpClient;
use Svmpforge\ProductSync\Transport\RestDiscovery;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Starts pairing with a store and activates the site when the store confirms.
 */
final class HubPairing {

	/**
	 * Constructor.
	 *
	 * @param HttpClient  $http    Transport for the unsigned pairing call.
	 * @param Secrets     $secrets Encryption.
	 * @param RoleManager $roles   Hub identity.
	 * @param Clock       $clock   Time.
	 * @param Ulid        $ulid    IDs.
	 * @param Logger      $logger  Audit.
	 */
	public function __construct(
		private readonly HttpClient $http,
		private readonly Secrets $secrets,
		private readonly RoleManager $roles,
		private readonly Clock $clock,
		private readonly Ulid $ulid,
		private readonly Logger $logger
	) {
	}

	/**
	 * Pair with a store using the code its admin created.
	 *
	 * @param string $store_url URL of the store (Settings → General site address).
	 * @param string $code      One-time code typed by the Hub admin.
	 * @param string $mode      `new` or `re_adopt`.
	 * @return array{site_id: string, name: string, status: string} The pending site.
	 * @throws SyncException On failure.
	 */
	public function start( string $store_url, string $code, string $mode = 'new' ): array {
		if ( ! $this->secrets->usesDedicatedKey() ) {
			if ( ConfigWriter::ensureDedicatedKey() ) {
				$this->secrets->adoptConstant();
			}
		}
		if ( ! $this->secrets->usesDedicatedKey() ) {
			throw new SyncException( ErrorCode::KeyCheckFailed, 'Product Sync could not save its encryption key on this server.' );
		}

		$code_key  = PairingCrypto::codeKey( PairingCrypto::parseCode( $code ) );
		$store_url = untrailingslashit( esc_url_raw( trim( $store_url ) ) );
		$node_host = strtolower( (string) wp_parse_url( $store_url, PHP_URL_HOST ) );
		$hub_host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( '' === $node_host ) {
			throw new SyncException( ErrorCode::InvalidField, 'Enter the store URL.' );
		}

		$hub_site  = $this->roles->siteId();
		$node_site = 'new' === $mode ? Ulid::siteId() : '';
		$pair_id   = $this->ulid->prefixed( 'pr' );
		$key_id    = $this->ulid->prefixed( 'k' );
		$keys      = PairingCrypto::keyPair();
		$hub_nonce = random_bytes( 32 );

		$t1 = PairingCrypto::transcript1(
			array(
				'pair_id'        => $pair_id,
				'mode'           => $mode,
				'hub_site_id'    => $hub_site,
				'node_site_id'   => $node_site,
				'hub_host'       => $hub_host,
				'node_host'      => $node_host,
				'hub_public_key' => $keys['public'],
				'hub_nonce'      => $hub_nonce,
			)
		);

		$payload = array(
			'pair_id'        => $pair_id,
			'mode'           => $mode,
			'site_id'        => '' === $node_site ? null : $node_site,
			'key_id'         => $key_id,
			'hub'            => array(
				'site_id'        => $hub_site,
				'url'            => home_url(),
				'rest_base'      => rest_url(),
				'name'           => get_bloginfo( 'name' ),
				'plugin_version' => defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev',
				'schema_min'     => 1,
				'schema_max'     => 1,
			),
			// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
			'hub_public_key' => base64_encode( $keys['public'] ),
			'hub_nonce'      => base64_encode( $hub_nonce ),
			'hub_mac'        => base64_encode( PairingCrypto::mac( $code_key, $t1 ) ),
			// phpcs:enable WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);

		$rest_root = ( new RestDiscovery( $this->http ) )->discover( $store_url );
		$response  = $this->http->request(
			'POST',
			SignedClient::buildUrl( $rest_root, '/svmp/v1/node/pair', array() ),
			array( 'Content-Type' => 'application/json; charset=utf-8' ),
			(string) wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
			15
		);

		if ( 0 === $response->status ) {
			throw new SyncException( ErrorCode::ConnectionError, 'Could not reach the store: ' . (string) $response->wp_error, array( 'url' => $store_url ) );
		}
		if ( ! $response->ok() ) {
			$known = ErrorCode::fromAny( (string) $response->svmpCode() );
			if ( null === $known ) {
				throw new SyncException( ErrorCode::ConnectionError, sprintf( 'The store answered HTTP %d. Is Svmpforge Product Sync active on it?', $response->status ), array( 'http_status' => $response->status ) );
			}
			throw new SyncException( $known, 'The store refused the connection code.', array( 'http_status' => $response->status ) );
		}

		$body        = $response->json();
		$node_public = self::b64( (string) ( $body['node_public_key'] ?? '' ) );
		$node_nonce  = self::b64( (string) ( $body['node_nonce'] ?? '' ) );
		$node_mac    = self::b64( (string) ( $body['node_mac'] ?? '' ) );
		$final_site  = (string) ( $body['site_id'] ?? '' );

		if ( ! Ulid::isValidSiteId( $final_site ) || ( 'new' === $mode && $final_site !== $node_site ) ) {
			throw new SyncException( ErrorCode::IdentityMismatch, 'The store answered with an unexpected site ID.' );
		}

		$t2 = PairingCrypto::transcript2( $t1, $final_site, $node_public, $node_nonce );
		if ( ! PairingCrypto::verifyMac( $code_key, $t2, $node_mac ) ) {
			throw new SyncException( ErrorCode::BadSignature, 'The store could not prove it holds the code.' );
		}

		$secret = PairingCrypto::deriveSecret( $keys['private'], $node_public, $hub_nonce, $node_nonce, $hub_site, $final_site, $key_id, $t2 );
		$node   = is_array( $body['node'] ?? null ) ? $body['node'] : array();

		$this->saveSite( $final_site, $store_url, $rest_root, $node, $key_id, $secret, $mode );
		$this->logger->audit(
			'pairing.started',
			array(
				'pair_id' => $pair_id,
				'mode'    => $mode,
			),
			'site',
			$final_site
		);

		return array(
			'site_id' => $final_site,
			'name'    => sanitize_text_field( (string) ( $node['name'] ?? $node_host ) ),
			'status'  => 'pending',
		);
	}

	/**
	 * Handle `POST /hub/pair/complete`, already authenticated with the new key.
	 *
	 * @param string $site_id Authenticated store.
	 */
	public function complete( string $site_id ): void {
		global $wpdb;
		$now = $this->clock->now()->format( 'Y-m-d H:i:s' );
		Formats::update(
			$wpdb->prefix . 'svmp_sites',
			array(
				'status'          => 'active',
				'paired_at'       => $now,
				'last_contact_at' => $now,
				'updated_at'      => $now,
			),
			array( 'site_id' => $site_id )
		);
		$this->logger->audit( 'site.connect', array( 'site_id' => $site_id ), 'site', $site_id );

		/**
		 * Fires when a pairing completes, on the Hub (`hub`) and on the store (`node`). Never receives secrets.
		 *
		 * @param string $site_id Store site ID.
		 * @param string $side    `hub` or `node`.
		 */
		do_action( 'svmp_site_paired', $site_id, 'hub' );
	}

	/**
	 * Disconnect a store: every key is revoked at once (no grace) and the site becomes `revoked`.
	 *
	 * @param SiteRegistry $sites     Registry.
	 * @param string       $site_id   Store.
	 * @param string       $initiator `hub`, or `node` when the store asked (it reset itself).
	 * @throws SyncException With E2004 when the site is unknown.
	 */
	public function disconnect( SiteRegistry $sites, string $site_id, string $initiator = 'hub' ): void {
		$before = $sites->revoke( $site_id );
		$this->logger->audit( 'site.disconnect', array( 'initiator' => $initiator ), 'site', $site_id );

		/** This action is documented in src/Pairing/NodePairing.php */
		do_action( 'svmp_site_disconnected', $site_id, $initiator );

		/**
		 * Fires when a store's status changes (watchdog, circuit breaker, admin).
		 *
		 * @param string $site_id Store.
		 * @param string $old     Previous status.
		 * @param string $new     New status.
		 */
		do_action( 'svmp_site_status_changed', $site_id, $before, 'revoked' );
	}

	/**
	 * Insert or update the `svmp_sites` row.
	 *
	 * @param string               $site_id   Store site ID.
	 * @param string               $store_url Store URL.
	 * @param string               $rest_root REST root discovered on the store.
	 * @param array<string, mixed> $node      Facts from the store.
	 * @param string               $key_id    Key ID.
	 * @param string               $secret    32 raw bytes.
	 * @param string               $mode      Pairing mode.
	 * @throws SyncException When a re-adoption collides with an active site.
	 */
	private function saveSite( string $site_id, string $store_url, string $rest_root, array $node, string $key_id, #[\SensitiveParameter] string $secret, string $mode ): void {
		global $wpdb;
		$table    = $wpdb->prefix . 'svmp_sites';
		$now      = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$existing = $wpdb->get_row( $wpdb->prepare( "SELECT id, status FROM %i WHERE site_id = %s",$table, $site_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table.

		$row = array(
			'name'           => substr( sanitize_text_field( (string) ( $node['name'] ?? '' ) ), 0, 190 ),
			'url'            => esc_url_raw( $store_url ),
			'rest_base'      => esc_url_raw( self::sameHost( (string) ( $node['rest_base'] ?? '' ), $store_url ) ? (string) $node['rest_base'] : $rest_root ),
			'host'           => strtolower( (string) wp_parse_url( $store_url, PHP_URL_HOST ) ),
			'status'         => 'pending',
			'identity_state' => 'ok',
			'install_id'     => substr( sanitize_key( (string) ( $node['install_id'] ?? '' ) ), 0, 32 ),
			'home_url_hash'  => preg_match( '/^[0-9a-f]{64}$/', (string) ( $node['home_url_hash'] ?? '' ) ) ? (string) $node['home_url_hash'] : '',
			'key_id'         => $key_id,
			'secret_enc'     => $this->secrets->encrypt( $secret ),
			'key_created_at' => $now,
			'plugin_version' => substr( sanitize_text_field( (string) ( $node['plugin_version'] ?? '' ) ), 0, 20 ),
			'wp_version'     => substr( sanitize_text_field( (string) ( $node['wp_version'] ?? '' ) ), 0, 20 ),
			'wc_version'     => substr( sanitize_text_field( (string) ( $node['wc_version'] ?? '' ) ), 0, 20 ),
			'currency'       => substr( strtoupper( sanitize_key( (string) ( $node['currency'] ?? '' ) ) ), 0, 3 ),
			'weight_unit'    => substr( sanitize_key( (string) ( $node['weight_unit'] ?? '' ) ), 0, 8 ),
			'dimension_unit' => substr( sanitize_key( (string) ( $node['dimension_unit'] ?? '' ) ), 0, 8 ),
			'updated_at'     => $now,
		);

		if ( is_array( $existing ) ) {
			if ( 'new' === $mode || ( 'active' === $existing['status'] && 're_adopt' !== $mode ) ) {
				throw new SyncException( ErrorCode::IdentityConflict, 'Another site already uses this site ID.' );
			}
			Formats::update( $table, $row, array( 'site_id' => $site_id ) );
			return;
		}

		$row['site_id']    = $site_id;
		$row['created_at'] = $now;
		Formats::insert( $table, $row );
	}

	/**
	 * Whether a URL is on the same host as the store (a store cannot point the Hub elsewhere).
	 *
	 * @param string $url       Candidate.
	 * @param string $store_url Store address.
	 */
	private static function sameHost( string $url, string $store_url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return '' !== $host && strtolower( (string) wp_parse_url( $store_url, PHP_URL_HOST ) ) === $host;
	}

	/**
	 * Strict base64 to 32 raw bytes.
	 *
	 * @param string $value Base64 text.
	 * @throws SyncException With E3101 when invalid.
	 */
	private static function b64( string $value ): string {
		$raw = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Protocol encoding.
		if ( false === $raw || 32 !== strlen( $raw ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'The store sent a malformed pairing response.' );
		}
		return $raw;
	}
}
