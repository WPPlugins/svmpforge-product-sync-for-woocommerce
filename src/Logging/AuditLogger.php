<?php
/**
 * Audit trail for admin and connection actions (canonical spec §9.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Roles\RoleManager;

/**
 * On a Hub, rows go to `svmp_audit_log` with user, IP and before/after values. On a Node-only site
 * they go to `svmp_node_log` with `category = 'audit'` (kept 365 days). Values are always redacted.
 */
final class AuditLogger {

	public const CATEGORIES = array( 'admin', 'connection', 'rules', 'job', 'system', 'notification' );

	/**
	 * Constructor.
	 *
	 * @param Clock       $clock Time.
	 * @param RoleManager $roles Decides the table.
	 */
	public function __construct( private readonly Clock $clock, private readonly RoleManager $roles ) {
	}

	/**
	 * Record an action.
	 *
	 * @param string               $action      Dotted action name, e.g. `site.disconnect`.
	 * @param array<string, mixed> $context     Identifiers and details.
	 * @param string               $category    One of self::CATEGORIES.
	 * @param string               $object_type Object type, e.g. `site`.
	 * @param string               $object_id   Object ID.
	 * @param mixed                $before      Previous value, if any.
	 * @param mixed                $after       New value, if any.
	 */
	public function record( string $action, array $context = array(), string $category = 'connection', string $object_type = '', string $object_id = '', mixed $before = null, mixed $after = null ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}

		$category = in_array( $category, self::CATEGORIES, true ) ? $category : 'admin';
		$user     = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$entry    = array(
			'occurred_at' => $this->clock->now()->format( 'Y-m-d H:i:s' ),
			'category'    => $category,
			'user_id'     => $user ? (int) $user->ID : 0,
			'user_login'  => $user ? substr( (string) $user->user_login, 0, 60 ) : '',
			'ip'          => self::clientIp(),
			'action'      => substr( $action, 0, 64 ),
			'object_type' => substr( $object_type, 0, 32 ),
			'object_id'   => substr( $object_id, 0, 64 ),
			'before'      => null === $before ? null : Redactor::redact( $before ),
			'after'       => null === $after ? null : Redactor::redact( $after ),
			'context'     => Redactor::redact( $context ),
		);

		if ( $this->roles->role()->isHub() ) {
			Formats::insert(
				$wpdb->prefix . 'svmp_audit_log',
				array(
					'occurred_at'  => $entry['occurred_at'],
					'category'     => $entry['category'],
					'user_id'      => $entry['user_id'],
					'user_login'   => $entry['user_login'],
					'ip'           => $entry['ip'],
					'action'       => $entry['action'],
					'object_type'  => $entry['object_type'],
					'object_id'    => $entry['object_id'],
					'before_value' => null === $entry['before'] ? null : wp_json_encode( $entry['before'] ),
					'after_value'  => null === $entry['after'] ? null : wp_json_encode( $entry['after'] ),
					'context'      => array() === $entry['context'] ? null : wp_json_encode( $entry['context'] ),
				)
			);
		} else {
			$details = $entry['context'];
			if ( '' !== $entry['object_id'] ) {
				$details['object'] = $entry['object_type'] . ':' . $entry['object_id'];
			}
			if ( null !== $entry['before'] || null !== $entry['after'] ) {
				$details['before'] = $entry['before'];
				$details['after']  = $entry['after'];
			}
			Formats::insert(
				$wpdb->prefix . 'svmp_node_log',
				array(
					'logged_at' => $entry['occurred_at'],
					'level'     => 'notice',
					'category'  => Logger::CATEGORY_AUDIT,
					'code'      => '',
					'message'   => $entry['action'],
					'context'   => array() === $details ? null : wp_json_encode( $details ),
					'event_id'  => '',
					'local_id'  => 0,
					'user_id'   => $entry['user_id'],
					'ip'        => $entry['ip'],
				)
			);
		}

		/**
		 * Fires after an audit row was written. The entry is already redacted.
		 *
		 * @param array<string, mixed> $entry Audit entry.
		 */
		do_action( 'svmp_audit_logged', $entry );
	}

	/**
	 * Requesting IP. REMOTE_ADDR only: proxy headers are spoofable.
	 */
	public static function clientIp(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
