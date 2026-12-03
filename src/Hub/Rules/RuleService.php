<?php
/**
 * Rules in use: loading, caching, product facts, and saving with `included_since`
 * (canonical spec §16, sync-modes-and-field-rules §4.3, §7.3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Svmpforge\ProductSync\Core\Clock;
use Svmpforge\ProductSync\Db\Formats;
use Svmpforge\ProductSync\Hub\Registry\TermMap;

/**
 * Rules are evaluated at dispatch from the documents active at that moment, so a rule change
 * affects deliveries not yet sent and never rewrites what a store already applied.
 */
final class RuleService {

	/**
	 * Constructor.
	 *
	 * @param RuleRepository $rules Documents.
	 * @param TermMap        $terms Term IDs (filter facts).
	 * @param Clock          $clock Time.
	 */
	public function __construct(
		private readonly RuleRepository $rules,
		private readonly TermMap $terms,
		private readonly Clock $clock
	) {
	}

	/**
	 * Effective rules for a product (or none) on a destination along a relationship.
	 *
	 * @param array<string, mixed>|null $relationship Relationship row (null for stock to the source).
	 * @param string                    $destination  Destination.
	 * @param array<string, mixed>|null $product      Product-level document (`svmp_rules` field of the canonical state).
	 */
	public function effective( ?array $relationship, string $destination, ?array $product = null ): EffectiveRules {
		$rel         = null === $relationship ? null : $this->rules->active( 'relationship', (string) $relationship['relationship_id'] );
		$product_doc = null;
		if ( is_array( $product ) && array() !== $product ) {
			try {
				$product_doc = RuleDocument::normalize( $product, true );
			} catch ( \InvalidArgumentException $e ) {
				$product_doc = null; // A malformed product setting is ignored, never half-applied.
			}
		}
		return RuleResolver::resolve(
			$product_doc,
			null === $rel ? null : $rel['definition'],
			$this->rules->active( 'site', $destination )['definition'] ?? null,
			$this->rules->active( 'network', '' )['definition'] ?? null,
			$destination
		);
	}

	/**
	 * Filter facts from canonical state (source terms carry IDs and slugs).
	 *
	 * @param array<string, mixed> $fields       Canonical fields.
	 * @param string               $product_type Product type.
	 * @param string               $source_site  Source.
	 * @param int                  $source_id    Source product ID.
	 * @return array<string, mixed>
	 */
	public function facts( array $fields, string $product_type, string $source_site, int $source_id ): array {
		$facts = array(
			'type'               => $product_type,
			'sku'                => (string) ( $fields['sku'] ?? '' ),
			'status'             => (string) ( $fields['status'] ?? '' ),
			'stock_status'       => (string) ( $fields['stock_status'] ?? '' ),
			'price'              => (string) ( $fields['regular_price'] ?? '' ),
			'product_id'         => (string) $source_id,
			'catalog_visibility' => (string) ( $fields['catalog_visibility'] ?? '' ),
			'shipping_class'     => (string) ( $fields['shipping_class'] ?? '' ),
		);
		foreach ( array(
			'category' => array( 'categories', 'product_cat' ),
			'tag'      => array( 'tags', 'product_tag' ),
			'brand'    => array( 'brands', 'product_brand' ),
		) as $attr => $def ) {
			$values = array();
			foreach ( (array) ( $fields[ $def[0] ] ?? array() ) as $term ) {
				$values[] = (string) $term['slug'];
				$values[] = $this->terms->gtid( $source_site, $def[1], (int) $term['term_id'], (string) $term['slug'], (string) $term['name'] );
			}
			$facts[ $attr ] = $values;
		}
		return $facts;
	}

	/**
	 * Highest rule-set version in force (recorded on each delivery).
	 */
	public function version(): int {
		return $this->rules->maxVersion();
	}

	/**
	 * Save a scope's document. Fields that become synced again on a relationship get
	 * `included_since = now`, so deliveries already behind never back-fill them (spec §16).
	 *
	 * @param string               $scope        Scope.
	 * @param string               $scope_id     Scope ID.
	 * @param array<string, mixed> $definition   Raw document.
	 * @param int                  $base_version Version the editor started from.
	 * @param string               $comment      Comment.
	 * @param int                  $user_id      Author.
	 * @return array{rule_id: string, version: int, fields_newly_synced: array<string, list<string>>, backfill_suggested: bool}
	 * @throws \InvalidArgumentException For an invalid document.
	 * @throws \RuntimeException With code 409 when `base_version` is stale.
	 */
	public function save( string $scope, string $scope_id, array $definition, int $base_version, string $comment, int $user_id ): array {
		$doc      = RuleDocument::normalize( $definition );
		$affected = $this->affected( $scope, $scope_id );
		$before   = array();
		foreach ( $affected as $rel ) {
			$before[ (string) $rel['relationship_id'] ] = $this->syncedFields( $rel );
		}

		$saved = $this->rules->save( $scope, $scope_id, $doc, $base_version, $comment, $user_id );
		$this->rules->flush();

		$newly = array();
		$now   = $this->clock->now()->format( 'Y-m-d\TH:i:s\Z' );
		foreach ( $affected as $rel ) {
			$id    = (string) $rel['relationship_id'];
			$added = array_values( array_diff( $this->syncedFields( $rel ), $before[ $id ] ) );
			if ( array() === $added ) {
				continue;
			}
			$since = json_decode( (string) ( $rel['included_since'] ?? '' ), true );
			$since = is_array( $since ) ? $since : array();
			foreach ( $added as $field ) {
				$since[ $field ] = $now;
			}
			global $wpdb;
			Formats::update( $wpdb->prefix . 'svmp_relationships', array( 'included_since' => (string) wp_json_encode( $since ) ), array( 'relationship_id' => $id ) );
			$newly[ $id ] = $added;
		}
		return $saved + array(
			'fields_newly_synced' => $newly,
			'backfill_suggested'  => array() !== $newly,
		);
	}

	/**
	 * Relationships a scope's document applies to.
	 *
	 * @param string $scope    Scope.
	 * @param string $scope_id Scope ID.
	 * @return list<array<string, mixed>>
	 */
	public function affected( string $scope, string $scope_id ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'svmp_relationships';
		$rows  = match ( $scope ) {
			'network'      => $wpdb->get_results($wpdb->prepare( "SELECT * FROM %i",$table), ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table, small.
			'site'         => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE destination_site = %s",$table, $scope_id ), ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
			default        => $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE relationship_id = %s",$table, $scope_id ), ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Plugin table.
		};
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Fields a relationship syncs after create, ignoring product-level settings.
	 *
	 * @param array<string, mixed> $relationship Relationship row.
	 * @return list<string>
	 */
	private function syncedFields( array $relationship ): array {
		$rules = $this->effective( $relationship, (string) $relationship['destination_site'] );
		return array_values( array_filter( FieldCatalog::all(), static fn ( string $f ): bool => $rules->sends( $f, false ) ) );
	}
}
