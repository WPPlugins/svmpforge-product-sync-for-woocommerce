<?php
/**
 * Local edits on copies (sync-modes-and-field-rules §3).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Detection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Product;

/**
 * A copy remembers the hashes of its own field values right after each apply (`_svmp_local_hashes`).
 * A later save that changes a synced field is a local edit: fields the copy controls (two-way
 * `incoming_fields`) become a proposal to the source, every other synced field is recorded in
 * `_svmp_modified_fields` and never sent (spec §5.3 rule 4b).
 *
 * The baseline uses the copy's own values, not the source's: references (terms, images, linked
 * products) have local IDs on the copy, so comparing with the applied payload would report every
 * reference field as changed.
 */
final class CopyEdits {

	public const META_LOCAL    = '_svmp_local_hashes';
	public const META_MODIFIED = '_svmp_modified_fields';
	public const META_POLICY   = '_svmp_edit_policy';
	public const META_INCOMING = '_svmp_incoming_fields';
	public const META_EXCLUDED = '_svmp_excluded_fields';

	public const POLICIES = array( 'protect_excluded_only', 'allow_and_keep', 'allow_until_next_change' );

	/**
	 * Constructor.
	 *
	 * @param SnapshotBuilder $builder Field reader.
	 */
	public function __construct( private readonly SnapshotBuilder $builder ) {
	}

	/**
	 * Hashes of a product's current values.
	 *
	 * @param WC_Product $product Product or variation.
	 * @return array<string, string>
	 */
	public function current( WC_Product $product ): array {
		return FieldHasher::hashAll( $this->builder->fields( $product ) );
	}

	/**
	 * Record the copy's current values as the baseline (after an apply, or after an edit was handled).
	 *
	 * @param int $id Product or variation ID.
	 */
	public function baseline( int $id ): void {
		$product = wc_get_product( $id );
		if ( $product instanceof WC_Product ) {
			update_post_meta( $id, self::META_LOCAL, (string) wp_json_encode( $this->current( $product ) ) );
		}
	}

	/**
	 * Synced fields changed on the copy since the baseline, with their canonical values.
	 *
	 * @param WC_Product $product Copy.
	 * @return array<string, mixed> Field => current value.
	 */
	public function changed( WC_Product $product ): array {
		$id      = $product->get_id();
		$base    = self::json( $id, self::META_LOCAL );
		$applied = self::json( $id, DurableCapture::META_HASHES );
		if ( array() === $base ) {
			return array();
		}
		$fields   = $this->builder->fields( $product );
		$now      = FieldHasher::hashAll( $fields );
		$excluded = self::json( $id, self::META_EXCLUDED );
		$out      = array();
		foreach ( $now as $field => $hash ) {
			// Only fields the source sends are synced; anything else is this store's own data.
			if ( ! array_key_exists( $field, $applied ) || ! isset( $base[ $field ] ) || in_array( $field, $excluded, true ) ) {
				continue;
			}
			if ( $base[ $field ] !== $hash ) {
				$out[ $field ] = $fields[ $field ] ?? null;
			}
		}
		return $out;
	}

	/**
	 * Fields edited locally: field => time of the edit (ISO 8601).
	 *
	 * @param int $id Product or variation ID.
	 * @return array<string, string>
	 */
	public static function modified( int $id ): array {
		return array_map( 'strval', self::json( $id, self::META_MODIFIED ) );
	}

	/**
	 * Replace the locally edited fields.
	 *
	 * @param int                   $id     Product or variation ID.
	 * @param array<string, string> $fields Field => time.
	 */
	public static function setModified( int $id, array $fields ): void {
		if ( array() === $fields ) {
			delete_post_meta( $id, self::META_MODIFIED );
			return;
		}
		ksort( $fields );
		update_post_meta( $id, self::META_MODIFIED, (string) wp_json_encode( $fields ) );
	}

	/**
	 * The copy's local edit policy.
	 *
	 * @param int $id Product or variation ID.
	 */
	public static function policy( int $id ): string {
		$policy = (string) get_post_meta( $id, self::META_POLICY, true );
		return in_array( $policy, self::POLICIES, true ) ? $policy : 'protect_excluded_only';
	}

	/**
	 * Fields this copy may send back to its source (two-way `incoming_fields`).
	 *
	 * @param int $id Product or variation ID.
	 * @return list<string>
	 */
	public static function incoming( int $id ): array {
		return array_values( array_map( 'strval', self::json( $id, self::META_INCOMING ) ) );
	}

	/**
	 * Decode a JSON meta value.
	 *
	 * @param int    $id  Post ID.
	 * @param string $key Meta key.
	 * @return array<string|int, mixed>
	 */
	private static function json( int $id, string $key ): array {
		$value = json_decode( (string) get_post_meta( $id, $key, true ), true );
		return is_array( $value ) ? $value : array();
	}
}
