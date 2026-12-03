<?php
/**
 * Creates and upgrades tables (data-model.md, migration runner).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Db;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Roles\Role;

/**
 * Runs dbDelta for the tables a role needs, guarded by a lock.
 */
final class Migrator {

	public const OPTION_VERSION   = 'svmp_db_version';
	public const OPTION_LOCK      = 'svmp_migration_lock';
	public const OPTION_TABLES_OK = 'svmp_db_tables_ok';

	/** Lock lifetime in seconds; a crashed migration frees the lock after this. */
	private const LOCK_TTL = 600;

	/**
	 * Whether tables still need to be created or upgraded for a role.
	 *
	 * True when the stored schema version is older than the code, and also when the version
	 * option is current but one of the role's tables is missing, so a failed create is retried.
	 *
	 * @param Role $role Site role.
	 */
	public function needsMigration( Role $role ): bool {
		if ( (int) get_option( self::OPTION_VERSION, 0 ) < Schema::VERSION ) {
			return true;
		}
		if ( (string) Schema::VERSION === (string) get_option( self::OPTION_TABLES_OK, '' ) ) {
			return false;
		}
		if ( array() !== $this->missingTables( $role ) ) {
			return true;
		}
		update_option( self::OPTION_TABLES_OK, (string) Schema::VERSION, true );
		return false;
	}

	/**
	 * Create or update tables for a role.
	 *
	 * The schema version option is written only after every table for the role exists, so a
	 * failed dbDelta() is retried on the next load instead of being treated as current.
	 *
	 * @param Role $role Site role.
	 * @return bool False when another process holds the lock, or when a required table is still missing.
	 */
	public function migrate( Role $role ): bool {
		if ( ! $this->acquireLock() ) {
			return false;
		}

		try {
			global $wpdb;
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';

			$statements = Schema::statements( $wpdb->prefix, $wpdb->get_charset_collate(), $role );
			foreach ( $statements as $sql ) {
				dbDelta( $sql );
			}

			if ( array() !== $this->missingTables( $role ) ) {
				delete_option( self::OPTION_TABLES_OK );
				return false;
			}

			update_option( self::OPTION_VERSION, Schema::VERSION, true );
			update_option( self::OPTION_TABLES_OK, (string) Schema::VERSION, true );

			/**
			 * Fires after the plugin's tables were created or upgraded.
			 *
			 * @param int    $version Schema version now installed.
			 * @param Role   $role    Role the tables were created for.
			 */
			do_action( 'svmp_db_migrated', Schema::VERSION, $role );
		} finally {
			$this->releaseLock();
		}

		return true;
	}

	/**
	 * Names of the role's tables missing from the database.
	 *
	 * @param Role $role Site role.
	 * @return list<string>
	 */
	public function missingTables( Role $role ): array {
		global $wpdb;
		$missing  = array();
		$suppress = $wpdb->suppress_errors( true );
		foreach ( Schema::tablesFor( $role ) as $table ) {
			$name = $wpdb->prefix . $table;
			$wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Schema check; works on MySQL and on Playground SQLite.
			if ( '' !== (string) $wpdb->last_error ) {
				$missing[] = $table;
			}
		}
		$wpdb->suppress_errors( $suppress );
		return $missing;
	}

	/**
	 * Atomic lock using add_option (fails when the option exists).
	 */
	private function acquireLock(): bool {
		$now = time();
		if ( add_option( self::OPTION_LOCK, (string) $now, '', false ) ) {
			return true;
		}
		$held_since = (int) get_option( self::OPTION_LOCK, '0' );
		if ( $held_since > 0 && $now - $held_since > self::LOCK_TTL ) {
			delete_option( self::OPTION_LOCK );
			return add_option( self::OPTION_LOCK, (string) $now, '', false );
		}
		return false;
	}

	/**
	 * Free the lock.
	 */
	private function releaseLock(): void {
		delete_option( self::OPTION_LOCK );
	}
}
