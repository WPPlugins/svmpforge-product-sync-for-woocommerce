<?php
/**
 * Structured, redacted logging to `svmp_node_log` (canonical spec §9.6, §10).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Logging;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Core\Clock;

/**
 * Writes log rows; every message and context passes through the Redactor first.
 */
final class Logger {

	public const LEVELS = array( 'debug', 'info', 'notice', 'warning', 'error', 'critical' );

	/** Category whose rows are kept 365 days (node-side audit, spec §9.6). */
	public const CATEGORY_AUDIT = 'audit';

	/**
	 * Audit destination, set once the role is known.
	 *
	 * @var AuditLogger|null
	 */
	private ?AuditLogger $audit = null;

	/**
	 * Constructor.
	 *
	 * @param Clock  $clock     Time source.
	 * @param string $min_level Lowest level written.
	 */
	public function __construct( private readonly Clock $clock, private readonly string $min_level = 'info' ) {
	}

	/**
	 * Route audit() calls to the audit trail.
	 *
	 * @param AuditLogger $audit Audit trail.
	 */
	public function setAuditLogger( AuditLogger $audit ): void {
		$this->audit = $audit;
	}

	/**
	 * Write a log row.
	 *
	 * @param string               $level    One of self::LEVELS.
	 * @param string               $message  Message; secrets are masked.
	 * @param array<string, mixed> $context  Structured context; secrets are masked.
	 * @param string               $category sync | connection | job | audit | security.
	 * @param string               $code     Optional SVMP-E code.
	 */
	public function log( string $level, string $message, array $context = array(), string $category = 'sync', string $code = '' ): void {
		if ( ! $this->shouldLog( $level ) ) {
			return;
		}
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return;
		}

		$context = Redactor::redact( $context );
		$row     = array(
			'logged_at' => $this->clock->now()->format( 'Y-m-d H:i:s' ),
			'level'     => $level,
			'category'  => substr( sanitize_key( $category ), 0, 20 ),
			'code'      => substr( $code, 0, 16 ),
			'message'   => Redactor::redactString( $message ),
			'context'   => array() === $context ? null : wp_json_encode( $context ),
			'event_id'  => isset( $context['event_id'] ) && is_string( $context['event_id'] ) ? substr( $context['event_id'], 0, 32 ) : '',
			'local_id'  => isset( $context['local_id'] ) ? absint( $context['local_id'] ) : 0,
			'user_id'   => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			'ip'        => self::CATEGORY_AUDIT === $category ? AuditLogger::clientIp() : '',
		);

		Formats::insert( $wpdb->prefix . 'svmp_node_log', $row );
	}

	/**
	 * Info-level shortcut.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 * @param string               $category Category.
	 */
	public function info( string $message, array $context = array(), string $category = 'sync' ): void {
		$this->log( 'info', $message, $context, $category );
	}

	/**
	 * Warning-level shortcut.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 * @param string               $category Category.
	 * @param string               $code    SVMP code.
	 */
	public function warning( string $message, array $context = array(), string $category = 'sync', string $code = '' ): void {
		$this->log( 'warning', $message, $context, $category, $code );
	}

	/**
	 * Error-level shortcut.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Context.
	 * @param string               $category Category.
	 * @param string               $code    SVMP code.
	 */
	public function error( string $message, array $context = array(), string $category = 'sync', string $code = '' ): void {
		$this->log( 'error', $message, $context, $category, $code );
	}

	/**
	 * Record an admin or connection action in the audit trail.
	 *
	 * @param string               $action      Action name, e.g. `pairing.code_created`.
	 * @param array<string, mixed> $context     Identifiers and details.
	 * @param string               $object_type Object type, e.g. `site`.
	 * @param string               $object_id   Object ID.
	 * @param string               $category    Audit category (AuditLogger::CATEGORIES).
	 */
	public function audit( string $action, array $context = array(), string $object_type = '', string $object_id = '', string $category = 'connection' ): void {
		if ( null !== $this->audit ) {
			$this->audit->record( $action, $context, $category, $object_type, $object_id );
			return;
		}
		$this->log( 'notice', $action, $context, self::CATEGORY_AUDIT );
	}

	/**
	 * Whether a level passes the threshold.
	 *
	 * @param string $level Level.
	 */
	public function shouldLog( string $level ): bool {
		$index = array_search( $level, self::LEVELS, true );
		$min   = array_search( $this->min_level, self::LEVELS, true );
		return false !== $index && false !== $min && $index >= $min;
	}
}
