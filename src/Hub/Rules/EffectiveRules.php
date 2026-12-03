<?php
/**
 * The resolved rules for one product on one destination.
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Rules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Answers "is this field sent?", "which mode?", "is this product eligible?", with the level each
 * answer came from (for the `admin/rules/effective` view). Immutable.
 */
final class EffectiveRules {

	/** Group pseudo-fields and the payload fields they govern. */
	private const GROUP_OF = array(
		'image'      => 'images',
		'gallery'    => 'images',
		'categories' => 'categories',
		'tags'       => 'tags',
		'brands'     => 'brands',
	);

	/**
	 * Constructor.
	 *
	 * @param array<string, array<string, mixed>> $levels Documents by level, most specific first.
	 */
	public function __construct( private readonly array $levels ) {
	}

	/**
	 * Resolution of one field.
	 *
	 * @param string $field Field.
	 * @return array{sync: bool|string, state: string, scope: string}
	 */
	public function field( string $field ): array {
		if ( in_array( $field, (array) ( $this->levels['exclusion']['exclude'] ?? array() ), true ) ) {
			// A named exclusion that matches this product wins over every other rule.
			return $this->result( $field, false, 'locked', 'exclusion' );
		}
		$group = self::GROUP_OF[ $field ] ?? null;
		foreach ( RuleResolver::LEVELS as $level => $state ) {
			$doc = $this->levels[ $level ];
			if ( in_array( $field, (array) ( $doc['exclude'] ?? array() ), true ) ) {
				return $this->result( $field, false, $state, $level );
			}
			$setting = (array) ( $doc['fields'][ $field ] ?? array() );
			if ( array_key_exists( 'sync', $setting ) ) {
				return $this->result( $field, $setting['sync'], $state, $level );
			}
			if ( null !== $group && isset( $doc['fields'][ $group ]['mode'] ) ) {
				$mode = (string) $doc['fields'][ $group ]['mode'];
				$sync = 'images' === $group ? ( 'gallery' === $mode || ( 'main' === $mode && 'image' === $field ) ) : 'none' !== $mode;
				return $this->result( $field, $sync, $state, $level );
			}
		}
		$default = ! FieldCatalog::is( $field, 'default_off' );
		if ( $default && FieldCatalog::is( $field, 'create_only' ) ) {
			$default = 'create_only';
		}
		return array(
			'sync'  => $default,
			'state' => 'inherited',
			'scope' => 'default',
		);
	}

	/**
	 * Whether a field is sent in this payload.
	 *
	 * @param string $field    Field.
	 * @param bool   $creating Whether the payload creates the copy.
	 */
	public function sends( string $field, bool $creating ): bool {
		$sync = $this->field( $field )['sync'];
		return true === $sync || ( 'create_only' === $sync && $creating );
	}

	/**
	 * Mode of a group (`images`, `categories`, `tags`, `brands`, `attributes`), its term map, and what
	 * a store does with terms it does not have. Mode and `missing` each come from the most specific
	 * scope that sets them.
	 *
	 * @param string $group Group.
	 * @return array{mode: string, map: array<string, string>, missing: string}
	 */
	public function group( string $group ): array {
		$mode    = null;
		$map     = array();
		$missing = null;
		foreach ( array_keys( RuleResolver::LEVELS ) as $level ) {
			$setting = (array) ( $this->levels[ $level ]['fields'][ $group ] ?? array() );
			if ( null === $mode && isset( $setting['mode'] ) ) {
				$mode = (string) $setting['mode'];
				$map  = (array) ( $setting['map'] ?? array() );
			}
			if ( null === $missing && isset( $setting['missing'] ) ) {
				$missing = (string) $setting['missing'];
			}
		}
		return array(
			'mode'    => $mode ?? match ( $group ) {
				'images'     => 'gallery',
				'attributes' => 'sync_all',
				default      => 'sync',
			},
			'map'     => $map,
			'missing' => $missing ?? 'create',
		);
	}

	/**
	 * A scalar setting from the most specific scope that sets it (products cannot).
	 *
	 * @param string $key     `inventory_model`, `deletion_policy`, `create_status`, `tax_class_map`, `shipping_class_map`.
	 * @param mixed  $fallback Default.
	 * @return mixed
	 */
	public function setting( string $key, mixed $fallback ): mixed {
		foreach ( array( 'exclusion', 'relationship', 'site', 'network' ) as $level ) {
			if ( isset( $this->levels[ $level ][ $key ] ) ) {
				return $this->levels[ $level ][ $key ];
			}
		}
		return $fallback;
	}

	/**
	 * The price rule in force, if any.
	 *
	 * @return array<string, mixed>|null
	 */
	public function priceRule(): ?array {
		foreach ( array_keys( RuleResolver::LEVELS ) as $level ) {
			$setting = (array) ( $this->levels[ $level ]['fields']['regular_price'] ?? array() );
			if ( isset( $setting['price_rule'] ) ) {
				return (array) $setting['price_rule'];
			}
			if ( false === ( $setting['sync'] ?? null ) || in_array( 'regular_price', (array) ( $this->levels[ $level ]['exclude'] ?? array() ), true ) ) {
				return null;
			}
		}
		return null;
	}

	/**
	 * Whether the product goes to this destination at all.
	 *
	 * @param array<string, mixed> $facts `type`, `category`/`tag`/`brand` (lists of gt_ IDs and slugs),
	 *                                    `sku`, `status`, `stock_status`, `price`, `product_id`.
	 * @return array{eligible: bool, excluded_by: string|null}
	 */
	public function eligibility( array $facts ): array {
		if ( ! empty( $this->levels['product']['excluded'] ) ) {
			return array(
				'eligible'    => false,
				'excluded_by' => 'product',
			);
		}
		$type = (string) ( $facts['type'] ?? '' );
		foreach ( array( 'relationship', 'site', 'network' ) as $level ) {
			if ( isset( $this->levels[ $level ]['product_types']['include'] ) ) {
				if ( 'variation' !== $type && '' !== $type && ! in_array( $type, (array) $this->levels[ $level ]['product_types']['include'], true ) ) {
					return array(
						'eligible'    => false,
						'excluded_by' => $level . ':product_types',
					);
				}
				break;
			}
		}
		foreach ( $this->exclusions() as $e ) {
			if ( 'skip' === $e[1]['action'] && self::matches( (array) $e[1]['when'], $facts ) ) {
				return array(
					'eligible'    => false,
					'excluded_by' => 'rule “' . $e[1]['name'] . '”',
				);
			}
		}
		foreach ( array( 'relationship', 'site', 'network' ) as $level ) {
			if ( isset( $this->levels[ $level ]['product_filter'] ) ) {
				if ( ! self::matches( (array) $this->levels[ $level ]['product_filter'], $facts ) ) {
					return array(
						'eligible'    => false,
						'excluded_by' => $level . ':product_filter',
					);
				}
				break;
			}
		}
		return array(
			'eligible'    => true,
			'excluded_by' => null,
		);
	}

	/**
	 * Enabled named exclusions of every scope, most specific first.
	 *
	 * @return list<array{0: string, 1: array<string, mixed>}> Level and exclusion.
	 */
	public function exclusions(): array {
		$out = array();
		foreach ( array( 'relationship', 'site', 'network' ) as $level ) {
			foreach ( (array) ( $this->levels[ $level ]['exclusions'] ?? array() ) as $x ) {
				if ( ! empty( $x['enabled'] ) ) {
					$out[] = array( $level, (array) $x );
				}
			}
		}
		return $out;
	}

	/**
	 * Whether an exclusion depends on the product beyond skipping it (fields or draft).
	 */
	public function conditional(): bool {
		foreach ( $this->exclusions() as $e ) {
			if ( 'skip' !== $e[1]['action'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * These rules for one product: exclusions that match it keep fields from syncing, or keep the
	 * copy a draft.
	 *
	 * @param array<string, mixed> $facts Product facts (see eligibility()).
	 */
	public function forProduct( array $facts ): self {
		$exclude = array();
		$draft   = false;
		foreach ( $this->exclusions() as $e ) {
			$x = $e[1];
			if ( 'skip' === $x['action'] || ! self::matches( (array) $x['when'], $facts ) ) {
				continue;
			}
			if ( 'fields' === $x['action'] ) {
				$exclude = array_merge( $exclude, (array) ( $x['fields'] ?? array() ) );
			} else {
				// Kept as a draft: created as one, and the source's status never publishes it.
				$draft     = true;
				$exclude[] = 'status';
			}
		}
		if ( array() === $exclude && ! $draft ) {
			return $this;
		}
		$levels              = $this->levels;
		$levels['exclusion'] = array( 'exclude' => array_values( array_unique( $exclude ) ) ) + ( $draft ? array( 'create_status' => 'draft' ) : array() ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Rule document field list, not a query argument.
		return new self( $levels );
	}

	/**
	 * Every applicable field with its resolution (the effective-rules view).
	 *
	 * @param string $type Product type ('' for any).
	 * @return list<array<string, mixed>>
	 */
	public function describe( string $type ): array {
		$out = array();
		foreach ( FieldCatalog::all() as $field ) {
			if ( ! FieldCatalog::appliesTo( $field, $type ) ) {
				continue;
			}
			$r     = $this->field( $field );
			$entry = array(
				'field'  => $field,
				'synced' => $r['sync'],
				'state'  => $r['state'],
				'origin' => array( 'scope' => $r['scope'] ),
			);
			if ( 'regular_price' === $field && null !== $this->priceRule() ) {
				$entry['value'] = array( 'price_rule' => $this->priceRule() );
			}
			$out[] = $entry;
		}
		return $out;
	}

	/**
	 * Evaluate a filter condition.
	 *
	 * @param array<string, mixed> $c     Condition.
	 * @param array<string, mixed> $facts Facts.
	 */
	public static function matches( array $c, array $facts ): bool {
		if ( isset( $c['all'] ) ) {
			foreach ( (array) $c['all'] as $sub ) {
				if ( ! self::matches( (array) $sub, $facts ) ) {
					return false;
				}
			}
			return true;
		}
		if ( isset( $c['any'] ) ) {
			foreach ( (array) $c['any'] as $sub ) {
				if ( self::matches( (array) $sub, $facts ) ) {
					return true;
				}
			}
			return false;
		}
		$have  = $facts[ (string) $c['attr'] ] ?? null;
		$value = $c['value'] ?? null;
		$list  = array_map( 'strval', is_array( $have ) ? $have : ( null === $have ? array() : array( $have ) ) );
		$want  = array_map( 'strval', is_array( $value ) ? $value : array( $value ) );
		$num   = is_numeric( $have ) ? (float) $have : null;
		return match ( (string) $c['op'] ) {
			'in'      => array() !== array_intersect( $list, $want ),
			'not_in'  => array() === array_intersect( $list, $want ),
			'eq'      => in_array( (string) $value, $list, true ),
			'neq'     => ! in_array( (string) $value, $list, true ),
			'lt'      => null !== $num && $num < (float) $value,
			'gt'      => null !== $num && $num > (float) $value,
			'between' => null !== $num && $num >= (float) ( $value[0] ?? 0 ) && $num <= (float) ( $value[1] ?? 0 ),
			'matches'     => is_string( $have ) && self::glob( (string) $value, $have ),
			'not_matches' => ! is_string( $have ) || ! self::glob( (string) $value, $have ),
			default   => false,
		};
	}

	/**
	 * SKU glob with `*` and `?` only (no user regex).
	 *
	 * @param string $pattern Pattern.
	 * @param string $subject SKU.
	 */
	private static function glob( string $pattern, string $subject ): bool {
		$regex = '/^' . str_replace( array( '\*', '\?' ), array( '.*', '.' ), preg_quote( $pattern, '/' ) ) . '$/i';
		return 1 === preg_match( $regex, $subject );
	}

	/**
	 * One field's result; fields needed to create a copy are never fully excluded.
	 *
	 * @param string      $field Field.
	 * @param bool|string $sync  Sync setting.
	 * @param string      $state UI state.
	 * @param string      $scope Level.
	 * @return array{sync: bool|string, state: string, scope: string}
	 */
	private function result( string $field, bool|string $sync, string $state, string $scope ): array {
		if ( false === $sync && FieldCatalog::is( $field, 'required' ) ) {
			// Without it a copy cannot be created; it is written on create only.
			$sync = 'create_only';
		}
		return array(
			'sync'  => $sync,
			'state' => $state,
			'scope' => $scope,
		);
	}
}
