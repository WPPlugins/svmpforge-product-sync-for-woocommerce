<?php
/**
 * Node → Hub heartbeat (api-specification §7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Roles\RoleManager;
use Svmpforge\ProductSync\Security\NodeCredentials;
use Svmpforge\ProductSync\Transport\SignedClient;

/**
 * Sends `POST /hub/heartbeat` once a minute while paired.
 */
final class NodeHeartbeat {

	public const HOOK = 'svmp_node_heartbeat';

	public const INTERVAL = 60;

	/** Option: whether the last heartbeat reached the Hub, and when that was recorded. */
	public const CONTACT = 'svmp_hub_contact';

	/**
	 * Constructor.
	 *
	 * @param NodeCredentials $credentials Hub key.
	 * @param RoleManager     $roles       Own identity.
	 * @param SignedClient    $client      Signed transport.
	 */
	public function __construct(
		private readonly NodeCredentials $credentials,
		private readonly RoleManager $roles,
		private readonly SignedClient $client
	) {
	}

	/**
	 * Schedule the recurring action while paired; unschedule it otherwise.
	 */
	public function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		$scheduled = as_has_scheduled_action( self::HOOK, array(), Deactivator::GROUP );
		if ( $this->credentials->isPaired() && ! $scheduled ) {
			as_schedule_recurring_action( time() + self::INTERVAL, self::INTERVAL, self::HOOK, array(), Deactivator::GROUP, true );
		} elseif ( ! $this->credentials->isPaired() && $scheduled ) {
			as_unschedule_all_actions( self::HOOK, array(), Deactivator::GROUP );
		}
	}

	/**
	 * Send one heartbeat. Failures are left to the Hub's offline detection.
	 *
	 * @return bool Whether the Hub accepted it.
	 */
	public function send(): bool {
		if ( ! $this->credentials->isPaired() ) {
			return false;
		}
		try {
			$response = $this->client->send(
				$this->credentials->currentKey(),
				$this->roles->siteId(),
				'POST',
				$this->credentials->hubRestBase(),
				'/svmp/v1/hub/heartbeat',
				array(),
				array(
					'runner'         => RunnerHeartbeat::state()['mode'],
					'plugin_version' => defined( 'SVMP_VERSION' ) ? SVMP_VERSION : 'dev',
					'identity_state' => $this->roles->identityState(),
					'environment'    => Environment::facts(),
				),
				10
			);
		} catch ( SyncException $e ) {
			return self::record( false );
		}
		return self::record( $response->ok() );
	}

	/**
	 * Whether the Hub answered the last heartbeat (true until one was sent).
	 */
	public static function reachable(): bool {
		$last = get_option( self::CONTACT );
		return ! is_array( $last ) || ! empty( $last['ok'] );
	}

	/**
	 * Remember a heartbeat's outcome: when it changes, and every few minutes at most otherwise.
	 *
	 * @param bool $ok Whether the Hub accepted it.
	 */
	private static function record( bool $ok ): bool {
		$last = get_option( self::CONTACT );
		if ( ! is_array( $last ) || (bool) ( $last['ok'] ?? false ) !== $ok || time() - (int) ( $last['at'] ?? 0 ) > 300 ) {
			update_option(
				self::CONTACT,
				array(
					'ok' => $ok,
					'at' => time(),
				),
				false
			);
		}
		return $ok;
	}
}
