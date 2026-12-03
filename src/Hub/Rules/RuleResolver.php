<?php
/**
 * Effective rules for one product on one destination (canonical spec §16).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolution order, most specific first: product → relationship → destination site → network.
 * At one level an exclusion beats an inclusion; across levels the more specific level wins.
 * Pure: the caller loads the documents.
 */
final class RuleResolver {

	/** Levels in resolution order, with the UI state each one produces. */
	public const LEVELS = array(
		'product'      => 'locked',
		'relationship' => 'overridden',
		'site'         => 'overridden',
		'network'      => 'inherited',
	);

	/**
	 * Resolve.
	 *
	 * @param array<string, mixed>|null $product      Product-level document (normalised).
	 * @param array<string, mixed>|null $relationship Relationship overrides.
	 * @param array<string, mixed>|null $site         Destination-site defaults.
	 * @param array<string, mixed>|null $network      Network defaults.
	 * @param string                    $destination  Destination site ID (selects the product document's per-store part).
	 */
	public static function resolve( ?array $product, ?array $relationship, ?array $site, ?array $network, string $destination ): EffectiveRules {
		return new EffectiveRules(
			array(
				'product'      => self::productLevel( $product, $destination ),
				'relationship' => $relationship ?? array(),
				'site'         => $site ?? array(),
				'network'      => $network ?? array(),
			)
		);
	}

	/**
	 * Product-wide settings plus the part for this destination (which is more specific).
	 *
	 * @param array<string, mixed>|null $doc         Product document.
	 * @param string                    $destination Destination.
	 * @return array<string, mixed>
	 */
	private static function productLevel( ?array $doc, string $destination ): array {
		if ( null === $doc ) {
			return array();
		}
		$dest = (array) ( $doc['destinations'][ $destination ] ?? array() );
		$out  = array(
			'fields'   => array_merge( (array) ( $doc['fields'] ?? array() ), (array) ( $dest['fields'] ?? array() ) ),
			'exclude'  => array_values( array_unique( array_merge( (array) ( $doc['exclude'] ?? array() ), (array) ( $dest['exclude'] ?? array() ) ) ) ), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Rule document field list, not a query argument.
			'excluded' => ! empty( $doc['excluded'] ) || ! empty( $dest['excluded'] ),
		);
		// A per-store "sync this field" beats a product-wide exclusion of the same field.
		foreach ( (array) ( $dest['fields'] ?? array() ) as $field => $setting ) {
			if ( true === ( $setting['sync'] ?? null ) && ! in_array( $field, (array) ( $dest['exclude'] ?? array() ), true ) ) {
				$out['exclude'] = array_values( array_diff( $out['exclude'], array( $field ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Rule document field list, not a query argument.
			}
		}
		return $out;
	}
}
