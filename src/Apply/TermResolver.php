<?php
/**
 * Maps global terms to local terms on a store (woocommerce-product-mapping §7.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;

/**
 * Order: the Hub's ref → an existing term with `_svmp_gtid` → the same slug (under the mapped
 * parent) → create (parents first). New links are reported back so the Hub can record them.
 */
final class TermResolver {

	/**
	 * Links made during this apply: gtid => local term ID.
	 *
	 * @var array<string, int>
	 */
	private array $linked = array();

	/**
	 * Constructor.
	 *
	 * @param array<string, int> $refs   Hub refs: gtid => local term ID.
	 * @param bool               $create Whether missing terms may be created.
	 */
	public function __construct( private array $refs, private readonly bool $create = true ) {
	}

	/**
	 * Local IDs for a list of terms in one taxonomy.
	 *
	 * @param string                     $taxonomy Taxonomy.
	 * @param list<array<string, mixed>> $terms    `{gtid, slug, name, parent_gtid}`, parents before children.
	 * @param bool                       $create   Whether missing terms may be created (false: fail with E3204).
	 * @return list<int>
	 * @throws SyncException With E3204 when a term is missing and cannot be created.
	 */
	public function resolve( string $taxonomy, array $terms, bool $create = true ): array {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			throw new SyncException( ErrorCode::TermMissing, sprintf( 'Taxonomy %s is not registered on this store.', $taxonomy ), array( 'taxonomy' => $taxonomy ) );
		}
		$ids = array();
		foreach ( $terms as $term ) {
			$ids[] = $this->one( $taxonomy, (array) $term, $create );
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Local IDs of the terms this store already has; missing ones are left out, never created.
	 *
	 * @param string                     $taxonomy Taxonomy.
	 * @param list<array<string, mixed>> $terms    Terms.
	 * @return list<int>
	 */
	public function resolveExisting( string $taxonomy, array $terms ): array {
		$ids = array();
		foreach ( $terms as $term ) {
			$term  = (array) $term;
			$local = (int) ( $this->refs[ (string) ( $term['gtid'] ?? '' ) ] ?? 0 );
			if ( $local <= 0 ) {
				$found = get_term_by( 'slug', (string) ( $term['slug'] ?? '' ), $taxonomy );
				$local = $found instanceof \WP_Term ? (int) $found->term_id : 0;
				if ( $local > 0 && '' !== (string) ( $term['gtid'] ?? '' ) ) {
					$this->link( (string) $term['gtid'], $local );
				}
			}
			if ( $local > 0 ) {
				$ids[] = $local;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Local ID of one term.
	 *
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $term     Term.
	 * @param bool                 $create   Whether a missing term may be created.
	 * @throws SyncException With E3204.
	 */
	public function one( string $taxonomy, array $term, bool $create = true ): int {
		$gtid = (string) ( $term['gtid'] ?? '' );
		$slug = sanitize_title( (string) ( $term['slug'] ?? '' ) );
		$name = wc_clean( (string) ( $term['name'] ?? $slug ) );

		if ( '' !== $gtid && isset( $this->refs[ $gtid ] ) && term_exists( (int) $this->refs[ $gtid ], $taxonomy ) ) {
			return (int) $this->refs[ $gtid ];
		}
		if ( '' !== $gtid ) {
			$found = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'meta_key'   => '_svmp_gtid', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Fallback only; the Hub ref is the hot path.
					'meta_value' => $gtid, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Fallback only.
					'fields'     => 'ids',
					'number'     => 1,
				)
			);
			if ( is_array( $found ) && array() !== $found ) {
				return $this->link( $gtid, (int) $found[0] );
			}
		}

		$parent = 0;
		if ( is_taxonomy_hierarchical( $taxonomy ) && '' !== (string) ( $term['parent_gtid'] ?? '' ) ) {
			$parent = (int) ( $this->refs[ (string) $term['parent_gtid'] ] ?? 0 );
		}

		// Same slug: the store's own term, under the same parent, or anywhere when the parent is
		// not known here (the Hub names a parent only when it is assigned too), instead of a
		// second "Shirts" at the top level.
		$existing = '' === $slug ? null : get_term_by( 'slug', $slug, $taxonomy );
		if ( $existing instanceof \WP_Term && ( ! is_taxonomy_hierarchical( $taxonomy ) || 0 === $parent || (int) $existing->parent === $parent ) ) {
			return $this->link( $gtid, (int) $existing->term_id );
		}

		if ( ! $this->create || ! $create ) {
			throw new SyncException(
				ErrorCode::TermMissing,
				sprintf( 'Term %1$s is missing in %2$s.', $slug, $taxonomy ),
				array(
					'taxonomy' => $taxonomy,
					'slug'     => $slug,
				)
			);
		}
		$created = wp_insert_term(
			'' === $name ? $slug : $name,
			$taxonomy,
			array(
				'slug'   => $slug,
				'parent' => $parent,
			)
		);
		if ( is_wp_error( $created ) ) {
			$id = (int) $created->get_error_data( 'term_exists' );
			if ( $id > 0 ) {
				return $this->link( $gtid, $id );
			}
			throw new SyncException(
				ErrorCode::TermMissing,
				sprintf( 'Could not create term %1$s in %2$s.', $slug, $taxonomy ),
				array(
					'taxonomy' => $taxonomy,
					'slug'     => $slug,
				)
			);
		}
		return $this->link( $gtid, (int) $created['term_id'] );
	}

	/**
	 * Links made during this apply.
	 *
	 * @return array<string, int>
	 */
	public function linked(): array {
		return $this->linked;
	}

	/**
	 * Record a link (term meta is the store's own record; the Hub learns it from the response).
	 *
	 * @param string $gtid    Global term ID ('' when unknown).
	 * @param int    $term_id Local term ID.
	 */
	private function link( string $gtid, int $term_id ): int {
		if ( '' !== $gtid ) {
			update_term_meta( $term_id, '_svmp_gtid', $gtid );
			$this->refs[ $gtid ]   = $term_id;
			$this->linked[ $gtid ] = $term_id;
		}
		return $term_id;
	}
}
