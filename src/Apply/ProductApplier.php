<?php
/**
 * Applies a product or variation payload through WooCommerce CRUD (woocommerce-product-mapping §9).
 *
 * @package Svmpforge\ProductSync
 */

declare( strict_types=1 );

namespace Svmpforge\ProductSync\Apply;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for REST JSON, WP-CLI and logs; the admin screens show them with textContent, never as HTML.

use Svmpforge\ProductSync\Detection\CopyEdits;
use Svmpforge\ProductSync\Detection\DurableCapture;
use Svmpforge\ProductSync\Detection\FieldHasher;
use Svmpforge\ProductSync\Errors\ErrorCode;
use Svmpforge\ProductSync\Errors\SyncException;
use Svmpforge\ProductSync\Hub\Rules\FieldCatalog;
use Svmpforge\ProductSync\Outbox\LocalMap;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Variation;

/**
 * Only keys present in the payload are written (absent never means empty, spec §16). Fields whose
 * value equals the last applied value are skipped (no-op suppression, spec §5.3 rule 1). Must run
 * inside ApplyContext.
 */
final class ProductApplier {

	/** Classes per product type (mapping §2). */
	private const CLASSES = array(
		'simple'   => 'WC_Product_Simple',
		'variable' => 'WC_Product_Variable',
		'grouped'  => 'WC_Product_Grouped',
		'external' => 'WC_Product_External',
	);

	/** Fields that are not applied by a setter in the main loop. */
	private const SPECIAL = array( 'type', 'slug', 'categories', 'tags', 'brands', 'attributes', 'default_attributes', 'image', 'gallery', 'variation_gvids', 'upsell_gpids', 'cross_sell_gpids', 'grouped_gpids', 'stock_quantity' );

	/**
	 * Warnings collected while applying.
	 *
	 * @var list<array{code: string, field: string}>
	 */
	private array $warnings = array();

	/**
	 * Media that the media phase must fetch: gmid => media object.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $media_pending = array();

	/**
	 * Whether attribute terms missing on this store are skipped instead of created
	 * (`attributes_mode = existing_terms_only`, canonical spec §16).
	 *
	 * @var bool
	 */
	private bool $existing_terms_only = false;

	/**
	 * What to do with categories, tags and brands this store does not have: group => create|fail|skip.
	 *
	 * @var array<string, string>
	 */
	private array $terms_missing = array();

	/**
	 * Whether a shipping class this store does not have leaves the product without one (instead of E3105).
	 *
	 * @var bool
	 */
	private bool $shipping_class_empty = false;

	/**
	 * Variable products whose variations changed in the current batch (null outside a batch).
	 *
	 * @var array<int, true>|null
	 */
	private ?array $parents = null;

	/**
	 * Constructor.
	 *
	 * @param CopyEdits|null $edits Local edit tracking (null: no baseline, no policies).
	 */
	public function __construct( private readonly ?CopyEdits $edits = null ) {
	}

	/**
	 * Apply a product or variation.
	 *
	 * @param array<string, mixed> $event      Event (`type`, `gpid`, `gvid`, `version`, `fields`, `full`, `source_site`, `source_id`).
	 * @param int                  $target     Hub hint: local ID, 0 when unknown.
	 * @param array<string, mixed> $refs       Hub refs.
	 * @param array<string, mixed> $directives Directives (`create_status`, `inventory_model`, `stock_baseline_seq`,
	 *                                         `local_edit_policy`, `incoming_fields`).
	 * @return array<string, mixed> Result.
	 * @throws SyncException On validation or mapping failures.
	 */
	public function apply( array $event, int $target, array $refs, array $directives ): array {
		$this->warnings             = array();
		$this->media_pending        = array();
		$this->existing_terms_only  = 'existing_terms_only' === ( $directives['attributes_mode'] ?? '' );
		$this->terms_missing        = array_map( 'strval', (array) ( $directives['terms_missing'] ?? array() ) );
		$this->shipping_class_empty = 'empty' === ( $directives['shipping_class_missing'] ?? '' );

		$is_variation = str_starts_with( (string) $event['type'], 'variation.' );
		$gid          = (string) ( $is_variation ? $event['gvid'] : $event['gpid'] );
		$fields       = (array) ( $event['fields'] ?? array() );
		$version      = (int) $event['version'];
		$product      = $this->locate( $gid, $target );

		// A reset (sync-modes-and-field-rules §3.3) re-applies the version this copy already holds.
		$reset = ! empty( $directives['reset_local_edits'] );
		$again = $reset || ! empty( $directives['resync'] );
		$held  = null === $product ? 0 : (int) $product->get_meta( DurableCapture::META_VERSION );
		if ( null !== $product && ( $version < $held || ( $version === $held && ! $again ) ) ) {
			return array(
				'status'          => 'skipped_stale',
				'local_id'        => $product->get_id(),
				'applied_version' => (int) $product->get_meta( DurableCapture::META_VERSION ),
			);
		}
		if ( null !== $product && 'copy' !== $product->get_meta( DurableCapture::META_ROLE ) ) {
			// Never overwrite a local product the Hub did not create or link as a copy.
			throw new SyncException( ErrorCode::IdentityConflict, 'The target is not a copy on this store.', array( 'local_id' => $product->get_id() ) );
		}

		if ( null === $product && $is_variation ) {
			// A linked product's own variations are adopted by SKU instead of duplicated (spec §17.3 step 2).
			$product = $this->adoptVariation( $gid, (int) ( $refs['parent_local_id'] ?? 0 ), (string) ( $fields['sku'] ?? '' ), $event );
		}
		$creating = null === $product;
		if ( $is_variation ) {
			$product = $this->variationObject( $product, $refs );
		} else {
			$product = $this->productObject( $product, (string) ( $fields['type'] ?? '' ) );
		}

		// No-op suppression: skip fields whose value equals the last applied one, or the copy's own
		// current value (a two-way change coming back from the source, spec §15).
		$previous = json_decode( (string) $product->get_meta( DurableCapture::META_HASHES ), true );
		$previous = is_array( $previous ) ? $previous : array();
		$local    = $creating ? array() : json_decode( (string) $product->get_meta( CopyEdits::META_LOCAL ), true );
		$local    = is_array( $local ) ? $local : array();
		$policy   = in_array( $directives['local_edit_policy'] ?? '', CopyEdits::POLICIES, true ) ? (string) $directives['local_edit_policy'] : 'protect_excluded_only';
		$modified = $creating || $reset ? array() : CopyEdits::modified( $product->get_id() );
		if ( $reset ) {
			// Forget local edits: every field is compared with the source's value again.
			$previous = array();
			$local    = array();
		}
		$hashes  = array();
		$write   = array();
		$skipped = array();
		$kept    = array();
		foreach ( $fields as $field => $value ) {
			if ( 'allow_and_keep' === $policy && isset( $modified[ $field ] ) ) {
				// Edited here under allow_and_keep: the field is this store's for this product.
				$kept[] = $field;
				continue;
			}
			$hashes[ $field ] = FieldHasher::hash( (string) $field, $value );
			if ( ! $creating && ( ( $previous[ $field ] ?? null ) === $hashes[ $field ] || ( $local[ $field ] ?? null ) === $hashes[ $field ] ) ) {
				$skipped[] = $field;
			} else {
				$write[ $field ] = $value;
			}
		}
		// The source's value now stands for every field it sent and this store did not keep; fields
		// the rules exclude are this store's own data, even if edited before it knew.
		$modified = array_diff_key( $modified, $hashes, array_flip( array_map( 'strval', (array) ( $directives['excluded_fields'] ?? array() ) ) ) );

		if ( $creating ) {
			$this->initCopy( $product, $gid, $event, $fields, $directives );
			// The create status replaces the source status, so the source value was not applied.
			unset( $hashes['status'] );
		}
		$this->setProps( $product, $write, $creating );
		if ( $is_variation && array_key_exists( 'attributes', $write ) ) {
			$product->set_attributes( $this->variationAttributes( (array) $write['attributes'] ) );
		}

		$terms = new TermResolver( (array) ( $refs['terms'] ?? array() ) );
		if ( ! $is_variation ) {
			$this->setRelations( $product, $write, $refs, $terms );
		}
		$this->setImages( $product, $write, (array) ( $refs['media'] ?? array() ) );

		$directed = $this->directedMeta( $directives );

		if ( array() !== $write || $creating ) {
			foreach ( $directed as $key => $value ) {
				$product->update_meta_data( $key, $value );
			}
			if ( $product->save() <= 0 ) {
				throw new SyncException( ErrorCode::ApplyException, 'WooCommerce did not save the product.' );
			}
			// At once: a retry after anything below failing finds this product again.
			LocalMap::put( $gid, $is_variation ? 'variation' : 'product', $product->get_id(), $is_variation ? $product->get_parent_id() : 0, 'copy' );
		} else {
			// Nothing changed: no product save hooks.
			foreach ( $directed as $key => $value ) {
				update_post_meta( $product->get_id(), $key, $value );
			}
		}
		if ( ! $creating ) {
			CopyEdits::setModified( $product->get_id(), $modified );
		}

		if ( ! $is_variation && array_key_exists( 'brands', $write ) && taxonomy_exists( 'product_brand' ) ) {
			wp_set_object_terms( $product->get_id(), $this->termIds( $terms, 'brands', 'product_brand', (array) $write['brands'] ), 'product_brand' );
		}
		if ( $is_variation && null !== $this->parents ) {
			// In a batch the parent is synced once, after its last variation.
			$this->parents[ $product->get_parent_id() ] = true;
		} elseif ( $is_variation ) {
			\WC_Product_Variable::sync( $product->get_parent_id() );
		}
		wc_delete_product_transients( $product->get_id() );
		// The version and hashes last: a create or update that stopped halfway is applied again
		// in full by the retry, instead of being taken as already there.
		update_post_meta( $product->get_id(), DurableCapture::META_VERSION, $version );
		update_post_meta( $product->get_id(), DurableCapture::META_HASHES, (string) wp_json_encode( array_merge( $previous, $hashes ) ) );
		update_post_meta( $product->get_id(), DurableCapture::META_HASH, FieldHasher::stateHash( array_merge( $previous, $hashes ) ) );
		// What this store now holds is the reference for detecting local edits.
		$this->edits?->baseline( $product->get_id() );
		if ( $is_variation && null === $this->parents ) {
			$this->edits?->baseline( $product->get_parent_id() );
		}

		return array(
			'status'                   => 'applied',
			'local_id'                 => $product->get_id(),
			'applied_version'          => $version,
			'local_hash'               => FieldHasher::stateHash( array_merge( $previous, $hashes ) ),
			'fields_written'           => array_keys( $write ),
			'fields_skipped_unchanged' => $skipped,
			'fields_kept_local'        => $kept,
			'modified_fields'          => array_keys( $modified ),
			'created'                  => $creating,
			'terms_linked'             => $terms->linked(),
			'media_pending'            => count( $this->media_pending ),
			'media'                    => array_values( $this->media_pending ),
			'warnings'                 => $this->warnings,
		);
	}

	/**
	 * Apply a change proposed by a two-way copy to this store's own product (`mode = resolve`,
	 * sync-modes-and-field-rules §3.4). Only fields that may come back are written; the caller
	 * then records a normal change, so this store emits the next version to every copy.
	 *
	 * @param array<string, mixed> $event  Event (`type`, `gpid`, `gvid`, `fields`).
	 * @param int                  $target Local ID of the source product.
	 * @return array<string, mixed> Result with `emit` (whether anything changed).
	 * @throws SyncException With E3002 when the target is not this store's product, E3301 when it is gone.
	 */
	public function resolve( array $event, int $target ): array {
		$this->warnings = array();
		$is_variation   = str_starts_with( (string) $event['type'], 'variation.' );
		$gid            = (string) ( $is_variation ? $event['gvid'] : $event['gpid'] );
		$product        = $target > 0 ? wc_get_product( $target ) : null;
		if ( ! $product instanceof WC_Product ) {
			throw new SyncException( ErrorCode::ParentMissing, 'The product is not on this store.' );
		}
		if ( $product->get_meta( DurableCapture::META_GPID ) !== $gid || in_array( (string) $product->get_meta( DurableCapture::META_ROLE ), array( 'copy', 'detached' ), true ) ) {
			throw new SyncException( ErrorCode::IdentityConflict, 'The target is not this store\'s own product.', array( 'local_id' => $target ) );
		}
		$write   = array();
		$ignored = array();
		foreach ( (array) ( $event['fields'] ?? array() ) as $field => $value ) {
			if ( ! FieldCatalog::canComeBack( (string) $field ) ) {
				$ignored[] = (string) $field;
				continue;
			}
			$write[ $field ] = $value;
		}
		if ( array() !== $write ) {
			$this->setProps( $product, $write, false );
			$product->save();
			wc_delete_product_transients( $product->get_id() );
		}
		return array(
			'status'          => 'applied',
			'local_id'        => $product->get_id(),
			'parent_id'       => $is_variation ? $product->get_parent_id() : 0,
			'applied_version' => (int) $product->get_meta( DurableCapture::META_VERSION ),
			'fields_written'  => array_keys( $write ),
			'fields_ignored'  => $ignored,
			'emit'            => array() !== $write,
			'warnings'        => $this->warnings,
		);
	}

	/**
	 * Link an existing local product or variation to a global ID (`mode = link`, spec §17.3 step 2):
	 * identity meta only, no field writes. The next delivery applies the source's fields to it.
	 *
	 * @param array<string, mixed> $link `{ local_id, gid, source_site, source_id }`.
	 * @return array<string, mixed>
	 * @throws SyncException With E3002 when the product is linked to another global ID or is this store's own synced product.
	 */
	public function link( array $link ): array {
		$local   = (int) ( $link['local_id'] ?? 0 );
		$gid     = (string) ( $link['gid'] ?? '' );
		$product = $local > 0 ? wc_get_product( $local ) : null;
		if ( ! $product instanceof WC_Product || ! preg_match( '/^g[pv]_[0-9A-HJKMNP-TV-Z]{26}$/', $gid ) ) {
			throw new SyncException( ErrorCode::InvalidField, 'Unknown product or global ID.' );
		}
		$existing = (string) $product->get_meta( DurableCapture::META_GPID );
		if ( '' !== $existing && $existing !== $gid ) {
			// The Hub relinks a product whose ID it no longer uses (left from before a reset or from
			// another Hub, or this store's own product that is the source of nothing) by naming it.
			if ( (string) ( $link['from_gid'] ?? '' ) !== $existing ) {
				throw new SyncException( ErrorCode::IdentityConflict, 'The product is linked to another global ID.', array( 'local_id' => $local ) );
			}
			$this->forgetIdentity( $product );
		}
		$is_variation = $product instanceof WC_Product_Variation;
		foreach ( array(
			DurableCapture::META_GPID => $gid,
			DurableCapture::META_ROLE => 'copy',
			'_svmp_source_site'       => (string) ( $link['source_site'] ?? '' ),
			'_svmp_source_id'         => (int) ( $link['source_id'] ?? 0 ),
		) as $key => $value ) {
			update_post_meta( $local, $key, $value );
		}
		LocalMap::put( $gid, $is_variation ? 'variation' : 'product', $local, $is_variation ? $product->get_parent_id() : 0, 'copy' );
		return array(
			'status'   => 'linked',
			'local_id' => $local,
		);
	}

	/**
	 * Start a batch: variable products are synced once at its end instead of after each variation
	 * (a parent sync is a full product save with every save hook).
	 */
	public function deferParents(): void {
		$this->parents = array();
	}

	/**
	 * End a batch: sync each variable product whose variations changed, once, and record it as
	 * the reference for local edits. WooCommerce's own deferred sync of them is then not needed.
	 */
	public function syncParents(): void {
		$parents       = array_keys( (array) $this->parents );
		$this->parents = null;
		foreach ( $parents as $parent_id ) {
			if ( $parent_id > 0 ) {
				\WC_Product_Variable::sync( $parent_id );
				$this->edits?->baseline( $parent_id );
			}
		}
		if ( array() !== $parents && ! empty( $GLOBALS['wc_deferred_product_sync'] ) ) {
			$GLOBALS['wc_deferred_product_sync'] = array_values( array_diff( wp_parse_id_list( $GLOBALS['wc_deferred_product_sync'] ), $parents ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce's own list.
		}
	}

	/**
	 * Drop a product's old sync identity before it is linked again: its IDs, version, hashes and
	 * local edit record, stock sequence, and its changes still waiting to be sent, on the product
	 * and its variations (which are then adopted by SKU like those of any linked product).
	 *
	 * @param WC_Product $product Product.
	 */
	private function forgetIdentity( WC_Product $product ): void {
		global $wpdb;
		$ids  = array_values( array_unique( array_merge( array( $product->get_id() ), array_map( 'intval', $product->get_children() ) ) ) );
		$keys = array( DurableCapture::META_GPID, DurableCapture::META_ROLE, DurableCapture::META_VERSION, DurableCapture::META_HASHES, DurableCapture::META_HASH, DurableCapture::META_DIRTY, DurableCapture::META_BASELINE, DurableCapture::META_SEQ, CopyEdits::META_LOCAL, CopyEdits::META_MODIFIED, CopyEdits::META_POLICY, CopyEdits::META_INCOMING, CopyEdits::META_EXCLUDED, '_svmp_source_site', '_svmp_source_id' );
		foreach ( $ids as $id ) {
			foreach ( $keys as $key ) {
				delete_post_meta( $id, $key );
			}
		}
		LocalMap::forget( $product->get_id() );
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE object_id IN (" . $in . ") AND status IN ('collecting','ready')",array_merge( array( $wpdb->prefix . 'svmp_outbox' ), $ids )) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.NotPrepared -- Plugin table; placeholders built above.
		$product->read_meta_data( true );
	}

	/**
	 * An unlinked variation of the parent with the same SKU, adopted as the copy of `$gid`.
	 *
	 * @param string               $gid    GVID.
	 * @param int                  $parent_id Parent copy.
	 * @param string               $sku    Source SKU.
	 * @param array<string, mixed> $event  Event.
	 */
	private function adoptVariation( string $gid, int $parent_id, string $sku, array $event ): ?WC_Product {
		$sku = trim( $sku );
		if ( $parent_id <= 0 || '' === $sku ) {
			return null;
		}
		$product = wc_get_product( $parent_id );
		if ( ! $product instanceof WC_Product || ! $product->is_type( 'variable' ) ) {
			return null;
		}
		foreach ( $product->get_children() as $child ) {
			$variation = wc_get_product( (int) $child );
			if ( $variation instanceof WC_Product_Variation && in_array( (string) $variation->get_meta( DurableCapture::META_GPID ), array( '', $gid ), true ) && trim( (string) $variation->get_sku( 'edit' ) ) === $sku ) {
				$this->link(
					array(
						'local_id'    => $variation->get_id(),
						'gid'         => $gid,
						'source_site' => (string) ( $event['source_site'] ?? '' ),
						'source_id'   => (int) ( $event['source_id'] ?? 0 ),
					)
				);
				return wc_get_product( $variation->get_id() );
			}
		}
		return null;
	}

	/**
	 * Meta recorded on a copy from the Hub's directives: its edit policy and the fields it controls.
	 *
	 * @param array<string, mixed> $directives Directives.
	 * @return array<string, string>
	 */
	private function directedMeta( array $directives ): array {
		$out = array();
		if ( isset( $directives['local_edit_policy'] ) && in_array( $directives['local_edit_policy'], CopyEdits::POLICIES, true ) ) {
			$out[ CopyEdits::META_POLICY ] = (string) $directives['local_edit_policy'];
		}
		foreach ( array(
			'incoming_fields' => CopyEdits::META_INCOMING,
			'excluded_fields' => CopyEdits::META_EXCLUDED,
		) as $directive => $key ) {
			if ( array_key_exists( $directive, $directives ) ) {
				$out[ $key ] = (string) wp_json_encode( array_values( array_map( 'strval', (array) $directives[ $directive ] ) ) );
			}
		}
		return $out;
	}

	/**
	 * Find the local copy: the Hub's hint if it carries the same global ID, else the local map.
	 *
	 * @param string $gid    Global ID.
	 * @param int    $target Hint.
	 * @throws SyncException With E3002 when the hint points at another object.
	 */
	private function locate( string $gid, int $target ): ?WC_Product {
		if ( $target > 0 ) {
			$product = wc_get_product( $target );
			if ( ! $product instanceof WC_Product ) {
				return null;
			}
			if ( $product->get_meta( DurableCapture::META_GPID ) !== $gid ) {
				throw new SyncException( ErrorCode::IdentityConflict, 'The target product is linked to another global ID.', array( 'local_id' => $target ) );
			}
			return $product;
		}
		global $wpdb;
		$local = (int) $wpdb->get_var( $wpdb->prepare( "SELECT local_id FROM %i WHERE gid = %s",$wpdb->prefix . 'svmp_local_map', $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin table.
		$found = $local > 0 ? wc_get_product( $local ) : null;
		if ( $found instanceof WC_Product && $found->get_meta( DurableCapture::META_GPID ) === $gid ) {
			return $found;
		}
		// A create that stopped after the save (a timeout, a failing hook) left a product with this
		// global ID but no map row: the retry continues with it instead of creating a second one.
		$local = (int) $wpdb->get_var( $wpdb->prepare( "SELECT pm.post_id FROM %i pm JOIN %i p ON p.ID = pm.post_id AND p.post_type IN ('product','product_variation') AND p.post_status <> 'trash' WHERE pm.meta_key = %s AND pm.meta_value = %s ORDER BY pm.post_id LIMIT 1",$wpdb->postmeta,$wpdb->posts, DurableCapture::META_GPID, $gid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.SlowDBQuery -- Only when the map has no row.
		$found = $local > 0 ? wc_get_product( $local ) : null;
		if ( ! $found instanceof WC_Product || 'copy' !== (string) $found->get_meta( DurableCapture::META_ROLE ) ) {
			return null;
		}
		LocalMap::put( $gid, $found instanceof WC_Product_Variation ? 'variation' : 'product', $found->get_id(), $found instanceof WC_Product_Variation ? $found->get_parent_id() : 0, 'copy' );
		return $found;
	}

	/**
	 * Product object of the right class, converting the type when it changed (mapping §4).
	 *
	 * @param WC_Product|null $product Existing copy.
	 * @param string          $type    Incoming type ('' = keep).
	 * @throws SyncException With E3103 for an unsupported type.
	 */
	private function productObject( ?WC_Product $product, string $type ): WC_Product {
		if ( '' === $type ) {
			if ( null === $product ) {
				throw new SyncException( ErrorCode::MissingField, 'type is required to create a product.' );
			}
			return $product;
		}
		if ( ! isset( self::CLASSES[ $type ] ) ) {
			throw new SyncException( ErrorCode::UnsupportedType, sprintf( 'Product type %s is not supported here.', $type ) );
		}
		if ( null === $product ) {
			$class = self::CLASSES[ $type ];
			return new $class();
		}
		if ( $product->get_type() === $type ) {
			return $product;
		}
		$class = \WC_Product_Factory::get_product_classname( $product->get_id(), $type );
		return new $class( $product->get_id() );
	}

	/**
	 * Variation object under its mapped parent.
	 *
	 * @param WC_Product|null      $variation Existing copy.
	 * @param array<string, mixed> $refs      Refs with `parent_local_id`.
	 * @throws SyncException With E3301 when the parent is not on this store yet.
	 */
	private function variationObject( ?WC_Product $variation, array $refs ): WC_Product_Variation {
		if ( $variation instanceof WC_Product_Variation ) {
			return $variation;
		}
		$parent = wc_get_product( (int) ( $refs['parent_local_id'] ?? 0 ) );
		if ( ! $parent instanceof WC_Product || ! $parent->is_type( 'variable' ) ) {
			throw new SyncException( ErrorCode::ParentMissing, 'The parent product is not on this store yet.' );
		}
		$new = new WC_Product_Variation();
		$new->set_parent_id( $parent->get_id() );
		return $new;
	}

	/**
	 * Identity and create-only values on a new copy.
	 *
	 * @param WC_Product           $product    New object.
	 * @param string               $gid        Global ID.
	 * @param array<string, mixed> $event      Event.
	 * @param array<string, mixed> $fields     Fields.
	 * @param array<string, mixed> $directives Directives.
	 */
	private function initCopy( WC_Product $product, string $gid, array $event, array $fields, array $directives ): void {
		$product->update_meta_data( DurableCapture::META_GPID, $gid );
		$product->update_meta_data( DurableCapture::META_ROLE, 'copy' );
		$product->update_meta_data( '_svmp_source_site', (string) ( $event['source_site'] ?? '' ) );
		$product->update_meta_data( '_svmp_source_id', (int) ( $event['source_id'] ?? 0 ) );

		if ( isset( $fields['slug'] ) ) {
			$product->set_slug( sanitize_title( (string) $fields['slug'] ) );
		}
		// A new copy uses the source product's status: published stays published, draft stays draft.
		$status = (string) ( $directives['create_status'] ?? 'publish' );
		if ( ! $product instanceof WC_Product_Variation ) {
			$product->set_status( in_array( $status, array( 'draft', 'pending', 'private', 'publish' ), true ) ? $status : 'draft' );
		}
		// Stock quantity is used only on create, as the baseline (spec §5.3 rule 3).
		if ( isset( $directives['stock_quantity'] ) && 'independent' !== ( $directives['inventory_model'] ?? 'shared' ) ) {
			$product->set_manage_stock( true );
			$product->set_stock_quantity( (int) $directives['stock_quantity'] );
			$product->update_meta_data( DurableCapture::META_BASELINE, (int) $directives['stock_quantity'] );
			$product->update_meta_data( DurableCapture::META_SEQ, (int) ( $directives['stock_baseline_seq'] ?? 0 ) );
		}
	}

	/**
	 * Scalar properties (mapping §3.1–§3.12).
	 *
	 * @param WC_Product           $product  Object.
	 * @param array<string, mixed> $f        Fields to write.
	 * @param bool                 $creating Whether this is a create.
	 * @throws SyncException With E3101/E3001/E3002/E3104/E3105.
	 */
	private function setProps( WC_Product $product, array $f, bool $creating ): void {
		$props = array();
		foreach ( $f as $field => $value ) {
			if ( in_array( $field, self::SPECIAL, true ) ) {
				continue;
			}
			switch ( $field ) {
				case 'name':
					$props['name'] = wc_clean( (string) $value );
					if ( '' === $props['name'] ) {
						throw new SyncException( ErrorCode::MissingField, 'name is required.', array( 'field' => 'name' ) );
					}
					break;
				case 'description':
				case 'short_description':
				case 'purchase_note':
					$props[ $field ] = wp_kses_post( (string) $value );
					break;
				case 'status':
					if ( ! $creating ) {
						$status          = 'future' === $value ? 'draft' : (string) $value;
						$props['status'] = in_array( $status, array( 'publish', 'draft', 'pending', 'private' ), true ) ? $status : 'draft';
					}
					break;
				case 'sku':
					$sku = trim( wc_clean( (string) $value ) );
					$this->checkSku( $product->get_id(), $sku );
					$props['sku'] = $sku;
					break;
				case 'global_unique_id':
					$gtin = wc_clean( (string) $value );
					// Despite its name, wc_product_has_global_unique_id() is true when the GTIN is still
					// free (unique) and false when another product holds it.
					if ( '' !== $gtin && function_exists( 'wc_product_has_global_unique_id' ) && ! wc_product_has_global_unique_id( $product->get_id(), $gtin ) ) {
						throw new SyncException( ErrorCode::GtinInUse, 'The GTIN is already used by another product here.', array( 'field' => 'global_unique_id' ) );
					}
					$props['global_unique_id'] = $gtin;
					break;
				case 'regular_price':
				case 'sale_price':
					if ( $product->is_type( array( 'variable', 'grouped' ) ) ) {
						break;
					}
					$price = '' === (string) $value ? '' : wc_format_decimal( (string) $value );
					if ( '' !== $price && (float) $price < 0 ) {
						throw new SyncException( ErrorCode::InvalidField, sprintf( '%s cannot be negative.', $field ), array( 'field' => $field ) );
					}
					$props[ $field ] = $price;
					break;
				case 'date_on_sale_from_gmt':
				case 'date_on_sale_to_gmt':
					$key           = str_replace( '_gmt', '', $field );
					$props[ $key ] = null === $value || '' === $value ? null : (int) strtotime( (string) $value );
					break;
				case 'tax_class':
					$props['tax_class'] = $this->taxClass( (string) $value, $product );
					break;
				case 'shipping_class':
					$props['shipping_class_id'] = $this->shippingClass( (string) $value );
					break;
				case 'dimensions':
					foreach ( array( 'length', 'width', 'height' ) as $dim ) {
						if ( is_array( $value ) && array_key_exists( $dim, $value ) ) {
							$props[ $dim ] = '' === (string) $value[ $dim ] ? '' : wc_format_decimal( (string) $value[ $dim ] );
						}
					}
					break;
				case 'weight':
					$props['weight'] = '' === (string) $value ? '' : wc_format_decimal( (string) $value );
					break;
				case 'stock_status':
					// Derived by WooCommerce when stock is managed.
					if ( null !== $value && ! $product->get_manage_stock() ) {
						$props['stock_status'] = (string) $value;
					}
					break;
				case 'manage_stock':
					$props['manage_stock'] = 'parent' === $value ? false : (bool) $value;
					break;
				case 'low_stock_amount':
					$props['low_stock_amount'] = null === $value ? '' : absint( $value );
					break;
				case 'menu_order':
				case 'download_limit':
				case 'download_expiry':
					$props[ $field ] = (int) $value;
					break;
				case 'external_url':
					$props['product_url'] = esc_url_raw( (string) $value, array( 'http', 'https' ) );
					break;
				case 'button_text':
					$props['button_text'] = wc_clean( (string) $value );
					break;
				case 'downloads':
					$props['downloads'] = $this->downloads( (array) $value );
					break;
				case 'catalog_visibility':
				case 'tax_status':
				case 'backorders':
					$props[ $field ] = (string) $value;
					break;
				case 'featured':
				case 'reviews_allowed':
				case 'sold_individually':
				case 'virtual':
				case 'downloadable':
					$props[ $field ] = (bool) $value;
					break;
				default:
					$this->warnings[] = array(
						'code'  => 'unknown_field',
						'field' => (string) $field,
					);
			}
		}

		$errors = $product->set_props( $props );
		if ( is_wp_error( $errors ) ) {
			throw new SyncException( ErrorCode::InvalidField, $errors->get_error_message(), array( 'field' => (string) $errors->get_error_code() ) );
		}
	}

	/**
	 * Terms, attributes, linked products.
	 *
	 * @param WC_Product           $product Object.
	 * @param array<string, mixed> $f       Fields to write.
	 * @param array<string, mixed> $refs    Refs.
	 * @param TermResolver         $terms   Term resolver.
	 */
	private function setRelations( WC_Product $product, array $f, array $refs, TermResolver $terms ): void {
		if ( array_key_exists( 'categories', $f ) ) {
			$product->set_category_ids( $this->termIds( $terms, 'categories', 'product_cat', (array) $f['categories'] ) );
		}
		if ( array_key_exists( 'tags', $f ) ) {
			$product->set_tag_ids( $this->termIds( $terms, 'tags', 'product_tag', (array) $f['tags'] ) );
		}
		if ( array_key_exists( 'attributes', $f ) ) {
			$product->set_attributes( $this->attributes( (array) $f['attributes'], $terms ) );
		}
		if ( array_key_exists( 'default_attributes', $f ) && $product->is_type( 'variable' ) ) {
			$product->set_default_attributes( array_map( 'strval', (array) $f['default_attributes'] ) );
		}
		$products = (array) ( $refs['products'] ?? array() );
		foreach ( array(
			'upsell_gpids'     => 'set_upsell_ids',
			'cross_sell_gpids' => 'set_cross_sell_ids',
			'grouped_gpids'    => 'set_children',
		) as $field => $setter ) {
			if ( ! array_key_exists( $field, $f ) || ( 'set_children' === $setter && ! $product->is_type( 'grouped' ) ) ) {
				continue;
			}
			$ids = array();
			foreach ( (array) $f[ $field ] as $gpid ) {
				if ( isset( $products[ $gpid ] ) ) {
					$ids[] = (int) $products[ $gpid ];
				} else {
					$this->warnings[] = array(
						'code'  => 'unresolved_ref',
						'field' => $field,
					);
				}
			}
			$product->$setter( $ids );
		}
	}

	/**
	 * Local IDs of a product's categories, tags or brands. Terms this store does not have are created,
	 * fail the apply (E3204) or are left out, as the rules say; a product left without categories
	 * gets the store's default category from WooCommerce.
	 *
	 * @param TermResolver               $terms    Term resolver.
	 * @param string                     $group    `categories`, `tags` or `brands`.
	 * @param string                     $taxonomy Taxonomy.
	 * @param list<array<string, mixed>> $wanted   Terms.
	 * @return list<int>
	 * @throws SyncException With E3204 when a term is missing and must not be created.
	 */
	private function termIds( TermResolver $terms, string $group, string $taxonomy, array $wanted ): array {
		$missing = $this->terms_missing[ $group ] ?? 'create';
		if ( 'skip' !== $missing ) {
			return $terms->resolve( $taxonomy, $wanted, 'fail' !== $missing );
		}
		$ids = $terms->resolveExisting( $taxonomy, $wanted );
		if ( count( $ids ) < count( $wanted ) ) {
			$this->warnings[] = array(
				'code'  => 'terms_left_out',
				'field' => $group,
			);
		}
		return $ids;
	}

	/**
	 * Product attributes; missing global attribute taxonomies are created (mapping §3.9).
	 *
	 * @param list<array<string, mixed>> $attributes Attributes.
	 * @param TermResolver               $terms      Term resolver.
	 * @return list<WC_Product_Attribute>
	 * @throws SyncException With E3201 when an attribute taxonomy cannot be created.
	 */
	private function attributes( array $attributes, TermResolver $terms ): array {
		$out = array();
		foreach ( $attributes as $a ) {
			$a    = (array) $a;
			$attr = new WC_Product_Attribute();
			if ( ! empty( $a['is_taxonomy'] ) ) {
				$taxonomy = wc_sanitize_taxonomy_name( (string) ( $a['taxonomy'] ?? $a['name'] ?? '' ) );
				if ( $this->existing_terms_only ) {
					// Only attributes and terms this store already has (spec §16 "only existing terms").
					$id = (int) wc_attribute_taxonomy_id_by_name( $taxonomy );
					if ( 0 === $id || ! taxonomy_exists( $taxonomy ) ) {
						$this->warnings[] = 'attribute_skipped:' . $taxonomy;
						continue;
					}
					$options = $terms->resolveExisting( $taxonomy, (array) ( $a['options'] ?? array() ) );
					if ( array() === $options ) {
						$this->warnings[] = 'attribute_skipped:' . $taxonomy;
						continue;
					}
					$attr->set_id( $id );
					$attr->set_name( $taxonomy );
					$attr->set_options( $options );
				} else {
					$id = $this->attributeTaxonomy( $taxonomy, (string) ( $a['label'] ?? $taxonomy ) );
					$attr->set_id( $id );
					$attr->set_name( $taxonomy );
					$attr->set_options( $terms->resolve( $taxonomy, (array) ( $a['options'] ?? array() ) ) );
				}
			} else {
				$attr->set_id( 0 );
				$attr->set_name( wc_clean( (string) ( $a['name'] ?? '' ) ) );
				$attr->set_options( array_map( 'wc_clean', array_map( 'strval', (array) ( $a['options'] ?? array() ) ) ) );
			}
			$attr->set_position( (int) ( $a['position'] ?? 0 ) );
			$attr->set_visible( (bool) ( $a['visible'] ?? true ) );
			$attr->set_variation( (bool) ( $a['variation'] ?? false ) );
			$out[] = $attr;
		}
		return $out;
	}

	/**
	 * ID of a global attribute taxonomy, created when missing.
	 *
	 * @param string $taxonomy `pa_*` name.
	 * @param string $label    Label.
	 * @throws SyncException With E3201.
	 */
	private function attributeTaxonomy( string $taxonomy, string $label ): int {
		$id = (int) wc_attribute_taxonomy_id_by_name( $taxonomy );
		if ( $id > 0 ) {
			return $id;
		}
		$slug    = preg_replace( '/^pa_/', '', $taxonomy );
		$created = wc_create_attribute(
			array(
				'name' => '' === $label ? $slug : $label,
				'slug' => $slug,
			)
		);
		if ( is_wp_error( $created ) ) {
			// A stale attribute cache can hide an existing attribute: refresh and look again.
			delete_transient( 'wc_attribute_taxonomies' );
			\WC_Cache_Helper::invalidate_cache_group( 'woocommerce-attributes' );
			$id = (int) wc_attribute_taxonomy_id_by_name( $taxonomy );
			if ( $id > 0 ) {
				return $id;
			}
			throw new SyncException( ErrorCode::AttributeMissing, sprintf( 'Attribute %1$s is missing and could not be created: %2$s', $taxonomy, $created->get_error_message() ) );
		}
		// Register now so its terms can be created in this request.
		register_taxonomy(
			$taxonomy,
			array( 'product' ),
			array(
				'hierarchical' => false,
				'show_ui'      => false,
				'query_var'    => false,
				'rewrite'      => false,
			)
		);
		return (int) $created;
	}

	/**
	 * Variation attribute values: `{ taxonomy-or-name: slug-or-text }`.
	 *
	 * @param array<string, mixed> $attributes Attributes.
	 * @return array<string, string>
	 */
	private function variationAttributes( array $attributes ): array {
		$out = array();
		foreach ( $attributes as $name => $value ) {
			$key         = str_starts_with( (string) $name, 'pa_' ) ? wc_sanitize_taxonomy_name( (string) $name ) : sanitize_title( (string) $name );
			$out[ $key ] = str_starts_with( (string) $name, 'pa_' ) ? sanitize_title( (string) $value ) : wc_clean( (string) $value );
		}
		return $out;
	}

	/**
	 * Images already on this store are set now; others wait for the media phase.
	 *
	 * @param WC_Product           $product Object.
	 * @param array<string, mixed> $f       Fields to write.
	 * @param array<string, mixed> $media   Refs: gmid => attachment ID.
	 */
	private function setImages( WC_Product $product, array $f, array $media ): void {
		if ( array_key_exists( 'image', $f ) ) {
			$image = $f['image'];
			if ( null === $image ) {
				$product->set_image_id( 0 );
			} else {
				$local = $this->localMedia( (array) $image, $media );
				if ( $local > 0 ) {
					$product->set_image_id( $local );
				} else {
					$this->media_pending[ (string) $image['gmid'] ] = (array) $image + array( 'role' => 'main' );
				}
			}
		}
		if ( array_key_exists( 'gallery', $f ) ) {
			$ids = array();
			foreach ( (array) $f['gallery'] as $item ) {
				$local = $this->localMedia( (array) $item, $media );
				if ( $local > 0 ) {
					$ids[] = $local;
				} else {
					$this->media_pending[ (string) $item['gmid'] ] = (array) $item + array( 'role' => 'gallery' );
				}
			}
			$product->set_gallery_image_ids( $ids );
		}
	}

	/**
	 * Local attachment for a media object: the Hub ref, else the same file already sideloaded.
	 *
	 * @param array<string, mixed> $item  Media object.
	 * @param array<string, mixed> $media Refs.
	 */
	private function localMedia( array $item, array $media ): int {
		$gmid = (string) ( $item['gmid'] ?? '' );
		if ( isset( $media[ $gmid ] ) && 'attachment' === get_post_type( (int) $media[ $gmid ] ) ) {
			return (int) $media[ $gmid ];
		}
		return MediaApplier::findExisting( $gmid, (string) ( $item['sha256'] ?? '' ) );
	}

	/**
	 * Downloads; the destination keeps its download ID when the file is unchanged (mapping §3.11).
	 *
	 * @param list<array<string, mixed>> $downloads Downloads.
	 * @return list<\WC_Product_Download>
	 */
	private function downloads( array $downloads ): array {
		$out = array();
		foreach ( $downloads as $d ) {
			$file = esc_url_raw( (string) ( $d['file'] ?? '' ), array( 'https' ) );
			if ( '' === $file ) {
				continue;
			}
			$download = new \WC_Product_Download();
			$download->set_id( sanitize_key( (string) ( $d['id'] ?? md5( $file ) ) ) );
			$download->set_name( wc_clean( (string) ( $d['name'] ?? '' ) ) );
			$download->set_file( $file );
			$out[] = $download;
		}
		return $out;
	}

	/**
	 * SKU uniqueness (mapping §3.3).
	 *
	 * @param int    $local_id Local ID (0 for a new product).
	 * @param string $sku      SKU.
	 * @throws SyncException With E3001 (unlinked holder) or E3002 (linked to another GPID).
	 */
	private function checkSku( int $local_id, string $sku ): void {
		if ( '' === $sku || wc_product_has_unique_sku( $local_id, $sku ) ) {
			return;
		}
		$holder = (int) wc_get_product_id_by_sku( $sku );
		if ( $holder > 0 && $holder === $local_id ) {
			return;
		}
		if ( $holder > 0 && '' !== (string) get_post_meta( $holder, DurableCapture::META_GPID, true ) ) {
			throw new SyncException(
				ErrorCode::IdentityConflict,
				'The SKU belongs to a product linked to another global ID.',
				array(
					'field'    => 'sku',
					'local_id' => $holder,
				)
			);
		}
		throw new SyncException(
			ErrorCode::SkuExists,
			'A product with this SKU exists here but is not linked.',
			array(
				'field'    => 'sku',
				'local_id' => $holder,
			)
		);
	}

	/**
	 * Tax class by slug (mapping §7.1).
	 *
	 * @param string     $slug    Slug ('' = standard).
	 * @param WC_Product $product Object.
	 * @throws SyncException With E3104.
	 */
	private function taxClass( string $slug, WC_Product $product ): string {
		if ( '' === $slug || ( 'parent' === $slug && $product instanceof WC_Product_Variation ) ) {
			return $slug;
		}
		if ( ! in_array( $slug, \WC_Tax::get_tax_class_slugs(), true ) ) {
			throw new SyncException( ErrorCode::TaxClassMissing, sprintf( 'Tax class %s does not exist here.', $slug ), array( 'field' => 'tax_class' ) );
		}
		return $slug;
	}

	/**
	 * Shipping class ID by slug (mapping §7.2).
	 *
	 * @param string $slug Slug ('' = none).
	 * @throws SyncException With E3105.
	 */
	private function shippingClass( string $slug ): int {
		if ( '' === $slug ) {
			return 0;
		}
		$term = get_term_by( 'slug', $slug, 'product_shipping_class' );
		if ( ! $term instanceof \WP_Term && $this->shipping_class_empty ) {
			$this->warnings[] = array(
				'code'  => 'shipping_class_left_out',
				'field' => 'shipping_class',
			);
			return 0;
		}
		if ( ! $term instanceof \WP_Term ) {
			throw new SyncException( ErrorCode::ShippingClassMissing, sprintf( 'Shipping class %s does not exist here.', $slug ), array( 'field' => 'shipping_class' ) );
		}
		return (int) $term->term_id;
	}
}
