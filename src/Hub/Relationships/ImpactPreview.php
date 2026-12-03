<?php
/**
 * What a relationship change would do, with counts (canonical spec §15 "Overwrite warnings",
 * api-specification §7.7 preview, sync-modes-and-field-rules §7.1).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Relationships;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Counts come from indexed reads of `svmp_map`. Nothing changes until the admin confirms.
 */
final class ImpactPreview {

	/**
	 * Effects of a proposed change.
	 *
	 * @param array<string, mixed> $rel   Relationship row.
	 * @param array<string, mixed> $patch Proposed `mode`, `incoming_fields`, `local_edit_policy`, `conflict_policy`, `status`.
	 * @return array<string, mixed>
	 */
	public function relationship( array $rel, array $patch ): array {
		$linked   = $this->linked( $rel );
		$enabled  = array_values( array_diff( array_map( 'strval', (array) ( $patch['incoming_fields'] ?? array() ) ), RelationshipRepository::incoming( $rel ) ) );
		$policy   = (string) ( $patch['local_edit_policy'] ?? $rel['local_edit_policy'] );
		$kept     = $this->withLocalEdits( $rel );
		$routing  = 'active' === ( $patch['status'] ?? $rel['status'] );
		$routed   = $routing ? $this->unrouted( $rel ) : array(
			'total' => 0,
			'link'  => 0,
		);
		$releases = 'allow_and_keep' === $rel['local_edit_policy'] && 'allow_and_keep' !== $policy;
		return array(
			'linked_copies'           => $linked,
			'newly_routed_products'   => $routed['total'],
			'would_create'            => $routed['total'] - $routed['link'],
			'would_link'              => $routed['link'],
			'needs_review'            => 0,
			'mode_change'             => isset( $patch['mode'] ) && $patch['mode'] !== $rel['mode'] ? array( (string) $rel['mode'], (string) $patch['mode'] ) : null,
			'two_way_fields_enabled'  => $enabled,
			'would_overwrite'         => array(
				'products' => array() === $enabled ? 0 : $linked,
				'fields'   => array_fill_keys( $enabled, $linked ),
			),
			'policy_change'           => $policy !== $rel['local_edit_policy'] ? array( (string) $rel['local_edit_policy'], $policy ) : null,
			'copies_with_local_edits' => $kept,
			// Locally kept values follow the source again from its next change of each field (TC-MODE-19).
			'local_values_released'   => $releases ? $kept : 0,
			'backfill'                => 'never (existing copies change only with the next source change, or a reset)',
			'estimated'               => false,
		);
	}

	/**
	 * Whether a change needs a confirmation.
	 *
	 * @param array<string, mixed> $rel   Relationship row.
	 * @param array<string, mixed> $patch Proposed change.
	 */
	public function risky( array $rel, array $patch ): bool {
		if ( isset( $patch['mode'] ) && $patch['mode'] !== $rel['mode'] ) {
			return true;
		}
		if ( array() !== array_diff( array_map( 'strval', (array) ( $patch['incoming_fields'] ?? array() ) ), RelationshipRepository::incoming( $rel ) ) ) {
			return true;
		}
		if ( isset( $patch['local_edit_policy'] ) && 'allow_and_keep' === $rel['local_edit_policy'] && 'allow_and_keep' !== $patch['local_edit_policy'] && $this->withLocalEdits( $rel ) > 0 ) {
			return true;
		}
		return 'active' === ( $patch['status'] ?? '' ) && 'active' !== $rel['status'] && $this->linked( $rel ) > 0;
	}

	/**
	 * Copies on the destination of products from the source.
	 *
	 * @param array<string, mixed> $rel Relationship.
	 */
	public function linked( array $rel ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i c JOIN %i s ON s.gpid = c.gpid AND s.role = 'source' AND s.site_id = %s WHERE c.site_id = %s AND c.role = 'copy' AND c.kind = 'product'",$wpdb->prefix . 'svmp_map',$wpdb->prefix . 'svmp_map', $rel['source_site'], $rel['destination_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table, site_state index.
	}

	/**
	 * Copies of this source's products with recorded local edits.
	 *
	 * @param array<string, mixed> $rel Relationship.
	 */
	private function withLocalEdits( array $rel ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i c JOIN %i s ON s.gpid = c.gpid AND s.role = 'source' AND s.site_id = %s WHERE c.site_id = %s AND c.role = 'copy' AND c.kind = 'product' AND c.modified_fields IS NOT NULL AND c.modified_fields <> '' AND c.modified_fields <> '[]'",$wpdb->prefix . 'svmp_map',$wpdb->prefix . 'svmp_map', $rel['source_site'], $rel['destination_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
	}

	/**
	 * Source products without a copy on the destination, and how many of them match a destination
	 * product by SKU (linked instead of created by the initial sync).
	 *
	 * @param array<string, mixed> $rel Relationship.
	 * @return array{total: int, link: int}
	 */
	private function unrouted( array $rel ): array {
		global $wpdb;
		$map   = $wpdb->prefix . 'svmp_map';
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i s LEFT JOIN %i c ON c.gpid = s.gpid AND c.site_id = %s WHERE s.site_id = %s AND s.role = 'source' AND s.kind = 'product' AND c.id IS NULL",$map,$map, $rel['destination_site'], $rel['source_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, gpid_site index.
		$link  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT s.gpid) FROM %i s LEFT JOIN %i c ON c.gpid = s.gpid AND c.site_id = %s JOIN %i d ON d.site_id = %s AND d.kind = 'product' AND d.sku = s.sku WHERE s.site_id = %s AND s.role = 'source' AND s.kind = 'product' AND s.sku <> '' AND c.id IS NULL",$map,$map,$map, $rel['destination_site'], $rel['destination_site'], $rel['source_site'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, site_sku index.
		return array(
			'total' => $total,
			'link'  => $link,
		);
	}
}
