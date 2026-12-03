<?php
/**
 * Personal data exporter and eraser for audit entries (canonical spec §9.6).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Security\Privacy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Db\Formats;

/**
 * Audit rows hold a user ID, login and IP. Export lists them; erasure anonymises them and keeps the
 * action itself, because the audit trail must still show that something happened.
 */
final class AuditExporterEraser {

	private const PAGE = 200;

	/**
	 * Hook into WordPress.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'erasers' ) );
	}

	/**
	 * Register the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function exporters( array $exporters ): array {
		$exporters['svmpforge-product-sync-for-woocommerce'] = array(
			'exporter_friendly_name' => __( 'Product Sync audit log', 'svmpforge-product-sync-for-woocommerce' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function erasers( array $erasers ): array {
		$erasers['svmpforge-product-sync-for-woocommerce'] = array(
			'eraser_friendly_name' => __( 'Product Sync audit log', 'svmpforge-product-sync-for-woocommerce' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export one page of a user's audit entries.
	 *
	 * @param string $email User email.
	 * @param int    $page  1-based page.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public function export( string $email, int $page = 1 ): array {
		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$rows  = $this->rows( (int) $user->ID, max( 1, $page ) );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => 'svmp-audit',
				'group_label' => __( 'Product Sync audit log', 'svmpforge-product-sync-for-woocommerce' ),
				'item_id'     => 'svmp-audit-' . $row['source'] . '-' . $row['id'],
				'data'        => array(
					array(
						'name'  => __( 'Action', 'svmpforge-product-sync-for-woocommerce' ),
						'value' => $row['action'],
					),
					array(
						'name'  => __( 'Time (UTC)', 'svmpforge-product-sync-for-woocommerce' ),
						'value' => $row['occurred_at'],
					),
					array(
						'name'  => __( 'IP address', 'svmpforge-product-sync-for-woocommerce' ),
						'value' => $row['ip'],
					),
				),
			);
		}

		return array(
			'data' => $items,
			'done' => count( $rows ) < self::PAGE,
		);
	}

	/**
	 * Anonymise a user's audit entries.
	 *
	 * @param string $email User email.
	 * @param int    $page  Ignored: every matching row is processed in one call.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email, int $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Eraser callback signature.
		global $wpdb;
		$user    = get_user_by( 'email', $email );
		$changed = 0;
		if ( $user ) {
			if ( $this->tableExists( 'svmp_audit_log' ) ) {
				$changed += (int) Formats::update(
					$wpdb->prefix . 'svmp_audit_log',
					array(
						'user_id'    => 0,
						'user_login' => '',
						'ip'         => '',
					),
					array( 'user_id' => (int) $user->ID )
				);
			}
			$changed += (int) Formats::update(
				$wpdb->prefix . 'svmp_node_log',
				array(
					'user_id' => 0,
					'ip'      => '',
				),
				array( 'user_id' => (int) $user->ID )
			);
		}

		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => $changed > 0,
			'messages'       => $changed > 0 ? array( __( 'Product Sync audit entries were anonymised; the recorded actions are kept for the audit trail.', 'svmpforge-product-sync-for-woocommerce' ) ) : array(),
			'done'           => true,
		);
	}

	/**
	 * A page of audit rows for a user from both tables.
	 *
	 * @param int $user_id User ID.
	 * @param int $page    1-based page.
	 * @return list<array{source: string, id: int, action: string, occurred_at: string, ip: string}>
	 */
	private function rows( int $user_id, int $page ): array {
		global $wpdb;
		$offset = ( $page - 1 ) * self::PAGE;
		$parts  = array();
		if ( $this->tableExists( 'svmp_audit_log' ) ) {
			$parts[] = $wpdb->prepare( "SELECT 'hub' AS source, id, action, occurred_at, ip FROM %i WHERE user_id = %d",$wpdb->prefix . 'svmp_audit_log', $user_id );
		}
		$parts[] = $wpdb->prepare( "SELECT 'node' AS source, id, message AS action, logged_at AS occurred_at, ip FROM %i WHERE user_id = %d AND category = 'audit'",$wpdb->prefix . 'svmp_node_log', $user_id );
		$sql     = implode( ' UNION ALL ', $parts ) . $wpdb->prepare( ' ORDER BY occurred_at, id LIMIT %d OFFSET %d', self::PAGE, $offset );
		$rows    = $wpdb->get_results( $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Parts prepared above.
		return array_map(
			static fn ( array $r ): array => array(
				'source'      => (string) $r['source'],
				'id'          => (int) $r['id'],
				'action'      => (string) $r['action'],
				'occurred_at' => (string) $r['occurred_at'],
				'ip'          => (string) $r['ip'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Whether a plugin table exists (Node-only sites have no Hub tables).
	 *
	 * @param string $table Table name without prefix.
	 */
	private function tableExists( string $table ): bool {
		global $wpdb;
		$name = $wpdb->prefix . $table;
		return $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema check.
	}
}
