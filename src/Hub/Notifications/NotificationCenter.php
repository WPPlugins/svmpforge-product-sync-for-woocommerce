<?php
/**
 * Alerts by email and signed webhooks, plus the in-app list (canonical spec §13,
 * api-specification §7.15, §11).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Notifications;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Deactivator;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Logging\AuditLogger;
use Svmpforge\ProductSync\Security\Secrets;
use Svmpforge\ProductSync\Transport\UrlPolicy;

/**
 * - Throttle: one message per event type per site per hour.
 * - Alerts carry counts and names only: never secrets, field values, descriptions or customer data.
 * - Each channel delivery is an Action Scheduler action with 3 attempts (1, 5, 15 minutes); after
 *   20 consecutive failures a channel is marked `failing` (never silently disabled).
 * - Every delivery is recorded in the audit log under the `notification` category.
 */
final class NotificationCenter {

	public const SEND_HOOK = 'svmp_send_notification';

	public const DIGEST_HOOK = 'svmp_daily_digest';

	public const OPTION_CHANNELS = 'svmp_notification_channels';

	public const OPTION_INBOX = 'svmp_notifications';

	public const INBOX_SIZE = 200;

	public const TYPES = array(
		'alert.site_offline'          => 'critical',
		'alert.site_recovered'        => 'info',
		'alert.needs_admin_increased' => 'warning',
		'alert.key_revoked'           => 'critical',
		'alert.identity_mismatch'     => 'critical',
		'alert.conflict_created'      => 'warning',
		'alert.reconcile_drift'       => 'warning',
		'digest.daily'                => 'info',
	);

	public const CHANNEL_TYPES = array( 'email', 'slack', 'teams', 'webhook' );

	private const SEVERITY = array(
		'info'     => 0,
		'warning'  => 1,
		'critical' => 2,
	);

	private const RETRY_MINUTES = array( 1, 5, 15 );

	/**
	 * Constructor.
	 *
	 * @param Secrets          $secrets Encrypts channel URLs and signing secrets.
	 * @param Clock            $clock   Time.
	 * @param Ulid             $ulid    IDs.
	 * @param AuditLogger|null $audit   Audit log.
	 */
	public function __construct(
		private readonly Secrets $secrets,
		private readonly Clock $clock,
		private readonly Ulid $ulid,
		private readonly ?AuditLogger $audit = null
	) {
	}

	/**
	 * Raise an alert.
	 *
	 * @param string               $type    Event type (TYPES).
	 * @param string               $site    Site ID ('' for the network).
	 * @param string               $summary One line for people.
	 * @param array<string, int>   $counts  Counts.
	 * @param array<string, mixed> $site_info `name` of the site, if known.
	 * @return string|null Notification ID, or null when throttled or unknown.
	 */
	public function raise( string $type, string $site, string $summary, array $counts = array(), array $site_info = array() ): ?string {
		/**
		 * Notification event types and severities (api-specification §11.1).
		 *
		 * @param array $types Type => severity.
		 */
		$types = (array) apply_filters( 'svmp_notification_events', self::TYPES );
		if ( ! isset( $types[ $type ] ) ) {
			return null;
		}
		$throttle = 'svmp_ntf_' . md5( $type . '|' . $site );
		if ( false !== get_transient( $throttle ) ) {
			return null;
		}
		set_transient( $throttle, 1, HOUR_IN_SECONDS );

		$id           = $this->ulid->prefixed( 'ntf' );
		$notification = array(
			'id'          => $id,
			'type'        => $type,
			'occurred_at' => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
			'severity'    => (string) $types[ $type ],
			'network'     => wp_strip_all_tags( (string) get_bloginfo( 'name' ) ),
			'site'        => '' === $site ? null : array(
				'site_id' => $site,
				'name'    => wp_strip_all_tags( (string) ( $site_info['name'] ?? '' ) ),
			),
			'summary'     => wp_strip_all_tags( $summary ),
			'counts'      => array_map( 'intval', $counts ),
			'link'        => admin_url( 'admin.php?page=wc-admin&path=/product-sync' . ( '' === $site ? '' : '/sites/' . $site ) ),
			'read'        => false,
		);

		$inbox = (array) get_option( self::OPTION_INBOX, array() );
		array_unshift( $inbox, $notification );
		update_option( self::OPTION_INBOX, array_slice( $inbox, 0, self::INBOX_SIZE ), false );

		foreach ( $this->channels() as $channel ) {
			if ( ! $channel['enabled'] || ( array() !== $channel['events'] && ! in_array( $type, $channel['events'], true ) ) ) {
				continue;
			}
			if ( self::SEVERITY[ $notification['severity'] ] < self::SEVERITY[ $channel['min_severity'] ] ) {
				continue;
			}
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::SEND_HOOK, array( $id, (string) $channel['id'], 1 ), Deactivator::GROUP );
			}
		}
		/**
		 * Fires when an alert is raised (before channel delivery).
		 *
		 * @param array $notification Payload (api-specification §11.2).
		 */
		do_action( 'svmp_notification_raised', $notification );
		return $id;
	}

	/**
	 * Deliver one notification to one channel (Action Scheduler handler).
	 *
	 * @param string $notification_id Notification.
	 * @param string $channel_id      Channel.
	 * @param int    $attempt         Attempt number (1–3).
	 * @return bool Whether it was delivered.
	 */
	public function send( string $notification_id, string $channel_id, int $attempt = 1 ): bool {
		$notification = $this->find( $notification_id );
		$channel      = $this->channel( $channel_id );
		if ( null === $notification || null === $channel ) {
			return false;
		}
		unset( $notification['read'] );
		$ok = $this->deliver( $channel, $notification );

		$this->audit?->record(
			'notification.sent',
			array(
				'notification_id' => $notification_id,
				'type'            => $notification['type'],
				'channel_type'    => $channel['type'],
				'attempt'         => $attempt,
				'result'          => $ok ? 'delivered' : 'failed',
			),
			'notification',
			'notification_channel',
			$channel_id
		);
		$this->recordResult( $channel_id, $ok );
		if ( ! $ok && $attempt < count( self::RETRY_MINUTES ) + 1 && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + 60 * self::RETRY_MINUTES[ $attempt - 1 ], self::SEND_HOOK, array( $notification_id, $channel_id, $attempt + 1 ), Deactivator::GROUP );
		}
		return $ok;
	}

	/**
	 * Send to a channel now (the "Test" button), bypassing throttling.
	 *
	 * @param string $channel_id Channel.
	 */
	public function test( string $channel_id ): bool {
		$channel = $this->channel( $channel_id );
		if ( null === $channel ) {
			return false;
		}
		return $this->deliver(
			$channel,
			array(
				'id'          => $this->ulid->prefixed( 'ntf' ),
				'type'        => 'test',
				'occurred_at' => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
				'severity'    => 'info',
				'network'     => wp_strip_all_tags( (string) get_bloginfo( 'name' ) ),
				'site'        => null,
				'summary'     => 'Test notification from Svmpforge Product Sync.',
				'counts'      => array(),
				'link'        => admin_url( 'admin.php?page=wc-admin&path=/product-sync' ),
			)
		);
	}

	/**
	 * In-app notifications, newest first.
	 *
	 * @param bool $unread_only Only unread.
	 * @return list<array<string, mixed>>
	 */
	public function inbox( bool $unread_only = false ): array {
		$items = array_values( (array) get_option( self::OPTION_INBOX, array() ) );
		return $unread_only ? array_values( array_filter( $items, static fn ( $n ): bool => empty( $n['read'] ) ) ) : $items;
	}

	/**
	 * Mark one (or every) notification read.
	 *
	 * @param string|null $id Notification, null for all.
	 * @return int Marked.
	 */
	public function markRead( ?string $id ): int {
		$items = (array) get_option( self::OPTION_INBOX, array() );
		$n     = 0;
		foreach ( $items as $i => $item ) {
			if ( ( null === $id || $item['id'] === $id ) && empty( $item['read'] ) ) {
				$items[ $i ]['read'] = true;
				++$n;
			}
		}
		update_option( self::OPTION_INBOX, $items, false );
		return $n;
	}

	/**
	 * Channels with secrets masked (for GET).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function publicChannels(): array {
		return array_map(
			static function ( array $c ): array {
				unset( $c['secret_enc'], $c['url_enc'] );
				$c['config'] = 'email' === $c['type'] ? array( 'recipients' => $c['recipients'] ) : array( 'url' => '••••' . $c['url_hint'] );
				unset( $c['recipients'], $c['url_hint'] );
				return $c;
			},
			$this->channels()
		);
	}

	/**
	 * Create or replace a channel.
	 *
	 * @param array<string, mixed> $input `type`, `name`, `enabled`, `events`, `min_severity`, `config` {recipients}|{url, secret}.
	 * @param string|null          $id    Existing channel to replace (secrets kept when not given).
	 * @return array<string, mixed> The stored channel (masked).
	 * @throws \InvalidArgumentException For invalid input.
	 */
	public function saveChannel( array $input, ?string $id = null ): array {
		$old  = null === $id ? null : $this->channel( $id );
		$type = (string) ( $input['type'] ?? $old['type'] ?? '' );
		if ( ! in_array( $type, self::CHANNEL_TYPES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown channel type.' );
		}
		$config  = (array) ( $input['config'] ?? array() );
		$channel = array(
			'id'           => $old['id'] ?? $this->ulid->prefixed( 'nch' ),
			'type'         => $type,
			'name'         => sanitize_text_field( (string) ( $input['name'] ?? $old['name'] ?? ucfirst( $type ) ) ),
			'enabled'      => (bool) ( $input['enabled'] ?? $old['enabled'] ?? true ),
			'events'       => array_values( array_intersect( array_map( 'strval', (array) ( $input['events'] ?? $old['events'] ?? array() ) ), array_keys( self::TYPES ) ) ),
			'min_severity' => isset( self::SEVERITY[ (string) ( $input['min_severity'] ?? '' ) ] ) ? (string) $input['min_severity'] : (string) ( $old['min_severity'] ?? 'warning' ),
			'status'       => (string) ( $old['status'] ?? 'ok' ),
			'failures'     => (int) ( $old['failures'] ?? 0 ),
			'recipients'   => array(),
			'url_enc'      => (string) ( $old['url_enc'] ?? '' ),
			'url_hint'     => (string) ( $old['url_hint'] ?? '' ),
			'secret_enc'   => (string) ( $old['secret_enc'] ?? '' ),
		);
		if ( 'email' === $type ) {
			$recipients = array_values( array_filter( array_map( 'sanitize_email', (array) ( $config['recipients'] ?? $old['recipients'] ?? array() ) ), 'is_email' ) );
			if ( array() === $recipients ) {
				throw new \InvalidArgumentException( 'An email channel needs at least one valid recipient.' );
			}
			$channel['recipients'] = array_slice( $recipients, 0, 20 );
		} else {
			if ( isset( $config['url'] ) ) {
				$url = esc_url_raw( (string) $config['url'], array( 'https' ) );
				try {
					( new UrlPolicy( false, false ) )->inspect( $url );
				} catch ( SyncException ) {
					throw new \InvalidArgumentException( 'The webhook URL must be a public https URL.' );
				}
				$channel['url_enc']  = $this->secrets->encrypt( $url );
				$channel['url_hint'] = substr( $url, -4 );
			}
			if ( '' === $channel['url_enc'] ) {
				throw new \InvalidArgumentException( 'A webhook channel needs a URL.' );
			}
			if ( 'webhook' === $type ) {
				$secret                = (string) ( $config['secret'] ?? '' );
				$channel['secret_enc'] = '' !== $secret ? $this->secrets->encrypt( $secret ) : ( '' !== $channel['secret_enc'] ? $channel['secret_enc'] : $this->secrets->encrypt( 'whsec_' . bin2hex( random_bytes( 24 ) ) ) );
			}
		}

		$all = array_values( array_filter( $this->channels(), static fn ( array $c ): bool => $c['id'] !== $channel['id'] ) );
		if ( count( $all ) >= 20 ) {
			throw new \InvalidArgumentException( 'At most 20 channels.' );
		}
		$all[] = $channel;
		update_option( self::OPTION_CHANNELS, $all, false );
		$this->audit?->record( null === $old ? 'notification.channel_create' : 'notification.channel_update', array( 'channel_type' => $type ), 'notification', 'notification_channel', (string) $channel['id'] );
		foreach ( $this->publicChannels() as $c ) {
			if ( $c['id'] === $channel['id'] ) {
				return $c;
			}
		}
		return array();
	}

	/**
	 * Delete a channel.
	 *
	 * @param string $id Channel.
	 * @return bool Whether it existed.
	 */
	public function deleteChannel( string $id ): bool {
		$all  = $this->channels();
		$kept = array_values( array_filter( $all, static fn ( array $c ): bool => $c['id'] !== $id ) );
		update_option( self::OPTION_CHANNELS, $kept, false );
		if ( count( $kept ) !== count( $all ) ) {
			$this->audit?->record( 'notification.channel_delete', array(), 'notification', 'notification_channel', $id );
			return true;
		}
		return false;
	}

	/**
	 * Signature header value of a generic webhook (api-specification §11.3).
	 *
	 * @param string $secret    Signing secret.
	 * @param string $id        Notification ID.
	 * @param int    $timestamp Unix time.
	 * @param string $body      Raw body.
	 */
	public static function signature( #[\SensitiveParameter] string $secret, string $id, int $timestamp, string $body ): string {
		return 'v1=' . hash_hmac( 'sha256', $id . '.' . $timestamp . '.' . $body, $secret );
	}

	/**
	 * Send to one channel.
	 *
	 * @param array<string, mixed> $channel      Channel (stored form).
	 * @param array<string, mixed> $notification Payload.
	 */
	private function deliver( array $channel, array $notification ): bool {
		if ( 'email' === $channel['type'] ) {
			$subject = sprintf( '[%s] %s', (string) $notification['network'], (string) $notification['summary'] );
			$body    = (string) $notification['summary'] . "\n\n" . (string) $notification['link'];
			foreach ( (array) $notification['counts'] as $label => $count ) {
				$body .= "\n" . $label . ': ' . (int) $count;
			}
			return (bool) wp_mail( (array) $channel['recipients'], $subject, $body );
		}

		$url = $this->secrets->decrypt( (string) $channel['url_enc'] );
		if ( '' === $url ) {
			return false;
		}
		try {
			$checked = ( new UrlPolicy( false, false ) )->inspect( $url );
		} catch ( SyncException ) {
			return false;
		}
		$headers = array( 'Content-Type' => 'application/json' );
		if ( 'webhook' === $channel['type'] ) {
			$body                                = (string) wp_json_encode( $notification, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
			$timestamp                           = $this->clock->now()->getTimestamp();
			$headers['X-Svmp-Webhook-Id']        = (string) $notification['id'];
			$headers['X-Svmp-Webhook-Timestamp'] = (string) $timestamp;
			$headers['X-Svmp-Webhook-Signature'] = self::signature( $this->secrets->decrypt( (string) $channel['secret_enc'] ), (string) $notification['id'], $timestamp, $body );
		} else {
			// Slack and Teams incoming webhooks take a plain text message.
			$body = (string) wp_json_encode( array( 'text' => (string) $notification['summary'] . ' ' . (string) $notification['link'] ) );
		}
		$pin = UrlPolicy::pinCurl( $checked['host'], $url, $checked['ips'] );
		add_action( 'http_api_curl', $pin );
		try {
			$response = wp_safe_remote_post(
				$url,
				array(
					'timeout'     => 5,
					'redirection' => 0,
					'headers'     => $headers,
					'body'        => $body,
				)
			);
		} finally {
			remove_action( 'http_api_curl', $pin );
		}
		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		return $code >= 200 && $code < 300;
	}

	/**
	 * Track consecutive failures; 20 marks a channel `failing` (and says so in-app).
	 *
	 * @param string $id Channel.
	 * @param bool   $ok Delivered.
	 */
	private function recordResult( string $id, bool $ok ): void {
		$all = $this->channels();
		foreach ( $all as $i => $c ) {
			if ( $c['id'] !== $id ) {
				continue;
			}
			$was                   = (string) $c['status'];
			$all[ $i ]['failures'] = $ok ? 0 : (int) $c['failures'] + 1;
			$all[ $i ]['status']   = $ok ? 'ok' : ( $all[ $i ]['failures'] >= 20 ? 'failing' : $was );
			update_option( self::OPTION_CHANNELS, $all, false );
			if ( 'failing' === $all[ $i ]['status'] && 'failing' !== $was ) {
				$inbox = (array) get_option( self::OPTION_INBOX, array() );
				array_unshift(
					$inbox,
					array(
						'id'          => $this->ulid->prefixed( 'ntf' ),
						'type'        => 'channel.failing',
						'occurred_at' => $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' ),
						'severity'    => 'warning',
						'site'        => null,
						'summary'     => sprintf( 'The notification channel "%s" failed 20 times in a row.', (string) $c['name'] ),
						'counts'      => array(),
						'read'        => false,
					)
				);
				update_option( self::OPTION_INBOX, array_slice( $inbox, 0, self::INBOX_SIZE ), false );
			}
			return;
		}
	}

	/**
	 * Stored channels.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function channels(): array {
		return array_values( array_filter( (array) get_option( self::OPTION_CHANNELS, array() ), 'is_array' ) );
	}

	/**
	 * One stored channel.
	 *
	 * @param string $id Channel.
	 * @return array<string, mixed>|null
	 */
	private function channel( string $id ): ?array {
		foreach ( $this->channels() as $c ) {
			if ( $c['id'] === $id ) {
				return $c;
			}
		}
		return null;
	}

	/**
	 * One stored notification.
	 *
	 * @param string $id Notification.
	 * @return array<string, mixed>|null
	 */
	private function find( string $id ): ?array {
		foreach ( $this->inbox() as $n ) {
			if ( $n['id'] === $id ) {
				return $n;
			}
		}
		return null;
	}
}
