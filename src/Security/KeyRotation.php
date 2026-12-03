<?php
/**
 * Key rotation from either side (canonical spec §9.1 step 6, api-specification §5.8 and §6.4).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Registry\SiteRegistry;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * A fresh X25519 exchange, carried in a request and response signed with the current key. Both sides
 * switch to the new key at once and accept the old one for 600 seconds.
 */
final class KeyRotation {

	public const ROUTE_NODE = '/svmp/v1/node/rotate-key';
	public const ROUTE_HUB  = '/svmp/v1/hub/rotate-key';

	/** Message of the `409 svmp_rotation_in_progress` failure. */
	private const IN_PROGRESS = 'A key rotation finished less than 10 minutes ago. Try again later.';

	/**
	 * Constructor.
	 *
	 * @param SiteRegistry    $sites       Hub key storage.
	 * @param NodeCredentials $credentials Node key storage.
	 * @param RoleManager     $roles       Own identity.
	 * @param SignedClient    $client      Signed transport.
	 * @param Ulid            $ulid        IDs.
	 * @param Logger          $logger      Audit.
	 */
	public function __construct(
		private readonly SiteRegistry $sites,
		private readonly NodeCredentials $credentials,
		private readonly RoleManager $roles,
		private readonly SignedClient $client,
		private readonly Ulid $ulid,
		private readonly Logger $logger
	) {
	}

	/**
	 * Hub admin rotates a store's key.
	 *
	 * @param string $site_id Store.
	 * @return string The new key ID.
	 * @throws SyncException On failure (E1006 / 409 when a rotation finished within 10 minutes); the current key stays in use.
	 */
	public function rotateFromHub( string $site_id ): string {
		if ( $this->sites->rotationInProgress( $site_id ) ) {
			throw new SyncException( ErrorCode::InProgress, self::IN_PROGRESS, array( 'reason' => 'rotation_in_progress' ) );
		}
		$this->sites->require( $site_id );
		$current    = $this->sites->currentKey( $site_id );
		$rotation   = $this->ulid->prefixed( 'rot' );
		$new_key_id = $this->ulid->prefixed( 'k' );
		$keys       = PairingCrypto::keyPair();
		$hub_nonce  = random_bytes( 32 );

		$response = $this->client->send(
			$current,
			$site_id,
			'POST',
			$this->sites->restBase( $site_id ),
			self::ROUTE_NODE,
			array(),
			array(
				'rotation_id'    => $rotation,
				'new_key_id'     => $new_key_id,
				'hub_public_key' => self::b64( $keys['public'] ),
				'hub_nonce'      => self::b64( $hub_nonce ),
			),
			15
		);
		if ( ! $response->ok() ) {
			throw new SyncException( ErrorCode::fromAny( (string) $response->svmpCode() ) ?? ErrorCode::ConnectionError, 'The store did not accept the new key.', array( 'http_status' => $response->status ) );
		}

		$body = $response->json();
		if ( ( $body['rotation_id'] ?? '' ) !== $rotation ) {
			throw new SyncException( ErrorCode::BadSignature, 'Unexpected rotation response.' );
		}
		$node_public = PairingCrypto::decode32( (string) ( $body['node_public_key'] ?? '' ) );
		$node_nonce  = PairingCrypto::decode32( (string) ( $body['node_nonce'] ?? '' ) );

		$hub_site = $this->roles->siteId();
		$t        = PairingCrypto::rotationTranscript( $rotation, 'hub', $hub_site, $site_id, $new_key_id, $keys['public'], $hub_nonce, $node_public, $node_nonce );
		$secret   = PairingCrypto::deriveSecret( $keys['private'], $node_public, $hub_nonce, $node_nonce, $hub_site, $site_id, $new_key_id, $t );

		$this->sites->rotateKey( $site_id, $new_key_id, $secret );
		$this->finished( $site_id, $new_key_id, 'hub', $rotation );
		return $new_key_id;
	}

	/**
	 * Node side of a Hub-initiated rotation (`POST /node/rotate-key`).
	 *
	 * @param array<string, mixed> $request Request body.
	 * @param PeerKey              $current Key that authenticated the request.
	 * @return array<string, string> Response body.
	 * @throws SyncException On failure.
	 */
	public function answerOnNode( array $request, PeerKey $current ): array {
		if ( $this->credentials->rotationInProgress() ) {
			throw new SyncException( ErrorCode::InProgress, self::IN_PROGRESS, array( 'reason' => 'rotation_in_progress' ) );
		}
		$rotation   = self::id( $request, 'rotation_id', 'rot' );
		$new_key_id = self::id( $request, 'new_key_id', 'k' );
		$hub_public = PairingCrypto::decode32( (string) ( $request['hub_public_key'] ?? '' ) );
		$hub_nonce  = PairingCrypto::decode32( (string) ( $request['hub_nonce'] ?? '' ) );

		$keys       = PairingCrypto::keyPair();
		$node_nonce = random_bytes( 32 );
		$node_site  = $this->roles->siteId();
		$t          = PairingCrypto::rotationTranscript( $rotation, 'hub', $current->site_id, $node_site, $new_key_id, $hub_public, $hub_nonce, $keys['public'], $node_nonce );
		$secret     = PairingCrypto::deriveSecret( $keys['private'], $hub_public, $hub_nonce, $node_nonce, $current->site_id, $node_site, $new_key_id, $t );

		$this->credentials->rotate( $new_key_id, $secret );
		$this->finished( $node_site, $new_key_id, 'hub', $rotation );

		return array(
			'rotation_id'     => $rotation,
			'node_public_key' => self::b64( $keys['public'] ),
			'node_nonce'      => self::b64( $node_nonce ),
		);
	}

	/**
	 * Store admin rotates the key with its Hub.
	 *
	 * @return string The new key ID.
	 * @throws SyncException On failure (E1006 / 409 when a rotation finished within 10 minutes); the current key stays in use.
	 */
	public function rotateFromNode(): string {
		if ( $this->credentials->rotationInProgress() ) {
			throw new SyncException( ErrorCode::InProgress, self::IN_PROGRESS, array( 'reason' => 'rotation_in_progress' ) );
		}
		$current    = $this->credentials->currentKey();
		$hub        = $this->credentials->hub();
		$node_site  = $this->roles->siteId();
		$rotation   = $this->ulid->prefixed( 'rot' );
		$new_key_id = $this->ulid->prefixed( 'k' );
		$keys       = PairingCrypto::keyPair();
		$node_nonce = random_bytes( 32 );

		$response = $this->client->send(
			$current,
			$node_site,
			'POST',
			$this->credentials->hubRestBase(),
			self::ROUTE_HUB,
			array(),
			array(
				'rotation_id'     => $rotation,
				'new_key_id'      => $new_key_id,
				'node_public_key' => self::b64( $keys['public'] ),
				'node_nonce'      => self::b64( $node_nonce ),
			),
			15
		);
		if ( ! $response->ok() ) {
			throw new SyncException( ErrorCode::fromAny( (string) $response->svmpCode() ) ?? ErrorCode::ConnectionError, 'The Hub did not accept the new key.', array( 'http_status' => $response->status ) );
		}

		$body = $response->json();
		if ( ( $body['rotation_id'] ?? '' ) !== $rotation ) {
			throw new SyncException( ErrorCode::BadSignature, 'Unexpected rotation response.' );
		}
		$hub_public = PairingCrypto::decode32( (string) ( $body['hub_public_key'] ?? '' ) );
		$hub_nonce  = PairingCrypto::decode32( (string) ( $body['hub_nonce'] ?? '' ) );

		$t      = PairingCrypto::rotationTranscript( $rotation, 'node', $current->site_id, $node_site, $new_key_id, $hub_public, $hub_nonce, $keys['public'], $node_nonce );
		$secret = PairingCrypto::deriveSecret( $keys['private'], $hub_public, $hub_nonce, $node_nonce, $current->site_id, $node_site, $new_key_id, $t );

		$this->credentials->rotate( $new_key_id, $secret );
		$this->finished( $node_site, $new_key_id, 'node', $rotation );
		return $new_key_id;
	}

	/**
	 * Hub side of a Node-initiated rotation (`POST /hub/rotate-key`).
	 *
	 * @param array<string, mixed> $request Request body.
	 * @param PeerKey              $current Key that authenticated the request (site_id = the store).
	 * @return array<string, string> Response body.
	 * @throws SyncException On failure.
	 */
	public function answerOnHub( array $request, PeerKey $current ): array {
		$site_id = $current->site_id;
		if ( $this->sites->rotationInProgress( $site_id ) ) {
			throw new SyncException( ErrorCode::InProgress, self::IN_PROGRESS, array( 'reason' => 'rotation_in_progress' ) );
		}
		$rotation    = self::id( $request, 'rotation_id', 'rot' );
		$new_key_id  = self::id( $request, 'new_key_id', 'k' );
		$node_public = PairingCrypto::decode32( (string) ( $request['node_public_key'] ?? '' ) );
		$node_nonce  = PairingCrypto::decode32( (string) ( $request['node_nonce'] ?? '' ) );

		$keys      = PairingCrypto::keyPair();
		$hub_nonce = random_bytes( 32 );
		$hub_site  = $this->roles->siteId();
		$t         = PairingCrypto::rotationTranscript( $rotation, 'node', $hub_site, $site_id, $new_key_id, $keys['public'], $hub_nonce, $node_public, $node_nonce );
		$secret    = PairingCrypto::deriveSecret( $keys['private'], $node_public, $hub_nonce, $node_nonce, $hub_site, $site_id, $new_key_id, $t );

		$this->sites->rotateKey( $site_id, $new_key_id, $secret );
		$this->finished( $site_id, $new_key_id, 'node', $rotation );

		return array(
			'rotation_id'    => $rotation,
			'hub_public_key' => self::b64( $keys['public'] ),
			'hub_nonce'      => self::b64( $hub_nonce ),
		);
	}

	/**
	 * Audit and announce a finished rotation.
	 *
	 * @param string $site_id    Store site ID.
	 * @param string $new_key_id New key ID.
	 * @param string $initiator  `hub` or `node`.
	 * @param string $rotation   Rotation ID.
	 */
	private function finished( string $site_id, string $new_key_id, string $initiator, string $rotation ): void {
		$this->logger->audit(
			'key.rotate',
			array(
				'key_id'      => $new_key_id,
				'initiator'   => $initiator,
				'rotation_id' => $rotation,
			),
			'site',
			$site_id
		);

		/**
		 * Fires after a key rotation. Never receives secrets.
		 *
		 * @param string $site_id    Store site ID.
		 * @param string $new_key_id New key ID.
		 * @param string $initiator  `hub` or `node`.
		 */
		do_action( 'svmp_key_rotated', $site_id, $new_key_id, $initiator );
	}

	/**
	 * Validated prefixed ID from a request.
	 *
	 * @param array<string, mixed> $request Request body.
	 * @param string               $field   Field name.
	 * @param string               $prefix  ID prefix.
	 * @throws SyncException With E3101.
	 */
	private static function id( array $request, string $field, string $prefix ): string {
		$value = (string) ( $request[ $field ] ?? '' );
		if ( ! Ulid::isValid( $value, $prefix ) ) {
			throw new SyncException( ErrorCode::InvalidField, sprintf( 'Invalid %s.', $field ) );
		}
		return $value;
	}

	/**
	 * Base64 encode.
	 *
	 * @param string $raw Raw bytes.
	 */
	private static function b64( string $raw ): string {
		return base64_encode( $raw ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
	}
}
