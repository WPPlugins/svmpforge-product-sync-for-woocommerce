<?php
/**
 * Builds a destination's apply request from canonical state (sync-engine §8.3, api-specification §5.2).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Hub\Dispatcher;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\ProductState\ProductStateRepository;
use Svmpforge\ProductSync\Hub\Registry\IdentityMap;
use Svmpforge\ProductSync\Hub\Registry\TermMap;
use Svmpforge\ProductSync\Hub\Relationships\RelationshipRepository;
use Svmpforge\ProductSync\Hub\Rules\EffectiveRules;
use Svmpforge\ProductSync\Hub\Rules\FieldCatalog;
use Svmpforge\ProductSync\Hub\Rules\RuleResolver;
use Svmpforge\ProductSync\Hub\Rules\RuleService;

/**
 * Payloads are computed at dispatch, not at intake: a destination gets every field that changed
 * after its applied version (all fields when it has none), with the source's references translated
 * to global IDs and `refs` resolved to the destination's local IDs.
 */
final class PayloadBuilder {

	/**
	 * Per-delivery rules context.
	 *
	 * @var array<string, array{0: EffectiveRules, 1: array<string, mixed>|null, 2: array<string, mixed>|null}>
	 */
	private array $context = array();

	/**
	 * Constructor.
	 *
	 * @param ProductStateRepository      $states        State.
	 * @param IdentityMap                 $map           Products, variations, media.
	 * @param TermMap                     $terms         Terms.
	 * @param RuleService|null            $rules         Per-destination rules (null: defaults only).
	 * @param RelationshipRepository|null $relationships Relationships (`included_since`).
	 */
	public function __construct(
		private readonly ProductStateRepository $states,
		private readonly IdentityMap $map,
		private readonly TermMap $terms,
		private readonly ?RuleService $rules = null,
		private readonly ?RelationshipRepository $relationships = null
	) {
	}

	/**
	 * Why a delivery must not be sent under the rules in force (null: it may be sent).
	 *
	 * Products the rules exclude are left as they are on the destination (BR-013); stock is not
	 * applied where the inventory model is `independent`.
	 *
	 * @param array<string, mixed> $delivery Delivery row.
	 * @return string|null Reason, for example `site:product_filter` or `inventory_model:independent`.
	 */
	public function exclusion( array $delivery ): ?string {
		list( $rules, $relationship, $parent ) = $this->context( $delivery );
		if ( str_starts_with( (string) $delivery['type'], 'stock.' ) ) {
			if ( null !== $relationship && 'independent' === $rules->setting( 'inventory_model', 'shared' ) ) {
				return 'inventory_model:independent';
			}
			return null;
		}
		if ( null === $parent ) {
			return null;
		}
		$source = $this->map->source( (string) $parent['gpid'] );
		$facts  = null === $this->rules ? array( 'type' => (string) $parent['product_type'] ) : $this->rules->facts( (array) $parent['fields'], (string) $parent['product_type'], (string) $parent['source_site'], (int) ( $source['local_id'] ?? 0 ) );
		$result = $rules->eligibility( $facts );
		return $result['eligible'] ? null : (string) $result['excluded_by'];
	}

	/**
	 * Deletion policy in force for a delivery (default `mirror_trash`, D-23).
	 *
	 * @param array<string, mixed> $delivery Delivery row.
	 */
	public function deletionPolicy( array $delivery ): string {
		return (string) $this->context( $delivery )[0]->setting( 'deletion_policy', 'mirror_trash' );
	}

	/**
	 * Highest rule-set version in force (recorded on the delivery).
	 */
	public function ruleVersion(): int {
		return null === $this->rules ? 0 : $this->rules->version();
	}

	/**
	 * Fields-phase request for a delivery.
	 *
	 * @param array<string, mixed> $delivery Delivery row.
	 * @param array<string, mixed> $event    Event row.
	 * @param array<string, mixed> $extra    Directives to add (stock baseline on create).
	 * @return array<string, mixed>
	 * @throws SyncException With E3301 when a variation's parent is not on the destination yet.
	 */
	public function build( array $delivery, array $event, array $extra = array() ): array {
		$site   = (string) $delivery['site_id'];
		$gid    = (string) $delivery['gpid'];
		$type   = (string) $delivery['type'];
		$copy   = $this->map->row( $gid, $site );
		$source = $this->map->source( $gid );

		$envelope = array(
			'event_id'      => (string) $event['event_id'],
			'type'          => $type,
			'schema'        => 1,
			'emitting_site' => (string) $event['emitting_site'],
			'source_site'   => (string) $event['source_site'],
			'source_id'     => (int) $event['source_id'],
			'gpid'          => null !== $source && '' !== (string) $source['parent_gpid'] ? (string) $source['parent_gpid'] : $gid,
			'gvid'          => str_starts_with( $gid, 'gv_' ) ? $gid : null,
			'version'       => (int) $event['version'],
			'base_version'  => (int) $event['base_version'],
			'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $event['occurred_at'] . ' UTC' ) ),
			'actor'         => array(
				'type'     => (string) $event['actor_type'],
				'id'       => (int) $event['actor_id'] ?: null,
				'order_id' => (int) $event['actor_order_id'] ?: null,
			),
			'full'          => false,
			'fields'        => array(),
			'stock'         => null,
		);
		$refs     = array();
		$warnings = array();

		if ( str_starts_with( $type, 'stock.' ) ) {
			$envelope['gpid']  = $gid;
			$envelope['gvid']  = null;
			$envelope['stock'] = array(
				'target'         => $gid,
				'delta'          => null === $event['stock_delta'] ? null : (int) $event['stock_delta'],
				'set'            => null === $event['stock_set'] ? null : (int) $event['stock_set'],
				'stock_seq'      => (int) $event['stock_seq'],
				'base_stock_seq' => (int) $event['base_stock_seq'],
				'reason'         => (string) $event['stock_reason'],
			);
		} elseif ( in_array( $type, array( 'product.created', 'product.updated', 'variation.created', 'variation.updated' ), true ) ) {
			$state = $this->states->get( $gid );
			if ( null === $state ) {
				throw new SyncException( ErrorCode::ParentMissing, 'No canonical state yet.' );
			}
			$applied             = null === $copy ? 0 : (int) $copy['applied_version'];
			$envelope['version'] = $state['version'];
			$envelope['full']    = 0 === $applied || in_array( (string) ( $delivery['reason'] ?? '' ), array( 'reset', 'resync' ), true );

			list( $rules, $relationship ) = $this->context( $delivery );
			$since                        = json_decode( (string) ( $relationship['included_since'] ?? '' ), true );
			$since                        = is_array( $since ) ? $since : array();

			$fields = array();
			foreach ( $state['fields'] as $field => $value ) {
				// Excluded fields are never added: absent never means empty (spec §16).
				if ( in_array( $field, FieldCatalog::NEVER_SENT, true ) || ! $rules->sends( (string) $field, 0 === $applied ) ) {
					continue;
				}
				if ( $envelope['full'] ) {
					$fields[ $field ] = $value;
					continue;
				}
				$newer = (int) ( $state['field_versions'][ $field ] ?? 0 ) > $applied;
				// A field synced again since a given time never back-fills older changes (spec §16).
				$stale = isset( $since[ $field ] ) && (string) ( $state['field_changed'][ $field ] ?? '' ) < (string) $since[ $field ];
				if ( $newer && ! $stale ) {
					$fields[ $field ] = $value;
				}
			}
			$source_site        = (string) $event['source_site'];
			$envelope['fields'] = $this->applyRules( $this->translate( $fields, $source_site ), $rules, $source_site, $site, $warnings );
			$refs               = $this->refs( $envelope['fields'], $site );
			if ( null !== $envelope['gvid'] ) {
				$parent = $this->map->row( (string) $envelope['gpid'], $site );
				if ( null === $parent ) {
					throw new SyncException( ErrorCode::ParentMissing, 'The parent product is not on this store yet.' );
				}
				$refs['parent_local_id'] = (int) $parent['local_id'];
			}
		}

		return array(
			'delivery_id'     => (string) $delivery['delivery_id'],
			'attempt'         => (int) $delivery['attempts'] + 1,
			'phase'           => 'fields',
			'mode'            => 'normal',
			'event'           => $envelope,
			'target_local_id' => null === $copy ? 0 : (int) $copy['local_id'],
			'refs'            => $refs,
			'directives'      => $this->directives( $delivery, (array) $envelope['fields'], (bool) $envelope['full'] ) + $extra
				+ ( 'reset' === (string) ( $delivery['reason'] ?? '' ) ? array( 'reset_local_edits' => true ) : array() )
				+ ( 'resync' === (string) ( $delivery['reason'] ?? '' ) ? array( 'resync' => true ) : array() ),
		) + ( array() === $warnings ? array() : array( 'hub_warnings' => $warnings ) );
	}

	/**
	 * Directives from the rules: create status, deletion policy, inventory model, attribute terms, and
	 * what to do with categories, tags, brands and shipping classes the store does not have.
	 *
	 * @param array<string, mixed> $delivery Delivery.
	 * @param array<string, mixed> $fields   Fields sent.
	 * @param bool                 $full     Whether the payload creates the copy.
	 * @return array<string, mixed>
	 */
	private function directives( array $delivery, array $fields, bool $full ): array {
		list( $rules, $relationship, $parent ) = $this->context( $delivery );
		$create                                = (string) $rules->setting( 'create_status', 'publish' );
		$restore                               = array();
		if ( 'product.restored' === (string) $delivery['type'] && $rules->sends( 'status', false ) && isset( $parent['fields']['status'] ) ) {
			// WordPress untrashes posts as drafts; a copy that syncs status returns to the source's.
			$restore = array( 'restore_status' => (string) $parent['fields']['status'] );
		}
		if ( $full && isset( $fields['status'] ) && in_array( $fields['status'], array( 'draft', 'pending', 'private', 'publish' ), true ) ) {
			// Status is synced (opted in): the copy starts with the source's status.
			$create = (string) $fields['status'];
		}
		return array(
			'create_status'          => $create,
			'deletion_policy'        => (string) $rules->setting( 'deletion_policy', 'mirror_trash' ),
			'inventory_model'        => (string) $rules->setting( 'inventory_model', 'shared' ),
			'attributes_mode'        => $rules->group( 'attributes' )['mode'],
			'terms_missing'          => array(
				'categories' => $rules->group( 'categories' )['missing'],
				'tags'       => $rules->group( 'tags' )['missing'],
				'brands'     => $rules->group( 'brands' )['missing'],
			),
			'shipping_class_missing' => (string) $rules->setting( 'shipping_class_missing', 'empty' ), // A store without the class still gets the product.
		) + $restore + ( null === $relationship ? array() : array(
			// What the copy may do with local edits, and which fields it proposes back (§3).
			'local_edit_policy' => (string) ( $relationship['local_edit_policy'] ?? 'protect_excluded_only' ),
			'incoming_fields'   => 'two_way' === ( $relationship['mode'] ?? '' ) ? RelationshipRepository::incoming( $relationship ) : array(),
			// Edits to these are the destination's own data, never local edits of synced fields.
			'excluded_fields'   => array_values( array_filter( FieldCatalog::all(), static fn ( string $f ): bool => ! $rules->sends( $f, false ) ) ),
		) );
	}

	/**
	 * Request applying a two-way copy's proposed change to the source product (`mode = resolve`,
	 * sync-modes-and-field-rules §3.4). Built from the proposal's own fields, which intake already
	 * limited to the relationship's `incoming_fields`.
	 *
	 * @param array<string, mixed> $delivery Delivery to the source.
	 * @param array<string, mixed> $event    Proposal event row.
	 * @return array<string, mixed>
	 * @throws SyncException With E3301 when the source product is not known.
	 */
	public function proposal( array $delivery, array $event ): array {
		$gid    = (string) $delivery['gpid'];
		$source = $this->map->source( $gid );
		if ( null === $source || (string) $source['site_id'] !== (string) $delivery['site_id'] ) {
			throw new SyncException( ErrorCode::ParentMissing, 'The source product is not known.' );
		}
		$payload = (string) $event['payload'];
		$payload = json_decode( 'gzip' === (string) $event['payload_encoding'] ? (string) gzinflate( $payload ) : $payload, true );
		return array(
			'delivery_id'     => (string) $delivery['delivery_id'],
			'attempt'         => (int) $delivery['attempts'] + 1,
			'phase'           => 'fields',
			'mode'            => 'resolve',
			'event'           => array(
				'event_id'      => (string) $event['event_id'],
				'type'          => (string) $delivery['type'],
				'schema'        => 1,
				'emitting_site' => (string) $event['emitting_site'],
				'source_site'   => (string) $event['source_site'],
				'source_id'     => (int) $source['local_id'],
				'gpid'          => '' !== (string) $source['parent_gpid'] ? (string) $source['parent_gpid'] : $gid,
				'gvid'          => str_starts_with( $gid, 'gv_' ) ? $gid : null,
				'version'       => (int) $event['version'],
				'base_version'  => (int) $event['base_version'],
				'occurred_at'   => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $event['occurred_at'] . ' UTC' ) ),
				'actor'         => array(
					'type'     => (string) $event['actor_type'],
					'id'       => null,
					'order_id' => null,
				),
				'full'          => false,
				'fields'        => (array) ( is_array( $payload ) ? ( $payload['fields'] ?? array() ) : array() ),
				'stock'         => null,
			),
			'target_local_id' => (int) $source['local_id'],
			'refs'            => array(),
			'directives'      => array( 'proposed_by' => (string) $event['emitting_site'] ),
		);
	}

	/**
	 * Rules, relationship and parent state of a delivery (cached per delivery).
	 *
	 * @param array<string, mixed> $delivery Delivery.
	 * @return array{0: EffectiveRules, 1: array<string, mixed>|null, 2: array<string, mixed>|null}
	 */
	private function context( array $delivery ): array {
		$key = (string) $delivery['delivery_id'] . '|' . ( null === $this->rules ? 0 : $this->rules->version() );
		if ( isset( $this->context[ $key ] ) ) {
			return $this->context[ $key ];
		}
		$site         = (string) $delivery['site_id'];
		$gid          = (string) $delivery['gpid'];
		$source       = $this->map->source( $gid );
		$parent_gid   = null !== $source && '' !== (string) $source['parent_gpid'] ? (string) $source['parent_gpid'] : $gid;
		$parent       = str_starts_with( $parent_gid, 'gp_' ) ? $this->states->get( $parent_gid ) : null;
		$relationship = '' !== (string) ( $delivery['relationship_id'] ?? '' ) && null !== $this->relationships ? $this->relationships->find( (string) $delivery['relationship_id'] ) : null;
		$product      = is_array( $parent['fields']['svmp_rules'] ?? null ) ? $parent['fields']['svmp_rules'] : null;
		$rules        = null === $this->rules ? RuleResolver::resolve( null, null, null, null, $site ) : $this->rules->effective( $relationship, $site, $product );
		if ( null !== $this->rules && null !== $parent && $rules->conditional() ) {
			// Named exclusions that keep fields back or create drafts depend on the product.
			$owner = $this->map->source( $parent_gid );
			$rules = $rules->forProduct( $this->rules->facts( (array) $parent['fields'], (string) $parent['product_type'], (string) $parent['source_site'], (int) ( $owner['local_id'] ?? 0 ) ) );
		}
		if ( count( $this->context ) > 500 ) {
			$this->context = array();
		}
		$this->context[ $key ] = array( $rules, $relationship, null === $parent ? null : $parent + array( 'gpid' => $parent_gid ) );
		return $this->context[ $key ];
	}

	/**
	 * Per-destination changes to translated fields: term maps, tax and shipping class maps, the
	 * currency guard and price rules (sync-modes-and-field-rules §6.2).
	 *
	 * @param array<string, mixed> $fields   Translated fields.
	 * @param EffectiveRules       $rules    Rules.
	 * @param string               $source   Source site.
	 * @param string               $site     Destination.
	 * @param string[]             $warnings Warnings (updated).
	 * @return array<string, mixed>
	 */
	private function applyRules( array $fields, EffectiveRules $rules, string $source, string $site, array &$warnings ): array {
		foreach ( array( 'categories', 'tags', 'brands' ) as $group ) {
			$g = $rules->group( $group );
			if ( 'map' !== $g['mode'] || ! isset( $fields[ $group ] ) ) {
				continue;
			}
			foreach ( (array) $fields[ $group ] as $i => $term ) {
				foreach ( array( 'gtid', 'parent_gtid' ) as $key ) {
					if ( isset( $term[ $key ], $g['map'][ $term[ $key ] ] ) ) {
						$fields[ $group ][ $i ][ $key ] = $g['map'][ $term[ $key ] ];
					}
				}
			}
		}
		foreach ( array(
			'tax_class'      => 'tax_class_map',
			'shipping_class' => 'shipping_class_map',
		) as $field => $setting ) {
			$map = (array) $rules->setting( $setting, array() );
			if ( isset( $fields[ $field ] ) && is_string( $fields[ $field ] ) && isset( $map[ $fields[ $field ] ] ) ) {
				$fields[ $field ] = $map[ $fields[ $field ] ];
			}
		}

		$price_fields = array( 'regular_price', 'sale_price', 'date_on_sale_from_gmt', 'date_on_sale_to_gmt' );
		if ( array() === array_intersect_key( $fields, array_flip( $price_fields ) ) ) {
			return $fields;
		}
		$rule = $rules->priceRule();
		if ( null === $rule || ! empty( $rule['currency_guard'] ) ) {
			$currencies = $this->currencies( $source, $site );
			if ( null === $rule && '' !== $currencies[0] && '' !== $currencies[1] && $currencies[0] !== $currencies[1] ) {
				// Different currencies and no price rule: never send a number in the wrong currency.
				foreach ( $price_fields as $f ) {
					unset( $fields[ $f ] );
				}
				$warnings[] = 'currency_mismatch';
				return $fields;
			}
		}
		if ( null === $rule ) {
			return $fields;
		}
		foreach ( array( 'regular_price', 'sale_price' ) as $f ) {
			if ( isset( $fields[ $f ] ) && is_numeric( $fields[ $f ] ) ) {
				$fields[ $f ] = self::price( (float) $fields[ $f ], $rule );
			}
		}
		if ( isset( $fields['sale_price'], $fields['regular_price'] ) && '' !== $fields['sale_price'] && '' !== $fields['regular_price'] && (float) $fields['sale_price'] >= (float) $fields['regular_price'] ) {
			// Rounding pushed the sale price up to the regular price: no sale rather than a fake one.
			$fields['sale_price'] = '';
			$warnings[]           = 'sale_not_below_regular';
		}
		return $fields;
	}

	/**
	 * Apply a price rule: multiplier, then add, then rounding. A rounding of 0.5 or more is an ending
	 * (0.99 → 12.99), a smaller one is a step (0.05 → nearest 0.05) [P].
	 *
	 * @param float                $price Price.
	 * @param array<string, mixed> $rule  Rule.
	 */
	public static function price( float $price, array $rule ): string {
		$value = $price * (float) ( $rule['multiplier'] ?? 1 ) + (float) ( $rule['add'] ?? 0 );
		$round = (float) ( $rule['rounding'] ?? 0 );
		if ( $round >= 0.5 ) {
			$value = floor( $value ) + $round;
		} elseif ( $round > 0 ) {
			$value = round( $value / $round ) * $round;
		}
		return number_format( max( 0.0, $value ), 2, '.', '' );
	}

	/**
	 * Base currencies of two stores (as reported at pairing).
	 *
	 * @param string $source Source.
	 * @param string $site   Destination.
	 * @return array{0: string, 1: string}
	 */
	private function currencies( string $source, string $site ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT site_id, currency FROM %i WHERE site_id IN (%s, %s)",$wpdb->prefix . 'svmp_sites', $source, $site ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$by   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$by[ (string) $row['site_id'] ] = strtoupper( (string) $row['currency'] );
		}
		return array( $by[ $source ] ?? '', $by[ $site ] ?? '' );
	}

	/**
	 * Translate source references to global IDs (mapping §1.2).
	 *
	 * @param array<string, mixed> $fields Fields in source terms.
	 * @param string               $site   Source site.
	 * @return array<string, mixed>
	 */
	public function translate( array $fields, string $site ): array {
		foreach ( array(
			'categories' => 'product_cat',
			'tags'       => 'product_tag',
			'brands'     => 'product_brand',
		) as $field => $taxonomy ) {
			if ( isset( $fields[ $field ] ) ) {
				$fields[ $field ] = $this->termList( (array) $fields[ $field ], $taxonomy, $site );
			}
		}
		if ( isset( $fields['attributes'] ) && is_array( $fields['attributes'] ) && array_is_list( $fields['attributes'] ) ) {
			foreach ( $fields['attributes'] as $i => $attribute ) {
				if ( ! empty( $attribute['is_taxonomy'] ) ) {
					$fields['attributes'][ $i ]['taxonomy'] = (string) $attribute['name'];
					$fields['attributes'][ $i ]['options']  = array_map(
						fn ( $o ) => array(
							'gtid' => $this->terms->gtid( $site, (string) $attribute['name'], (int) $o['term_id'], (string) $o['slug'], (string) $o['name'] ),
							'slug' => (string) $o['slug'],
							'name' => (string) $o['name'],
						),
						(array) $attribute['options']
					);
				}
			}
		}
		foreach ( array( 'image' ) as $field ) {
			if ( array_key_exists( $field, $fields ) ) {
				$fields[ $field ] = null === $fields[ $field ] ? null : $this->mediaObject( (array) $fields[ $field ], $site );
			}
		}
		if ( isset( $fields['gallery'] ) ) {
			$fields['gallery'] = array_values( array_map( fn ( $m ) => $this->mediaObject( (array) $m, $site ), (array) $fields['gallery'] ) );
		}
		foreach ( array(
			'upsell_ids'     => 'upsell_gpids',
			'cross_sell_ids' => 'cross_sell_gpids',
			'grouped_ids'    => 'grouped_gpids',
		) as $from => $to ) {
			if ( array_key_exists( $from, $fields ) ) {
				$fields[ $to ] = $this->gpids( (array) $fields[ $from ], $site, 'product' );
				unset( $fields[ $from ] );
			}
		}
		if ( array_key_exists( 'variations', $fields ) ) {
			$fields['variation_gvids'] = $this->gpids( (array) $fields['variations'], $site, 'variation' );
			unset( $fields['variations'] );
		}
		return $fields;
	}

	/**
	 * Destination local IDs for every global ID in a payload.
	 *
	 * @param array<string, mixed> $fields Translated fields.
	 * @param string               $site   Destination.
	 * @return array<string, mixed>
	 */
	private function refs( array $fields, string $site ): array {
		$gtids = array();
		foreach ( array( 'categories', 'tags', 'brands' ) as $field ) {
			foreach ( (array) ( $fields[ $field ] ?? array() ) as $term ) {
				$gtids[] = (string) $term['gtid'];
			}
		}
		foreach ( (array) ( $fields['attributes'] ?? array() ) as $attribute ) {
			foreach ( ! empty( $attribute['is_taxonomy'] ) ? (array) $attribute['options'] : array() as $option ) {
				$gtids[] = (string) $option['gtid'];
			}
		}
		$gmids = array();
		foreach ( array_merge( array( $fields['image'] ?? null ), (array) ( $fields['gallery'] ?? array() ) ) as $media ) {
			if ( is_array( $media ) ) {
				$gmids[] = (string) $media['gmid'];
			}
		}
		$gpids = array_merge( (array) ( $fields['upsell_gpids'] ?? array() ), (array) ( $fields['cross_sell_gpids'] ?? array() ), (array) ( $fields['grouped_gpids'] ?? array() ) );
		return array(
			'terms'    => $this->terms->locals( $gtids, $site ),
			'media'    => $this->map->locals( $gmids, $site ),
			'products' => $this->map->locals( $gpids, $site ),
		);
	}

	/**
	 * Term list in the destination shape, parents before children.
	 *
	 * @param list<array<string, mixed>> $terms    Source terms `{term_id, slug, name, parent}`.
	 * @param string                     $taxonomy Taxonomy.
	 * @param string                     $site     Source site.
	 * @return list<array{gtid: string, slug: string, name: string, parent_gtid: string}>
	 */
	private function termList( array $terms, string $taxonomy, string $site ): array {
		$by_id = array();
		foreach ( $terms as $term ) {
			$by_id[ (int) $term['term_id'] ] = $term;
		}
		$depth = static function ( int $id ) use ( &$depth, $by_id ): int {
			$parent = (int) ( $by_id[ $id ]['parent'] ?? 0 );
			return isset( $by_id[ $parent ] ) && $parent !== $id ? 1 + $depth( $parent ) : 0;
		};
		uasort( $by_id, static fn ( $a, $b ) => $depth( (int) $a['term_id'] ) <=> $depth( (int) $b['term_id'] ) );

		$out   = array();
		$gtids = array();
		foreach ( $by_id as $id => $term ) {
			$parent       = (int) ( $term['parent'] ?? 0 );
			$parent_gtid  = $gtids[ $parent ] ?? '';
			$gtids[ $id ] = $this->terms->gtid( $site, $taxonomy, $id, (string) $term['slug'], (string) $term['name'], $parent_gtid );
			$out[]        = array(
				'gtid'        => $gtids[ $id ],
				'slug'        => (string) $term['slug'],
				'name'        => (string) $term['name'],
				'parent_gtid' => $parent_gtid,
			);
		}
		return $out;
	}

	/**
	 * Media object with its global ID.
	 *
	 * @param array<string, mixed> $media Source media object.
	 * @param string               $site  Source site.
	 * @return array<string, mixed>
	 */
	private function mediaObject( array $media, string $site ): array {
		$media['gmid'] = $this->map->media( $site, (int) ( $media['source_id'] ?? 0 ), (string) ( $media['sha256'] ?? '' ) );
		unset( $media['source_id'] );
		return $media;
	}

	/**
	 * Global IDs of source objects (unknown ones are dropped: they are not synced yet).
	 *
	 * @param list<int|string> $ids  Source local IDs.
	 * @param string           $site Source site.
	 * @param string           $kind `product` or `variation`.
	 * @return list<string>
	 */
	private function gpids( array $ids, string $site, string $kind ): array {
		$out = array();
		foreach ( $ids as $id ) {
			$gid = $this->map->find( $site, $kind, (int) $id );
			if ( null !== $gid ) {
				$out[] = $gid;
			}
		}
		return $out;
	}
}
