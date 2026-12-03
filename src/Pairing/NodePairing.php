<?php
/**
 * Node side of pairing (canonical spec §9.1, api-specification §5.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Pairing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Logging\Logger;
use Svmpforge\ProductSync\Roles\Role;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Security\PairingCrypto;
use Svmpforge\ProductSync\Security\PeerKey;
use Svmpforge\ProductSync\Security\Secrets;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Issues one-time codes, answers the Hub's pairing request and confirms the result.
 */
final class NodePairing {

	/** Code lifetime (spec §9.1). */
	public const CODE_TTL = 900;

	/** Failed MAC attempts allowed per code. */
	public const MAX_ATTEMPTS = 5;

	/** Pending secrets are discarded after this many seconds without confirmation. */
	public const PENDING_TTL = 600;

	/**
	 * Constructor.
	 *
	 * @param PairingStore    $store       `svmp_pairing` rows.
	 * @param Secrets         $secrets     Encryption.
	 * @param RoleManager     $roles       Own identity.
	 * @param NodeCredentials $credentials Hub connection.
	 * @param Clock           $clock       Time.
	 * @param Ulid            $ulid        IDs.
	 * @param Logger          $logger      Audit and log.
	 */
	public function __construct(
		private readonly PairingStore $store,
		private readonly Secrets $secrets,
		private readonly RoleManager $roles,
		private readonly NodeCredentials $credentials,
		private readonly Clock $clock,
		private readonly Ulid $ulid,
		private readonly Logger $logger
	) {
	}

	/**
	 * Create a one-time code. Any earlier active code is cancelled.
	 *
	 * @param string $mode              `new` or `re_adopt`.
	 * @param string $expected_hub_host Optional host the Hub must use.
	 * @param int    $user_id           Admin creating the code.
	 * @return array{code: string, expires_at: string} The code is shown once and never stored.
	 * @throws SyncException When the mode is invalid or the store is already paired.
	 */
	public function createCode( string $mode, string $expected_hub_host, int $user_id ): array {
		if ( ! in_array( $mode, array( 'new', 're_adopt' ), true ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Unknown pairing mode.' );
		}
		if ( 'new' === $mode && $this->credentials->isPaired() ) {
			throw new SyncException( ErrorCode::IdentityConflict, 'This store is already paired. Disconnect it first, or create a re-adoption code.' );
		}

		$this->store->cancelActive();

		$code    = PairingCrypto::generateCode();
		$keys    = PairingCrypto::keyPair();
		$now     = $this->clock->now();
		$expires = $now->modify( '+' . self::CODE_TTL . ' seconds' );

		$this->store->insert(
			array(
				'code_hash'         => bin2hex( PairingCrypto::codeKey( $code['bytes'] ) ),
				'mode'              => $mode,
				'eph_public'        => base64_encode( $keys['public'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Key encoding.
				'eph_private_enc'   => $this->secrets->encrypt( $keys['private'] ),
				'expected_hub_host' => strtolower( $expected_hub_host ),
				'status'            => 'active',
				'created_by'        => $user_id,
				'created_at'        => $now->format( 'Y-m-d H:i:s' ),
				'expires_at'        => $expires->format( 'Y-m-d H:i:s' ),
			)
		);

		$this->logger->audit(
			'pairing.code_created',
			array(
				'mode'       => $mode,
				'expires_at' => $expires->format( DATE_ATOM ),
			)
		);

		return array(
			'code'       => $code['code'],
			'expires_at' => $expires->format( DATE_ATOM ),
		);
	}

	/**
	 * Answer `POST /node/pair`.
	 *
	 * @param array<string, mixed> $request   Validated request body.
	 * @param string               $node_host This store's host.
	 * @return array<string, mixed> Response body.
	 * @throws SyncException On any failure.
	 */
	public function handlePairRequest( array $request, string $node_host ): array {
		$row = $this->store->findActive( $this->clock->now()->format( 'Y-m-d H:i:s' ) );
		if ( null === $row || (int) $row['attempts'] >= self::MAX_ATTEMPTS ) {
			throw new SyncException( ErrorCode::KeyRevoked, 'No valid connection code. Create a new one on this store.', array( 'reason' => 'code_expired' ) );
		}

		$mode = (string) $request['mode'];
		if ( $mode !== $row['mode'] ) {
			throw new SyncException( ErrorCode::InvalidField, 'The pairing mode does not match the code.' );
		}

		$hub      = (array) $request['hub'];
		$hub_host = strtolower( (string) wp_parse_url( (string) $hub['url'], PHP_URL_HOST ) );
		if ( '' !== $row['expected_hub_host'] && $row['expected_hub_host'] !== $hub_host ) {
			throw new SyncException( ErrorCode::IdentityMismatch, 'This code is reserved for another Hub.' );
		}
		if ( 'new' === $mode && $this->credentials->isPaired() ) {
			throw new SyncException( ErrorCode::IdentityConflict, 'This store is already paired.' );
		}

		$hub_public = self::b64( (string) $request['hub_public_key'] );
		$hub_nonce  = self::b64( (string) $request['hub_nonce'] );
		$hub_mac    = self::b64( (string) $request['hub_mac'] );

		$assigned_site = 'new' === $mode ? (string) $request['site_id'] : '';
		$final_site    = 'new' === $mode ? $assigned_site : $this->roles->siteId();
		if ( ! Ulid::isValidSiteId( $final_site ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Invalid site ID.' );
		}

		$t1 = PairingCrypto::transcript1(
			array(
				'pair_id'        => (string) $request['pair_id'],
				'mode'           => $mode,
				'hub_site_id'    => (string) $hub['site_id'],
				'node_site_id'   => $assigned_site,
				'hub_host'       => $hub_host,
				'node_host'      => $node_host,
				'hub_public_key' => $hub_public,
				'hub_nonce'      => $hub_nonce,
			)
		);

		$code_key = hex2bin( (string) $row['code_hash'] );
		if ( false === $code_key || ! PairingCrypto::verifyMac( $code_key, $t1, $hub_mac ) ) {
			$this->store->incrementAttempts( (int) $row['id'] );
			throw new SyncException( ErrorCode::BadSignature, 'Pairing verification failed.' );
		}

		$node_private = $this->secrets->decrypt( (string) $row['eph_private_enc'] );
		$node_public  = self::b64( (string) $row['eph_public'] );
		$node_nonce   = random_bytes( 32 );
		$t2           = PairingCrypto::transcript2( $t1, $final_site, $node_public, $node_nonce );
		$secret       = PairingCrypto::deriveSecret( $node_private, $hub_public, $hub_nonce, $node_nonce, (string) $hub['site_id'], $final_site, (string) $request['key_id'], $t2 );

		$this->store->markPending(
			(int) $row['id'],
			(string) $request['pair_id'],
			$this->secrets->encrypt(
				(string) wp_json_encode(
					array(
						'secret'      => base64_encode( $secret ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Key encoding.
						'site_id'     => $final_site,
						'hub_site_id' => (string) $hub['site_id'],
						'hub_url'     => (string) $hub['url'],
						'rest_base'   => (string) $hub['rest_base'],
						'expires'     => $this->clock->now()->getTimestamp() + self::PENDING_TTL,
					)
				)
			),
			(string) $request['key_id']
		);

		$this->logger->audit(
			'pairing.pending',
			array(
				'pair_id'     => (string) $request['pair_id'],
				'hub_site_id' => (string) $hub['site_id'],
			)
		);

		/**
		 * Fires after the Node answered a valid pairing request; the confirmation call follows.
		 *
		 * @param string $pair_id Pairing ID.
		 */
		do_action( 'svmp_pairing_pending', (string) $request['pair_id'] );

		return array(
			'pair_id'         => (string) $request['pair_id'],
			'site_id'         => $final_site,
			'node_public_key' => base64_encode( $node_public ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
			'node_nonce'      => base64_encode( $node_nonce ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
			'node_mac'        => base64_encode( PairingCrypto::mac( $code_key, $t2 ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Protocol encoding.
			'node'            => NodeInfo::collect( $this->roles ),
		);
	}

	/**
	 * Describe the code or confirmation in play, for the admin screen. Never returns the code
	 * itself: only its hash is stored, so a code cannot be shown again after it was created.
	 *
	 * @return array{status: string, mode: string, expires_at: string}|null
	 */
	public function codeState(): ?array {
		$row = $this->store->current( $this->clock->now()->format( 'Y-m-d H:i:s' ) );
		if ( null === $row ) {
			return null;
		}
		return array(
			'status'     => (string) $row['status'],
			'mode'       => (string) $row['mode'],
			'expires_at' => ( new \DateTimeImmutable( (string) $row['expires_at'], new \DateTimeZone( 'UTC' ) ) )->format( DATE_ATOM ),
		);
	}

	/**
	 * Finish a pairing that waits for confirmation, right now.
	 *
	 * The scheduled `svmp_pairing_confirm` action normally does this within seconds. On hosts where
	 * background actions are slow or loopback requests are blocked, this runs from the admin's
	 * connection poll instead, so the pairing completes while they watch. Safe to call repeatedly:
	 * it does nothing when nothing is pending, and a short lock keeps polls from stacking attempts
	 * while one is under way.
	 *
	 * @param SignedClient $client Signed transport.
	 * @return bool Whether this call confirmed a pairing.
	 */
	public function confirmPendingNow( SignedClient $client ): bool {
		$row = $this->store->current( $this->clock->now()->format( 'Y-m-d H:i:s' ) );
		if ( null === $row || 'pending_confirm' !== (string) $row['status'] ) {
			return false;
		}
		if ( false !== get_transient( 'svmp_pairing_confirm_lock' ) ) {
			return false;
		}
		set_transient( 'svmp_pairing_confirm_lock', '1', 15 );
		try {
			$this->confirm( (string) $row['pair_id'], $client );
		} catch ( SyncException $e ) {
			// The scheduled action may have won the race, or the Hub is unreachable; the poll retries.
			$this->logger->info( 'Pairing confirmation from the connection screen did not finish: ' . $e->getMessage(), array( 'pair_id' => (string) $row['pair_id'] ), 'pairing' );
			return false;
		}
		delete_transient( 'svmp_pairing_confirm_lock' );
		return true;
	}

	/**
	 * Confirm a pending pairing with `POST /hub/pair/complete`, signed with the new secret.
	 *
	 * @param string       $pair_id Pairing ID.
	 * @param SignedClient $client  Signed transport.
	 * @throws SyncException When nothing is pending or the Hub refuses.
	 */
	public function confirm( string $pair_id, SignedClient $client ): void {
		$row = $this->store->findPending( $pair_id );
		if ( null === $row || '' === (string) $row['pending_secret_enc'] ) {
			throw new SyncException( ErrorCode::KeyRevoked, 'Nothing to confirm.' );
		}
		$pending = json_decode( $this->secrets->decrypt( (string) $row['pending_secret_enc'] ), true );
		if ( ! is_array( $pending ) || (int) $pending['expires'] < $this->clock->now()->getTimestamp() ) {
			$this->store->markStatus( (int) $row['id'], 'expired' );
			throw new SyncException( ErrorCode::KeyRevoked, 'The pairing expired before it was confirmed.' );
		}

		$secret = base64_decode( (string) $pending['secret'], true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Key encoding.
		if ( false === $secret ) {
			throw new SyncException( ErrorCode::KeyCheckFailed, 'Corrupt pending secret.' );
		}

		$key      = new PeerKey( (string) $pending['hub_site_id'], (string) $row['pending_key_id'], $secret );
		$response = $client->send(
			$key,
			(string) $pending['site_id'],
			'POST',
			(string) $pending['rest_base'],
			'/svmp/v1/hub/pair/complete',
			array(),
			array( 'pair_id' => $pair_id ),
			15
		);
		if ( ! $response->ok() ) {
			throw new SyncException( ErrorCode::fromAny( (string) $response->svmpCode() ) ?? ErrorCode::BadSignature, 'The Hub did not confirm the pairing.' );
		}

		$this->roles->setSiteId( (string) $pending['site_id'] );
		$this->credentials->store( (string) $pending['hub_site_id'], (string) $pending['hub_url'], (string) $pending['rest_base'], (string) $row['pending_key_id'], $secret );
		if ( ! $this->roles->role()->isNode() ) {
			$this->roles->setRole( $this->roles->role()->isHub() ? Role::HubNode : Role::Node );
		}
		$this->roles->recordFingerprint();
		$this->store->markStatus( (int) $row['id'], 'used' );

		$this->logger->audit(
			'pairing.confirmed',
			array(
				'pair_id'     => $pair_id,
				'hub_site_id' => (string) $pending['hub_site_id'],
			),
			'site',
			(string) $pending['site_id']
		);

		/** This action is documented in src/Pairing/HubPairing.php */
		do_action( 'svmp_site_paired', (string) $pending['site_id'], 'node' );
	}

	/**
	 * Disconnect this store from its Hub: the key is forgotten at once (no grace).
	 *
	 * Product copies become `detached` when the applier exists (Phase 6); for now the hook lets
	 * integrations react.
	 *
	 * @throws SyncException With E2004 when not paired.
	 */
	public function disconnect(): void {
		if ( ! $this->credentials->isPaired() ) {
			throw new SyncException( ErrorCode::UnknownSite, 'This store is not connected to a Hub.' );
		}
		$hub = $this->credentials->hub();
		$this->credentials->clear();
		$this->store->cancelActive();

		$role = $this->roles->role();
		if ( Role::HubNode === $role ) {
			$this->roles->setRole( Role::Hub );
		} elseif ( Role::Node === $role ) {
			$this->roles->setRole( Role::Unconfigured );
		}

		$this->logger->audit(
			'site.disconnect',
			array(
				'hub_site_id' => $hub['hub_site_id'],
				'initiator'   => 'node',
			),
			'site',
			$this->roles->siteId()
		);

		/**
		 * Fires after a store and its Hub were disconnected. Never receives secrets.
		 *
		 * @param string $site_id   Store site ID.
		 * @param string $initiator `hub` or `node`.
		 */
		do_action( 'svmp_site_disconnected', $this->roles->siteId(), 'node' );
	}

	/**
	 * Strict base64 decode to raw bytes.
	 *
	 * @param string $value Base64 text.
	 * @throws SyncException With E3101 when invalid.
	 */
	private static function b64( string $value ): string {
		$raw = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Protocol encoding.
		if ( false === $raw || 32 !== strlen( $raw ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Expected 32 bytes in base64.' );
		}
		return $raw;
	}
}
