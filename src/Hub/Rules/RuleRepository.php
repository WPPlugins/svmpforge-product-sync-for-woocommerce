<?php
/**
 * Versioned rule documents in `svmp_rules` (data-model §4.7).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Db\Transaction;

/**
 * One document per scope (`network` + '', `site` + site ID, `relationship` + relationship ID).
 * Every save is a new version; all versions are kept; exactly one is active. `set_version` grows
 * across the whole table, so the highest one identifies the rule set in force.
 */
final class RuleRepository {

	public const SCOPES = array( 'network', 'site', 'relationship' );

	public const KIND = 'document';

	/**
	 * Request cache of active documents.
	 *
	 * @var array<string, array<string, mixed>|null>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 * @param Ulid  $ulid  IDs.
	 */
	public function __construct( private readonly Clock $clock, private readonly Ulid $ulid ) {
	}

	/**
	 * The active document of a scope.
	 *
	 * @param string $scope    Scope.
	 * @param string $scope_id Scope ID.
	 * @return array{rule_id: string, version: int, definition: array<string, mixed>, comment: string, created_by: int, created_at: string}|null
	 */
	public function active( string $scope, string $scope_id ): ?array {
		$key = $scope . '|' . $scope_id;
		if ( array_key_exists( $key, $this->cache ) ) {
			return $this->cache[ $key ];
		}
		global $wpdb;
		$row                 = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE is_active = 1 AND scope = %s AND scope_id = %s AND kind = %s LIMIT 1",$this->table(), $scope, $scope_id, self::KIND ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, active_scope index.
		$this->cache[ $key ] = is_array( $row ) ? self::shape( $row ) : null;
		return $this->cache[ $key ];
	}

	/**
	 * Save a new version and make it active.
	 *
	 * @param string               $scope        Scope.
	 * @param string               $scope_id     Scope ID.
	 * @param array<string, mixed> $definition   Normalised document.
	 * @param int                  $base_version Version the editor started from (0 for none).
	 * @param string               $comment      Comment.
	 * @param int                  $user_id      Author.
	 * @return array{rule_id: string, version: int}
	 * @throws \RuntimeException With code 409 when `base_version` is stale.
	 */
	public function save( string $scope, string $scope_id, array $definition, int $base_version, string $comment, int $user_id ): array {
		return Transaction::run(
			function () use ( $scope, $scope_id, $definition, $base_version, $comment, $user_id ): array {
				global $wpdb;
				unset( $this->cache[ $scope . '|' . $scope_id ] );
				$current = $wpdb->get_row( $wpdb->prepare( "SELECT rule_id, set_version FROM %i WHERE is_active = 1 AND scope = %s AND scope_id = %s AND kind = %s LIMIT 1 FOR UPDATE",$this->table(), $scope, $scope_id, self::KIND ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
				$have    = is_array( $current ) ? (int) $current['set_version'] : 0;
				if ( $base_version !== $have ) {
					throw new \RuntimeException( sprintf( 'The rules changed since you opened them (version %d, you started from %d).', $have, $base_version ), 409 );
				}
				$rule_id = is_array( $current ) ? (string) $current['rule_id'] : $this->ulid->prefixed( 'rul' );
				$version = 1 + (int) $wpdb->get_var($wpdb->prepare( "SELECT MAX(set_version) FROM %i" ,$this->table())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, set_version index.
				$wpdb->query( $wpdb->prepare( "UPDATE %i SET is_active = 0 WHERE rule_id = %s AND is_active = 1",$this->table(), $rule_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
				Formats::insert(
					$this->table(),
					array(
						'rule_id'     => $rule_id,
						'set_version' => $version,
						'scope'       => $scope,
						'scope_id'    => $scope_id,
						'kind'        => self::KIND,
						'is_active'   => 1,
						'definition'  => (string) wp_json_encode( $definition, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
						'comment'     => substr( $comment, 0, 500 ),
						'created_by'  => $user_id,
						'created_at'  => $this->clock->now()->format( 'Y-m-d H:i:s' ),
					)
				);
				wp_cache_delete( 'rules_max', 'svmp' );
				return array(
					'rule_id' => $rule_id,
					'version' => $version,
				);
			}
		);
	}

	/**
	 * Versions of one scope (or every scope), newest first.
	 *
	 * @param string|null $scope    Scope.
	 * @param string      $scope_id Scope ID.
	 * @return list<array<string, mixed>>
	 */
	public function versions( ?string $scope = null, string $scope_id = '' ): array {
		global $wpdb;
		$rows = null === $scope
			? $wpdb->get_results($wpdb->prepare( "SELECT * FROM %i ORDER BY set_version DESC LIMIT 200",$this->table()), ARRAY_A ) // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE scope = %s AND scope_id = %s ORDER BY set_version DESC LIMIT 200",$this->table(), $scope, $scope_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		return array_map(
			static fn ( array $r ): array => self::shape( $r ) + array(
				'scope'     => $r['scope'],
				'scope_id'  => $r['scope_id'],
				'is_active' => (bool) (int) $r['is_active'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * One stored version.
	 *
	 * @param string $rule_id Rule.
	 * @param int    $version Version.
	 * @return array<string, mixed>|null
	 */
	public function version( string $rule_id, int $version ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE rule_id = %s AND set_version = %d",$this->table(), $rule_id, $version ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, rule_version index.
		return is_array( $row ) ? self::shape( $row ) + array(
			'scope'    => $row['scope'],
			'scope_id' => $row['scope_id'],
		) : null;
	}

	/**
	 * Highest version in force (cache key for compiled rules).
	 */
	public function maxVersion(): int {
		$cached = wp_cache_get( 'rules_max', 'svmp' );
		if ( false !== $cached ) {
			return (int) $cached;
		}
		global $wpdb;
		$max = (int) $wpdb->get_var($wpdb->prepare( "SELECT MAX(set_version) FROM %i" ,$this->table())); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		wp_cache_set( 'rules_max', $max, 'svmp', 60 );
		return $max;
	}

	/**
	 * Forget cached documents (after a save from another request, in long-running workers).
	 */
	public function flush(): void {
		$this->cache = array();
	}

	/**
	 * Row to array.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return array{rule_id: string, version: int, definition: array<string, mixed>, comment: string, created_by: int, created_at: string}
	 */
	private static function shape( array $row ): array {
		$definition = json_decode( (string) $row['definition'], true );
		return array(
			'rule_id'    => (string) $row['rule_id'],
			'version'    => (int) $row['set_version'],
			'definition' => is_array( $definition ) ? $definition : array(),
			'comment'    => (string) $row['comment'],
			'created_by' => (int) $row['created_by'],
			'created_at' => (string) $row['created_at'],
		);
	}

	/**
	 * Table.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_rules';
	}
}
