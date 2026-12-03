<?php
/**
 * The Node's connection to its Hub (data-model.md: option `svmp_node_credentials`).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Roles\RoleManager;

/**
 * Stores the Hub identity and the encrypted shared secret, with a rotation grace key.
 */
final class NodeCredentials implements PeerKeyResolver {

	public const OPTION = 'svmp_node_credentials';

	/** Grace period for the previous key after rotation (spec §9.1). */
	public const ROTATION_GRACE = 600;

	/**
	 * Constructor.
	 *
	 * @param Secrets     $secrets Encryption.
	 * @param RoleManager $roles   Own identity.
	 */
	public function __construct( private readonly Secrets $secrets, private readonly RoleManager $roles ) {
	}

	/**
	 * Whether the Node is paired with a Hub.
	 */
	public function isPaired(): bool {
		$data = $this->data();
		return '' !== ( $data['hub_site_id'] ?? '' ) && '' !== ( $data['secret_enc'] ?? '' );
	}

	/**
	 * Hub identity for display and outbound calls (no secrets).
	 *
	 * @return array{hub_site_id: string, hub_url: string, rest_base: string, key_id: string, paired_at: string}
	 */
	public function hub(): array {
		$data = $this->data();
		return array(
			'hub_site_id' => (string) ( $data['hub_site_id'] ?? '' ),
			'hub_url'     => (string) ( $data['hub_url'] ?? '' ),
			'rest_base'   => (string) ( $data['rest_base'] ?? '' ),
			'key_id'      => (string) ( $data['key_id'] ?? '' ),
			'paired_at'   => (string) ( $data['paired_at'] ?? '' ),
		);
	}

	/**
	 * REST root of the Hub. Credentials saved without one use the Hub URL plus `wp-json/`.
	 */
	public function hubRestBase(): string {
		$hub = $this->hub();
		return SiteRegistry::resolveRestBase( $hub['rest_base'], $hub['hub_url'] );
	}

	/**
	 * Store a confirmed pairing.
	 *
	 * @param string $hub_site_id Hub site ID.
	 * @param string $hub_url     Hub URL.
	 * @param string $rest_base   Hub REST base URL.
	 * @param string $key_id      Key ID.
	 * @param string $secret      32 raw bytes.
	 */
	public function store( string $hub_site_id, string $hub_url, string $rest_base, string $key_id, #[\SensitiveParameter] string $secret ): void {
		$previous = $this->data();
		$data     = array(
			'hub_site_id' => $hub_site_id,
			'hub_url'     => esc_url_raw( $hub_url ),
			'rest_base'   => esc_url_raw( $rest_base ),
			'key_id'      => $key_id,
			'secret_enc'  => $this->secrets->encrypt( $secret ),
			'key_check'   => $this->secrets->keyCheckValue(),
			'paired_at'   => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( '' !== ( $previous['secret_enc'] ?? '' ) && ( $previous['hub_site_id'] ?? '' ) === $hub_site_id ) {
			$data['prev_key_id']     = (string) ( $previous['key_id'] ?? '' );
			$data['prev_secret_enc'] = (string) $previous['secret_enc'];
			$data['prev_expires_at'] = time() + self::ROTATION_GRACE;
		}
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Replace the key after a rotation; the old key stays valid for the grace period.
	 *
	 * @param string $key_id New key ID.
	 * @param string $secret 32 raw bytes.
	 */
	public function rotate( string $key_id, #[\SensitiveParameter] string $secret ): void {
		$data = $this->data();
		$hub  = $this->hub();
		$this->store( $hub['hub_site_id'], $hub['hub_url'], $hub['rest_base'], $key_id, $secret );
		$new               = $this->data();
		$new['paired_at']  = (string) ( $data['paired_at'] ?? $new['paired_at'] );
		$new['rotated_at'] = gmdate( 'Y-m-d H:i:s' );
		update_option( self::OPTION, $new, false );
	}

	/**
	 * Whether a rotation happened within the grace period (a new one must wait).
	 */
	public function rotationInProgress(): bool {
		return (int) ( $this->data()['prev_expires_at'] ?? 0 ) > time();
	}

	/**
	 * Forget the Hub (disconnect).
	 */
	public function clear(): void {
		delete_option( self::OPTION );
	}

	/**
	 * Resolve the key for a request coming from the Hub.
	 *
	 * Hub → Node requests carry the Node's own site ID in X-Svmp-Site.
	 *
	 * @param string $site_id X-Svmp-Site.
	 * @param string $key_id  X-Svmp-Key-Id.
	 * @throws SyncException On failure.
	 */
	public function resolve( string $site_id, string $key_id ): PeerKey {
		$data = $this->data();
		if ( '' === ( $data['secret_enc'] ?? '' ) || $site_id !== $this->roles->siteId() ) {
			throw new SyncException( ErrorCode::UnknownSite, 'This store is not paired with that site.' );
		}
		if ( ! $this->secrets->matchesKeyCheck( (string) ( $data['key_check'] ?? '' ) ) ) {
			throw new SyncException( ErrorCode::KeyCheckFailed, 'The encryption key changed. Re-pairing is required.' );
		}

		$hub = (string) $data['hub_site_id'];
		if ( hash_equals( (string) $data['key_id'], $key_id ) ) {
			return new PeerKey( $hub, $key_id, $this->secrets->decrypt( (string) $data['secret_enc'] ) );
		}
		if ( '' !== ( $data['prev_key_id'] ?? '' ) && hash_equals( (string) $data['prev_key_id'], $key_id ) && (int) ( $data['prev_expires_at'] ?? 0 ) > time() ) {
			return new PeerKey( $hub, $key_id, $this->secrets->decrypt( (string) $data['prev_secret_enc'] ) );
		}
		throw new SyncException( ErrorCode::KeyRevoked, 'Unknown or revoked key.' );
	}

	/**
	 * Current key for outbound calls to the Hub.
	 *
	 * @throws SyncException When not paired.
	 */
	public function currentKey(): PeerKey {
		$data = $this->data();
		if ( '' === ( $data['secret_enc'] ?? '' ) ) {
			throw new SyncException( ErrorCode::UnknownSite, 'This store is not paired.' );
		}
		return new PeerKey( (string) $data['hub_site_id'], (string) $data['key_id'], $this->secrets->decrypt( (string) $data['secret_enc'] ) );
	}

	/**
	 * Raw option data.
	 *
	 * @return array<string, mixed>
	 */
	private function data(): array {
		$data = get_option( self::OPTION, array() );
		return is_array( $data ) ? $data : array();
	}
}
