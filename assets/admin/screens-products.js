/**
 * Products (design mockup ProductDetail.dc.html): the product list, and one product's page with
 * where it is, how each copy is doing, a live field comparison, variations and conflicts.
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

	var STATUS = {
		in_sync: __( 'In sync', 'svmpforge-product-sync-for-woocommerce' ),
		behind: __( 'Behind', 'svmpforge-product-sync-for-woocommerce' ),
		modified: __( 'Modified copy', 'svmpforge-product-sync-for-woocommerce' ),
		drift: __( 'Changed on the store', 'svmpforge-product-sync-for-woocommerce' ),
		missing: __( 'Missing', 'svmpforge-product-sync-for-woocommerce' ),
		needs_admin: __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ),
		held: __( 'Held', 'svmpforge-product-sync-for-woocommerce' ),
		paused: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ),
		inactive: __( 'Not active', 'svmpforge-product-sync-for-woocommerce' ),
		creating: __( 'Being created', 'svmpforge-product-sync-for-woocommerce' ),
		queued: __( 'Update queued', 'svmpforge-product-sync-for-woocommerce' ),
		not_sent: __( 'Not sent yet', 'svmpforge-product-sync-for-woocommerce' ),
		excluded: __( 'Excluded', 'svmpforge-product-sync-for-woocommerce' ),
		unlinked: __( 'Unlinked', 'svmpforge-product-sync-for-woocommerce' ),
	};
	var ROWS = {
		name: __( 'Name', 'svmpforge-product-sync-for-woocommerce' ),
		sku: __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ),
		global_unique_id: __( 'GTIN / UPC / EAN', 'svmpforge-product-sync-for-woocommerce' ),
		status: __( 'Status', 'svmpforge-product-sync-for-woocommerce' ),
		regular_price: __( 'Regular price', 'svmpforge-product-sync-for-woocommerce' ),
		sale_price: __( 'Sale price', 'svmpforge-product-sync-for-woocommerce' ),
		tax: __( 'Tax status / class', 'svmpforge-product-sync-for-woocommerce' ),
		stock: __( 'Stock', 'svmpforge-product-sync-for-woocommerce' ),
		backorders: __( 'Backorders', 'svmpforge-product-sync-for-woocommerce' ),
		shipping_class: __( 'Shipping class', 'svmpforge-product-sync-for-woocommerce' ),
		dimensions: __( 'Weight & dimensions', 'svmpforge-product-sync-for-woocommerce' ),
		description: __( 'Description', 'svmpforge-product-sync-for-woocommerce' ),
		short_description: __( 'Short description', 'svmpforge-product-sync-for-woocommerce' ),
		images: __( 'Images', 'svmpforge-product-sync-for-woocommerce' ),
		categories: __( 'Categories', 'svmpforge-product-sync-for-woocommerce' ),
		tags: __( 'Tags', 'svmpforge-product-sync-for-woocommerce' ),
		brands: __( 'Brand', 'svmpforge-product-sync-for-woocommerce' ),
		attributes: __( 'Attributes', 'svmpforge-product-sync-for-woocommerce' ),
	};
	var OWNERS = {
		source: __( 'Source', 'svmpforge-product-sync-for-woocommerce' ),
		source_locked: __( 'Source (locked)', 'svmpforge-product-sync-for-woocommerce' ),
		not_synced: __( 'Not synced', 'svmpforge-product-sync-for-woocommerce' ),
		mapped: __( 'Mapped per store', 'svmpforge-product-sync-for-woocommerce' ),
		some_stores: __( 'Source, some stores', 'svmpforge-product-sync-for-woocommerce' ),
		stock_shared: __( 'Inventory rules (shared stock)', 'svmpforge-product-sync-for-woocommerce' ),
		stock_source_authoritative: __( 'Inventory rules (source quantity)', 'svmpforge-product-sync-for-woocommerce' ),
		stock_independent: __( 'Each store', 'svmpforge-product-sync-for-woocommerce' ),
		stock_mixed: __( 'Inventory rules per store', 'svmpforge-product-sync-for-woocommerce' ),
	};
	var WHY = {
		local_only: [ __( 'Local only', 'svmpforge-product-sync-for-woocommerce' ), 'excl' ],
		modified: [ __( 'Modified', 'svmpforge-product-sync-for-woocommerce' ), 'mod' ],
		drift: [ __( 'Changed on the store', 'svmpforge-product-sync-for-woocommerce' ), 'mod' ],
		mapped: [ __( 'Mapped', 'svmpforge-product-sync-for-woocommerce' ), 'ok' ],
		price_rule: [ __( 'Price rule', 'svmpforge-product-sync-for-woocommerce' ), 'ok' ],
		currency: [ __( 'Other currency', 'svmpforge-product-sync-for-woocommerce' ), 'excl' ],
		behind: [ __( 'Update pending', 'svmpforge-product-sync-for-woocommerce' ), 'pend' ],
		different: [ __( 'Differs', 'svmpforge-product-sync-for-woocommerce' ), 'fail' ],
	};
	var COLORS = { ok: '#00a32a', mod: '#e26f2c', pend: '#dba617', dead: '#d63638', fail: '#d63638', excl: '#c3c4c7' };
	var LINES = { ok: 'solid', mod: 'solid', pend: 'dashed', dead: 'dashed', fail: 'dashed', excl: 'dotted' };
	var TONES = { info: '#2271b1', ok: '#00a32a', warn: '#dba617', bad: '#d63638', muted: '#c3c4c7', mod: '#e26f2c' };
	var POLICY = {
		source_wins: __( 'Source store wins; if the source change is older, ask', 'svmpforge-product-sync-for-woocommerce' ),
		master_wins: __( 'Master store wins', 'svmpforge-product-sync-for-woocommerce' ),
		latest_wins: __( 'Latest change wins', 'svmpforge-product-sync-for-woocommerce' ),
		manual: __( 'Always ask', 'svmpforge-product-sync-for-woocommerce' ),
	};

	function initials( name ) {
		return (
			String( name || '?' )
				.split( /\s+/ )
				.filter( Boolean )
				.slice( 0, 2 )
				.map( function ( w ) {
					return w.charAt( 0 ).toUpperCase();
				} )
				.join( '' ) || '?'
		);
	}

	/** A steady colour per store, for product thumbnails. */
	function storeColor( site ) {
		var palette = [ '#2271b1', '#996800', '#007017', '#00678a', '#8a2424', '#50575e' ];
		var h = 0;
		String( site || '' )
			.split( '' )
			.forEach( function ( ch ) {
				h = ( h * 31 + ch.charCodeAt( 0 ) ) % 9973;
			} );
		return palette[ h % palette.length ];
	}

	function fieldList( fields ) {
		return ( fields || [] )
			.map( function ( f ) {
				return S.label( f ).toLowerCase();
			} )
			.join( ', ' );
	}

	function price( p ) {
		if ( ! p ) {
			return '—';
		}
		return p[ 0 ] === p[ 1 ] ? p[ 0 ].toFixed( 2 ) : p[ 0 ].toFixed( 2 ) + ' – ' + p[ 1 ].toFixed( 2 );
	}

	function excludedText( by ) {
		if ( ! by ) {
			return '';
		}
		if ( 'product' === by ) {
			return __( 'This product’s own setting: Don’t sync this product', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 0 === by.indexOf( 'rule ' ) ) {
			return sprintf( __( 'Rule: %s', 'svmpforge-product-sync-for-woocommerce' ), by.slice( 5 ).replace( /^“|”$/g, '' ) );
		}
		if ( /:product_types$/.test( by ) ) {
			return __( 'Its product type is not synced to this store', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( /:product_filter$/.test( by ) ) {
			return __( 'Outside this store’s “Only include if” condition', 'svmpforge-product-sync-for-woocommerce' );
		}
		return by;
	}

	function statusLabel( d ) {
		if ( 'retrying' === d.key && d.failure ) {
			return sprintf( __( 'Retrying %1$d of %2$d', 'svmpforge-product-sync-for-woocommerce' ), Math.max( 1, d.failure.attempts ), Math.max( d.failure.attempts, d.failure.max_attempts ) );
		}
		return STATUS[ d.key ] || S.label( d.key );
	}

	function failureWhy( f ) {
		return [ f.http_status ? String( f.http_status ) : '', f.code || '' ].filter( Boolean ).join( ' ' ) || __( 'failed', 'svmpforge-product-sync-for-woocommerce' );
	}

	/** One line under a destination's name. */
	function destMeta( d ) {
		switch ( d.key ) {
			case 'in_sync':
				return sprintf( __( 'Synced %s', 'svmpforge-product-sync-for-woocommerce' ), S.when( d.last_synced_at ) ) + ( 'two_way' === d.rel_mode ? ' · ' + __( 'two-way', 'svmpforge-product-sync-for-woocommerce' ) : '' );
			case 'behind':
				return sprintf( __( 'Has version %1$d; the source is at a newer one', 'svmpforge-product-sync-for-woocommerce' ), d.applied_version );
			case 'modified':
				return sprintf( __( 'Synced %1$s · %2$s edited locally', 'svmpforge-product-sync-for-woocommerce' ), S.when( d.last_synced_at ), fieldList( d.modified_fields ) || __( 'fields', 'svmpforge-product-sync-for-woocommerce' ) );
			case 'drift':
				return sprintf( __( '%s changed on the store', 'svmpforge-product-sync-for-woocommerce' ), fieldList( d.drift_fields ) || __( 'fields', 'svmpforge-product-sync-for-woocommerce' ) );
			case 'missing':
				return __( 'The copy was deleted on the store', 'svmpforge-product-sync-for-woocommerce' );
			case 'retrying':
				return sprintf( __( '%1$s · next attempt %2$s', 'svmpforge-product-sync-for-woocommerce' ), failureWhy( d.failure ), S.when( d.failure.next_at ) );
			case 'needs_admin':
			case 'held':
				return sprintf( __( '%s · not retried', 'svmpforge-product-sync-for-woocommerce' ), failureWhy( d.failure ) );
			case 'paused':
				return __( 'Relationship paused: changes wait', 'svmpforge-product-sync-for-woocommerce' );
			case 'inactive':
				return __( 'Relationship not active yet', 'svmpforge-product-sync-for-woocommerce' );
			case 'creating':
			case 'queued':
				return __( 'On its way to the store', 'svmpforge-product-sync-for-woocommerce' );
			case 'not_sent':
				return __( 'Not on this store yet', 'svmpforge-product-sync-for-woocommerce' );
			case 'excluded':
				return excludedText( d.excluded_by );
			case 'unlinked':
				return __( 'Kept on the store as a normal product', 'svmpforge-product-sync-for-woocommerce' );
		}
		return '';
	}

	/** The note in a copy's details. */
	function destNote( d ) {
		switch ( d.key ) {
			case 'in_sync':
				return __( 'All synchronized fields match the source.', 'svmpforge-product-sync-for-woocommerce' );
			case 'behind':
				return __( 'A newer version has not reached this store yet. Resync this copy to send it now.', 'svmpforge-product-sync-for-woocommerce' );
			case 'modified':
				return sprintf( __( 'Local edits are allowed here for %s. Source updates to all other fields still apply.', 'svmpforge-product-sync-for-woocommerce' ), fieldList( d.modified_fields ) || __( 'some fields', 'svmpforge-product-sync-for-woocommerce' ) );
			case 'drift':
				return sprintf( __( '%s changed on the store although the source controls them. Overwrite them with the source values, or keep the store’s values.', 'svmpforge-product-sync-for-woocommerce' ), fieldList( d.drift_fields ) || __( 'Some fields', 'svmpforge-product-sync-for-woocommerce' ) );
			case 'missing':
				return __( 'The copy is gone from the store. Resync this copy to create it again.', 'svmpforge-product-sync-for-woocommerce' );
			case 'retrying':
				return __( 'The change waits in this store’s queue and is applied once when the store responds. The event ID makes sure no duplicate is created.', 'svmpforge-product-sync-for-woocommerce' );
			case 'needs_admin':
			case 'held':
				return sprintf( __( 'Blocked: %s Fix the cause, then retry it from Failures or resync this copy.', 'svmpforge-product-sync-for-woocommerce' ), d.failure && d.failure.message ? d.failure.message : '' );
			case 'paused':
				return __( 'The relationship is paused, so changes wait until it is resumed.', 'svmpforge-product-sync-for-woocommerce' );
			case 'not_sent':
				return __( 'This product existed before the relationship, or was never sent here. Resync this copy to create it.', 'svmpforge-product-sync-for-woocommerce' );
			case 'excluded':
				return sprintf( __( 'This product is never sent here. %s.', 'svmpforge-product-sync-for-woocommerce' ), excludedText( d.excluded_by ) );
			case 'unlinked':
				return __( 'The store unlinked this copy. It keeps the product and no longer receives updates.', 'svmpforge-product-sync-for-woocommerce' );
		}
		return __( 'On its way to the store.', 'svmpforge-product-sync-for-woocommerce' );
	}

	function timelineText( e ) {
		var fields = ( e.fields || [] ).slice( 0, 4 ).map( S.label ).join( ', ' ) + ( ( e.fields || [] ).length > 4 ? '…' : '' );
		switch ( e.kind ) {
			case 'created':
				return sprintf( __( 'Created on %1$s (version %2$d)', 'svmpforge-product-sync-for-woocommerce' ), e.store, e.version ) + ( e.deliveries ? ' · ' + S.plural( e.deliveries, __( 'sent to %s store', 'svmpforge-product-sync-for-woocommerce' ), __( 'sent to %s stores', 'svmpforge-product-sync-for-woocommerce' ) ) : '' );
			case 'updated':
				return ( fields ? sprintf( __( 'Updated on %1$s (%2$s) → version %3$d', 'svmpforge-product-sync-for-woocommerce' ), e.store, fields, e.version ) : sprintf( __( 'Updated on %1$s → version %2$d', 'svmpforge-product-sync-for-woocommerce' ), e.store, e.version ) ) + ( e.deliveries ? ' · ' + S.plural( e.deliveries, __( '%s delivery', 'svmpforge-product-sync-for-woocommerce' ), __( '%s deliveries', 'svmpforge-product-sync-for-woocommerce' ) ) : '' );
			case 'repair':
				return sprintf( __( 'Version %d sent again (resync or repair)', 'svmpforge-product-sync-for-woocommerce' ), e.version );
			case 'stock.adjusted':
				return null !== e.stock_set ? sprintf( __( 'Stock set to %1$d on %2$s', 'svmpforge-product-sync-for-woocommerce' ), e.stock_set, e.store ) : sprintf( __( 'Stock %1$s on %2$s', 'svmpforge-product-sync-for-woocommerce' ), ( e.stock_delta > 0 ? '+' : '' ) + e.stock_delta, e.store );
			case 'trashed':
				return sprintf( __( 'Moved to Trash on %s', 'svmpforge-product-sync-for-woocommerce' ), e.store );
			case 'restored':
				return sprintf( __( 'Restored on %s', 'svmpforge-product-sync-for-woocommerce' ), e.store );
			case 'deleted':
				return sprintf( __( 'Deleted permanently on %s', 'svmpforge-product-sync-for-woocommerce' ), e.store );
			case 'delivery':
				if ( 'succeeded' === e.status ) {
					return e.created ? sprintf( __( '%1$s: created as product %2$d', 'svmpforge-product-sync-for-woocommerce' ), e.store, e.local_id ) : sprintf( __( '%1$s: version %2$d applied', 'svmpforge-product-sync-for-woocommerce' ), e.store, e.version );
				}
				if ( 'partial' === e.status ) {
					return sprintf( __( '%s: applied, but some images could not be copied', 'svmpforge-product-sync-for-woocommerce' ), e.store );
				}
				if ( 'excluded' === e.status ) {
					return sprintf( __( '%s: not sent (excluded by the rules)', 'svmpforge-product-sync-for-woocommerce' ), e.store );
				}
				if ( 'retry_scheduled' === e.status ) {
					return sprintf( __( '%1$s: %2$s → retry %3$d scheduled', 'svmpforge-product-sync-for-woocommerce' ), e.store, e.why || __( 'failed', 'svmpforge-product-sync-for-woocommerce' ), e.attempts + 1 );
				}
				return sprintf( __( '%1$s: %2$s → Needs admin', 'svmpforge-product-sync-for-woocommerce' ), e.store, e.why || __( 'failed', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		return sprintf( '%1$s · %2$s', S.label( e.kind ), e.store );
	}

	function value( v ) {
		if ( null === v || undefined === v || '' === v ) {
			return '—';
		}
		return 'object' === typeof v ? JSON.stringify( v ) : String( v );
	}

	/* ------------------------------------------------------------------ list */

	function ProductList( props ) {
		var initialView = { conflicts: 'conflicts', copies: 'modified', attention: 'attention', modified: 'modified' }[ props.route[ 1 ] ] || 'all';
		var view = useState( initialView );
		var q = useState( '' );
		var typed = useState( '' );
		var page = useState( 1 );
		var site = useState( '' );
		var stores = useState( [] );
		S.useHeader( { crumbs: [ { label: __( 'Products', 'svmpforge-product-sync-for-woocommerce' ) } ] } );
		useEffect( function () {
			S.get( '/admin/sites' )
				.then( function ( r ) {
					stores[ 1 ]( r.sites || [] );
				} )
				.catch( function () {} );
		}, [] );
		useEffect(
			function () {
				var t = window.setTimeout( function () {
					q[ 1 ]( typed[ 0 ] );
					page[ 1 ]( 1 );
				}, 400 );
				return function () {
					window.clearTimeout( t );
				};
			},
			[ typed[ 0 ] ]
		);
		var query = '/admin/products?view=' + view[ 0 ] + '&page=' + page[ 0 ] + '&per_page=20&q=' + encodeURIComponent( q[ 0 ] ) + '&site=' + site[ 0 ];
		var poll = S.usePoll(
			function () {
				return S.get( query );
			},
			15000,
			[ query ]
		);
		var data = poll.data;
		var counts = ( data && data.counts ) || {};
		var views = [
			[ 'all', __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'attention', __( 'Needs attention', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'conflicts', __( 'Conflicts', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'modified', __( 'Modified copies', 'svmpforge-product-sync-for-woocommerce' ) ],
		];
		function chips( p ) {
			var out = [];
			if ( p.in_sync ) {
				out.push( [ 'ok', sprintf( __( '%s in sync', 'svmpforge-product-sync-for-woocommerce' ), S.n( p.in_sync ) ) ] );
			}
			if ( p.modified ) {
				out.push( [ 'mod', sprintf( __( '%s modified', 'svmpforge-product-sync-for-woocommerce' ), S.n( p.modified ) ) ] );
			}
			if ( p.behind ) {
				out.push( [ 'pend', sprintf( __( '%s behind', 'svmpforge-product-sync-for-woocommerce' ), S.n( p.behind ) ) ] );
			}
			if ( p.pending.length ) {
				out.push( [ 'pend', sprintf( __( '%s queued', 'svmpforge-product-sync-for-woocommerce' ), S.n( p.pending.length ) ) ] );
			}
			if ( p.retrying.length ) {
				out.push( [ 'pend', sprintf( __( '%s retrying', 'svmpforge-product-sync-for-woocommerce' ), S.n( p.retrying.length ) ) ] );
			}
			if ( p.failing.length ) {
				out.push( [ 'dead', sprintf( __( '%s needs admin', 'svmpforge-product-sync-for-woocommerce' ), S.n( p.failing.length ) ) ] );
			}
			if ( p.missing ) {
				out.push( [ 'fail', sprintf( __( '%s missing', 'svmpforge-product-sync-for-woocommerce' ), S.n( p.missing ) ) ] );
			}
			return out;
		}
		return html`<div class="wrap">
			<div class="head"><div><h2 class="wp-heading-inline">${ __( 'Products', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ __( 'Every product in the network: where its copies are, how each one is doing, and what needs a decision. Open a product to see its copies, compare fields across stores and resolve conflicts.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			<ul class="subsubsub">${ views.map( function ( v ) {
				return html`<li key=${ v[ 0 ] }><a href="#" class=${ view[ 0 ] === v[ 0 ] ? 'current' : '' } aria-current=${ view[ 0 ] === v[ 0 ] ? 'page' : undefined } onClick=${ function ( e ) {
					e.preventDefault();
					view[ 1 ]( v[ 0 ] );
					page[ 1 ]( 1 );
				} }>${ v[ 1 ] } <span class="count">(${ S.n( counts[ v[ 0 ] ] || 0 ) })</span></a></li>`;
			} ) }</ul>
			<div class="tablenav">
				<label class="sr" for="svmp-pq">${ __( 'Search products', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-pq" type="search" class="wp-input" style="min-width: 260px" placeholder=${ __( 'Name, SKU or global ID', 'svmpforge-product-sync-for-woocommerce' ) } value=${ typed[ 0 ] } onInput=${ function ( e ) {
					typed[ 1 ]( e.target.value );
				} } />
				<select class="wp-input" aria-label=${ __( 'Source store', 'svmpforge-product-sync-for-woocommerce' ) } value=${ site[ 0 ] } onChange=${ function ( e ) {
					site[ 1 ]( e.target.value );
					page[ 1 ]( 1 );
				} }><option value="">${ __( 'All source stores', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ stores[ 0 ].map( function ( s ) {
					return html`<option key=${ s.site_id } value=${ s.site_id }>${ s.name || s.host }</option>`;
				} ) }</select>
				${ data ? html`<div class="tablenav-pages"><span>${ S.plural( data.total, __( '%s product', 'svmpforge-product-sync-for-woocommerce' ), __( '%s products', 'svmpforge-product-sync-for-woocommerce' ) ) }</span>${ data.pages > 1
					? html`<${ Fragment }><a class=${ 'pg' + ( data.page <= 1 ? ' dis' : '' ) } href="#" aria-label=${ __( 'Previous page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function ( e ) {
							e.preventDefault();
							if ( data.page > 1 ) {
								page[ 1 ]( data.page - 1 );
							}
					  } }>‹</a><span>${ sprintf( __( '%1$d of %2$d', 'svmpforge-product-sync-for-woocommerce' ), data.page, data.pages ) }</span><a class=${ 'pg' + ( data.page >= data.pages ? ' dis' : '' ) } href="#" aria-label=${ __( 'Next page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function ( e ) {
							e.preventDefault();
							if ( data.page < data.pages ) {
								page[ 1 ]( data.page + 1 );
							}
					  } }>›</a></${ Fragment }>`
					: null }</div>` : null }
			</div>
			${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : null }
			<div class="tbl-wrap"><table class="widefat">
				<thead><tr><th scope="col" style="width: 52px"><span class="sr">${ __( 'Image', 'svmpforge-product-sync-for-woocommerce' ) }</span></th><th scope="col">${ __( 'Product', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Source', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Copies', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Conflicts', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Last change', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
				<tbody>${ ! data
					? html`<tr><td colspan="6" class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>`
					: ! data.items.length
					? html`<tr><td colspan="6" style="padding: 32px 16px; text-align: center"><strong>${ __( 'No products here.', 'svmpforge-product-sync-for-woocommerce' ) }</strong><div class="muted">${ q[ 0 ] ? __( 'Try another search.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Products appear once a store sends them to the Hub.', 'svmpforge-product-sync-for-woocommerce' ) }</div></td></tr>`
					: data.items.map( function ( p ) {
							var c = chips( p );
							return html`<tr key=${ p.gid }>
								<td><span class="thumb" style=${ 'background: ' + storeColor( p.source_site ) } aria-hidden="true">${ initials( p.name ) }</span></td>
								<td><strong><a href=${ '#/products/' + p.gid }>${ p.name }</a></strong><div class="muted" style="font-size: 12px">${ p.sku ? html`<code>${ p.sku }</code> · ` : null }${ S.label( p.type ) }${ p.variations ? ' · ' + S.plural( p.variations, __( '%s variation', 'svmpforge-product-sync-for-woocommerce' ), __( '%s variations', 'svmpforge-product-sync-for-woocommerce' ) ) : '' }</div></td>
								<td>${ p.source_name }</td>
								<td>${ c.length
									? html`<span class="row" style="gap: 4px">${ c.map( function ( x, i ) {
											return html`<span key=${ i } class=${ 'st ' + x[ 0 ] }>${ x[ 1 ] }</span>`;
									  } ) }</span>`
									: html`<span class="muted">${ __( 'Not on other stores', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }</td>
								<td>${ p.conflicts ? html`<a href=${ '#/products/' + p.gid + '/conflicts' }><span class="st conf">${ S.n( p.conflicts ) }</span></a>` : html`<span class="muted">-</span>` }</td>
								<td>${ S.timeAgo( p.updated_at ) }<div class="muted">${ sprintf( __( 'version %d', 'svmpforge-product-sync-for-woocommerce' ), p.version ) }</div></td>
							</tr>`;
					  } ) }</tbody>
			</table></div>
		</div>`;
	}

	/* ------------------------------------------------------------------ product page */

	function ProductPage( props ) {
		var gid = props.route[ 1 ];
		var poll = S.usePoll(
			function () {
				return S.get( '/admin/products/' + gid );
			},
			10000,
			[ gid ]
		);
		var compare = useState( null );
		var comparing = useState( false );
		var tab = useState( { fields: 'fields', variations: 'vars', conflicts: 'conflict' }[ props.route[ 2 ] ] || 'rel' );
		var sel = useState( '' );
		var onlyDiff = useState( false );
		var note = useState( null );
		var busy = useState( false );
		var ask = useState( null );
		var others = useState( [] );
		var p = poll.data;

		S.useHeader( { crumbs: [ { label: __( 'Products', 'svmpforge-product-sync-for-woocommerce' ), href: '#/products' }, { label: p ? p.name : '…' } ] } );

		function runCompare( fresh ) {
			comparing[ 1 ]( true );
			S.post( '/admin/products/' + gid + '/compare', { fresh: !! fresh } )
				.then( function ( r ) {
					compare[ 1 ]( r );
					comparing[ 1 ]( false );
				} )
				.catch( function ( e ) {
					compare[ 1 ]( { error: e.message } );
					comparing[ 1 ]( false );
				} );
		}
		useEffect(
			function () {
				runCompare( false );
				S.get( '/admin/conflicts?status=open&per_page=200' )
					.then( function ( r ) {
						others[ 1 ]( r.items || [] );
					} )
					.catch( function () {} );
			},
			[ gid ]
		);

		if ( ! p ) {
			return html`<div class="wrap">${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message } <a href="#/products">${ __( 'All products', 'svmpforge-product-sync-for-woocommerce' ) }</a></p></div>` : html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>`;
		}

		var dests = p.destinations;
		var picked =
			dests.filter( function ( d ) {
				return d.site_id === sel[ 0 ];
			} )[ 0 ] ||
			dests.filter( function ( d ) {
				return 'in_sync' !== d.key;
			} )[ 0 ] ||
			dests[ 0 ];
		var cmp = compare[ 0 ];
		var operate = !! S.boot.caps.operate;

		function act( path, data, done ) {
			busy[ 1 ]( true );
			S.post( path, data || {} )
				.then( function () {
					busy[ 1 ]( false );
					ask[ 1 ]( null );
					note[ 1 ]( { kind: 'success', text: done } );
					poll.reload();
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					ask[ 1 ]( null );
					note[ 1 ]( { kind: 'error', text: e.message } );
				} );
		}

		/* -- summary -- */
		var groups = {
			ok: { label: STATUS.in_sync, cls: 'ok', keys: [ 'in_sync' ] },
			mod: { label: __( 'Modified copy', 'svmpforge-product-sync-for-woocommerce' ), cls: 'mod', keys: [ 'modified', 'drift' ] },
			pend: { label: __( 'On its way', 'svmpforge-product-sync-for-woocommerce' ), cls: 'pend', keys: [ 'creating', 'queued', 'behind', 'not_sent', 'paused' ] },
			retry: { label: __( 'Retrying', 'svmpforge-product-sync-for-woocommerce' ), cls: 'pend', keys: [ 'retrying' ] },
			bad: { label: STATUS.needs_admin, cls: 'dead', keys: [ 'needs_admin', 'held', 'missing' ] },
		};
		var excludedCount = dests.filter( function ( d ) {
			return [ 'excluded', 'unlinked', 'inactive' ].indexOf( d.key ) >= 0;
		} ).length;
		var summary = Object.keys( groups )
			.map( function ( k ) {
				var g = groups[ k ];
				var hits = dests.filter( function ( d ) {
					return g.keys.indexOf( d.key ) >= 0;
				} );
				return { k: k, g: g, hits: hits };
			} )
			.filter( function ( x ) {
				return x.hits.length || 'ok' === x.k;
			} );

		var header = html`<section class="card">
			<div class="card-b" style="display: flex; flex-wrap: wrap; gap: 18px; align-items: center">
				${ p.image
					? html`<img src=${ p.image } alt="" style="width: 80px; height: 80px; object-fit: cover; border-radius: 2px; border: 1px solid #dcdcde" />`
					: html`<div class="thumb" style=${ 'width: 80px; height: 80px; font-size: 20px; background: ' + storeColor( p.source.site_id ) } role="img" aria-label=${ __( 'Product image placeholder', 'svmpforge-product-sync-for-woocommerce' ) }>${ initials( p.name ) }</div>` }
				<div style="flex: 1 1 320px; min-width: 0; display: flex; flex-direction: column; gap: 6px">
					<div class="row" style="gap: 6px"><span class="tag src">${ __( 'Primary product', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="tag">${ 'variable' === p.type ? sprintf( __( 'Variable product · %d variations', 'svmpforge-product-sync-for-woocommerce' ), p.variations ) : sprintf( __( '%s product', 'svmpforge-product-sync-for-woocommerce' ), S.label( p.type ) ) }</span>${ p.status ? html`<span class="tag">${ 'publish' === p.status ? __( 'Published', 'svmpforge-product-sync-for-woocommerce' ) : S.label( p.status ) }</span>` : null }${ p.excluded_here ? html`<span class="tag">${ __( 'Not synced (product setting)', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</div>
					<h2 class="wp-heading-inline">${ p.name }</h2>
					<div class="muted">${ p.sku ? html`${ __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ) } <code>${ p.sku }</code> · ` : null }${ __( 'Source', 'svmpforge-product-sync-for-woocommerce' ) } <strong style="color: #1d2327">${ p.source.name }</strong>, ${ sprintf( __( 'product ID %d', 'svmpforge-product-sync-for-woocommerce' ), p.source.local_id ) }${ p.source.edit_url ? html` (<a href=${ p.source.edit_url } target="_blank" rel="noopener">${ sprintf( __( 'edit on %s ↗', 'svmpforge-product-sync-for-woocommerce' ), p.source.name ) }</a>)` : null } · ${ __( 'Global ID', 'svmpforge-product-sync-for-woocommerce' ) } <code title=${ p.gid }>${ p.gid.slice( 0, 12 ) }…</code> · ${ sprintf( __( 'Source version %d', 'svmpforge-product-sync-for-woocommerce' ), p.version ) }</div>
				</div>
				<div class="row"><a class="components-button is-tertiary" href=${ '#/queue/product/' + p.gid }>${ __( 'View log', 'svmpforge-product-sync-for-woocommerce' ) }</a><button type="button" class="components-button is-secondary" disabled=${ comparing[ 0 ] } onClick=${ function () {
					tab[ 1 ]( 'fields' );
					runCompare( true );
				} }>${ comparing[ 0 ] ? __( 'Comparing…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Compare with all copies', 'svmpforge-product-sync-for-woocommerce' ) }</button>${ operate
					? html`<button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] || ! dests.length } onClick=${ function () {
							ask[ 1 ]( { kind: 'resync_all' } );
					  } }>${ __( 'Resync all copies', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }</div>
			</div>
		</section>`;

		var summaryStrip = html`<section class="summary" aria-label=${ __( 'Copy status summary', 'svmpforge-product-sync-for-woocommerce' ) }>
			<div class="it"><span class="lbl">${ __( 'Destinations', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( dests.length ) }</span><span class="sub">${ sprintf( __( '%1$d eligible · %2$d excluded', 'svmpforge-product-sync-for-woocommerce' ), dests.length - excludedCount, excludedCount ) }</span></div>
			${ summary.map( function ( x ) {
				return html`<div key=${ x.k } class=${ 'it' + ( 'bad' === x.k ? ' bad' : '' ) }><span class="lbl"><span class=${ 'st ' + x.g.cls }>${ x.g.label }</span></span><span class="val">${ S.n( x.hits.length ) }</span><span class="sub">${ x.hits.length
					? x.hits
							.map( function ( d ) {
								return d.name + ( 'mod' === x.k ? ' · ' + ( fieldList( d.drift_fields.length ? d.drift_fields : d.modified_fields ) || __( 'fields', 'svmpforge-product-sync-for-woocommerce' ) ) : 'retry' === x.k && d.failure ? ' · ' + S.when( d.failure.next_at ) : 'bad' === x.k && d.failure ? ' · ' + ( d.failure.code || d.failure.http_status ) : '' );
							} )
							.join( ', ' )
					: __( 'No store yet', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>`;
			} ) }
		</section>`;

		var diffs = cmp && cmp.rows ? cmp.differences : null;
		var tabs = [
			[ 'rel', __( 'Relationship', 'svmpforge-product-sync-for-woocommerce' ), null ],
			[ 'fields', __( 'Field comparison', 'svmpforge-product-sync-for-woocommerce' ), diffs ],
			[ 'vars', __( 'Variations', 'svmpforge-product-sync-for-woocommerce' ), p.variations || null ],
			[ 'conflict', __( 'Conflicts', 'svmpforge-product-sync-for-woocommerce' ), p.conflicts.length || null ],
		];
		var tabBar = html`<div class="svmp-nav" role="tablist" aria-label=${ __( 'Product views', 'svmpforge-product-sync-for-woocommerce' ) } style="border: 1px solid #dcdcde; padding: 0 8px">${ tabs.map( function ( t ) {
			return html`<a key=${ t[ 0 ] } href="#" role="tab" class=${ tab[ 0 ] === t[ 0 ] ? 'active' : '' } aria-selected=${ tab[ 0 ] === t[ 0 ] ? 'true' : 'false' } onClick=${ function ( e ) {
				e.preventDefault();
				tab[ 1 ]( t[ 0 ] );
			} }>${ t[ 1 ] }${ t[ 2 ] ? html` <span class="count">${ S.n( t[ 2 ] ) }</span>` : null }</a>`;
		} ) }</div>`;

		/* -- relationship tab -- */
		var relTab = html`<${ Fragment }>
			<section class="card">
				<div class="card-h"><div><h2>${ __( 'Where this product is', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'One source, every copy. Select a store to see its copy.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><div class="legend"><span><i class="sw" style="background: #00a32a"></i>${ __( 'In sync', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #e26f2c"></i>${ __( 'Modified', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #dba617"></i>${ __( 'On its way / retrying', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #d63638"></i>${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #c3c4c7"></i>${ __( 'Excluded', 'svmpforge-product-sync-for-woocommerce' ) }</span></div></div>
				<div class="card-b" style="display: grid; grid-template-columns: minmax(220px, 290px) minmax(50px, 1fr) minmax(260px, 2.4fr); align-items: center">
					<div style="border: 2px solid #2271b1; border-radius: 2px; padding: 14px; display: flex; flex-direction: column; gap: 6px; background: #f0f6fc">
						<span class="tag src" style="align-self: flex-start">${ __( 'Source', 'svmpforge-product-sync-for-woocommerce' ) }</span><strong style="font-size: 15px">${ p.source.name }</strong><span class="muted mono">${ p.source.host }</span>
						<dl class="kv" style="grid-template-columns: auto 1fr; font-size: 12.5px"><dt>${ __( 'Product ID', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd class="mono">${ p.source.local_id }</dd><dt>${ __( 'Version', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd class="mono">${ p.version } · ${ S.hm( p.updated_at ) }</dd><dt>${ __( 'Regular price', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ price( p.price ) }</dd><dt>${ __( 'Stock', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ cmp && cmp.source_stock ? cmp.source_stock : '—' }</dd><dt>${ __( 'Images', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ p.images ? sprintf( __( '%1$d main + %2$d gallery', 'svmpforge-product-sync-for-woocommerce' ), p.images - p.gallery, p.gallery ) : __( 'None', 'svmpforge-product-sync-for-woocommerce' ) }</dd></dl>
					</div>
					<div style="align-self: stretch; display: flex; flex-direction: column; justify-content: space-around; padding: 26px 0">${ dests.map( function ( d ) {
						return html`<div key=${ d.site_id } style=${ 'border-top: 2px ' + LINES[ d.cls ] + ' ' + COLORS[ d.cls ] + '; position: relative' }><span style=${ 'position: absolute; right: -1px; top: -6px; border-left: 8px solid ' + COLORS[ d.cls ] + '; border-top: 5px solid transparent; border-bottom: 5px solid transparent' }></span></div>`;
					} ) }</div>
					<div style="display: flex; flex-direction: column; gap: 8px">${ dests.length
						? dests.map( function ( d ) {
								var on = picked && d.site_id === picked.site_id;
								return html`<button key=${ d.site_id } type="button" aria-pressed=${ on ? 'true' : 'false' } onClick=${ function () {
									sel[ 1 ]( d.site_id );
								} } style=${ 'text-align: left; font: inherit; cursor: pointer; border: 1px solid ' + ( on ? '#2271b1' : '#dcdcde' ) + '; background: ' + ( on ? '#f0f6fc' : '#fff' ) + '; border-radius: 2px; padding: 10px 12px; display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 4px 12px; align-items: center; color: #1d2327' }>
									<strong>${ d.name }</strong><span class=${ 'st ' + d.cls }>${ statusLabel( d ) }</span><span class="muted" style="font-size: 12px">${ destMeta( d ) }</span><span class="muted mono">${ d.local_id ? sprintf( __( 'product %d', 'svmpforge-product-sync-for-woocommerce' ), d.local_id ) : __( 'not created yet', 'svmpforge-product-sync-for-woocommerce' ) }</span>
								</button>`;
						  } )
						: html`<p class="muted" style="margin: 0">${ __( 'No store receives products from this source yet.', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/relationships">${ __( 'Relationships & rules', 'svmpforge-product-sync-for-woocommerce' ) }</a></p>` }</div>
				</div>
			</section>
			<div class="split">
				${ picked
					? html`<section class="card panel">
						<div class="card-h"><div><h2>${ picked.name }</h2><p>${ __( 'Copy details', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><span class=${ 'st ' + picked.cls }>${ statusLabel( picked ) }</span></div>
						<div class="card-b"><dl class="kv">
							<dt>${ __( 'Local product ID', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd class="mono">${ picked.local_id || __( 'not created yet', 'svmpforge-product-sync-for-woocommerce' ) }</dd>
							<dt>${ __( 'Source product', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd class="mono">${ p.source.name } · ${ p.source.local_id }</dd>
							<dt>${ __( 'Last successful sync', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ picked.last_synced_at ? S.when( picked.last_synced_at ) : __( 'Never', 'svmpforge-product-sync-for-woocommerce' ) }</dd>
							<dt>${ __( 'Applied version', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd class="mono">${ picked.applied_version || '-' }</dd>
							<dt>${ __( 'Rule set', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ picked.rule_set ? html`<a href=${ '#/relationships/' + picked.relationship_id }>${ sprintf( __( 'Relationship rules, version %d', 'svmpforge-product-sync-for-woocommerce' ), picked.rule_set ) }</a>` : html`<a href=${ '#/relationships/' + picked.relationship_id }>${ __( 'Network defaults', 'svmpforge-product-sync-for-woocommerce' ) }</a>` }</dd>
							<dt>${ __( 'Note', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ destNote( picked ) }</dd>
						</dl></div>
						${ operate
							? html`<div class="card-f">
								${ picked.failure ? html`<a class="components-button is-primary is-small" href=${ '#/failures/dest/' + picked.site_id }>${ __( 'Open failure', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }
								${ 'drift' === picked.key || 'modified' === picked.key
									? html`<button type="button" class="components-button is-secondary is-small" disabled=${ busy[ 0 ] } onClick=${ function () {
											ask[ 1 ]( { kind: 'overwrite', d: picked } );
									  } }>${ __( 'Overwrite with source', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
									: null }
								${ 'drift' === picked.key
									? html`<button type="button" class="components-button is-secondary is-small" disabled=${ busy[ 0 ] } onClick=${ function () {
											act( '/admin/products/' + p.gid + '/keep', { site: picked.site_id }, sprintf( __( 'The values on %s are kept. The next source change to those fields still updates them.', 'svmpforge-product-sync-for-woocommerce' ), picked.name ) );
									  } }>${ __( 'Keep local changes', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
									: null }
								${ [ 'excluded', 'unlinked', 'inactive' ].indexOf( picked.key ) < 0
									? html`<button type="button" class="components-button is-tertiary is-small" disabled=${ busy[ 0 ] || 'paused' === picked.key } onClick=${ function () {
											act( '/admin/products/' + p.gid + '/resync', { site: picked.site_id }, sprintf( __( '%s will receive the current version in the background.', 'svmpforge-product-sync-for-woocommerce' ), picked.name ) );
									  } }>${ __( 'Resync this copy', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
									: null }
								${ S.boot.caps.rules && 'excluded' !== picked.key
									? html`<button type="button" class="components-button is-tertiary is-small" disabled=${ busy[ 0 ] } onClick=${ function () {
											ask[ 1 ]( { kind: 'exclude', d: picked } );
									  } }>${ __( 'Exclude from this store', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
									: null }
							</div>`
							: null }
					</section>`
					: html`<section class="card panel"><div class="card-b"><p class="muted" style="margin: 0">${ __( 'No copies yet.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></section>` }
				<section class="card panel">
					<div class="card-h"><div><h2>${ __( 'Distribution timeline', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Every event for this product, oldest first', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
					<div class="card-b">${ p.timeline.length
						? html`<ol style="list-style: none; margin: 0; padding: 0">${ p.timeline.map( function ( e, i ) {
								return html`<li key=${ i } style="display: grid; grid-template-columns: 14px minmax(0, 1fr) auto; gap: 10px; padding: 6px 0; border-bottom: 1px solid #f0f0f1"><span style=${ 'width: 10px; height: 10px; border-radius: 50%; background: ' + ( TONES[ e.tone ] || TONES.info ) + '; margin-top: 4px' }></span><span>${ timelineText( e ) }</span><span class="muted mono" title=${ S.dateTime( e.at ) }>${ S.when( e.at ) }</span></li>`;
						  } ) }</ol>`
						: html`<p class="muted" style="margin: 0">${ __( 'Nothing recorded yet.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>
				</section>
			</div>
		</${ Fragment }>`;

		/* -- field comparison -- */
		var rows = cmp && cmp.rows ? cmp.rows : [];
		var shown = onlyDiff[ 0 ]
			? rows.filter( function ( r ) {
					return Object.keys( r.cells ).some( function ( s ) {
						return r.cells[ s ].diff;
					} );
			  } )
			: rows;
		var byId = {};
		dests.forEach( function ( d ) {
			byId[ d.site_id ] = d;
		} );
		var fieldsTab = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Field comparison', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'WooCommerce product data on each store, read live from the stores. Highlighted cells differ from the source.', 'svmpforge-product-sync-for-woocommerce' ) }${ cmp && cmp.compared_at ? ' ' + sprintf( __( 'Read %s.', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( cmp.compared_at ) ) : '' }${ cmp && cmp.rows && ! cmp.source_live ? ' ' + __( 'The source did not answer, so its column shows the Hub’s copy.', 'svmpforge-product-sync-for-woocommerce' ) : '' }</p></div><div class="row"><label style="display: inline-flex; gap: 8px; align-items: center"><input type="checkbox" class="cb" checked=${ onlyDiff[ 0 ] } onChange=${ function () {
				onlyDiff[ 1 ]( ! onlyDiff[ 0 ] );
			} } />${ __( 'Show differences only', 'svmpforge-product-sync-for-woocommerce' ) }</label><button type="button" class="components-button is-secondary is-small" disabled=${ comparing[ 0 ] } onClick=${ function () {
				runCompare( true );
			} }>${ comparing[ 0 ] ? __( 'Reading the stores…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Compare again', 'svmpforge-product-sync-for-woocommerce' ) }</button></div></div>
			${ ! cmp || ( comparing[ 0 ] && ! cmp.rows )
				? html`<div class="card-b"><p class="muted" style="margin: 0">${ __( 'Reading the product on every store…', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
				: cmp.error
				? html`<div class="card-b"><div class="notice notice-error"><p>${ cmp.error }</p></div></div>`
				: html`<div class="tbl-wrap" style="border: 0; box-shadow: none"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'Field', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Controlled by', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ sprintf( __( '%s (source)', 'svmpforge-product-sync-for-woocommerce' ), p.source.name ) }</th>${ dests.map( function ( d ) {
						return html`<th key=${ d.site_id } scope="col">${ d.name }</th>`;
					} ) }</tr></thead>
					<tbody>${ shown.length
						? shown.map( function ( r ) {
								return html`<tr key=${ r.key }><th scope="row" style="font-weight: 600">${ ROWS[ r.key ] || r.key }<div class="muted mono" style="font-weight: 400">${ r.fields.join( ', ' ) }</div></th><td><span class="tag">${ OWNERS[ r.owner ] || r.owner }</span></td><td style="max-width: 220px">${ value( r.source ) }</td>${ dests.map( function ( d ) {
									var c = r.cells[ d.site_id ];
									if ( ! c ) {
										return html`<td key=${ d.site_id }></td>`;
									}
									if ( 'no_copy' === c.why || 'unreachable' === c.why ) {
										var dd = byId[ d.site_id ];
										return html`<td key=${ d.site_id } style="background: #fcf9e8; max-width: 220px">—${ ' ' }<span class=${ 'st ' + ( 'unreachable' === c.why ? 'fail' : dd.cls ) }>${ 'unreachable' === c.why ? __( 'Store did not answer', 'svmpforge-product-sync-for-woocommerce' ) : statusLabel( dd ) }</span></td>`;
									}
									var why = WHY[ c.why ];
									return html`<td key=${ d.site_id } style=${ 'max-width: 220px; background: ' + ( c.diff ? '#fcf9e8' : 'transparent' ) }>${ value( c.v ) }${ why ? html` <span class=${ 'st ' + why[ 1 ] }>${ why[ 0 ] }</span>` : null }</td>`;
								} ) }</tr>`;
						  } )
						: html`<tr><td colspan=${ 3 + dests.length } class="muted">${ __( 'Every compared field matches the source on every store.', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>` }</tbody>
				</table></div>` }
		</section>`;

		/* -- variations -- */
		var vstock = ( cmp && cmp.variation_stock ) || {};
		var varsTab = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Variations', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Each variation is matched by its global ID, falling back to SKU. Attributes use the global attributes of each store.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			${ p.variation_rows.length
				? html`<div class="tbl-wrap" style="border: 0; box-shadow: none"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'Variation', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Regular price', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Stock (source)', 'svmpforge-product-sync-for-woocommerce' ) }</th>${ dests.map( function ( d ) {
						return html`<th key=${ d.site_id } scope="col">${ d.name }</th>`;
					} ) }</tr></thead>
					<tbody>${ p.variation_rows.map( function ( v ) {
						return html`<tr key=${ v.gid }><td>${ v.name }</td><td class="mono">${ v.sku || '—' }</td><td>${ v.regular_price || '—' }</td><td>${ undefined === vstock[ v.gid ] || null === vstock[ v.gid ] ? '—' : vstock[ v.gid ] }</td>${ dests.map( function ( d ) {
							var c = v.cells[ d.site_id ] || { cls: 'pend', key: 'not_sent' };
							var label = 'copy' === c.key ? '#' + c.local_id : { excluded: '-', retrying: __( 'Retrying', 'svmpforge-product-sync-for-woocommerce' ), failed: __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ), queued: __( 'Queued', 'svmpforge-product-sync-for-woocommerce' ), not_sent: __( 'Not sent', 'svmpforge-product-sync-for-woocommerce' ) }[ c.key ];
							return html`<td key=${ d.site_id }>${ 'excluded' === c.key ? html`<span class="muted">-</span>` : html`<span class=${ 'st ' + c.cls }>${ label }</span>` }</td>`;
						} ) }</tr>`;
					} ) }</tbody>
				</table></div>`
				: html`<div class="card-b"><p class="muted" style="margin: 0">${ __( 'This product has no variations.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` }
		</section>`;

		/* -- conflicts -- */
		var conflictTab = p.conflicts.length
			? html`<${ Fragment }>${ p.conflicts.map( function ( c ) {
					return html`<${ ConflictCard } key=${ c.conflict_id } c=${ c } product=${ p } names=${ byId } others=${ others[ 0 ] } onDone=${ function ( text ) {
						note[ 1 ]( { kind: 'success', text: text } );
						poll.reload();
						S.get( '/admin/conflicts?status=open&per_page=200' )
							.then( function ( r ) {
								others[ 1 ]( r.items || [] );
							} )
							.catch( function () {} );
					} } />`;
			  } ) }</${ Fragment }>`
			: html`<section class="card"><div class="card-b"><p class="muted" style="margin: 0">${ __( 'No open conflicts for this product. Conflicts appear when two stores change the same field at nearly the same time.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></section>`;

		var dialog = null;
		if ( ask[ 0 ] ) {
			var a = ask[ 0 ];
			var spec = {
				resync_all: [ __( 'Resync all copies?', 'svmpforge-product-sync-for-woocommerce' ), sprintf( __( 'Failed deliveries are retried and the current version (%d) is sent again to every store that receives this product. Local edits the rules allow are kept.', 'svmpforge-product-sync-for-woocommerce' ), p.version ), __( 'Resync all copies', 'svmpforge-product-sync-for-woocommerce' ), function () {
					act( '/admin/products/' + p.gid + '/resync', {}, __( 'Every copy will receive the current version in the background.', 'svmpforge-product-sync-for-woocommerce' ) );
				} ],
				overwrite: [ sprintf( __( 'Overwrite the copy on %s?', 'svmpforge-product-sync-for-woocommerce' ), a.d && a.d.name ), __( 'Every synced field is sent again and replaces the store’s values, including local edits. This cannot be undone on the store.', 'svmpforge-product-sync-for-woocommerce' ), __( 'Overwrite with source', 'svmpforge-product-sync-for-woocommerce' ), function () {
					act( '/admin/copies/' + p.gid + '/' + a.d.site_id + '/reset', {}, sprintf( __( 'The copy on %s will be overwritten with the source values.', 'svmpforge-product-sync-for-woocommerce' ), a.d.name ) );
				} ],
				exclude: [ sprintf( __( 'Stop sending this product to %s?', 'svmpforge-product-sync-for-woocommerce' ), a.d && a.d.name ), __( 'The product is added to the relationship’s “Products excluded one by one” rule. Its copy stays on the store but no longer receives updates. You can undo this under Relationships & rules → Products.', 'svmpforge-product-sync-for-woocommerce' ), __( 'Exclude from this store', 'svmpforge-product-sync-for-woocommerce' ), function () {
					act( '/admin/products/' + p.gid + '/exclude', { site: a.d.site_id }, sprintf( __( 'This product is no longer sent to %s.', 'svmpforge-product-sync-for-woocommerce' ), a.d.name ) );
				} ],
			}[ a.kind ];
			dialog = html`<${ S.Dialog } title=${ spec[ 0 ] } busy=${ busy[ 0 ] } onClose=${ function () {
				ask[ 1 ]( null );
			} } footer=${ html`<${ Fragment }><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ function () {
				ask[ 1 ]( null );
			} }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class=${ 'components-button ' + ( 'overwrite' === a.kind ? 'is-primary is-destructive' : 'is-primary' ) } disabled=${ busy[ 0 ] } onClick=${ spec[ 3 ] }>${ spec[ 2 ] }</button></${ Fragment }>` }><p style="margin: 0">${ spec[ 1 ] }</p></${ S.Dialog }>`;
		}

		return html`<div class="wrap">
			${ note[ 0 ] ? html`<div class=${ 'notice notice-' + note[ 0 ].kind } role="status"><p>${ note[ 0 ].text }</p></div>` : null }
			${ header }
			${ summaryStrip }
			${ tabBar }
			${ 'rel' === tab[ 0 ] ? relTab : 'fields' === tab[ 0 ] ? fieldsTab : 'vars' === tab[ 0 ] ? varsTab : conflictTab }
			${ dialog }
		</div>`;
	}

	/** One open conflict, resolved as in the mockup: keep the source value, use the store's, or another. */
	function ConflictCard( props ) {
		var c = props.c;
		var choice = useState( 'source' );
		var custom = useState( '' );
		var same = useState( false );
		var busy = useState( false );
		var err = useState( null );
		var srcName = ( props.product.source || {} ).name || c.source.site_id;
		var copyName = ( props.names[ c.copy.site_id ] || {} ).name || c.copy.site_id;
		var similar = ( props.others || [] ).filter( function ( o ) {
			return o.conflict_id !== c.conflict_id && o.field === c.field && o.candidates && o.candidates[ 1 ] && o.candidates[ 1 ].site_id === c.copy.site_id;
		} );
		var options = [
			[ 'source', __( 'Keep the source value', 'svmpforge-product-sync-for-woocommerce' ), value( c.source.value ), sprintf( __( '%1$s (source) · version %2$d', 'svmpforge-product-sync-for-woocommerce' ), srcName, c.source.version ), 'source_wins' === c.policy ],
			[ 'copy', sprintf( __( 'Use the %s value', 'svmpforge-product-sync-for-woocommerce' ), copyName ), value( c.copy.value ), copyName, false ],
			[ 'custom', __( 'Enter another value', 'svmpforge-product-sync-for-woocommerce' ), null, __( 'Saved on the source store, then sent to all copies', 'svmpforge-product-sync-for-woocommerce' ), false ],
		];
		var outcome = {
			source: sprintf( __( '%1$s stays on every store. The %2$s change is undone and kept in the conflict history.', 'svmpforge-product-sync-for-woocommerce' ), value( c.source.value ), copyName ),
			copy: sprintf( __( '%1$s becomes the new source value and is sent to all copies.', 'svmpforge-product-sync-for-woocommerce' ), value( c.copy.value ) ),
			custom: __( 'Your value becomes the new source value and is sent to all copies.', 'svmpforge-product-sync-for-woocommerce' ),
		}[ choice[ 0 ] ];
		function resolve() {
			busy[ 1 ]( true );
			err[ 1 ]( null );
			var body = { choice: choice[ 0 ] };
			if ( 'custom' === choice[ 0 ] ) {
				body.custom_value = custom[ 0 ];
			}
			var ids = [ c.conflict_id ].concat(
				same[ 0 ]
					? similar.map( function ( o ) {
							return o.conflict_id;
					  } )
					: []
			);
			ids
				.reduce( function ( chain, id ) {
					return chain.then( function () {
						return S.post( '/admin/conflicts/' + id + '/resolve', body );
					} );
				}, Promise.resolve() )
				.then( function () {
					busy[ 1 ]( false );
					props.onDone( S.plural( ids.length, __( '%s conflict resolved.', 'svmpforge-product-sync-for-woocommerce' ), __( '%s conflicts resolved.', 'svmpforge-product-sync-for-woocommerce' ) ) );
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					err[ 1 ]( e.message );
				} );
		}
		return html`<section class="card">
			<div class="card-h"><div><div class="row" style="gap: 8px"><span class="st conf">${ __( 'Conflict', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="muted">${ sprintf( __( 'Detected %1$s · %2$s%3$s', 'svmpforge-product-sync-for-woocommerce' ), S.when( c.detected_at ), props.product.name, c.gid !== props.product.gid ? ' (' + __( 'variation', 'svmpforge-product-sync-for-woocommerce' ) + ')' : '' ) }</span></div><h2 style="margin-top: 6px">${ sprintf( __( '%s was changed on 2 stores at nearly the same time', 'svmpforge-product-sync-for-woocommerce' ), S.label( c.field ) ) }</h2><p>${ __( 'Field rule:', 'svmpforge-product-sync-for-woocommerce' ) } <strong>${ POLICY[ c.policy ] || S.label( c.policy ) }</strong>. ${ sprintf( __( 'The %1$s change came after a change on %2$s, so it is waiting for you.', 'svmpforge-product-sync-for-woocommerce' ), copyName, srcName ) }</p></div></div>
			<div class="card-b grid" style="grid-template-columns: repeat(auto-fit, minmax(min(100%, 280px), 1fr)); gap: 14px">${ options.map( function ( o ) {
				var on = choice[ 0 ] === o[ 0 ];
				return html`<label key=${ o[ 0 ] } style=${ 'border: 2px solid ' + ( on ? '#2271b1' : '#dcdcde' ) + '; background: ' + ( on ? '#f0f6fc' : '#fff' ) + '; border-radius: 2px; padding: 14px; display: flex; flex-direction: column; gap: 6px; cursor: pointer' }>
					<span style="display: flex; gap: 8px; align-items: center"><input type="radio" name=${ 'res-' + c.conflict_id } checked=${ on } onChange=${ function () {
						choice[ 1 ]( o[ 0 ] );
					} } /><strong>${ o[ 1 ] }</strong></span>
					${ 'custom' === o[ 0 ] ? html`<input type="text" class="wp-input" aria-label=${ __( 'Another value', 'svmpforge-product-sync-for-woocommerce' ) } value=${ custom[ 0 ] } onFocus=${ function () {
						choice[ 1 ]( 'custom' );
					} } onInput=${ function ( e ) {
						custom[ 1 ]( e.target.value );
					} } />` : html`<span style="font-size: 24px; word-break: break-word">${ o[ 2 ] }</span>` }<span class="muted" style="font-size: 12px">${ o[ 3 ] }</span>
					${ o[ 4 ] ? html`<span class="st ok" style="align-self: flex-start">${ __( 'Matches the field rule', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }
				</label>`;
			} ) }</div>
			<div class="card-b" style="padding-top: 0"><div class="notice notice-info"><p>${ __( 'Result:', 'svmpforge-product-sync-for-woocommerce' ) } <strong>${ outcome }</strong></p></div>${ err[ 0 ] ? html`<div class="notice notice-error"><p>${ err[ 0 ] }</p></div>` : null }</div>
			<div class="card-f" style="justify-content: space-between">${ similar.length
				? html`<label style="display: inline-flex; gap: 8px; align-items: center"><input type="checkbox" class="cb" checked=${ same[ 0 ] } onChange=${ function () {
						same[ 1 ]( ! same[ 0 ] );
				  } } />${ sprintf( 1 === similar.length ? __( 'Apply the same choice to the other %1$s conflict from %2$s', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Apply the same choice to the %3$s other %1$s conflicts from %2$s', 'svmpforge-product-sync-for-woocommerce' ), S.label( c.field ).toLowerCase(), copyName, S.n( similar.length ) ) }</label>`
				: html`<span></span>` }<div class="row"><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] || ! S.boot.caps.conflicts || ( 'custom' === choice[ 0 ] && '' === custom[ 0 ].trim() ) } onClick=${ resolve }>${ busy[ 0 ] ? __( 'Applying…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Apply', 'svmpforge-product-sync-for-woocommerce' ) }</button></div></div>
		</section>`;
	}

	function Products( props ) {
		var id = props.route[ 1 ];
		return id && /^gp_/.test( id ) ? html`<${ ProductPage } route=${ props.route } />` : html`<${ ProductList } route=${ props.route } />`;
	}

	S.screens.products = Products;
} )( window.svmp );
