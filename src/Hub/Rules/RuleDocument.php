<?php
/**
 * Validation and normalisation of rule documents (api-specification §7.8).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use InvalidArgumentException;

/**
 * One document per scope (network, destination site, relationship) and one per product (product
 * level, from the source product's settings). Unknown keys are refused, so a typo never silently
 * turns a field back on.
 */
final class RuleDocument {

	public const MAX_BYTES = 262144;

	public const MAX_LEAVES = 20;

	public const MAX_DEPTH = 3;

	public const INVENTORY_MODELS = array( 'shared', 'source_authoritative', 'independent' );

	/** `mirror_trash` (default, D-23): trash and restore with the source, delete 30 days after it. */
	public const DELETION_POLICIES = array( 'mirror_trash', 'draft', 'trash', 'delete', 'ask', 'keep' );

	public const CREATE_STATUSES = array( 'draft', 'pending', 'private', 'publish' );

	public const IMAGE_MODES = array( 'gallery', 'main', 'none' );

	public const TERM_MODES = array( 'sync', 'map', 'none' );

	public const ATTRIBUTE_MODES = array( 'sync_all', 'existing_terms_only' );

	/** What a store does with a category, tag or brand it does not have: create it, fail, or leave it out. */
	public const TERM_MISSING = array( 'create', 'fail', 'skip' );

	/** What a store does with a shipping class it does not have: fail (SVMP-E3105) or leave the product without one. */
	public const SHIPPING_CLASS_MISSING = array( 'fail', 'empty' );

	public const FILTER_ATTRS = array( 'category', 'tag', 'brand', 'product_id', 'sku', 'status', 'stock_status', 'price', 'type', 'catalog_visibility', 'shipping_class' );

	public const FILTER_OPS = array( 'in', 'not_in', 'eq', 'neq', 'lt', 'gt', 'between', 'matches', 'not_matches' );

	/** What a named exclusion does to the products it matches. */
	public const EXCLUSION_ACTIONS = array( 'skip', 'fields', 'draft' );

	/** Most named exclusions per document. */
	public const MAX_EXCLUSIONS = 50;

	/** Pseudo-fields that hold a mode rather than sync on/off. */
	public const GROUPS = array( 'images', 'categories', 'tags', 'brands', 'attributes' );

	/**
	 * Validate and normalise.
	 *
	 * @param array<string, mixed> $doc     Raw document.
	 * @param bool                 $product Whether this is a product-level document.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException With a message naming the problem.
	 */
	public static function normalize( array $doc, bool $product = false ): array {
		if ( strlen( (string) wp_json_encode( $doc ) ) > self::MAX_BYTES ) {
			throw new InvalidArgumentException( 'The rule document is larger than 256 KiB.' );
		}
		$allowed = $product
			? array( 'schema', 'excluded', 'fields', 'exclude', 'destinations' )
			: array( 'schema', 'product_types', 'product_filter', 'exclusions', 'fields', 'exclude', 'inventory_model', 'tax_class_map', 'shipping_class_map', 'shipping_class_missing', 'deletion_policy', 'create_status', 'base_version' );
		$unknown = array_diff( array_keys( $doc ), $allowed );
		if ( array() !== $unknown ) {
			throw new InvalidArgumentException( 'Unknown rule keys: ' . implode( ', ', $unknown ) . '.' );
		}

		$out = array( 'schema' => 1 );
		if ( isset( $doc['fields'] ) ) {
			$out['fields'] = self::fields( (array) $doc['fields'] );
		}
		if ( isset( $doc['exclude'] ) ) {
			$out['exclude'] = self::fieldList( (array) $doc['exclude'] ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Rule document field list, not a query argument.
		}

		if ( $product ) {
			if ( isset( $doc['excluded'] ) ) {
				$out['excluded'] = (bool) $doc['excluded'];
			}
			if ( isset( $doc['destinations'] ) ) {
				$out['destinations'] = array();
				foreach ( (array) $doc['destinations'] as $site => $dest ) {
					if ( 1 !== preg_match( '/^site_[a-z2-7]{8}$/', (string) $site ) ) {
						throw new InvalidArgumentException( 'Unknown store in product rules: ' . $site . '.' );
					}
					$dest = (array) $dest;
					$d    = array();
					if ( isset( $dest['excluded'] ) ) {
						$d['excluded'] = (bool) $dest['excluded'];
					}
					if ( isset( $dest['fields'] ) ) {
						$d['fields'] = self::fields( (array) $dest['fields'] );
					}
					if ( isset( $dest['exclude'] ) ) {
						$d['exclude'] = self::fieldList( (array) $dest['exclude'] ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Rule document field list, not a query argument.
					}
					$out['destinations'][ (string) $site ] = self::tidy( $d );
				}
			}
			return self::tidy( $out );
		}

		if ( isset( $doc['product_types'] ) ) {
			$types = array_values( array_intersect( array_map( 'strval', (array) ( $doc['product_types']['include'] ?? array() ) ), array( 'simple', 'variable', 'grouped', 'external' ) ) );
			if ( array() === $types ) {
				throw new InvalidArgumentException( 'product_types.include needs at least one of simple, variable, grouped, external.' );
			}
			$out['product_types'] = array( 'include' => $types );
		}
		if ( isset( $doc['product_filter'] ) ) {
			$leaves                = 0;
			$out['product_filter'] = self::condition( (array) $doc['product_filter'], 1, $leaves );
		}
		if ( isset( $doc['exclusions'] ) ) {
			$out['exclusions'] = self::exclusions( (array) $doc['exclusions'] );
		}
		foreach ( array(
			'inventory_model'        => self::INVENTORY_MODELS,
			'deletion_policy'        => self::DELETION_POLICIES,
			'create_status'          => self::CREATE_STATUSES,
			'shipping_class_missing' => self::SHIPPING_CLASS_MISSING,
		) as $key => $values ) {
			if ( isset( $doc[ $key ] ) ) {
				if ( ! in_array( $doc[ $key ], $values, true ) ) {
					throw new InvalidArgumentException( $key . ' must be one of ' . implode( ', ', $values ) . '.' );
				}
				$out[ $key ] = (string) $doc[ $key ];
			}
		}
		foreach ( array( 'tax_class_map', 'shipping_class_map' ) as $key ) {
			if ( isset( $doc[ $key ] ) ) {
				$out[ $key ] = array();
				foreach ( (array) $doc[ $key ] as $from => $to ) {
					$out[ $key ][ sanitize_title( (string) $from ) ] = sanitize_title( (string) $to );
				}
			}
		}
		return self::tidy( $out );
	}

	/**
	 * Without the maps and lists that ended up empty. An empty PHP array is encoded as a JSON list
	 * (`[]`), which the console would then treat as a list instead of a map: the console's rules
	 * editors could no longer record edits to it. An empty map means "nothing set", so it is left out.
	 *
	 * @param array<string, mixed> $doc Normalised document or destination entry.
	 * @return array<string, mixed>
	 */
	private static function tidy( array $doc ): array {
		foreach ( array( 'fields', 'exclude', 'tax_class_map', 'shipping_class_map', 'destinations' ) as $key ) {
			if ( isset( $doc[ $key ] ) && array() === $doc[ $key ] ) {
				unset( $doc[ $key ] );
			}
		}
		if ( isset( $doc['destinations'] ) ) {
			$doc['destinations'] = array_filter( $doc['destinations'], static fn ( array $d ): bool => array() !== $d );
			if ( array() === $doc['destinations'] ) {
				unset( $doc['destinations'] );
			}
		}
		return $doc;
	}

	/**
	 * One filter condition, validated and normalised (for previews and counts).
	 *
	 * @param array<string, mixed> $c Raw condition.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException For invalid conditions.
	 */
	public static function filter( array $c ): array {
		$leaves = 0;
		return self::condition( $c, 1, $leaves );
	}

	/**
	 * Field settings.
	 *
	 * @param array<string, mixed> $fields Raw.
	 * @return array<string, array<string, mixed>>
	 * @throws InvalidArgumentException For unknown fields or values.
	 */
	private static function fields( array $fields ): array {
		$out = array();
		foreach ( $fields as $field => $setting ) {
			$field   = (string) $field;
			$setting = is_array( $setting ) ? $setting : array( 'sync' => $setting );
			if ( 'images' === $field && ! isset( $setting['mode'] ) && ! isset( $setting['missing'] ) ) {
				// `images: false` is shorthand for no images at all.
				$setting = array( 'mode' => false === ( $setting['sync'] ?? true ) ? 'none' : 'gallery' );
			}
			if ( in_array( $field, self::GROUPS, true ) && ( isset( $setting['mode'] ) || isset( $setting['missing'] ) ) ) {
				$entry = array();
				if ( isset( $setting['mode'] ) ) {
					$modes = match ( $field ) {
						'images'     => self::IMAGE_MODES,
						'attributes' => self::ATTRIBUTE_MODES,
						default      => self::TERM_MODES,
					};
					if ( ! in_array( $setting['mode'], $modes, true ) ) {
						throw new InvalidArgumentException( $field . '.mode must be one of ' . implode( ', ', $modes ) . '.' );
					}
					$entry['mode'] = (string) $setting['mode'];
					if ( 'map' === $setting['mode'] ) {
						$entry['map'] = array();
						foreach ( (array) ( $setting['map'] ?? array() ) as $from => $to ) {
							if ( 1 !== preg_match( '/^gt_[0-9A-HJKMNP-TV-Z]{26}$/', (string) $from ) || 1 !== preg_match( '/^gt_[0-9A-HJKMNP-TV-Z]{26}$/', (string) $to ) ) {
								throw new InvalidArgumentException( $field . '.map keys and values must be term IDs (gt_…).' );
							}
							$entry['map'][ (string) $from ] = (string) $to;
						}
					}
				}
				if ( isset( $setting['missing'] ) ) {
					if ( ! in_array( $field, array( 'categories', 'tags', 'brands' ), true ) || ! in_array( $setting['missing'], self::TERM_MISSING, true ) ) {
						throw new InvalidArgumentException( $field . '.missing must be one of ' . implode( ', ', self::TERM_MISSING ) . ' (categories, tags and brands only).' );
					}
					$entry['missing'] = (string) $setting['missing'];
				}
				$out[ $field ] = $entry;
				if ( ! in_array( $field, array( 'categories', 'tags', 'brands', 'attributes' ), true ) || ! isset( $setting['sync'] ) ) {
					continue;
				}
			}
			if ( ! FieldCatalog::known( $field ) ) {
				throw new InvalidArgumentException( 'Unknown field: ' . $field . '.' );
			}
			$sync = $setting['sync'] ?? true;
			if ( ! is_bool( $sync ) && 'create_only' !== $sync ) {
				throw new InvalidArgumentException( $field . '.sync must be true, false or "create_only".' );
			}
			$entry = ( $out[ $field ] ?? array() ) + array( 'sync' => $sync );
			if ( isset( $setting['price_rule'] ) ) {
				if ( 'regular_price' !== $field ) {
					throw new InvalidArgumentException( 'price_rule belongs on regular_price (it applies to all prices).' );
				}
				$entry['price_rule'] = self::priceRule( (array) $setting['price_rule'] );
			}
			$out[ $field ] = $entry;
		}
		return $out;
	}

	/**
	 * Named exclusions: `{id, name, enabled, when, action: skip|fields|draft, fields}`. They win over
	 * every other rule of their scope and apply in every more specific scope too.
	 *
	 * @param array<int|string, mixed> $entries Raw.
	 * @return list<array<string, mixed>>
	 * @throws InvalidArgumentException For invalid entries.
	 */
	private static function exclusions( array $entries ): array {
		if ( count( $entries ) > self::MAX_EXCLUSIONS ) {
			throw new InvalidArgumentException( 'At most 50 exclusions per scope.' );
		}
		$out = array();
		$ids = array();
		foreach ( array_values( $entries ) as $x ) {
			$x  = (array) $x;
			$id = (string) ( $x['id'] ?? '' );
			if ( 1 !== preg_match( '/^exc_[a-z0-9]{4,32}$/', $id ) || isset( $ids[ $id ] ) ) {
				throw new InvalidArgumentException( 'Each exclusion needs its own id (exc_ and 4 to 32 letters or digits).' );
			}
			$ids[ $id ] = true;
			$name       = trim( sanitize_text_field( (string) ( $x['name'] ?? '' ) ) );
			if ( '' === $name || strlen( $name ) > 120 ) {
				throw new InvalidArgumentException( 'Each exclusion needs a name of at most 120 characters.' );
			}
			$action = (string) ( $x['action'] ?? 'skip' );
			if ( ! in_array( $action, self::EXCLUSION_ACTIONS, true ) ) {
				throw new InvalidArgumentException( 'An exclusion action must be one of ' . implode( ', ', self::EXCLUSION_ACTIONS ) . '.' );
			}
			$leaves = 0;
			$entry  = array(
				'id'      => $id,
				'name'    => $name,
				'enabled' => ! isset( $x['enabled'] ) || (bool) $x['enabled'],
				'when'    => self::condition( (array) ( $x['when'] ?? array() ), 1, $leaves ),
				'action'  => $action,
			);
			if ( 'fields' === $action ) {
				$entry['fields'] = self::fieldList( (array) ( $x['fields'] ?? array() ) );
				if ( array() === $entry['fields'] ) {
					throw new InvalidArgumentException( 'Choose the fields this exclusion keeps from syncing.' );
				}
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * A list of known field names.
	 *
	 * @param array<int|string, mixed> $fields Raw.
	 * @return list<string>
	 * @throws InvalidArgumentException For unknown fields.
	 */
	private static function fieldList( array $fields ): array {
		$out = array();
		foreach ( $fields as $field ) {
			$field = (string) $field;
			if ( ! FieldCatalog::known( $field ) ) {
				throw new InvalidArgumentException( 'Unknown field: ' . $field . '.' );
			}
			$out[] = $field;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Price rule: multiplier, add, rounding (".99" endings or a step), currency guard.
	 *
	 * @param array<string, mixed> $rule Raw.
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException For invalid numbers.
	 */
	private static function priceRule( array $rule ): array {
		$out = array( 'currency_guard' => (bool) ( $rule['currency_guard'] ?? true ) );
		foreach ( array( 'multiplier', 'add', 'rounding' ) as $key ) {
			if ( ! isset( $rule[ $key ] ) || '' === $rule[ $key ] ) {
				continue;
			}
			if ( ! is_numeric( $rule[ $key ] ) ) {
				throw new InvalidArgumentException( 'price_rule.' . $key . ' must be a number.' );
			}
			$out[ $key ] = (string) $rule[ $key ];
		}
		if ( isset( $out['multiplier'] ) && ( (float) $out['multiplier'] <= 0 || (float) $out['multiplier'] > 100 ) ) {
			throw new InvalidArgumentException( 'price_rule.multiplier must be above 0 and at most 100.' );
		}
		if ( isset( $out['rounding'] ) && ( (float) $out['rounding'] < 0 || (float) $out['rounding'] >= 100 ) ) {
			throw new InvalidArgumentException( 'price_rule.rounding must be between 0 and 100 (for example 0.99 or 0.05).' );
		}
		return $out;
	}

	/**
	 * A filter condition: `{all: [...]}`, `{any: [...]}` or a leaf `{attr, op, value}`.
	 *
	 * @param array<string, mixed> $c      Raw condition.
	 * @param int                  $depth  Nesting depth.
	 * @param int                  $leaves Leaves so far (updated).
	 * @return array<string, mixed>
	 * @throws InvalidArgumentException For invalid conditions.
	 */
	private static function condition( array $c, int $depth, int &$leaves ): array {
		foreach ( array( 'all', 'any' ) as $group ) {
			if ( isset( $c[ $group ] ) ) {
				if ( $depth > self::MAX_DEPTH ) {
					throw new InvalidArgumentException( 'product_filter nests more than 3 levels.' );
				}
				return array( $group => array_map( fn ( $x ) => self::condition( (array) $x, $depth + 1, $leaves ), array_values( (array) $c[ $group ] ) ) );
			}
		}
		if ( ++$leaves > self::MAX_LEAVES ) {
			throw new InvalidArgumentException( 'product_filter has more than 20 conditions.' );
		}
		$attr = (string) ( $c['attr'] ?? '' );
		$op   = (string) ( $c['op'] ?? '' );
		if ( ! in_array( $attr, self::FILTER_ATTRS, true ) || ! in_array( $op, self::FILTER_OPS, true ) ) {
			throw new InvalidArgumentException( 'Filter conditions need attr (' . implode( ', ', self::FILTER_ATTRS ) . ') and op (' . implode( ', ', self::FILTER_OPS ) . ').' );
		}
		if ( in_array( $op, array( 'matches', 'not_matches' ), true ) && ( 'sku' !== $attr || strlen( (string) ( $c['value'] ?? '' ) ) > 64 ) ) {
			throw new InvalidArgumentException( '"matches" and "not_matches" are for SKU patterns of at most 64 characters (* and ? wildcards).' );
		}
		if ( 'between' === $op && ( ! is_array( $c['value'] ?? null ) || 2 !== count( $c['value'] ) ) ) {
			throw new InvalidArgumentException( '"between" needs [min, max].' );
		}
		return array(
			'attr'  => $attr,
			'op'    => $op,
			'value' => $c['value'] ?? null,
		);
	}
}
