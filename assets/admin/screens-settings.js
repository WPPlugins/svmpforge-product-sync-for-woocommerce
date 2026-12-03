/**
 * Settings (design mockup Rules.dc.html): the network's default rules and each store's overrides,
 * named exclusions, mapping, routing, deletion and conflict settings, saved as one rule set version.
 *
 * @package Svmpforge\ProductSync
 */
( function ( S ) {
	'use strict';

	if ( ! S.boot.isHub ) {
		return;
	}

	var html = S.html;
	var __ = S.__;
	var sprintf = S.sprintf;
	var useState = S.useState;
	var useEffect = S.useEffect;
	var useRef = S.useRef;
	var Fragment = S.Fragment;

	/* ------------------------------------------------------------------ catalogue */

	var TYPES = [
		[ 'simple', __( 'Simple', 'svmpforge-product-sync-for-woocommerce' ), __( 'Including virtual and downloadable products', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'variable', __( 'Variable', 'svmpforge-product-sync-for-woocommerce' ), __( 'Parent and all variations', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'grouped', __( 'Grouped', 'svmpforge-product-sync-for-woocommerce' ), __( 'Child products linked by global ID. Children must sync too.', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'external', __( 'External / Affiliate', 'svmpforge-product-sync-for-woocommerce' ), __( 'Product URL and button text', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var UNSUPPORTED = [
		[ 'subscription', __( 'Subscriptions', 'svmpforge-product-sync-for-woocommerce' ), __( 'Not supported in this version. Needs an adapter (extension point).', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'bundle', __( 'Product Bundles', 'svmpforge-product-sync-for-woocommerce' ), __( 'Not supported in this version', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'composite', __( 'Composite Products', 'svmpforge-product-sync-for-woocommerce' ), __( 'Not supported in this version', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'booking', __( 'Bookings', 'svmpforge-product-sync-for-woocommerce' ), __( 'Not supported in this version', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	/** Rows of the Fields table: `kind` says how the switch maps onto the rule document. */
	var FIELDS = [
		{ id: 'name', label: __( 'Product name', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'name' ], kind: 'fields', required: true },
		{ id: 'slug', label: __( 'Slug', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'slug' ], kind: 'slug', note: __( 'Off: each store keeps its own URL slug after creation, which protects SEO.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'status', label: __( 'Status & catalog visibility', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'status', 'catalog_visibility', 'featured' ], kind: 'fields', note: __( 'Off by default: new copies are created as drafts (see Mapping and deletion).', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'description', label: __( 'Description', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'description' ], kind: 'fields' },
		{ id: 'short', label: __( 'Short description', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'short_description' ], kind: 'fields' },
		{ id: 'sku', label: __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'sku' ], kind: 'fields', note: __( 'Fallback match key. Uniqueness is checked on each store.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'gtin', label: __( 'GTIN, UPC, EAN or ISBN', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'global_unique_id' ], kind: 'fields', note: __( 'Must be unique on each store.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'price', label: __( 'Regular price', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'regular_price' ], kind: 'fields', note: __( 'Not sent to stores with a different currency unless a price rule exists.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'sale', label: __( 'Sale price & schedule', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'sale_price', 'date_on_sale_from_gmt', 'date_on_sale_to_gmt' ], kind: 'fields', note: __( 'Off: each store runs its own promotions.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'tax', label: __( 'Tax status & tax class', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'tax_status', 'tax_class' ], kind: 'fields', note: __( 'Tax class is matched by slug. See Mapping.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'stock', label: __( 'Stock quantity', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'manage_stock' ], kind: 'stock', note: __( 'See Stock & conflicts.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'stockStatus', label: __( 'Stock status & low-stock amount', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'stock_status', 'low_stock_amount' ], kind: 'fields', note: __( 'When stock is managed, WooCommerce works out the stock status from the quantity.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'backorders', label: __( 'Backorders & sold individually', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'backorders', 'sold_individually' ], kind: 'fields' },
		{ id: 'dims', label: __( 'Weight & dimensions', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'weight', 'dimensions' ], kind: 'fields', note: __( 'Values are copied as entered. Stores must use the same weight and dimension units.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'shipping', label: __( 'Shipping class', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'shipping_class' ], kind: 'fields' },
		{ id: 'images', label: __( 'Product image & gallery', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'image', 'gallery' ], kind: 'group', group: 'images', note: __( 'Copied into each store’s Media Library with alt text. Duplicates are detected by checksum.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'cats', label: __( 'Categories', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'categories' ], kind: 'group', group: 'categories' },
		{ id: 'tags', label: __( 'Tags', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'tags' ], kind: 'group', group: 'tags' },
		{ id: 'brand', label: __( 'Brand', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'brands' ], kind: 'group', group: 'brands' },
		{ id: 'attrs', label: __( 'Attributes & default attributes', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'attributes', 'default_attributes' ], kind: 'fields' },
		{ id: 'vars', label: __( 'Variations', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'variations' ], kind: 'fields', note: __( 'Each variation syncs its own price, stock, SKU, image, description and dimensions.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'upsell', label: __( 'Upsells & cross-sells', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'upsell_ids', 'cross_sell_ids' ], kind: 'fields', note: __( 'Linked by global ID. Only products that exist on the destination are linked.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'downloads', label: __( 'Downloadable files', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'downloads' ], kind: 'fields', note: __( 'Off by default. File URLs would point at the source store, so check file permissions before enabling.', 'svmpforge-product-sync-for-woocommerce' ) },
		{ id: 'purchase', label: __( 'Purchase note & menu order', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'purchase_note', 'menu_order' ], kind: 'fields' },
		{ id: 'other', label: __( 'Other product settings', 'svmpforge-product-sync-for-woocommerce' ), keys: [ 'reviews_allowed', 'virtual', 'downloadable', 'download_limit', 'download_expiry', 'grouped_ids', 'external_url', 'button_text' ], kind: 'fields', note: __( 'Reviews allowed, virtual and downloadable flags, download limits, grouped children, external URL and button text.', 'svmpforge-product-sync-for-woocommerce' ) },
	];

	var ATTRS = [
		[ 'category', __( 'Product category', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'tag', __( 'Product tag', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'brand', __( 'Brand', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'type', __( 'Product type', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'sku', __( 'SKU matches pattern', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'product_id', __( 'Specific products (IDs on the source store)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'status', __( 'Status (draft, private, pending)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'catalog_visibility', __( 'Catalog visibility', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'stock_status', __( 'Stock status', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'shipping_class', __( 'Shipping class', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'price', __( 'Regular price', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var CHOICES = {
		type: [ [ 'simple', __( 'Simple', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'variable', __( 'Variable', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'grouped', __( 'Grouped', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'external', __( 'External', 'svmpforge-product-sync-for-woocommerce' ) ] ],
		status: [ [ 'publish', __( 'Published', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'draft', __( 'Draft', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'pending', __( 'Pending review', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'private', __( 'Private', 'svmpforge-product-sync-for-woocommerce' ) ] ],
		catalog_visibility: [ [ 'visible', __( 'Shop and search results', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'catalog', __( 'Shop only', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'search', __( 'Search results only', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'hidden', __( 'Hidden', 'svmpforge-product-sync-for-woocommerce' ) ] ],
		stock_status: [ [ 'instock', __( 'In stock', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'outofstock', __( 'Out of stock', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'onbackorder', __( 'On backorder', 'svmpforge-product-sync-for-woocommerce' ) ] ],
	};

	/** What a store does with a category, tag or brand it does not have. */
	var MISSING = {
		categories: [ [ 'create', __( 'Create it (keeping the hierarchy)', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'fail', __( 'Fail with SVMP-E3204', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'skip', __( 'Use “Uncategorized”', 'svmpforge-product-sync-for-woocommerce' ) ] ],
		tags: [ [ 'create', __( 'Create it', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'skip', __( 'Skip the tag', 'svmpforge-product-sync-for-woocommerce' ) ] ],
		brands: [ [ 'create', __( 'Create it', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'skip', __( 'Skip the brand', 'svmpforge-product-sync-for-woocommerce' ) ] ],
	};
	var TAXONOMY = { category: 'product_cat', tag: 'product_tag', brand: 'product_brand' };
	var TERM_TAX = { categories: 'product_cat', tags: 'product_tag', brands: 'product_brand' };

	function opsFor( attr ) {
		if ( 'sku' === attr ) {
			return [ [ 'matches', __( 'matches', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'not_matches', __( 'does not match', 'svmpforge-product-sync-for-woocommerce' ) ] ];
		}
		if ( 'price' === attr ) {
			return [ [ 'gt', __( 'is above', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'lt', __( 'is below', 'svmpforge-product-sync-for-woocommerce' ) ] ];
		}
		return [ [ 'in', __( 'is any of', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'not_in', __( 'is none of', 'svmpforge-product-sync-for-woocommerce' ) ] ];
	}

	var DELETION = [
		[ 'keep', __( 'Do nothing', 'svmpforge-product-sync-for-woocommerce' ), __( 'Copies stay published and become normal, unlinked products.', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'mirror_trash', __( 'Move copies to Trash when the source is trashed; restore them when it is restored', 'svmpforge-product-sync-for-woocommerce' ), __( 'Reversible. Copies are permanently deleted only after the source is permanently deleted and they have been in Trash for 30 days.', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'draft', __( 'Set copies to Draft', 'svmpforge-product-sync-for-woocommerce' ), __( 'Copies stay on each store, unpublished; restoring the source publishes them again.', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'trash', __( 'Move copies to Trash only', 'svmpforge-product-sync-for-woocommerce' ), __( 'Copies go to Trash with the source but are never deleted permanently by Product Sync.', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'ask', __( 'Ask for approval', 'svmpforge-product-sync-for-woocommerce' ), __( 'Each deletion waits in the queue as “Awaiting approval”.', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'delete', __( 'Mirror the source exactly, including permanent deletion', 'svmpforge-product-sync-for-woocommerce' ), __( 'Copies are deleted permanently on every store.', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	var WINDOWS = [ 30, 120, 600, 3600 ];

	var CONFLICT = [
		[ 'source_wins', __( 'Source store wins; ask if the source change is older', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'master_wins', __( 'Master store wins', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'latest_wins', __( 'Latest change wins', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'manual', __( 'Always ask', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	/* ------------------------------------------------------------------ helpers */

	/** A map that arrived as an empty JSON list (PHP encodes an empty array as `[]`) becomes an object. */
	function tidy( doc ) {
		if ( ! doc || 'object' !== typeof doc ) {
			return doc;
		}
		[ 'fields', 'tax_class_map', 'shipping_class_map', 'destinations' ].forEach( function ( key ) {
			if ( Array.isArray( doc[ key ] ) ) {
				doc[ key ] = {};
			}
		} );
		Object.keys( doc.fields || {} ).forEach( function ( key ) {
			if ( doc.fields[ key ] && Array.isArray( doc.fields[ key ].map ) ) {
				doc.fields[ key ].map = {};
			}
		} );
		Object.keys( doc.destinations || {} ).forEach( function ( site ) {
			tidy( doc.destinations[ site ] );
		} );
		return doc;
	}

	function clone( v ) {
		return tidy( JSON.parse( JSON.stringify( v ) ) );
	}

	function same( a, b ) {
		return JSON.stringify( a ) === JSON.stringify( b );
	}

	function newId() {
		var chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
		var out = 'exc_';
		for ( var i = 0; i < 10; i++ ) {
			out += chars.charAt( Math.floor( Math.random() * chars.length ) );
		}
		return out;
	}

	/** Sync value of one rule field in one document: true, false, 'create_only' or undefined. */
	function fieldAt( doc, key ) {
		if ( ! doc ) {
			return undefined;
		}
		if ( ( doc.exclude || [] ).indexOf( key ) >= 0 ) {
			return false;
		}
		var f = ( doc.fields || {} )[ key ];
		return f && Object.prototype.hasOwnProperty.call( f, 'sync' ) ? f.sync : undefined;
	}

	function modeAt( doc, group ) {
		var f = doc && ( doc.fields || {} )[ group ];
		return f && f.mode ? f.mode : undefined;
	}

	/** First defined value across documents (most specific first). */
	function first( docs, read ) {
		for ( var i = 0; i < docs.length; i++ ) {
			var v = read( docs[ i ] );
			if ( undefined !== v ) {
				return { value: v, level: i };
			}
		}
		return { value: undefined, level: -1 };
	}

	function catalogDefault( catalog, key ) {
		var f = catalog[ key ];
		if ( ! f ) {
			return true;
		}
		if ( ! f.default_synced ) {
			return false;
		}
		return f.create_only ? 'create_only' : true;
	}

	/** Whether a Fields row is on, and at which level it was decided (0 = this scope). */
	function rowState( row, docs, catalog ) {
		if ( row.required ) {
			return { on: true, level: -1 };
		}
		if ( 'stock' === row.kind ) {
			var inv = first( docs, function ( d ) {
				return d ? d.inventory_model : undefined;
			} );
			return { on: 'independent' !== ( inv.value || 'shared' ), level: inv.level };
		}
		if ( 'group' === row.kind ) {
			var m = first( docs, function ( d ) {
				return modeAt( d, row.group );
			} );
			return { on: 'none' !== ( m.value || ( 'images' === row.group ? 'gallery' : 'sync' ) ), level: m.level, mode: m.value };
		}
		var level = -1;
		var createOnly = true;
		var on = row.keys.every( function ( key ) {
			var r = first( docs, function ( d ) {
				return fieldAt( d, key );
			} );
			level = Math.max( level, r.level );
			var v = undefined === r.value ? catalogDefault( catalog, key ) : r.value;
			createOnly = createOnly && 'create_only' === v;
			return 'slug' === row.kind ? true === v : false !== v;
		} );
		return { on: on, level: level, owner: createOnly ? 'create_only' : 'source' };
	}

	/** The document with a Fields row synced always ('source') or only when a copy is created. */
	function setOwner( doc, row, owner ) {
		var next = clone( doc );
		next.fields = next.fields || {};
		row.keys.forEach( function ( key ) {
			next.fields[ key ] = Object.assign( {}, next.fields[ key ] || {}, { sync: 'create_only' === owner ? 'create_only' : true } );
		} );
		return next;
	}

	/** The document with a Fields row switched on or off. */
	function setRow( doc, row, on ) {
		var next = clone( doc );
		next.fields = next.fields || {};
		if ( 'stock' === row.kind ) {
			next.inventory_model = on ? ( 'independent' === next.inventory_model || ! next.inventory_model ? 'shared' : next.inventory_model ) : 'independent';
			return next;
		}
		if ( 'group' === row.kind ) {
			var old = next.fields[ row.group ] || {};
			next.fields[ row.group ] = Object.assign( {}, old, { mode: on ? ( 'map' === old.mode ? 'map' : 'images' === row.group ? 'gallery' : 'sync' ) : 'none' } );
			return next;
		}
		row.keys.forEach( function ( key ) {
			next.exclude = ( next.exclude || [] ).filter( function ( k ) {
				return k !== key;
			} );
			next.fields[ key ] = Object.assign( {}, next.fields[ key ] || {}, { sync: 'slug' === row.kind ? ( on ? true : 'create_only' ) : on } );
		} );
		if ( next.exclude && ! next.exclude.length ) {
			delete next.exclude;
		}
		return next;
	}

	/** The document without this scope's own setting for a row (follow the network again). */
	function clearRow( doc, row ) {
		var next = clone( doc );
		if ( 'stock' === row.kind ) {
			delete next.inventory_model;
			return next;
		}
		if ( 'group' === row.kind ) {
			if ( next.fields ) {
				delete next.fields[ row.group ];
			}
			return next;
		}
		row.keys.forEach( function ( key ) {
			if ( next.fields ) {
				delete next.fields[ key ];
			}
			next.exclude = ( next.exclude || [] ).filter( function ( k ) {
				return k !== key;
			} );
		} );
		if ( next.fields && ! Object.keys( next.fields ).length ) {
			delete next.fields;
		}
		if ( next.exclude && ! next.exclude.length ) {
			delete next.exclude;
		}
		return next;
	}

	function quote( list ) {
		return list
			.map( function ( v ) {
				return '“' + v + '”';
			} )
			.join( ', ' );
	}

	function attrLabel( attr ) {
		return (
			{
				category: __( 'category', 'svmpforge-product-sync-for-woocommerce' ),
				tag: __( 'tag', 'svmpforge-product-sync-for-woocommerce' ),
				brand: __( 'brand', 'svmpforge-product-sync-for-woocommerce' ),
				type: __( 'product type', 'svmpforge-product-sync-for-woocommerce' ),
				sku: __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ),
				product_id: __( 'product ID', 'svmpforge-product-sync-for-woocommerce' ),
				status: __( 'status', 'svmpforge-product-sync-for-woocommerce' ),
				catalog_visibility: __( 'catalog visibility', 'svmpforge-product-sync-for-woocommerce' ),
				stock_status: __( 'stock status', 'svmpforge-product-sync-for-woocommerce' ),
				shipping_class: __( 'shipping class', 'svmpforge-product-sync-for-woocommerce' ),
				price: __( 'regular price', 'svmpforge-product-sync-for-woocommerce' ),
			}[ attr ] || attr
		);
	}

	/** A condition in words: "category is any of “Internal use”, “Staff only”". */
	function condText( c ) {
		if ( ! c ) {
			return '';
		}
		if ( c.all ) {
			return c.all.map( condText ).join( ' ' + __( 'and', 'svmpforge-product-sync-for-woocommerce' ) + ' ' );
		}
		if ( c.any ) {
			return c.any.map( condText ).join( ' ' + __( 'or', 'svmpforge-product-sync-for-woocommerce' ) + ' ' );
		}
		var op =
			opsFor( c.attr ).filter( function ( o ) {
				return o[ 0 ] === c.op;
			} )[ 0 ] || [ c.op, c.op ];
		var values = ( Array.isArray( c.value ) ? c.value : [ c.value ] ).map( function ( v ) {
			var choice = ( CHOICES[ c.attr ] || [] ).filter( function ( x ) {
				return x[ 0 ] === String( v );
			} )[ 0 ];
			return choice ? choice[ 1 ] : String( v );
		} );
		return attrLabel( c.attr ) + ' ' + op[ 1 ] + ' ' + quote( values );
	}

	function actionText( x ) {
		if ( 'fields' === x.action ) {
			return sprintf( __( 'Don’t sync fields: %s', 'svmpforge-product-sync-for-woocommerce' ), ( x.fields || [] ).map( S.label ).join( ', ' ) );
		}
		return 'draft' === x.action ? __( 'Sync, but keep as Draft', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Don’t sync', 'svmpforge-product-sync-for-woocommerce' );
	}

	/* ------------------------------------------------------------------ pieces */

	function Toggle( props ) {
		return html`<button type="button" class=${ 'toggle' + ( props.on ? ' on' : '' ) } role="switch" aria-checked=${ props.on ? 'true' : 'false' } aria-label=${ props.label } disabled=${ props.disabled } onClick=${ props.onClick }></button>`;
	}

	/** Values of one condition: term chips with suggestions, fixed choices, IDs, a pattern or a number. */
	function ValueInput( props ) {
		var attr = props.attr;
		var value = props.value;
		var text = useState( '' );
		var raw = useState( Array.isArray( value ) ? value.join( ', ' ) : '' );
		var hints = useState( [] );
		useEffect(
			function () {
				if ( ! TAXONOMY[ attr ] ) {
					return undefined;
				}
				var cancelled = false;
				S.get( '/admin/terms?taxonomy=' + TAXONOMY[ attr ] + '&q=' + encodeURIComponent( text[ 0 ] ) )
					.then( function ( data ) {
						if ( ! cancelled ) {
							hints[ 1 ]( data.terms || [] );
						}
					} )
					.catch( function () {} );
				return function () {
					cancelled = true;
				};
			},
			[ attr, text[ 0 ] ]
		);
		var list = Array.isArray( value ) ? value : [];
		function add( slug ) {
			slug = String( slug || '' ).trim();
			if ( slug && list.indexOf( slug ) < 0 ) {
				props.onChange( list.concat( [ slug ] ) );
			}
			text[ 1 ]( '' );
		}
		var box = 'display: inline-flex; gap: 6px; flex-wrap: wrap; border: 1px solid #8c8f94; border-radius: 3px; padding: 3px 6px; min-height: 30px; align-items: center; background: #fff';
		if ( CHOICES[ attr ] ) {
			return html`<span style=${ box }>${ CHOICES[ attr ].map( function ( c ) {
				var on = list.indexOf( c[ 0 ] ) >= 0;
				return html`<label key=${ c[ 0 ] } style="display: inline-flex; gap: 4px; align-items: center"><input type="checkbox" class="cb" checked=${ on } onChange=${ function () {
					props.onChange(
						on
							? list.filter( function ( v ) {
									return v !== c[ 0 ];
							  } )
							: list.concat( [ c[ 0 ] ] )
					);
				} } />${ c[ 1 ] }</label>`;
			} ) }</span>`;
		}
		if ( 'sku' === attr ) {
			return html`<input type="text" class="wp-input" placeholder="TEST-*" aria-label=${ __( 'SKU pattern', 'svmpforge-product-sync-for-woocommerce' ) } value=${ 'string' === typeof value ? value : '' } onInput=${ function ( e ) {
				props.onChange( e.target.value );
			} } />`;
		}
		if ( 'price' === attr ) {
			return html`<input type="number" min="0" step="0.01" class="wp-input" style="width: 110px" aria-label=${ __( 'Price', 'svmpforge-product-sync-for-woocommerce' ) } value=${ undefined === value || null === value ? '' : value } onInput=${ function ( e ) {
				props.onChange( e.target.value );
			} } />`;
		}
		if ( 'product_id' === attr || 'shipping_class' === attr ) {
			var pattern = 'product_id' === attr ? /^\d+$/ : /^[a-z0-9_-]+$/;
			return html`<input type="text" class="wp-input" style="min-width: 220px" placeholder=${ 'product_id' === attr ? '10011, 10102' : 'bulky, freight' } aria-label=${ 'product_id' === attr ? __( 'Product IDs, separated by commas', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Shipping class slugs, separated by commas', 'svmpforge-product-sync-for-woocommerce' ) } value=${ raw[ 0 ] } onInput=${ function ( e ) {
				raw[ 1 ]( e.target.value );
				props.onChange(
					e.target.value
						.toLowerCase()
						.split( /[\s,]+/ )
						.filter( function ( v ) {
							return pattern.test( v );
						} )
				);
			} } />`;
		}
		var listId = 'svmp-terms-' + attr;
		return html`<span style=${ box }>
			${ list.map( function ( slug ) {
				return html`<span key=${ slug } class="tag">${ slug } <a href="#" aria-label=${ sprintf( __( 'Remove %s', 'svmpforge-product-sync-for-woocommerce' ), slug ) } onClick=${ function ( e ) {
					e.preventDefault();
					props.onChange(
						list.filter( function ( v ) {
							return v !== slug;
						} )
					);
				} }>×</a></span>`;
			} ) }
			<input type="text" list=${ listId } style="border: 0; outline: 0; min-width: 140px; font: inherit" placeholder=${ sprintf( __( 'Search %s…', 'svmpforge-product-sync-for-woocommerce' ), attrLabel( attr ) ) } aria-label=${ sprintf( __( 'Add a %s', 'svmpforge-product-sync-for-woocommerce' ), attrLabel( attr ) ) } value=${ text[ 0 ] } onInput=${ function ( e ) {
				var v = e.target.value;
				var hit = hints[ 0 ].filter( function ( t ) {
					return t.slug === v;
				} )[ 0 ];
				if ( hit ) {
					add( hit.slug );
				} else {
					text[ 1 ]( v );
				}
			} } onKeyDown=${ function ( e ) {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
					add( text[ 0 ] );
				}
			} } />
			<datalist id=${ listId }>${ hints[ 0 ].map( function ( t ) {
				return html`<option key=${ t.gtid || t.slug } value=${ t.slug }>${ t.name }</option>`;
			} ) }</datalist>
		</span>`;
	}

	/** Builder for one named exclusion. */
	function ExclusionBuilder( props ) {
		var leaves = useState( [ { attr: 'category', op: 'in', value: [] } ] );
		var action = useState( 'skip' );
		var fields = useState( [] );
		var target = useState( props.defaultTarget || '' );
		var chosen = useState( props.defaultTarget ? [ props.defaultTarget ] : [] );
		var name = useState( '' );
		var preview = useState( null );
		var showList = useState( false );
		var timer = useRef( null );

		var filterMode = 'filter' === props.mode;
		var sites = props.sites ? props.sites : '*' === target[ 0 ] ? chosen[ 0 ] : target[ 0 ] ? [ target[ 0 ] ] : [];
		var valid =
			leaves[ 0 ].every( function ( l ) {
				return Array.isArray( l.value ) ? l.value.length > 0 : '' !== String( undefined === l.value || null === l.value ? '' : l.value ).trim();
			} ) &&
			( 'fields' !== action[ 0 ] || fields[ 0 ].length > 0 ) &&
			( '*' !== target[ 0 ] || chosen[ 0 ].length > 0 );
		function clean( l ) {
			return { attr: l.attr, op: l.op, value: 'price' === l.attr ? Number( l.value ) : l.value };
		}
		var when = 1 === leaves[ 0 ].length ? clean( leaves[ 0 ][ 0 ] ) : { all: leaves[ 0 ].map( clean ) };

		useEffect(
			function () {
				if ( ! valid ) {
					preview[ 1 ]( null );
					return undefined;
				}
				preview[ 1 ]( null );
				window.clearTimeout( timer.current );
				timer.current = window.setTimeout( function () {
					S.post( '/admin/rules/exclusions/count', { conditions: { draft: when }, sites: sites } )
						.then( function ( r ) {
							preview[ 1 ]( r );
						} )
						.catch( function ( e ) {
							preview[ 1 ]( { error: e.message } );
						} );
				}, 400 );
				return function () {
					window.clearTimeout( timer.current );
				};
			},
			[ JSON.stringify( when ), JSON.stringify( sites ), valid ]
		);

		function setLeaf( i, patch ) {
			leaves[ 1 ](
				leaves[ 0 ].map( function ( l, j ) {
					return j === i ? Object.assign( {}, l, patch ) : l;
				} )
			);
		}

		function add() {
			if ( filterMode ) {
				props.onAdd( sites, { when: when } );
				return;
			}
			var entry = Object.assign(
				{
					name: name[ 0 ].trim() || condText( when ).slice( 0, 110 ),
					enabled: true,
					when: when,
					action: action[ 0 ],
				},
				'fields' === action[ 0 ] ? { fields: fields[ 0 ] } : {}
			);
			props.onAdd( sites.length ? sites : [ '' ], entry );
		}

		var p = preview[ 0 ];
		var c = p && p.counts && p.counts.draft;
		var storeName = function ( id ) {
			return (
				( props.stores.filter( function ( s ) {
					return s.site_id === id;
				} )[ 0 ] || {} ).name || id
			);
		};
		return html`<div class="card-b" style="border-bottom: 1px solid rgba(0,0,0,.1); background: #f6f7f7; display: flex; flex-direction: column; gap: 12px">
			${ filterMode
				? html`<strong>${ __( 'Only include products where…', 'svmpforge-product-sync-for-woocommerce' ) }</strong>`
				: html`<div class="row"><strong>${ __( 'New exclusion', 'svmpforge-product-sync-for-woocommerce' ) }</strong><input type="text" class="wp-input" style="min-width: 260px" maxlength="120" placeholder=${ __( 'Name (optional), for example “Skip test SKUs”', 'svmpforge-product-sync-for-woocommerce' ) } aria-label=${ __( 'Exclusion name', 'svmpforge-product-sync-for-woocommerce' ) } value=${ name[ 0 ] } onInput=${ function ( e ) {
						name[ 1 ]( e.target.value );
				  } } /></div>` }
			${ leaves[ 0 ].map( function ( l, i ) {
				return html`<div key=${ i } class="row"><span class="tag" style="font-weight: 600">${ 0 === i ? __( 'If', 'svmpforge-product-sync-for-woocommerce' ) : __( 'And', 'svmpforge-product-sync-for-woocommerce' ) }</span>
					<select class="wp-input" aria-label=${ __( 'Condition', 'svmpforge-product-sync-for-woocommerce' ) } value=${ l.attr } onChange=${ function ( e ) {
						var attr = e.target.value;
						setLeaf( i, { attr: attr, op: opsFor( attr )[ 0 ][ 0 ], value: 'sku' === attr || 'price' === attr ? '' : [] } );
					} }>${ ATTRS.map( function ( a ) {
						return html`<option key=${ a[ 0 ] } value=${ a[ 0 ] }>${ a[ 1 ] }</option>`;
					} ) }</select>
					<select class="wp-input" aria-label=${ __( 'Operator', 'svmpforge-product-sync-for-woocommerce' ) } value=${ l.op } onChange=${ function ( e ) {
						setLeaf( i, { op: e.target.value } );
					} }>${ opsFor( l.attr ).map( function ( o ) {
						return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
					} ) }</select>
					<${ ValueInput } key=${ l.attr } attr=${ l.attr } value=${ l.value } onChange=${ function ( v ) {
						setLeaf( i, { value: v } );
					} } />
					${ i === leaves[ 0 ].length - 1 && leaves[ 0 ].length < 5
						? html`<button type="button" class="button" onClick=${ function () {
								leaves[ 1 ]( leaves[ 0 ].concat( [ { attr: 'category', op: 'in', value: [] } ] ) );
						  } }>${ __( '+ And', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
						: null }
					${ leaves[ 0 ].length > 1
						? html`<button type="button" class="components-button is-tertiary is-small" onClick=${ function () {
								leaves[ 1 ](
									leaves[ 0 ].filter( function ( x, j ) {
										return j !== i;
									} )
								);
						  } }>${ __( 'Remove', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
						: null }
				</div>`;
			} ) }
			${ filterMode ? null : html`<div class="row"><span class="tag" style="font-weight: 600">${ __( 'Then', 'svmpforge-product-sync-for-woocommerce' ) }</span>
				<select class="wp-input" aria-label=${ __( 'Action', 'svmpforge-product-sync-for-woocommerce' ) } value=${ action[ 0 ] } onChange=${ function ( e ) {
					action[ 1 ]( e.target.value );
				} }><option value="skip">${ __( 'Don’t sync the product', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="fields">${ __( 'Don’t sync these fields…', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="draft">${ __( 'Sync, but keep as Draft', 'svmpforge-product-sync-for-woocommerce' ) }</option></select>
				${ 'fields' === action[ 0 ]
					? html`<select class="wp-input" multiple size="4" aria-label=${ __( 'Fields', 'svmpforge-product-sync-for-woocommerce' ) } onChange=${ function ( e ) {
							fields[ 1 ](
								Array.prototype.filter
									.call( e.target.options, function ( o ) {
										return o.selected;
									} )
									.map( function ( o ) {
										return o.value;
									} )
							);
					  } }>${ props.fields
							.filter( function ( f ) {
								return ! f.required;
							} )
							.map( function ( f ) {
								return html`<option key=${ f.field } value=${ f.field } selected=${ fields[ 0 ].indexOf( f.field ) >= 0 }>${ S.label( f.field ) }</option>`;
							} ) }</select>`
					: null }
				${ props.sites
					? null
					: html`<span class="muted">${ __( 'to', 'svmpforge-product-sync-for-woocommerce' ) }</span>
				<select class="wp-input" aria-label=${ __( 'Stores', 'svmpforge-product-sync-for-woocommerce' ) } value=${ target[ 0 ] } onChange=${ function ( e ) {
					target[ 1 ]( e.target.value );
				} }><option value="">${ __( 'All stores', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ props.stores.map( function ( s ) {
					return html`<option key=${ s.site_id } value=${ s.site_id }>${ s.name }</option>`;
				} ) }${ props.stores.length > 1 ? html`<option value="*">${ __( 'Choose stores…', 'svmpforge-product-sync-for-woocommerce' ) }</option>` : null }</select>` }
				${ '*' === target[ 0 ] && ! props.sites
					? html`<span class="row" style="gap: 10px">${ props.stores.map( function ( s ) {
							var on = chosen[ 0 ].indexOf( s.site_id ) >= 0;
							return html`<label key=${ s.site_id } style="display: inline-flex; gap: 4px; align-items: center"><input type="checkbox" class="cb" checked=${ on } onChange=${ function () {
								chosen[ 1 ](
									on
										? chosen[ 0 ].filter( function ( x ) {
												return x !== s.site_id;
										  } )
										: chosen[ 0 ].concat( [ s.site_id ] )
								);
							} } />${ s.name }</label>`;
					  } ) }</span>`
					: null }
			</div>` }
			<div class="row" style="justify-content: space-between"><span>${ ! valid
				? html`<span class="muted">${ __( 'Choose what the exclusion matches to see how many products it covers.', 'svmpforge-product-sync-for-woocommerce' ) }</span>`
				: p && p.error
				? html`<span class="muted">${ p.error }</span>`
				: ! c
				? html`<span class="muted">${ __( 'Counting matching products…', 'svmpforge-product-sync-for-woocommerce' ) }</span>`
				: html`<${ Fragment }>${ __( 'Preview: matches', 'svmpforge-product-sync-for-woocommerce' ) } <strong>${ S.plural( c.products, __( '%s product', 'svmpforge-product-sync-for-woocommerce' ), __( '%s products', 'svmpforge-product-sync-for-woocommerce' ) ) }${ p.complete ? '' : '+' }</strong> (${ S.plural( c.copies, __( '%s copy', 'svmpforge-product-sync-for-woocommerce' ), __( '%s copies', 'svmpforge-product-sync-for-woocommerce' ) ) }).${ filterMode ? ' ' + __( 'Copies of products that do not match keep their copy, but it stops receiving updates.', 'svmpforge-product-sync-for-woocommerce' ) : c.copies && 'skip' === action[ 0 ] ? html` <strong>${ S.plural( c.copies, __( '%s existing copy', 'svmpforge-product-sync-for-woocommerce' ), __( '%s existing copies', 'svmpforge-product-sync-for-woocommerce' ) ) }</strong> ${ __( 'will stop receiving updates. They are not deleted.', 'svmpforge-product-sync-for-woocommerce' ) }` : '' }</${ Fragment }>` }</span>
				<div class="row"><button type="button" class="components-button is-tertiary" onClick=${ props.onCancel }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-secondary" disabled=${ ! c || ! c.products } onClick=${ function () {
					showList[ 1 ]( true );
				} }>${ __( 'Preview affected products', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ ! valid } onClick=${ add }>${ props.addLabel || __( 'Add exclusion', 'svmpforge-product-sync-for-woocommerce' ) }</button></div></div>
			${ showList[ 0 ] && c
				? html`<${ S.Dialog } wide=${ true } title=${ __( 'Products this exclusion matches', 'svmpforge-product-sync-for-woocommerce' ) } onClose=${ function () {
						showList[ 1 ]( false );
				  } } footer=${ html`<button type="button" class="components-button is-primary" onClick=${ function () {
						showList[ 1 ]( false );
				  } }>${ __( 'Close', 'svmpforge-product-sync-for-woocommerce' ) }</button>` }>
						<p style="margin: 0">${ sprintf( __( 'If %s', 'svmpforge-product-sync-for-woocommerce' ), condText( when ) ) }${ filterMode ? '' : ' → ' + actionText( { action: action[ 0 ], fields: fields[ 0 ] } ) }. ${ c.products > c.samples.length ? sprintf( __( 'Showing the first %1$d of %2$s.', 'svmpforge-product-sync-for-woocommerce' ), c.samples.length, S.n( c.products ) + ( p.complete ? '' : '+' ) ) : '' }</p>
						<div class="tbl-wrap"><table class="widefat"><thead><tr><th scope="col">${ __( 'Product', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Source store', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead><tbody>${ c.samples.map( function ( x ) {
							return html`<tr key=${ x.gid }><td><a href=${ window.location.pathname + window.location.search + '#/products/' + x.gid } target="_blank" rel="noopener">${ x.name || x.gid }</a></td><td class="mono">${ x.sku || '—' }</td><td>${ storeName( x.source_site ) }</td></tr>`;
						} ) }</tbody></table></div>
				  </${ S.Dialog }>`
				: null }
		</div>`;
	}

	/** Slug-to-slug mappings (tax and shipping classes). */
	function MapDialog( props ) {
		var rows = useState(
			Object.keys( props.map || {} )
				.map( function ( k ) {
					return { from: k, to: props.map[ k ] };
				} )
				.concat( [ { from: '', to: '' } ] )
		);
		function edit( i, key, v ) {
			rows[ 1 ](
				rows[ 0 ].map( function ( r, j ) {
					if ( j !== i ) {
						return r;
					}
					var next = Object.assign( {}, r );
					next[ key ] = v;
					return next;
				} )
			);
		}
		var footer = html`<${ Fragment }><button type="button" class="components-button is-tertiary" onClick=${ props.onClose }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" onClick=${ function () {
			var out = {};
			rows[ 0 ].forEach( function ( r ) {
				if ( r.from.trim() && r.to.trim() ) {
					out[ r.from.trim() ] = r.to.trim();
				}
			} );
			props.onSave( out );
		} }>${ __( 'Keep these mappings', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`;
		return html`<${ S.Dialog } title=${ props.title } onClose=${ props.onClose } footer=${ footer }>
			<p style="margin: 0">${ __( 'Map a slug on the source store to the slug the destination uses. Unmapped values are matched by slug.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			${ rows[ 0 ].map( function ( r, i ) {
				return html`<div key=${ i } class="row"><input type="text" class="wp-input" placeholder=${ __( 'Source slug', 'svmpforge-product-sync-for-woocommerce' ) } aria-label=${ __( 'Source slug', 'svmpforge-product-sync-for-woocommerce' ) } value=${ r.from } onInput=${ function ( e ) {
					edit( i, 'from', e.target.value );
				} } /><span>→</span><input type="text" class="wp-input" placeholder=${ __( 'Destination slug', 'svmpforge-product-sync-for-woocommerce' ) } aria-label=${ __( 'Destination slug', 'svmpforge-product-sync-for-woocommerce' ) } value=${ r.to } onInput=${ function ( e ) {
					edit( i, 'to', e.target.value );
				} } /></div>`;
			} ) }
			<div><button type="button" class="components-button is-secondary is-small" onClick=${ function () {
				rows[ 1 ]( rows[ 0 ].concat( [ { from: '', to: '' } ] ) );
			} }>${ __( 'Add a mapping', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
		</${ S.Dialog }>`;
	}

	/** One term, chosen by searching the terms the network knows. */
	function TermPick( props ) {
		var text = useState( '' );
		var hints = useState( [] );
		useEffect(
			function () {
				if ( props.value ) {
					return undefined;
				}
				var cancelled = false;
				var t = window.setTimeout( function () {
					S.get( '/admin/terms?taxonomy=' + props.taxonomy + '&q=' + encodeURIComponent( text[ 0 ] ) )
						.then( function ( data ) {
							if ( ! cancelled ) {
								hints[ 1 ]( data.terms || [] );
							}
						} )
						.catch( function () {} );
				}, 200 );
				return function () {
					cancelled = true;
					window.clearTimeout( t );
				};
			},
			[ props.taxonomy, text[ 0 ], props.value ]
		);
		if ( props.value ) {
			var known = props.names[ props.value ];
			return html`<span class="tag" style="min-height: 28px; display: inline-flex; align-items: center; gap: 6px">${ known ? known.name : props.value }${ known ? html` <span class="muted mono">${ known.slug }</span>` : null } <button type="button" class="components-button is-tertiary is-small" aria-label=${ __( 'Choose another term', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function () {
				props.onPick( '', null );
			} }>×</button></span>`;
		}
		var listId = 'svmp-pick-' + props.id;
		return html`<span><input type="text" class="wp-input" list=${ listId } placeholder=${ props.placeholder } aria-label=${ props.placeholder } value=${ text[ 0 ] } onInput=${ function ( e ) {
			var v = e.target.value;
			var hit = hints[ 0 ].filter( function ( t ) {
				return t.slug === v || t.name === v;
			} )[ 0 ];
			if ( hit && hints[ 0 ].length ) {
				text[ 1 ]( '' );
				props.onPick( hit.gtid, hit );
			} else {
				text[ 1 ]( v );
			}
		} } /><datalist id=${ listId }>${ hints[ 0 ].map( function ( t ) {
			return html`<option key=${ t.gtid } value=${ t.slug }>${ t.name }</option>`;
		} ) }</datalist></span>`;
	}

	/** Term mappings: where the source has one term, copies get another (categories, tags, brands). */
	function TermMapDialog( props ) {
		var rows = useState(
			Object.keys( props.map || {} )
				.map( function ( k ) {
					return { from: k, to: props.map[ k ] };
				} )
				.concat( [ { from: '', to: '' } ] )
		);
		var names = useState( Object.assign( {}, props.names ) );
		function edit( i, key, gtid, term ) {
			if ( term ) {
				var known = {};
				known[ gtid ] = term;
				names[ 1 ]( Object.assign( {}, names[ 0 ], known ) );
			}
			rows[ 1 ](
				rows[ 0 ].map( function ( r, j ) {
					if ( j !== i ) {
						return r;
					}
					var next = Object.assign( {}, r );
					next[ key ] = gtid;
					return next;
				} )
			);
		}
		var footer = html`<${ Fragment }><button type="button" class="components-button is-tertiary" onClick=${ props.onClose }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" onClick=${ function () {
			var out = {};
			rows[ 0 ].forEach( function ( r ) {
				if ( r.from && r.to && r.from !== r.to ) {
					out[ r.from ] = r.to;
				}
			} );
			props.onSave( out, names[ 0 ] );
		} }>${ __( 'Keep these mappings', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`;
		return html`<${ S.Dialog } wide=${ true } title=${ props.title } onClose=${ props.onClose } footer=${ footer }>
			<p style="margin: 0">${ __( 'Where a source product has the first term, its copies get the second one instead. Search by name or slug. Terms without a mapping are matched by slug.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			${ rows[ 0 ].map( function ( r, i ) {
				return html`<div key=${ i } class="row"><${ TermPick } id=${ 'f' + i } taxonomy=${ props.taxonomy } value=${ r.from } names=${ names[ 0 ] } placeholder=${ __( 'Term on the source store', 'svmpforge-product-sync-for-woocommerce' ) } onPick=${ function ( gtid, term ) {
					edit( i, 'from', gtid, term );
				} } /><span>→</span><${ TermPick } id=${ 't' + i } taxonomy=${ props.taxonomy } value=${ r.to } names=${ names[ 0 ] } placeholder=${ __( 'Term the copies get', 'svmpforge-product-sync-for-woocommerce' ) } onPick=${ function ( gtid, term ) {
					edit( i, 'to', gtid, term );
				} } />${ rows[ 0 ].length > 1
					? html`<button type="button" class="components-button is-tertiary is-small" onClick=${ function () {
							rows[ 1 ](
								rows[ 0 ].filter( function ( x, j ) {
									return j !== i;
								} )
							);
					  } }>${ __( 'Remove', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }</div>`;
			} ) }
			<div><button type="button" class="components-button is-secondary is-small" onClick=${ function () {
				rows[ 1 ]( rows[ 0 ].concat( [ { from: '', to: '' } ] ) );
			} }>${ __( 'Add a mapping', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
		</${ S.Dialog }>`;
	}

	function HistoryDialog( props ) {
		var poll = S.usePoll(
			function () {
				return S.get( '/admin/rules/versions?scope=' + props.scope + '&scope_id=' + encodeURIComponent( props.scopeId ) );
			},
			60000,
			[]
		);
		var busy = useState( false );
		var rows = ( poll.data && poll.data.versions ) || [];
		var footer = html`<button type="button" class="components-button is-tertiary" onClick=${ props.onClose }>${ __( 'Close', 'svmpforge-product-sync-for-woocommerce' ) }</button>`;
		return html`<${ S.Dialog } wide=${ true } title=${ __( 'Version history', 'svmpforge-product-sync-for-woocommerce' ) } onClose=${ props.onClose } footer=${ footer }>
			${ ! poll.data ? html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
			${ poll.data && ! rows.length ? html`<p class="muted" style="margin: 0">${ __( 'Nothing saved for this scope yet: the built-in defaults apply.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
			${ rows.length
				? html`<div class="tbl-wrap"><table class="widefat"><thead><tr><th scope="col">${ __( 'Version', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Saved', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'By', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Note', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col"></th></tr></thead><tbody>${ rows.map( function ( v ) {
						return html`<tr key=${ v.version }><td>${ v.version }${ v.is_active ? html` <span class="st ok">${ __( 'In force', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</td><td>${ S.dateTime( v.created_at.replace( ' ', 'T' ) + 'Z' ) }</td><td>${ v.author || '—' }</td><td>${ v.comment || '' }</td><td>${ ! v.is_active && S.boot.caps.rules
							? html`<button type="button" class="components-button is-secondary is-small" disabled=${ busy[ 0 ] } onClick=${ function () {
									busy[ 1 ]( true );
									S.post( '/admin/rules/versions/' + v.rule_id + '/' + v.version + '/restore', {} )
										.then( function () {
											props.onRestored( v.version );
										} )
										.catch( function ( error ) {
											window.alert( error.message );
											busy[ 1 ]( false );
										} );
							  } }>${ __( 'Restore', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
							: null }</td></tr>`;
				  } ) }</tbody></table></div>`
				: null }
		</${ S.Dialog }>`;
	}

	/* ------------------------------------------------------------------ screen */

	function loadAll() {
		return Promise.all( [ S.get( '/admin/sites' ), S.get( '/admin/rules/network' ), S.get( '/admin/relationships' ), S.get( '/admin/settings' ), S.get( '/admin/fields' ), S.get( '/admin/rules/versions?scope=network&scope_id=' ) ] ).then( function ( r ) {
			var sites = ( r[ 0 ].sites || [] ).filter( function ( s ) {
				return 'revoked' !== s.status;
			} );
			var stores = sites.map( function ( s ) {
				return { site_id: s.site_id, name: s.is_self ? sprintf( __( '%s (this website)', 'svmpforge-product-sync-for-woocommerce' ), S.boot.siteName || s.name ) : s.name || s.host, is_self: !! s.is_self, currency: s.currency || '' };
			} );
			return Promise.all(
				stores.map( function ( s ) {
					// One store's rules failing to load must not take the whole screen down.
					return S.get( '/admin/sites/' + s.site_id + '/rules' ).catch( function () {
						return { definition: { schema: 1 }, version: 0 };
					} );
				} )
			).then( function ( siteDocs ) {
				var docs = { network: { definition: clone( r[ 1 ].definition || { schema: 1 } ), version: r[ 1 ].version } };
				stores.forEach( function ( s, i ) {
					docs[ 'site:' + s.site_id ] = { definition: clone( siteDocs[ i ].definition || { schema: 1 } ), version: siteDocs[ i ].version };
				} );
				var catalog = {};
				( r[ 4 ].fields || [] ).forEach( function ( f ) {
					catalog[ f.field ] = f;
				} );
				return { stores: stores, docs: docs, rels: r[ 2 ].relationships || [], settings: r[ 3 ], fields: r[ 4 ].fields || [], catalog: catalog, latest: r[ 5 ].latest || 0 };
			} );
		} );
	}

	function Settings( props ) {
		var can = !! S.boot.caps.rules;
		var scopeSite = props.route[ 1 ] && /^site_/.test( props.route[ 1 ] ) ? props.route[ 1 ] : '';
		var scopeKey = scopeSite ? 'site:' + scopeSite : 'network';
		var data = useState( null );
		var error = useState( null );
		var drafts = useState( null );
		var routes = useState( {} );
		var conf = useState( {} );
		var builder = useState( false );
		var counts = useState( {} );
		var mapDialog = useState( null );
		var history = useState( false );
		var note = useState( null );
		var busy = useState( false );
		var impact = useState( null );
		var warn = useState( null );
		var termNames = useState( {} );
		var termDialog = useState( null );

		S.useHeader( { crumbs: [ { label: __( 'Rules & exclusions', 'svmpforge-product-sync-for-woocommerce' ) } ], pill: data[ 0 ] ? sprintf( __( 'Rule set version %d', 'svmpforge-product-sync-for-woocommerce' ), data[ 0 ].latest ) : undefined } );

		function load( message ) {
			loadAll()
				.then( function ( d ) {
					var initial = {};
					Object.keys( d.docs ).forEach( function ( k ) {
						initial[ k ] = clone( d.docs[ k ].definition );
					} );
					data[ 1 ]( d );
					drafts[ 1 ]( initial );
					routes[ 1 ]( {} );
					conf[ 1 ]( {} );
					warn[ 1 ]( null );
					if ( message ) {
						note[ 1 ]( message );
					}
				} )
				.catch( function ( e ) {
					error[ 1 ]( e );
				} );
		}
		useEffect( function () {
			load();
		}, [] );

		var d = data[ 0 ];
		var dr = drafts[ 0 ];

		// Matching products per exclusion, counted per scope.
		var exclusionKey = dr
			? JSON.stringify(
					Object.keys( dr ).map( function ( k ) {
						return [ k, ( dr[ k ].exclusions || [] ).map( function ( x ) {
							return [ x.id, x.when ];
						} ) ];
					} )
			  )
			: '';
		useEffect(
			function () {
				if ( ! dr ) {
					return;
				}
				Object.keys( dr ).forEach( function ( k ) {
					var list = dr[ k ].exclusions || [];
					if ( ! list.length ) {
						return;
					}
					var conditions = {};
					list.forEach( function ( x ) {
						conditions[ x.id ] = x.when;
					} );
					S.post( '/admin/rules/exclusions/count', { conditions: conditions, scope: 'network' === k ? 'network' : 'site', scope_id: 'network' === k ? '' : k.slice( 5 ) } )
						.then( function ( r ) {
							counts[ 1 ]( function ( prev ) {
								var next = Object.assign( {}, prev );
								Object.keys( r.counts || {} ).forEach( function ( id ) {
									next[ id ] = Object.assign( { complete: r.complete }, r.counts[ id ] );
								} );
								return next;
							} );
						} )
						.catch( function () {} );
				} );
			},
			[ exclusionKey ]
		);

		// Names of the terms used in term mappings.
		var mapKey = dr
			? JSON.stringify(
					Object.keys( dr ).map( function ( k ) {
						var f = dr[ k ].fields || {};
						return [ 'categories', 'tags', 'brands' ].map( function ( g ) {
							return f[ g ] && f[ g ].map ? f[ g ].map : null;
						} );
					} )
			  )
			: '';
		useEffect(
			function () {
				if ( ! dr ) {
					return;
				}
				Object.keys( TERM_TAX ).forEach( function ( g ) {
					var ids = {};
					Object.keys( dr ).forEach( function ( k ) {
						var m = dr[ k ].fields && dr[ k ].fields[ g ] && dr[ k ].fields[ g ].map;
						Object.keys( m || {} ).forEach( function ( from ) {
							ids[ from ] = true;
							ids[ m[ from ] ] = true;
						} );
					} );
					var list = Object.keys( ids ).filter( function ( id ) {
						return ! termNames[ 0 ][ id ];
					} );
					if ( ! list.length ) {
						return;
					}
					S.get( '/admin/terms?taxonomy=' + TERM_TAX[ g ] + '&include=' + list.join( ',' ) )
						.then( function ( r ) {
							termNames[ 1 ]( function ( prev ) {
								var next = Object.assign( {}, prev );
								( r.terms || [] ).forEach( function ( t ) {
									next[ t.gtid ] = t;
								} );
								return next;
							} );
						} )
						.catch( function () {} );
				} );
			},
			[ mapKey ]
		);

		if ( ! d || ! dr ) {
			return html`<div class="wrap">${ error[ 0 ] ? html`<div class="notice notice-error"><p>${ error[ 0 ].message }</p></div>` : html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>`;
		}
		if ( scopeSite && ! dr[ scopeKey ] ) {
			return html`<div class="wrap"><div class="notice notice-warning"><p>${ __( 'This store is not connected any more.', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/settings">${ __( 'Open the network defaults', 'svmpforge-product-sync-for-woocommerce' ) }</a></p></div></div>`;
		}

		var doc = dr[ scopeKey ];
		var chain = scopeSite ? [ doc, dr.network ] : [ doc ];
		var storeName = scopeSite
			? ( d.stores.filter( function ( s ) {
					return s.site_id === scopeSite;
			  } )[ 0 ] || {} ).name
			: '';
		var dirtyDocs = Object.keys( dr ).filter( function ( k ) {
			return ! same( dr[ k ], d.docs[ k ].definition );
		} );
		var dirty = dirtyDocs.length > 0 || Object.keys( routes[ 0 ] ).length > 0 || Object.keys( conf[ 0 ] ).length > 0;

		function setDoc( key, next ) {
			drafts[ 1 ]( function ( prev ) {
				var out = Object.assign( {}, prev );
				out[ key ] = next;
				return out;
			} );
			note[ 1 ]( null );
		}
		function edit( fn ) {
			setDoc( scopeKey, fn( clone( doc ) ) );
		}

		// Turning a field on: what it overwrites, from the server's preview.
		function previewField( label, nextDoc ) {
			var scope = scopeSite ? 'site' : 'network';
			S.post( '/admin/rules/preview', { scope: scope, scope_id: scopeSite, definition: nextDoc } )
				.then( function ( p ) {
					var stores = 0;
					var copies = 0;
					Object.keys( p.would_change || {} ).forEach( function ( site ) {
						var on = p.would_change[ site ].fields_newly_synced || {};
						var keys = Object.keys( on );
						if ( keys.length ) {
							stores++;
							copies += on[ keys[ 0 ] ] || 0;
						}
					} );
					warn[ 1 ]( stores ? { label: label, stores: stores, copies: copies } : null );
				} )
				.catch( function () {
					warn[ 1 ]( null );
				} );
		}

		function flipRow( row ) {
			var st = rowState( row, chain, d.catalog );
			var next = setRow( doc, row, ! st.on );
			setDoc( scopeKey, next );
			if ( ! st.on ) {
				previewField( row.label, next );
			} else {
				warn[ 1 ]( null );
			}
		}

		function save() {
			busy[ 1 ]( true );
			note[ 1 ]( null );
			var steps = dirtyDocs.map( function ( k ) {
				return function () {
					var scope = 'network' === k ? 'network' : 'site';
					var id = 'network' === k ? '' : k.slice( 5 );
					var path = 'network' === k ? '/admin/rules/network' : '/admin/sites/' + id + '/rules';
					return S.post( '/admin/rules/preview', { scope: scope, scope_id: id, definition: dr[ k ] } ).then( function ( p ) {
						return S.api( path, { method: 'PUT', data: { definition: dr[ k ], base_version: d.docs[ k ].version, confirm_token: p.confirm_token, comment: __( 'Saved from Settings', 'svmpforge-product-sync-for-woocommerce' ) } } );
					} );
				};
			} );
			if ( Object.keys( conf[ 0 ] ).length ) {
				steps.push( function () {
					return S.api( '/admin/settings', { method: 'PATCH', data: conf[ 0 ] } );
				} );
			}
			Object.keys( routes[ 0 ] ).forEach( function ( pair ) {
				steps.push( function () {
					return route( pair, routes[ 0 ][ pair ] );
				} );
			} );
			steps
				.reduce( function ( chainP, step ) {
					return chainP.then( step );
				}, Promise.resolve() )
				.then( function () {
					busy[ 1 ]( false );
					load( { kind: 'success', text: __( 'Rules saved. New changes follow them at once; use “Apply rules to existing copies” to update existing products.', 'svmpforge-product-sync-for-woocommerce' ) } );
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					note[ 1 ]( { kind: 'error', text: 409 === e.status ? __( 'Someone else saved these rules meanwhile. Discard your changes to see theirs, then try again.', 'svmpforge-product-sync-for-woocommerce' ) : e.message } );
				} );
		}

		// Switch one route on (create or resume the relationship) or off (pause it).
		function route( pair, on ) {
			var parts = pair.split( '|' );
			var rel = d.rels.filter( function ( r ) {
				return r.source_site === parts[ 0 ] && r.destination_site === parts[ 1 ];
			} )[ 0 ];
			function activate( id ) {
				return S.post( '/admin/relationships/' + id + '/activate', {} ).catch( function ( e ) {
					if ( 428 !== e.status ) {
						throw e;
					}
					return S.post( '/admin/relationships/' + id + '/preview', {} ).then( function ( p ) {
						return S.post( '/admin/relationships/' + id + '/activate', { confirm_token: p.confirm_token } );
					} );
				} );
			}
			if ( ! on ) {
				return rel && 'active' === rel.status ? S.post( '/admin/relationships/' + rel.relationship_id + '/pause', {} ) : Promise.resolve();
			}
			if ( rel ) {
				return 'paused' === rel.status ? S.post( '/admin/relationships/' + rel.relationship_id + '/resume', {} ) : 'draft' === rel.status ? activate( rel.relationship_id ) : Promise.resolve();
			}
			return S.post( '/admin/relationships', { source_site: parts[ 0 ], destination_site: parts[ 1 ] } ).then( function ( created ) {
				return activate( created.relationship_id );
			} );
		}

		function showImpact() {
			impact[ 1 ]( { loading: true } );
			Promise.all(
				dirtyDocs.map( function ( k ) {
					return S.post( '/admin/rules/preview', { scope: 'network' === k ? 'network' : 'site', scope_id: 'network' === k ? '' : k.slice( 5 ), definition: dr[ k ] } );
				} )
			)
				.then( function ( previews ) {
					var lines = [];
					previews.forEach( function ( p ) {
						Object.keys( p.would_change || {} ).forEach( function ( site ) {
							var w = p.would_change[ site ];
							var name = ( d.stores.filter( function ( s ) {
								return s.site_id === site;
							} )[ 0 ] || {} ).name || site;
							var on = Object.keys( w.fields_newly_synced || {} );
							var off = Object.keys( w.fields_newly_excluded || {} );
							if ( on.length ) {
								lines.push( sprintf( __( '%1$s: %2$s will be synced again on %3$s linked products, from each product’s next change (existing values are then overwritten).', 'svmpforge-product-sync-for-woocommerce' ), name, on.map( S.label ).join( ', ' ), S.n( w.linked_copies ) ) );
							}
							if ( off.length ) {
								lines.push( sprintf( __( '%1$s: %2$s will no longer be synced; the store keeps its own values.', 'svmpforge-product-sync-for-woocommerce' ), name, off.map( S.label ).join( ', ' ) ) );
							}
						} );
					} );
					impact[ 1 ]( { lines: lines } );
				} )
				.catch( function ( e ) {
					impact[ 1 ]( { lines: [ e.message ] } );
				} );
		}

		function jump( id ) {
			return function ( e ) {
				e.preventDefault();
				var node = document.getElementById( id );
				if ( node ) {
					node.scrollIntoView( { behavior: 'smooth', block: 'start' } );
				}
			};
		}

		/* ---- product types ---- */
		var typesAt = first( chain, function ( x ) {
			return x && x.product_types ? x.product_types.include : undefined;
		} );
		var types = typesAt.value || [ 'simple', 'variable', 'grouped', 'external' ];
		function flipType( type ) {
			var on = types.indexOf( type ) >= 0;
			var next = on
				? types.filter( function ( t ) {
						return t !== type;
				  } )
				: types.concat( [ type ] );
			if ( ! next.length ) {
				note[ 1 ]( { kind: 'warning', text: __( 'At least one product type must sync.', 'svmpforge-product-sync-for-woocommerce' ) } );
				return;
			}
			edit( function ( x ) {
				x.product_types = { include: next };
				return x;
			} );
		}

		/* ---- exclusions ---- */
		var rows = [];
		Object.keys( dr ).forEach( function ( k ) {
			if ( scopeSite && k !== scopeKey && 'network' !== k ) {
				return;
			}
			var sid = 'network' === k ? '' : k.slice( 5 );
			var label = sid
				? ( d.stores.filter( function ( s ) {
						return s.site_id === sid;
				  } )[ 0 ] || {} ).name || sid
				: __( 'All stores', 'svmpforge-product-sync-for-woocommerce' );
			( dr[ k ].exclusions || [] ).forEach( function ( x ) {
				rows.push( { key: k, x: x, scope: label, inherited: !! scopeSite && 'network' === k } );
			} );
		} );
		function setExclusion( key, id, patch ) {
			var list = ( dr[ key ].exclusions || [] )
				.map( function ( x ) {
					return x.id === id ? ( null === patch ? null : Object.assign( {}, x, patch ) ) : x;
				} )
				.filter( Boolean );
			var next = clone( dr[ key ] );
			if ( list.length ) {
				next.exclusions = list;
			} else {
				delete next.exclusions;
			}
			setDoc( key, next );
		}

		/* ---- mapping ---- */
		function groupMode( group ) {
			return first( chain, function ( x ) {
				return modeAt( x, group );
			} ).value;
		}
		function setGroupMode( group, mode ) {
			edit( function ( x ) {
				x.fields = x.fields || {};
				x.fields[ group ] = Object.assign( {}, x.fields[ group ] || {}, { mode: mode } );
				if ( 'map' !== mode ) {
					delete x.fields[ group ].map;
				}
				return x;
			} );
		}
		function mapOf( key ) {
			return first( chain, function ( x ) {
				return x ? x[ key ] : undefined;
			} ).value || {};
		}
		function mappings( n ) {
			return n ? S.plural( n, __( '%s mapping', 'svmpforge-product-sync-for-woocommerce' ), __( '%s mappings', 'svmpforge-product-sync-for-woocommerce' ) ) : '—';
		}
		function groupMissing( group ) {
			return (
				first( chain, function ( x ) {
					return x && x.fields && x.fields[ group ] ? x.fields[ group ].missing : undefined;
				} ).value || 'create'
			);
		}
		function setMissing( group, value ) {
			edit( function ( x ) {
				x.fields = x.fields || {};
				x.fields[ group ] = Object.assign( {}, x.fields[ group ] || {}, { missing: value } );
				return x;
			} );
		}
		/** Term mappings in force: those of the scope that set the group's mode, when that mode is "map". */
		function termMap( group ) {
			var m = first( chain, function ( x ) {
				return modeAt( x, group );
			} );
			return 'map' === m.value ? chain[ m.level ].fields[ group ].map || {} : {};
		}
		function setTermMap( group, map ) {
			var inherited = 'map' === groupMode( group );
			edit( function ( x ) {
				x.fields = x.fields || {};
				var next = Object.assign( {}, x.fields[ group ] || {} );
				if ( Object.keys( map ).length ) {
					next.mode = 'map';
					next.map = map;
				} else {
					delete next.map;
					if ( 'map' === next.mode || inherited ) {
						next.mode = 'sync';
					}
				}
				x.fields[ group ] = next;
				return x;
			} );
		}
		/** "(e.g. hoodies → kapuzenpullover)" for the first mapping whose names are known. */
		function example( map, names ) {
			var from = Object.keys( map ).filter( function ( k ) {
				return names( k ) && names( map[ k ] );
			} )[ 0 ];
			return from ? ' ' + sprintf( __( '(e.g. %1$s → %2$s)', 'svmpforge-product-sync-for-woocommerce' ), names( from ), names( map[ from ] ) ) : '';
		}
		var termName = function ( gtid ) {
			return termNames[ 0 ][ gtid ] ? termNames[ 0 ][ gtid ].name : '';
		};
		var slugName = function ( slug ) {
			return slug;
		};
		var shipMissing =
			first( chain, function ( x ) {
				return x ? x.shipping_class_missing : undefined;
			} ).value || 'empty';

		/* ---- routing ---- */
		function routeOn( src, dst ) {
			var key = src + '|' + dst;
			if ( Object.prototype.hasOwnProperty.call( routes[ 0 ], key ) ) {
				return routes[ 0 ][ key ];
			}
			return d.rels.some( function ( r ) {
				return r.source_site === src && r.destination_site === dst && 'active' === r.status;
			} );
		}
		function flipRoute( src, dst ) {
			var key = src + '|' + dst;
			var current = d.rels.some( function ( r ) {
				return r.source_site === src && r.destination_site === dst && 'active' === r.status;
			} );
			var next = ! routeOn( src, dst );
			routes[ 1 ]( function ( prev ) {
				var out = Object.assign( {}, prev );
				if ( next === current ) {
					delete out[ key ];
				} else {
					out[ key ] = next;
				}
				return out;
			} );
		}
		var senders = {};
		d.rels.forEach( function ( r ) {
			senders[ r.source_site ] = true;
		} );

		/* ---- policies ---- */
		var deletion = first( chain, function ( x ) {
			return x ? x.deletion_policy : undefined;
		} );
		var delValue = deletion.value || 'mirror_trash';
		var delOptions = DELETION.filter( function ( o ) {
			return [ 'keep', 'mirror_trash', 'ask', 'delete' ].indexOf( o[ 0 ] ) >= 0 || o[ 0 ] === delValue;
		} );
		var inventory = first( chain, function ( x ) {
			return x ? x.inventory_model : undefined;
		} ).value || 'shared';
		var settings = Object.assign( {}, d.settings, conf[ 0 ] );
		function setConf( key, value ) {
			conf[ 1 ]( function ( prev ) {
				var out = Object.assign( {}, prev );
				if ( d.settings[ key ] === value ) {
					delete out[ key ];
				} else {
					out[ key ] = value;
				}
				return out;
			} );
		}

		function storeLabel( id ) {
			return (
				( d.stores.filter( function ( x ) {
					return x.site_id === id;
				} )[ 0 ] || {} ).name || id
			);
		}

		// Relationships between stores with different currencies, and whether a price rule covers them.
		var currencyOf = {};
		d.stores.forEach( function ( x ) {
			currencyOf[ x.site_id ] = x.currency;
		} );
		var currencies = Object.keys(
			d.stores.reduce( function ( acc, x ) {
				if ( x.currency ) {
					acc[ x.currency ] = true;
				}
				return acc;
			}, {} )
		);
		var currencyRows = d.rels
			.filter( function ( r ) {
				var a = currencyOf[ r.source_site ];
				var b = currencyOf[ r.destination_site ];
				return 'active' === r.status && a && b && a !== b && ( ! scopeSite || r.destination_site === scopeSite );
			} )
			.map( function ( r ) {
				var from = storeLabel( r.source_site ) + ' (' + currencyOf[ r.source_site ] + ')';
				var to = storeLabel( r.destination_site ) + ' (' + currencyOf[ r.destination_site ] + ')';
				return {
					key: r.relationship_id,
					text: r.price_rule
						? sprintf( __( '%1$s → %2$s: prices follow the price rule (× %3$s).', 'svmpforge-product-sync-for-woocommerce' ), from, to, r.price_rule.multiplier || '1' )
						: sprintf( __( '%1$s → %2$s: no price rule, so prices are not sent.', 'svmpforge-product-sync-for-woocommerce' ), from, to ),
				};
			} );

		// What happens to local edits of synced fields on copies, from the relationships in scope.
		var policies = {};
		d.rels.forEach( function ( r ) {
			if ( 'active' === r.status && ( ! scopeSite || r.destination_site === scopeSite ) ) {
				policies[ r.local_edit_policy || 'protect_excluded_only' ] = true;
			}
		} );
		var policyList = Object.keys( policies );
		var editLabel = [ __( 'Overwritten by source', 'svmpforge-product-sync-for-woocommerce' ), 'pend' ];
		if ( policyList.length > 1 ) {
			editLabel = [ __( 'Depends on the relationship', 'svmpforge-product-sync-for-woocommerce' ), 'pend' ];
		} else if ( 'allow_and_keep' === policyList[ 0 ] ) {
			editLabel = [ __( 'Allowed · marked Modified', 'svmpforge-product-sync-for-woocommerce' ), 'mod' ];
		} else if ( 'allow_until_next_change' === policyList[ 0 ] ) {
			editLabel = [ __( 'Allowed until the next change', 'svmpforge-product-sync-for-woocommerce' ), 'mod' ];
		}

		var fieldsOn = FIELDS.filter( function ( row ) {
			return rowState( row, chain, d.catalog ).on;
		} ).length;
		var overridden = function ( level ) {
			return scopeSite && 0 === level;
		};

		return html`<div class="wrap" style=${ dirty ? 'padding-bottom: 70px' : '' }>
			<div class="head">
				<div><h2 class="wp-heading-inline">${ scopeSite ? sprintf( __( 'Settings: overrides for %s', 'svmpforge-product-sync-for-woocommerce' ), storeName ) : __( 'Settings: network default rules & exclusions', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ scopeSite
					? __( 'Values set here apply to this store only and override the network defaults. Everything else is inherited.', 'svmpforge-product-sync-for-woocommerce' )
					: html`<${ Fragment }>${ __( 'Defaults for every store. A single destination can override them under', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/relationships">${ __( 'Relationships & rules', 'svmpforge-product-sync-for-woocommerce' ) }</a>${ __( ', where every value shows whether it is inherited or overridden. Saved changes apply to new changes only. Use “Apply rules to existing copies” to update existing products.', 'svmpforge-product-sync-for-woocommerce' ) }</${ Fragment }>` }</p></div>
				<div class="row"><label class="sr" for="svmp-scope">${ __( 'Rule scope', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-scope" class="wp-input" style="min-height: 36px" value=${ scopeSite } onChange=${ function ( e ) {
					if ( dirty && ! window.confirm( __( 'Leave without saving your changes?', 'svmpforge-product-sync-for-woocommerce' ) ) ) {
						return;
					}
					window.location.hash = '#/settings' + ( e.target.value ? '/' + e.target.value : '' );
				} }><option value="">${ __( 'Network defaults', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ d.stores.map( function ( s ) {
					return html`<option key=${ s.site_id } value=${ s.site_id }>${ sprintf( __( 'Overrides: %s', 'svmpforge-product-sync-for-woocommerce' ), s.name ) }</option>`;
				} ) }</select><button type="button" class="components-button is-tertiary" onClick=${ function () {
					history[ 1 ]( true );
				} }>${ __( 'Version history', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
			</div>
			<ul class="subsubsub" aria-label=${ __( 'Sections', 'svmpforge-product-sync-for-woocommerce' ) }>${ [
				[ 'svmp-types', __( 'Product types', 'svmpforge-product-sync-for-woocommerce' ) ],
				[ 'svmp-fields', __( 'Fields', 'svmpforge-product-sync-for-woocommerce' ) ],
				[ 'svmp-excl', __( 'Exclusions', 'svmpforge-product-sync-for-woocommerce' ) ],
				[ 'svmp-mapping', __( 'Mapping', 'svmpforge-product-sync-for-woocommerce' ) ],
				[ 'svmp-routing', __( 'Routing', 'svmpforge-product-sync-for-woocommerce' ) ],
				[ 'svmp-policies', __( 'Stock, deletion & conflicts', 'svmpforge-product-sync-for-woocommerce' ) ],
			].map( function ( s, i ) {
				return html`<li key=${ s[ 0 ] }><a href="#" class=${ 0 === i ? 'current' : '' } onClick=${ jump( s[ 0 ] ) }>${ s[ 1 ] }</a></li>`;
			} ) }</ul>
			${ note[ 0 ] ? html`<div class=${ 'notice notice-' + note[ 0 ].kind } role="status"><p>${ note[ 0 ].text }</p></div>` : null }

			<section class="card" id="svmp-types">
				<div class="card-h"><div><h2>${ __( 'Product types', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Only product types with a tested sync adapter can be enabled', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>${ scopeSite ? html`<span class=${ 'tag' + ( 0 === typesAt.level ? ' src' : '' ) }>${ 0 === typesAt.level ? __( 'Overridden for this store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Inherited: network default', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</div>
				<div class="card-b grid" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 260px), 1fr)); gap: 10px">
					${ TYPES.map( function ( t ) {
						var on = types.indexOf( t[ 0 ] ) >= 0;
						return html`<div key=${ t[ 0 ] } style="border: 1px solid #dcdcde; border-radius: 2px; padding: 10px 12px; display: flex; gap: 10px; align-items: flex-start">
							<${ Toggle } on=${ on } disabled=${ ! can } label=${ sprintf( __( 'Sync %s', 'svmpforge-product-sync-for-woocommerce' ), t[ 1 ] ) } onClick=${ function () {
								flipType( t[ 0 ] );
							} } />
							<div><strong>${ t[ 1 ] }</strong> <code>${ t[ 0 ] }</code><div class="help">${ t[ 2 ] }</div></div>
						</div>`;
					} ) }
					${ UNSUPPORTED.map( function ( t ) {
						return html`<div key=${ t[ 0 ] } style="border: 1px solid #dcdcde; border-radius: 2px; padding: 10px 12px; display: flex; gap: 10px; align-items: flex-start; opacity: 0.6">
							<${ Toggle } on=${ false } disabled=${ true } label=${ sprintf( __( 'Sync %s', 'svmpforge-product-sync-for-woocommerce' ), t[ 1 ] ) } />
							<div><strong>${ t[ 1 ] }</strong> <code>${ t[ 0 ] }</code><div class="help">${ t[ 2 ] }</div></div>
						</div>`;
					} ) }
				</div>
			</section>

			<section class="card" id="svmp-fields">
				<div class="card-h"><div><h2>${ __( 'Fields & ownership', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ sprintf( __( '%1$d of %2$d WooCommerce product fields are synchronized', 'svmpforge-product-sync-for-woocommerce' ), fieldsOn, FIELDS.length ) }</p></div></div>
				${ warn[ 0 ]
					? html`<div class="card-b" style="padding-bottom: 0"><div class="notice notice-warning"><p><strong>${ sprintf( __( 'Turning on “%s” overwrites existing values', 'svmpforge-product-sync-for-woocommerce' ), warn[ 0 ].label ) }</strong> ${ sprintf( __( 'on up to %1$s for about %2$s linked products the next time each product syncs. Preview the impact before you save.', 'svmpforge-product-sync-for-woocommerce' ), S.plural( warn[ 0 ].stores, __( '%s store', 'svmpforge-product-sync-for-woocommerce' ), __( '%s stores', 'svmpforge-product-sync-for-woocommerce' ) ), S.n( warn[ 0 ].copies ) ) }</p></div></div>`
					: null }
				<div class="card-b"><div class="tbl-wrap"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'Field', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Sync', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Controlled by', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Local edits on copies', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Notes', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
					<tbody>${ FIELDS.map( function ( row ) {
						var st = rowState( row, chain, d.catalog );
						var choose = 'fields' === row.kind && ! row.required;
						var owners = [ [ 'source', __( 'Source store', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'create_only', __( 'Set on create only', 'svmpforge-product-sync-for-woocommerce' ) ] ];
						var ownerValue = 'slug' === row.kind ? ( st.on ? 'source' : 'create_only' ) : st.owner || 'source';
						if ( 'stock' === row.kind ) {
							owners = [ [ 'stock', __( 'Stock model', 'svmpforge-product-sync-for-woocommerce' ) ] ];
							ownerValue = 'stock';
						} else if ( 'group' === row.kind || row.required ) {
							owners = [ [ 'source', 'map' === st.mode && Object.keys( termMap( row.group ) ).length ? __( 'Mapped per store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Source store', 'svmpforge-product-sync-for-woocommerce' ) ] ];
							ownerValue = 'source';
						}
						var classMap = 'tax' === row.id ? mapOf( 'tax_class_map' ) : 'shipping' === row.id ? mapOf( 'shipping_class_map' ) : {};
						var local;
						if ( ! st.on ) {
							local = 'slug' === row.kind ? [ __( 'Kept after creation', 'svmpforge-product-sync-for-woocommerce' ), 'mod' ] : [ __( 'Not synced', 'svmpforge-product-sync-for-woocommerce' ), 'excl' ];
						} else if ( 'create_only' === st.owner ) {
							local = [ __( 'Kept after creation', 'svmpforge-product-sync-for-woocommerce' ), 'mod' ];
						} else if ( 'stock' === row.kind ) {
							local = 'shared' === inventory ? [ __( 'Shared: sales and refunds sync', 'svmpforge-product-sync-for-woocommerce' ), 'pend' ] : [ __( 'Overwritten by source', 'svmpforge-product-sync-for-woocommerce' ), 'pend' ];
						} else {
							local = editLabel;
						}
						return html`<tr key=${ row.id }>
							<th scope="row"><strong>${ row.label }</strong><div class="muted mono">${ row.keys.join( ', ' ) }</div></th>
							<td><${ Toggle } on=${ st.on } disabled=${ ! can || row.required } label=${ sprintf( __( 'Synchronize %s', 'svmpforge-product-sync-for-woocommerce' ), row.label ) } onClick=${ function () {
								flipRow( row );
							} } /></td>
							<td><select class="wp-input" aria-label=${ sprintf( __( '%s controlled by', 'svmpforge-product-sync-for-woocommerce' ), row.label ) } disabled=${ ! can || ! choose || ! st.on } value=${ ownerValue } onChange=${ function ( e ) {
								setDoc( scopeKey, setOwner( doc, row, e.target.value ) );
								warn[ 1 ]( null );
							} }>${ owners.map( function ( o ) {
								return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
							} ) }</select>${ Object.keys( classMap ).length ? html`<div class="muted">${ sprintf( __( 'Mapped per store (%s)', 'svmpforge-product-sync-for-woocommerce' ), mappings( Object.keys( classMap ).length ) ) }</div>` : null }${ overridden( st.level ) && can
								? html`<div><a href="#" onClick=${ function ( e ) {
										e.preventDefault();
										setDoc( scopeKey, clearRow( doc, row ) );
								  } }>${ __( 'Use network default', 'svmpforge-product-sync-for-woocommerce' ) }</a></div>`
								: null }</td>
							<td><span class=${ 'st ' + local[ 1 ] }>${ local[ 0 ] }</span></td>
							<td class="muted" style="max-width: 340px">${ row.required ? __( 'Needed to create a copy; always synced.', 'svmpforge-product-sync-for-woocommerce' ) : row.note || '' }${ scopeSite ? html` <span class=${ 'tag' + ( 0 === st.level ? ' src' : '' ) }>${ 0 === st.level ? __( 'Overridden for this store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Inherited', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</td>
						</tr>`;
					} ) }</tbody>
				</table></div><p class="help" style="margin: 8px 0 0">${ __( 'Relationships can allow local edits on copies (Relationships & rules → Direction & mode).', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			</section>

			<section class="card" id="svmp-excl">
				<div class="card-h"><div><h2>${ __( 'Exclusions: what should not sync', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Exclusions always win over other rules. Excluded products show as “Excluded” with the rule name, never as failures.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>${ can ? html`<button type="button" class="components-button is-primary" onClick=${ function () {
					builder[ 1 ]( ! builder[ 0 ] );
				} }>${ __( 'Add exclusion', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }</div>
				${ builder[ 0 ]
					? html`<${ ExclusionBuilder } stores=${ d.stores } fields=${ d.fields } defaultTarget=${ scopeSite } onCancel=${ function () {
							builder[ 1 ]( false );
					  } } onAdd=${ function ( sites, x ) {
							sites.forEach( function ( site ) {
								var key = site ? 'site:' + site : 'network';
								var next = clone( dr[ key ] );
								next.exclusions = ( next.exclusions || [] ).concat( [ Object.assign( { id: newId() }, x ) ] );
								setDoc( key, next );
							} );
							builder[ 1 ]( false );
					  } } />`
					: null }
				<div class="card-b" style="display: flex; flex-direction: column; gap: 8px">
					${ rows.length
						? rows.map( function ( r ) {
								var c = counts[ 0 ][ r.x.id ];
								var on = false !== r.x.enabled;
								return html`<div key=${ r.key + r.x.id } style=${ 'border: 1px solid #dcdcde; border-radius: 2px; padding: 10px 12px; display: grid; grid-template-columns: auto minmax(0, 1fr) auto; gap: 12px; align-items: center; opacity: ' + ( on ? '1' : '0.6' ) }>
									<${ Toggle } on=${ on } disabled=${ ! can || r.inherited } label=${ sprintf( __( 'Enable %s', 'svmpforge-product-sync-for-woocommerce' ), r.x.name ) } onClick=${ function () {
										setExclusion( r.key, r.x.id, { enabled: ! on } );
									} } />
									<div style="min-width: 0"><div class="row" style="gap: 6px"><strong>${ r.x.name }</strong><span class="tag">${ r.scope }${ r.inherited ? ' · ' + __( 'inherited', 'svmpforge-product-sync-for-woocommerce' ) : '' }</span>${ can && ! r.inherited
										? html`<a href="#" style="font-size: 12px; color: #b32d2e" onClick=${ function ( e ) {
												e.preventDefault();
												setExclusion( r.key, r.x.id, null );
										  } }>${ __( 'Remove', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
										: null }</div><div style="margin-top: 2px"><span class="muted">${ __( 'If', 'svmpforge-product-sync-for-woocommerce' ) }</span> ${ condText( r.x.when ) } <span class="muted">→</span> ${ actionText( r.x ) }</div></div>
									<div style="text-align: right"><strong>${ c ? S.n( c.products ) + ( c.complete ? '' : '+' ) : '…' }</strong><div class="muted">${ __( 'products', 'svmpforge-product-sync-for-woocommerce' ) }</div></div>
								</div>`;
						  } )
						: html`<p class="muted" style="margin: 0">${ __( 'No exclusions yet: every product of the enabled types syncs.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }
					<div class="notice notice-info"><p>${ __( 'You can also exclude a single product on its edit screen:', 'svmpforge-product-sync-for-woocommerce' ) } <strong>${ __( 'Product data → Product Sync → Don’t sync this product', 'svmpforge-product-sync-for-woocommerce' ) }</strong>${ __( ', for all stores or for selected stores.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
				</div>
			</section>

			<section class="card" id="svmp-mapping">
				<div class="card-h"><div><h2>${ __( 'Mapping between stores', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Categories, attributes, tax classes and shipping classes are matched by slug. Unmatched values follow these rules.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
				<div class="card-b"><div class="tbl-wrap"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'Data', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Match by', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'If missing on the destination', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Custom mappings', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
					<tbody>
						${ [
							[ 'categories', __( 'Product categories', 'svmpforge-product-sync-for-woocommerce' ), 'product_cat', __( 'Slug, including parent path', 'svmpforge-product-sync-for-woocommerce' ), __( 'Category mappings', 'svmpforge-product-sync-for-woocommerce' ) ],
							[ 'tags', __( 'Tags', 'svmpforge-product-sync-for-woocommerce' ), 'product_tag', __( 'Slug', 'svmpforge-product-sync-for-woocommerce' ), __( 'Tag mappings', 'svmpforge-product-sync-for-woocommerce' ) ],
							[ 'brands', __( 'Brands', 'svmpforge-product-sync-for-woocommerce' ), 'product_brand', __( 'Slug', 'svmpforge-product-sync-for-woocommerce' ), __( 'Brand mappings', 'svmpforge-product-sync-for-woocommerce' ) ],
						].map( function ( g ) {
							var off = 'none' === ( groupMode( g[ 0 ] ) || 'sync' );
							var missing = groupMissing( g[ 0 ] );
							var options = MISSING[ g[ 0 ] ].concat(
								MISSING[ g[ 0 ] ].some( function ( o ) {
									return o[ 0 ] === missing;
								} )
									? []
									: [ [ missing, missing ] ]
							);
							var map = termMap( g[ 0 ] );
							var n = Object.keys( map ).length;
							return html`<tr key=${ g[ 0 ] }><th scope="row"><strong>${ g[ 1 ] }</strong> <code>${ g[ 2 ] }</code>${ off ? html`<div class="muted">${ __( 'Not synced (see Fields)', 'svmpforge-product-sync-for-woocommerce' ) }</div>` : null }</th><td>${ g[ 3 ] }</td><td><select class="wp-input" disabled=${ ! can || off } aria-label=${ sprintf( __( 'Missing %s', 'svmpforge-product-sync-for-woocommerce' ), g[ 1 ] ) } value=${ missing } onChange=${ function ( e ) {
								setMissing( g[ 0 ], e.target.value );
							} }>${ options.map( function ( o ) {
								return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
							} ) }</select>${ 'skip' === missing && 'categories' === g[ 0 ] ? html`<div class="help">${ __( 'Missing categories are left out; a product left without any gets the store’s default category.', 'svmpforge-product-sync-for-woocommerce' ) }</div>` : null }</td><td>${ can && ! off
								? html`<a href="#" onClick=${ function ( e ) {
										e.preventDefault();
										termDialog[ 1 ]( g );
								  } }>${ n ? mappings( n ) : __( 'Add mapping', 'svmpforge-product-sync-for-woocommerce' ) }</a>${ example( map, termName ) }`
								: html`${ mappings( n ) }${ example( map, termName ) }` }</td></tr>`;
						} ) }
						<tr><th scope="row"><strong>${ __( 'Global attributes', 'svmpforge-product-sync-for-woocommerce' ) }</strong> <code>pa_*</code></th><td>${ __( 'Attribute slug, then term slug', 'svmpforge-product-sync-for-woocommerce' ) }</td><td><select class="wp-input" disabled=${ ! can } aria-label=${ __( 'Missing attribute terms', 'svmpforge-product-sync-for-woocommerce' ) } value=${ groupMode( 'attributes' ) || 'sync_all' } onChange=${ function ( e ) {
							setGroupMode( 'attributes', e.target.value );
						} }><option value="sync_all">${ __( 'Create attribute and terms', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="existing_terms_only">${ __( 'Use only the attributes and terms the store has', 'svmpforge-product-sync-for-woocommerce' ) }</option></select></td><td>-</td></tr>
						<tr><th scope="row"><strong>${ __( 'Custom product attributes', 'svmpforge-product-sync-for-woocommerce' ) }</strong></th><td>${ __( 'Name (copied as-is)', 'svmpforge-product-sync-for-woocommerce' ) }</td><td>${ __( 'Always copied', 'svmpforge-product-sync-for-woocommerce' ) }</td><td>-</td></tr>
						<tr><th scope="row"><strong>${ __( 'Tax classes', 'svmpforge-product-sync-for-woocommerce' ) }</strong></th><td>${ __( 'Slug', 'svmpforge-product-sync-for-woocommerce' ) }</td><td>${ __( 'Fail with SVMP-E3104. Tax classes are never created automatically, because tax rates are store-specific.', 'svmpforge-product-sync-for-woocommerce' ) }</td><td>${ can
							? html`<a href="#" onClick=${ function ( e ) {
									e.preventDefault();
									mapDialog[ 1 ]( 'tax_class_map' );
							  } }>${ Object.keys( mapOf( 'tax_class_map' ) ).length ? mappings( Object.keys( mapOf( 'tax_class_map' ) ).length ) : __( 'Add mapping', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
							: mappings( Object.keys( mapOf( 'tax_class_map' ) ).length ) }${ example( mapOf( 'tax_class_map' ), slugName ) }</td></tr>
						<tr><th scope="row"><strong>${ __( 'Shipping classes', 'svmpforge-product-sync-for-woocommerce' ) }</strong> <code>product_shipping_class</code></th><td>${ __( 'Slug', 'svmpforge-product-sync-for-woocommerce' ) }</td><td><select class="wp-input" disabled=${ ! can } aria-label=${ __( 'Missing shipping classes', 'svmpforge-product-sync-for-woocommerce' ) } value=${ shipMissing } onChange=${ function ( e ) {
							var v = e.target.value;
							edit( function ( x ) {
								x.shipping_class_missing = v;
								return x;
							} );
						} }><option value="empty">${ __( 'Leave empty (No shipping class)', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="fail">${ __( 'Fail with SVMP-E3105', 'svmpforge-product-sync-for-woocommerce' ) }</option></select></td><td>${ can
							? html`<a href="#" onClick=${ function ( e ) {
									e.preventDefault();
									mapDialog[ 1 ]( 'shipping_class_map' );
							  } }>${ Object.keys( mapOf( 'shipping_class_map' ) ).length ? mappings( Object.keys( mapOf( 'shipping_class_map' ) ).length ) : __( 'Add mapping', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
							: mappings( Object.keys( mapOf( 'shipping_class_map' ) ).length ) }${ example( mapOf( 'shipping_class_map' ), slugName ) }</td></tr>
					</tbody>
				</table></div></div>
			</section>

			<section class="card" id="svmp-routing">
				<div class="card-h"><div><h2>${ __( 'Routing', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Which stores send products to which. Rows send, columns receive.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><span class="muted">${ __( 'New stores start with the network defaults', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="card-b"><div class="tbl-wrap"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'From ↓ / To →', 'svmpforge-product-sync-for-woocommerce' ) }</th>${ d.stores.map( function ( s ) {
						return html`<th key=${ s.site_id } scope="col" style="text-align: center">${ s.name }</th>`;
					} ) }</tr></thead>
					<tbody>${ d.stores.map( function ( src ) {
						return html`<tr key=${ src.site_id }><th scope="row"><strong>${ src.name }</strong>${ senders[ src.site_id ] ? '' : html` <span class="muted">${ __( '(receives only)', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }</th>${ d.stores.map( function ( dst ) {
							return html`<td key=${ dst.site_id } style="text-align: center">${ src.site_id === dst.site_id
								? html`<span class="muted">-</span>`
								: html`<input type="checkbox" class="cb" disabled=${ ! can } checked=${ routeOn( src.site_id, dst.site_id ) } onChange=${ function () {
										flipRoute( src.site_id, dst.site_id );
								  } } aria-label=${ sprintf( __( 'Send from %1$s to %2$s', 'svmpforge-product-sync-for-woocommerce' ), src.name, dst.name ) } />` }</td>`;
						} ) }</tr>`;
					} ) }</tbody>
				</table></div><p class="help" style="margin: 8px 0 0">${ __( 'Switching a route off pauses that relationship; its copies stay on the store. Switching one on starts sending new changes; use Sync products to copy what already exists.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			</section>

			<section class="grid g-2" id="svmp-policies">
				<div class="card">
					<div class="card-h"><div><h2>${ __( 'When a source product is deleted', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Moving to Trash and permanent deletion are handled separately', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>${ scopeSite ? html`<span class=${ 'tag' + ( 0 === deletion.level ? ' src' : '' ) }>${ 0 === deletion.level ? __( 'Overridden', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Inherited', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</div>
					<div class="card-b" style="display: flex; flex-direction: column; gap: 8px">
						${ delOptions.map( function ( o ) {
							var on = o[ 0 ] === delValue;
							return html`<label key=${ o[ 0 ] } style=${ 'display: flex; gap: 8px; align-items: flex-start; border: 1px solid ' + ( on ? '#2271b1' : '#dcdcde' ) + '; background: ' + ( on ? '#f0f6fc' : '#fff' ) + '; border-radius: 2px; padding: 10px 12px; cursor: pointer' }><input type="radio" name="svmp-del" disabled=${ ! can } checked=${ on } onChange=${ function () {
								edit( function ( x ) {
									x.deletion_policy = o[ 0 ];
									return x;
								} );
							} } style="margin-top: 2px" /><span><strong>${ o[ 1 ] }</strong>${ 'mirror_trash' === o[ 0 ] ? html` <span class="st ok">${ __( 'Recommended', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }<div class="muted">${ o[ 2 ] }</div></span></label>`;
						} ) }
						${ 'delete' === delValue ? html`<div class="notice notice-error"><p>${ __( 'Permanent deletion cannot be undone on destination stores. Orders keep the product name, but links, reviews and the product page are lost.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
					</div>
				</div>
				<div class="card">
					<div class="card-h"><div><h2>${ __( 'Stock & conflicts', 'svmpforge-product-sync-for-woocommerce' ) }</h2></div></div>
					<div class="card-b" style="display: flex; flex-direction: column; gap: 14px">
						<div class="field"><label for="svmp-inv">${ __( 'Stock model', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-inv" disabled=${ ! can } value=${ inventory } onChange=${ function ( e ) {
							var v = e.target.value;
							edit( function ( x ) {
								x.inventory_model = v;
								return x;
							} );
						} }><option value="shared">${ __( 'Shared stock: each sale or refund is sent as a + / − change', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="source_authoritative">${ __( 'Source is authoritative: copy the source quantity', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="independent">${ __( 'Independent stock on each store', 'svmpforge-product-sync-for-woocommerce' ) }</option></select><span class="help">${ __( 'Shared stock stops two simultaneous sales from overwriting each other. Applies only to products with “Manage stock” enabled. Stock status and backorder settings follow field ownership. A nightly check fixes any drift.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
						${ scopeSite
							? html`<p class="help" style="margin: 0">${ __( 'The conflict rule and window are network settings: switch the scope to Network defaults to change them.', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
							: html`<${ Fragment }>
								<div class="field"><label for="svmp-cp">${ __( 'Conflict rule (default)', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-cp" disabled=${ ! can } value=${ settings.default_conflict_policy } onChange=${ function ( e ) {
									setConf( 'default_conflict_policy', e.target.value );
								} }>${ CONFLICT.map( function ( c ) {
									var master = ( d.stores.filter( function ( s ) {
										return s.site_id === settings.master_site;
									} )[ 0 ] || {} ).name;
									return html`<option key=${ c[ 0 ] } value=${ c[ 0 ] }>${ 'master_wins' === c[ 0 ] && master ? c[ 1 ] + ' (' + master + ')' : c[ 1 ] }</option>`;
								} ) }</select><span class="help">${ __( 'Used by new relationships; each relationship can change it.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
								${ 'master_wins' === settings.default_conflict_policy
									? html`<div class="field"><label for="svmp-master">${ __( 'Master store', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-master" disabled=${ ! can } value=${ settings.master_site } onChange=${ function ( e ) {
											setConf( 'master_site', e.target.value );
									  } }><option value="">${ __( 'Choose a store', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ d.stores.map( function ( s ) {
											return html`<option key=${ s.site_id } value=${ s.site_id }>${ s.name }</option>`;
									  } ) }</select></div>`
									: null }
								<div class="field"><label for="svmp-cw">${ __( 'Treat changes as conflicting when they are within', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-cw" disabled=${ ! can } value=${ String( settings.conflict_window ) } onChange=${ function ( e ) {
									setConf( 'conflict_window', Number( e.target.value ) );
								} }>${ WINDOWS.concat( WINDOWS.indexOf( Number( settings.conflict_window ) ) >= 0 ? [] : [ Number( settings.conflict_window ) ] ).map( function ( v ) {
									return html`<option key=${ v } value=${ String( v ) }>${ v < 60 ? sprintf( __( '%d seconds', 'svmpforge-product-sync-for-woocommerce' ), v ) : 3600 === v ? __( '1 hour', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%d minutes', 'svmpforge-product-sync-for-woocommerce' ), Math.round( v / 60 ) ) }</option>`;
								} ) }</select><span class="help">${ __( 'Two changes to the same field on different stores within this time are held for review instead of one silently overwriting the other.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
							</${ Fragment }>` }
						<div class="field"><span class="lab">${ __( 'Prices between stores with different currencies', 'svmpforge-product-sync-for-woocommerce' ) }</span><span>${ __( 'Prices are not sent to a store with a different store currency, unless its relationship has a fixed price rule (for example × 1.08, round to .99) under Relationships & rules → Stock, prices & media.', 'svmpforge-product-sync-for-woocommerce' ) }</span>${ currencyRows.length
							? html`<ul style="margin: 4px 0 0; padding-left: 18px">${ currencyRows.map( function ( c ) {
									return html`<li key=${ c.key }>${ c.text }</li>`;
							  } ) }</ul>`
							: html`<span class="muted">${ currencies.length ? sprintf( __( 'Every store uses %s, so prices are sent as they are.', 'svmpforge-product-sync-for-woocommerce' ), currencies[ 0 ] ) : '' }</span>` }<span class="help">${ __( 'Product Sync does not convert currencies automatically.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
					</div>
				</div>
			</section>

			${ scopeSite ? null : html`<${ S.ResetCard } />` }

			${ dirty && can
				? html`<div style="position: fixed; left: 0; right: 0; bottom: 0; z-index: 50; background: #fff; border-top: 1px solid #dcdcde; box-shadow: 0 -2px 6px rgba(0,0,0,.06); padding: 10px 20px; display: flex; flex-wrap: wrap; gap: 10px; align-items: center" role="region" aria-label=${ __( 'Unsaved changes', 'svmpforge-product-sync-for-woocommerce' ) }>
					<strong>${ __( 'Unsaved changes', 'svmpforge-product-sync-for-woocommerce' ) }</strong><span class="muted">${ dirtyDocs.length ? sprintf( __( 'Saving creates rule set version %d', 'svmpforge-product-sync-for-woocommerce' ), d.latest + 1 ) : __( 'Routing and conflict settings', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="spacer"></span>
					<button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ function () {
						load();
					} }>${ __( 'Discard', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-secondary" disabled=${ busy[ 0 ] || ! dirtyDocs.length } onClick=${ showImpact }>${ __( 'Preview impact', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ save }>${ busy[ 0 ] ? __( 'Saving…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Save rules', 'svmpforge-product-sync-for-woocommerce' ) }</button>
				</div>`
				: null }
			${ mapDialog[ 0 ]
				? html`<${ MapDialog } title=${ 'tax_class_map' === mapDialog[ 0 ] ? __( 'Tax class mappings', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Shipping class mappings', 'svmpforge-product-sync-for-woocommerce' ) } map=${ mapOf( mapDialog[ 0 ] ) } onClose=${ function () {
						mapDialog[ 1 ]( null );
				  } } onSave=${ function ( map ) {
						var key = mapDialog[ 0 ];
						edit( function ( x ) {
							if ( Object.keys( map ).length ) {
								x[ key ] = map;
							} else {
								delete x[ key ];
							}
							return x;
						} );
						mapDialog[ 1 ]( null );
				  } } />`
				: null }
			${ termDialog[ 0 ]
				? html`<${ TermMapDialog } title=${ termDialog[ 0 ][ 4 ] } taxonomy=${ termDialog[ 0 ][ 2 ] } map=${ termMap( termDialog[ 0 ][ 0 ] ) } names=${ termNames[ 0 ] } onClose=${ function () {
						termDialog[ 1 ]( null );
				  } } onSave=${ function ( map, names ) {
						termNames[ 1 ]( Object.assign( {}, termNames[ 0 ], names ) );
						setTermMap( termDialog[ 0 ][ 0 ], map );
						termDialog[ 1 ]( null );
				  } } />`
				: null }
			${ history[ 0 ]
				? html`<${ HistoryDialog } scope=${ scopeSite ? 'site' : 'network' } scopeId=${ scopeSite } onClose=${ function () {
						history[ 1 ]( false );
				  } } onRestored=${ function ( v ) {
						history[ 1 ]( false );
						load( { kind: 'success', text: sprintf( __( 'Version %d restored as a new version.', 'svmpforge-product-sync-for-woocommerce' ), v ) } );
				  } } />`
				: null }
			${ impact[ 0 ]
				? html`<${ S.Dialog } title=${ __( 'Impact of these changes', 'svmpforge-product-sync-for-woocommerce' ) } onClose=${ function () {
						impact[ 1 ]( null );
				  } } footer=${ html`<button type="button" class="components-button is-primary" onClick=${ function () {
						impact[ 1 ]( null );
				  } }>${ __( 'OK', 'svmpforge-product-sync-for-woocommerce' ) }</button>` }>${ impact[ 0 ].loading
						? html`<p class="muted" style="margin: 0">${ __( 'Working it out…', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
						: impact[ 0 ].lines.length
						? html`<ul style="margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 6px">${ impact[ 0 ].lines.map( function ( l, i ) {
								return html`<li key=${ i }>${ l }</li>`;
						  } ) }</ul>`
						: html`<p style="margin: 0">${ __( 'No synced field changes on stores with copies. Exclusions and policies apply to new changes after saving.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</${ S.Dialog }>`
				: null }
		</div>`;
	}

	S.screens.settings = Settings;
	S.rulesKit = {
		FIELDS: FIELDS,
		TERM_TAX: TERM_TAX,
		clone: clone,
		same: same,
		first: first,
		modeAt: modeAt,
		rowState: rowState,
		setRow: setRow,
		clearRow: clearRow,
		setOwner: setOwner,
		condText: condText,
		actionText: actionText,
		newId: newId,
		Toggle: Toggle,
		ExclusionBuilder: ExclusionBuilder,
		TermMapDialog: TermMapDialog,
	};
} )( window.svmp );
