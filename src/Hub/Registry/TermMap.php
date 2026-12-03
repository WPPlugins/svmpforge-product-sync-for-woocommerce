<?php
/**
 * `svmp_term_map`: global term identity (data-model §4.6, mapping §7.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Registry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Core\Ulid;
use Svmpforge\ProductSync\Db\Formats;

/**
 * `gt_` IDs are assigned to source terms when a payload first references them; destinations report
 * the local terms they linked or created.
 */
final class TermMap {

	/**
	 * Constructor.
	 *
	 * @param Clock $clock Time.
	 * @param Ulid  $ulid  IDs.
	 */
	public function __construct( private readonly Clock $clock, private readonly Ulid $ulid ) {
	}

	/**
	 * Global ID of a source term, assigned on first use.
	 *
	 * @param string $site_id     Source site.
	 * @param string $taxonomy    Taxonomy.
	 * @param int    $term_id     Local term ID on the source.
	 * @param string $slug        Slug.
	 * @param string $name        Name.
	 * @param string $parent_gtid Parent's global ID.
	 */
	public function gtid( string $site_id, string $taxonomy, int $term_id, string $slug, string $name, string $parent_gtid = '' ): string {
		global $wpdb;
		$gtid = $wpdb->get_var( $wpdb->prepare( "SELECT gtid FROM %i WHERE site_id = %s AND kind = 'term' AND taxonomy = %s AND local_term_id = %d",$this->table(), $site_id, $taxonomy, $term_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		if ( is_string( $gtid ) && '' !== $gtid ) {
			return $gtid;
		}
		$gtid = $this->ulid->prefixed( 'gt' );
		$this->put( $gtid, $site_id, $taxonomy, $term_id, $slug, $name, $parent_gtid, 'source' );
		return $gtid;
	}

	/**
	 * Local term IDs of global terms on one site.
	 *
	 * @param string[] $gtids   Global IDs.
	 * @param string   $site_id Site.
	 * @return array<string, int>
	 */
	public function locals( array $gtids, string $site_id ): array {
		global $wpdb;
		if ( array() === $gtids ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $gtids ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT gtid, local_term_id FROM %i WHERE site_id = %s AND gtid IN (" . $in . ")",array_merge( array( $this->table() ), array_merge( array( $site_id ), array_values( $gtids ) ) )), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Placeholders built above.
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['gtid'] ] = (int) $row['local_term_id'];
		}
		return $out;
	}

	/**
	 * Record terms a destination linked or created.
	 *
	 * @param string             $site_id Destination.
	 * @param array<string, int> $links   gtid => local term ID.
	 */
	public function recordLinks( string $site_id, array $links ): void {
		global $wpdb;
		foreach ( $links as $gtid => $term_id ) {
			$source = $wpdb->get_row( $wpdb->prepare( "SELECT taxonomy, slug, name, parent_gtid FROM %i WHERE gtid = %s AND role = 'source' LIMIT 1",$this->table(), $gtid ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( ! is_array( $source ) ) {
				continue;
			}
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE gtid = %s AND site_id = %s",$this->table(), $gtid, $site_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			if ( null !== $exists ) {
				Formats::update(
					$this->table(),
					array(
						'local_term_id' => (int) $term_id,
						'updated_at'    => $this->now(),
					),
					array( 'id' => (int) $exists )
				);
				continue;
			}
			$this->put( (string) $gtid, $site_id, (string) $source['taxonomy'], (int) $term_id, (string) $source['slug'], (string) $source['name'], (string) $source['parent_gtid'], 'copy' );
		}
	}

	/**
	 * Insert a row.
	 *
	 * @param string $gtid        Global ID.
	 * @param string $site_id     Site.
	 * @param string $taxonomy    Taxonomy.
	 * @param int    $term_id     Local term ID.
	 * @param string $slug        Slug.
	 * @param string $name        Name.
	 * @param string $parent_gtid Parent.
	 * @param string $role        `source` or `copy`.
	 */
	private function put( string $gtid, string $site_id, string $taxonomy, int $term_id, string $slug, string $name, string $parent_gtid, string $role ): void {
		Formats::insert(
			$this->table(),
			array(
				'gtid'          => $gtid,
				'kind'          => 'term',
				'taxonomy'      => substr( $taxonomy, 0, 32 ),
				'site_id'       => $site_id,
				'local_term_id' => $term_id,
				'parent_gtid'   => $parent_gtid,
				'slug'          => substr( $slug, 0, 200 ),
				'name'          => substr( $name, 0, 200 ),
				'role'          => $role,
				'link_method'   => 'source' === $role ? 'created' : 'linked',
				'created_at'    => $this->now(),
				'updated_at'    => $this->now(),
			)
		);
	}

	/**
	 * Current UTC time.
	 */
	private function now(): string {
		return $this->clock->now()->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'svmp_term_map';
	}
}
