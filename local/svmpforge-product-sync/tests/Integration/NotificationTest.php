<?php
/**
 * Notifications: channels, signed webhooks, email, throttling and triggers (spec §13).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Tests\Integration;

use Svmpforge\ProductSync\Hub\Notifications\NotificationCenter;
use Svmpforge\ProductSync\Hub\Notifications\NotificationTriggers;
use WP_UnitTestCase;

final class NotificationTest extends WP_UnitTestCase {

	use PairedSites;

	private string $store;

	/** @var list<array{url: string, args: array}> */
	private array $posts = array();

	public function set_up(): void {
		parent::set_up();
		$this->setUpSites();
		$this->store = $this->pairSites();
		add_filter( 'pre_http_request', array( $this, 'capture' ), 5, 3 );
		delete_option( NotificationCenter::OPTION_CHANNELS );
		delete_option( NotificationCenter::OPTION_INBOX );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'capture' ), 5 );
		$this->tearDownSites();
		parent::tear_down();
	}

	public function capture( $pre, $args, $url ) {
		if ( ! str_starts_with( (string) $url, 'https://hooks.example.com/' ) ) {
			return $pre;
		}
		$this->posts[] = array(
			'url'  => (string) $url,
			'args' => (array) $args,
		);
		return array(
			'headers'  => array(),
			'body'     => 'ok',
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function center(): NotificationCenter {
		return $this->plugin->notifications;
	}

	public function test_channels_keep_secrets_write_only(): void {
		$r = $this->call(
			'POST',
			'/admin/notification-channels',
			array(
				'type'   => 'webhook',
				'name'   => 'Ops',
				'events' => array( 'alert.site_offline' ),
				'config' => array(
					'url'    => 'https://hooks.example.com/svmp/abcd',
					'secret' => 'whsec_test_secret',
				),
			)
		);
		$this->assertSame( 201, $r->get_status() );
		$this->assertSame( '••••abcd', $r->get_data()['config']['url'] );
		$listed = wp_json_encode( $this->call( 'GET', '/admin/notification-channels' )->get_data() );
		$this->assertStringNotContainsString( 'whsec_test_secret', $listed );
		$this->assertStringNotContainsString( 'hooks.example.com', $listed );
		$this->assertStringNotContainsString( 'whsec_test_secret', (string) wp_json_encode( get_option( NotificationCenter::OPTION_CHANNELS ) ), 'Stored encrypted.' );

		$this->assertSame( 400, $this->call( 'POST', '/admin/notification-channels', array( 'type' => 'webhook', 'config' => array( 'url' => 'http://insecure.example.com/' ) ) )->get_status() );
		$this->assertSame( 400, $this->call( 'POST', '/admin/notification-channels', array( 'type' => 'email', 'config' => array( 'recipients' => array( 'not-an-email' ) ) ) )->get_status() );

		$id = $r->get_data()['id'];
		$this->assertTrue( $this->call( 'POST', "/admin/notification-channels/$id/test" )->get_data()['delivered'] );
		$this->assertSame( 204, $this->call( 'DELETE', "/admin/notification-channels/$id" )->get_status() );
	}

	public function test_webhook_is_signed_and_alerts_are_throttled(): void {
		$channel = $this->center()->saveChannel(
			array(
				'type'         => 'webhook',
				'min_severity' => 'info',
				'config'       => array(
					'url'    => 'https://hooks.example.com/a',
					'secret' => 'whsec_test',
				),
			)
		);
		$id = $this->center()->raise( 'alert.site_offline', $this->store, 'Store is offline.', array( 'held_deliveries' => 4 ) );
		$this->assertNotNull( $id );
		$this->assertNull( $this->center()->raise( 'alert.site_offline', $this->store, 'Again.' ), 'One per type per site per hour.' );
		$this->assertNotNull( $this->center()->raise( 'alert.site_recovered', $this->store, 'Back.' ), 'Another type is not throttled.' );

		$this->assertTrue( $this->center()->send( $id, $channel['id'], 1 ) );
		$post    = end( $this->posts );
		$headers = $post['args']['headers'];
		$this->assertSame( NotificationCenter::signature( 'whsec_test', $id, (int) $headers['X-Svmp-Webhook-Timestamp'], (string) $post['args']['body'] ), $headers['X-Svmp-Webhook-Signature'] );
		$body = json_decode( (string) $post['args']['body'], true );
		$this->assertSame( array( 'alert.site_offline', 'critical', 4 ), array( $body['type'], $body['severity'], $body['counts']['held_deliveries'] ) );
		$this->assertArrayNotHasKey( 'read', $body );

		global $wpdb;
		$this->assertSame( '1', $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}svmp_audit_log WHERE category = 'notification' AND action = 'notification.sent'" ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( 2, $this->call( 'GET', '/admin/notifications' )->get_data()['unread'] );
		$this->assertSame( 2, $this->call( 'POST', '/admin/notifications/read-all' )->get_data()['marked'] );
	}

	public function test_email_channel(): void {
		reset_phpmailer_instance();
		$channel = $this->center()->saveChannel(
			array(
				'type'   => 'email',
				'config' => array( 'recipients' => array( 'ops@example.com' ) ),
			)
		);
		$id = $this->center()->raise( 'alert.key_revoked', $this->store, 'The key was revoked.' );
		$this->assertTrue( $this->center()->send( $id, $channel['id'] ) );
		$mail = tests_retrieve_phpmailer_instance()->get_sent();
		$this->assertSame( 'ops@example.com', $mail->to[0][0] );
		$this->assertStringContainsString( 'The key was revoked.', $mail->subject );
	}

	public function test_offline_alert_after_fifteen_minutes_and_recovery(): void {
		$triggers = new NotificationTriggers( $this->center(), $this->plugin->sites, $this->plugin->clock );
		$triggers->statusChanged( $this->store, 'active', 'offline' );
		$triggers->checkOffline();
		$this->assertSame( array(), $this->center()->inbox(), 'Not before 15 minutes.' );

		$since                          = get_option( NotificationTriggers::OFFLINE_OPTION );
		$since[ $this->store ]['at']   -= 901;
		update_option( NotificationTriggers::OFFLINE_OPTION, $since );
		$triggers->checkOffline();
		$triggers->checkOffline();
		$this->assertSame( array( 'alert.site_offline' ), array_column( $this->center()->inbox(), 'type' ), 'Once per outage.' );

		$triggers->statusChanged( $this->store, 'offline', 'active' );
		$this->assertSame( array( 'alert.site_recovered', 'alert.site_offline' ), array_column( $this->center()->inbox(), 'type' ) );
	}

	public function test_needs_admin_raises_an_alert(): void {
		do_action( 'svmp_delivery_needs_admin', array( 'site_id' => $this->store ), 'SVMP-E3104' );
		$items = $this->center()->inbox();
		$this->assertSame( 'alert.needs_admin_increased', $items[0]['type'] );
		$this->assertStringContainsString( 'SVMP-E3104', $items[0]['summary'] );
	}
}
