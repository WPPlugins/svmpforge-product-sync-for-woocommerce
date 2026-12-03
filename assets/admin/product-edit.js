/**
 * Product Sync on WooCommerce's product edit screen (design mockup ProductEdit.dc.html): fields
 * the source controls are read-only and marked with a lock on a received copy, and the network's
 * view of the product fills the sidebar box, the "Product Sync" tab and each variation's line.
 *
 * Locks are best effort on the classic editor (canonical spec §14): writes that slip past the
 * screen are still caught by change capture and the relationship's edit policy.
 *
 * @package Svmpforge\ProductSync
 */
( function ( $, wp ) {
	'use strict';

	var config = window.svmpProductEdit || { locked: [] };
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var D = 'svmpforge-product-sync-for-woocommerce';

	/** Field key → the selectors it locks. */
	var MAP = {
		name: [ '#title' ],
		slug: [ '#post_name', '#new-post-slug', '#edit-slug-buttons button' ],
		type: [ '#product-type' ],
		featured: [ '#_featured' ],
		catalog_visibility: [ 'input[name="_visibility"]' ],
		reviews_allowed: [ '#comment_status' ],
		grouped_ids: [ '#grouped_products' ],
		description: [ '#content' ],
		short_description: [ '#excerpt' ],
		sku: [ '#_sku' ],
		global_unique_id: [ '#_global_unique_id' ],
		regular_price: [ '#_regular_price' ],
		sale_price: [ '#_sale_price' ],
		date_on_sale_from_gmt: [ '#_sale_price_dates_from' ],
		date_on_sale_to_gmt: [ '#_sale_price_dates_to' ],
		tax_status: [ '#_tax_status' ],
		tax_class: [ '#_tax_class' ],
		manage_stock: [ '#_manage_stock' ],
		stock_status: [ '#_stock_status' ],
		backorders: [ '#_backorders' ],
		low_stock_amount: [ '#_low_stock_amount' ],
		sold_individually: [ '#_sold_individually' ],
		weight: [ '#_weight' ],
		dimensions: [ '#product_length', '#product_width', '#product_height' ],
		shipping_class: [ '#product_shipping_class' ],
		virtual: [ '#_virtual' ],
		downloadable: [ '#_downloadable' ],
		download_limit: [ '#_download_limit' ],
		download_expiry: [ '#_download_expiry' ],
		external_url: [ '#_product_url' ],
		button_text: [ '#_button_text' ],
		menu_order: [ '#menu_order' ],
		purchase_note: [ '#_purchase_note' ],
		upsell_ids: [ '#upsell_ids' ],
		cross_sell_ids: [ '#crosssell_ids' ],
		categories: [ '#product_catdiv input' ],
		tags: [ '#tagsdiv-product_tag input, #tagsdiv-product_tag button' ],
		brands: [ '#product_branddiv input, #tagsdiv-product_brand input, #tagsdiv-product_brand button' ],
		image: [ '#postimagediv a' ],
		gallery: [ '#woocommerce-product-images a' ],
		attributes: [ '#product_attributes input, #product_attributes select, #product_attributes button', '.generate_variations', '.add_variation_manually' ],
		default_attributes: [ '.variations_defaults select' ],
		downloads: [ '.downloadable_files input, .downloadable_files a' ],
	};

	/** Field key → the inputs it locks inside one variation. */
	var VARIATION = {
		sku: [ '[name^="variable_sku["]' ],
		global_unique_id: [ '[name^="variable_global_unique_id["]' ],
		regular_price: [ '[name^="variable_regular_price["]' ],
		sale_price: [ '[name^="variable_sale_price["]' ],
		date_on_sale_from_gmt: [ '[name^="variable_sale_price_dates_from["]' ],
		date_on_sale_to_gmt: [ '[name^="variable_sale_price_dates_to["]' ],
		status: [ '[name^="variable_enabled["]' ],
		virtual: [ '[name^="variable_is_virtual["]' ],
		downloadable: [ '[name^="variable_is_downloadable["]' ],
		manage_stock: [ '[name^="variable_manage_stock["]' ],
		stock_status: [ '[name^="variable_stock_status["]' ],
		backorders: [ '[name^="variable_backorders["]' ],
		low_stock_amount: [ '[name^="variable_low_stock_amount["]' ],
		weight: [ '[name^="variable_weight["]' ],
		dimensions: [ '[name^="variable_length["]', '[name^="variable_width["]', '[name^="variable_height["]' ],
		shipping_class: [ '[name^="variable_shipping_class["]' ],
		tax_class: [ '[name^="variable_tax_class["]' ],
		description: [ '[name^="variable_description["]' ],
		download_limit: [ '[name^="variable_download_limit["]' ],
		download_expiry: [ '[name^="variable_download_expiry["]' ],
		image: [ '.upload_image_button' ],
		attributes: [ 'h3 select[name^="attribute_"]', 'h3 .remove_variation' ],
		downloads: [ '.downloadable_files input', '.downloadable_files a' ],
	};

	/** Where the lock goes for fields edited in a box rather than one input. */
	var BOXES = {
		categories: '#product_catdiv .hndle',
		tags: '#tagsdiv-product_tag .hndle',
		brands: '#product_branddiv .hndle, #tagsdiv-product_brand .hndle',
		image: '#postimagediv .hndle',
		gallery: '#woocommerce-product-images .hndle',
	};

	/** Keys of a copy that is still on its way, retried or stuck. */
	var WAITING = [ 'creating', 'queued', 'behind', 'not_sent', 'paused', 'retrying', 'needs_admin', 'held', 'missing' ];

	var STATUS = {
		in_sync: __( 'In sync', D ),
		behind: __( 'Behind', D ),
		modified: __( 'Modified copy', D ),
		drift: __( 'Changed on the store', D ),
		missing: __( 'Missing', D ),
		needs_admin: __( 'Needs admin', D ),
		held: __( 'Held', D ),
		paused: __( 'Paused', D ),
		inactive: __( 'Not active', D ),
		creating: __( 'Being created', D ),
		queued: __( 'Update queued', D ),
		not_sent: __( 'Not sent yet', D ),
		excluded: __( 'Excluded by rule', D ),
		unlinked: __( 'Unlinked', D ),
	};

	var copy = 'copy' === config.role;

	/** The product's state as last shown, for variations that load later. */
	var shown = null;

	/** Copies of this store's product on other stores, as the Hub last told. */
	var copiesCount = 0;

	function el( tag, cls, text ) {
		var node = document.createElement( tag );
		if ( cls ) {
			node.className = cls;
		}
		if ( undefined !== text ) {
			node.textContent = text;
		}
		return node;
	}

	function ago( iso ) {
		if ( ! iso ) {
			return __( 'not yet', D );
		}
		var s = Math.max( 0, Math.round( ( Date.now() - new Date( iso ).getTime() ) / 1000 ) );
		if ( s < 90 ) {
			return __( 'just now', D );
		}
		if ( s < 5400 ) {
			return sprintf( __( '%d minutes ago', D ), Math.round( s / 60 ) );
		}
		if ( s < 129600 ) {
			return sprintf( __( '%d hours ago', D ), Math.round( s / 3600 ) );
		}
		return sprintf( __( '%d days ago', D ), Math.round( s / 86400 ) );
	}

	/** "today 14:32:04", "yesterday 09:01:12" or a date and time. */
	function when( iso ) {
		var d = new Date( iso );
		var time = d.toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit', second: '2-digit' } );
		var day = new Date();
		if ( d.toDateString() === day.toDateString() ) {
			return sprintf( __( 'today %s', D ), time );
		}
		day.setDate( day.getDate() - 1 );
		if ( d.toDateString() === day.toDateString() ) {
			return sprintf( __( 'yesterday %s', D ), time );
		}
		return d.toLocaleDateString( [], { month: 'short', day: 'numeric', year: 'numeric' } ) + ' ' + time;
	}

	/* ---------------------------------------------------------------- Locks on a copy */

	function lockIcon() {
		var icon = el( 'span', 'dashicons dashicons-lock svmp-lock' );
		icon.title = sprintf( __( 'Controlled by %s', D ), config.source );
		icon.setAttribute( 'role', 'img' );
		icon.setAttribute( 'aria-label', icon.title );
		return icon;
	}

	/** Make the inputs of these fields read-only inside a part of the page. */
	function lockIn( $root, map, fields ) {
		var selectors = [];
		fields.forEach( function ( field ) {
			( map[ field ] || [] ).forEach( function ( selector ) {
				selectors.push( selector );
			} );
		} );
		if ( ! selectors.length ) {
			return;
		}
		$root.find( selectors.join( ', ' ) ).each( function () {
			var $element = $( this );
			if ( $element.is( 'a, button' ) ) {
				$element.addClass( 'svmp-locked-link' ).attr( 'aria-disabled', 'true' ).off( 'click' ).on( 'click', function ( event ) {
					event.preventDefault();
					event.stopImmediatePropagation();
				} );
				return;
			}
			$element.prop( 'readonly', true ).prop( 'disabled', $element.is( 'select, input[type=checkbox], input[type=radio]' ) ).addClass( 'svmp-locked' ).attr( 'title', sprintf( __( 'Controlled by %s', D ), config.source ) );
			var id = $element.attr( 'id' );
			var $label = id ? $( 'label[for="' + id + '"]' ).not( '.screen-reader-text, #title-prompt-text' ) : $();
			if ( $label.length && ! $label.find( '.svmp-lock' ).length ) {
				$label.append( lockIcon() );
			}
		} );
	}

	/** Each variation of a copy locks the fields its own source controls. */
	function lockVariations() {
		$( '.woocommerce_variation' ).each( function () {
			var fields = ( $( this ).find( '[data-svmp-locked]' ).attr( 'data-svmp-locked' ) || '' ).split( ',' ).filter( Boolean );
			lockIn( $( this ), VARIATION, fields );
		} );
	}

	function lock() {
		lockIn( $( document ), MAP, config.locked );
		Object.keys( BOXES ).forEach( function ( field ) {
			if ( config.locked.indexOf( field ) >= 0 ) {
				$( BOXES[ field ] ).each( function () {
					if ( ! $( this ).find( '.svmp-lock' ).length ) {
						this.appendChild( lockIcon() );
					}
				} );
			}
		} );
		if ( config.locked.indexOf( 'sku' ) >= 0 ) {
			$( '._sku_field .svmp-help' ).remove();
			$( '._sku_field' ).append( el( 'span', 'description svmp-help', sprintf( __( 'Controlled by %s (source). Used to match products across stores.', D ), config.source ) ) );
		}
		// The visual editor for a locked description (TinyMCE 4 in WordPress, 5+ elsewhere).
		var editor = window.tinymce && window.tinymce.get( 'content' );
		if ( config.locked.indexOf( 'description' ) >= 0 && editor ) {
			if ( editor.mode && editor.mode.set ) {
				editor.mode.set( 'readonly' );
			} else if ( editor.setMode ) {
				editor.setMode( 'readonly' );
			}
		}
	}

	/** A note under the categories box. */
	function categoriesHelp() {
		var text;
		if ( copy ) {
			text = config.locked.indexOf( 'categories' ) >= 0 ? sprintf( __( 'Categories come from %s, mapped to this store’s categories.', D ), config.source ) : __( 'Categories are mapped per store and can be changed here.', D );
		} else if ( 'source' === config.role ) {
			text = __( 'Categories are sent by slug and mapped on each store.', D );
		}
		if ( text ) {
			$( '#product_catdiv .inside .svmp-help' ).remove();
			$( '#product_catdiv .inside' ).append( el( 'p', 'description svmp-help', text ) );
		}
	}

	/* ---------------------------------------------------------------- The network's view */

	/** A received copy: [chip class, box label, variation label, detail]. */
	function copyState( n, p ) {
		if ( 'detached' === n.copy_state ) {
			return [ 'excl', __( 'Unlinked', D ), __( 'Unlinked', D ), __( 'No longer receives updates', D ) ];
		}
		if ( n.failing && 'retry_scheduled' !== n.failing.status ) {
			return [ 'dead', __( 'Update failed', D ), __( 'Received · update failed', D ), sprintf( __( 'The latest update could not be applied (%s). It can be retried on the hub.', D ), n.failing.code || __( 'error', D ) ) ];
		}
		if ( n.failing ) {
			return [ 'pend', __( 'Retrying', D ), __( 'Received · update retrying', D ), sprintf( __( 'Applying the latest update: attempt %1$d of %2$d', D ), n.failing.attempts, n.failing.max_attempts ) ];
		}
		if ( n.applied_version < n.version ) {
			return [ 'pend', __( 'Update pending', D ), __( 'Received · update pending', D ), sprintf( __( 'Version %d is on its way', D ), n.version ) ];
		}
		if ( n.drift ) {
			return [ 'mod', __( 'Changed here', D ), __( 'Received · changed here', D ), __( 'A synced field was changed on this store', D ) ];
		}
		if ( p.modified && p.modified.length ) {
			return [ 'mod', __( 'Modified here', D ), __( 'Received · modified here', D ), p.detail ];
		}
		return [ 'ok', __( 'In sync', D ), __( 'Received · in sync', D ), sprintf( __( 'Last update %1$s · version %2$d', D ), ago( n.last_synced_at ), n.applied_version ) ];
	}

	/** A product of this store: [chip class, box label, variation label, detail, stores sent to]. */
	function primaryState( n, p ) {
		var s = n.summary;
		var stores = ( n.stores || [] ).filter( function ( d ) {
			return [ 'excluded', 'unlinked', 'inactive' ].indexOf( d.key ) < 0;
		} );
		var waiting = stores.filter( function ( d ) {
			return WAITING.indexOf( d.key ) >= 0;
		} ).length;
		if ( p.excluded ) {
			return [ 'excl', __( 'Not synced', D ), __( 'Primary · not synced', D ), __( 'This product’s setting: Don’t sync this product', D ), 0 ];
		}
		if ( ! stores.length ) {
			return [ 'excl', __( 'Not on other stores yet', D ), __( 'Primary · not on other stores yet', D ), ( n.stores || [] ).length ? __( 'Every store it could go to excludes it', D ) : __( 'This store does not send products to other stores yet', D ), 0 ];
		}
		var parts = [];
		if ( s.retrying.length ) {
			parts.push( sprintf( _n( '%1$d retrying (%2$s)', '%1$d retrying (%2$s)', s.retrying.length, D ), s.retrying.length, s.retrying.join( ', ' ) ) );
		}
		if ( s.failing.length ) {
			parts.push( sprintf( _n( '%1$d needs admin (%2$s)', '%1$d need admin (%2$s)', s.failing.length, D ), s.failing.length, s.failing.join( ', ' ) ) );
		}
		if ( s.pending.length ) {
			parts.push( sprintf( _n( '%1$d on its way (%2$s)', '%1$d on their way (%2$s)', s.pending.length, D ), s.pending.length, s.pending.join( ', ' ) ) );
		}
		if ( s.behind ) {
			parts.push( sprintf( _n( '%d copy waits for the latest version', '%d copies wait for the latest version', s.behind, D ), s.behind ) );
		}
		var detail = parts.join( ' · ' ) || ( s.modified ? sprintf( _n( '%d copy edited on its store', '%d copies edited on their stores', s.modified, D ), s.modified ) : __( 'All copies in sync', D ) );
		if ( waiting ) {
			return [ 'pend', sprintf( __( '%1$d of %2$d stores pending', D ), waiting, stores.length ), sprintf( __( 'Primary · %1$d of %2$d stores pending', D ), waiting, stores.length ), detail, stores.length ];
		}
		return [ 'ok', __( 'In sync', D ), sprintf( _n( 'Primary · sent to %d store', 'Primary · sent to %d stores', stores.length, D ), stores.length ), detail, stores.length ];
	}

	function chip( node, cls, label ) {
		node.className = 'svmp-st ' + cls;
		node.textContent = label;
	}

	function variations() {
		if ( shown ) {
			$( '[data-svmp-var="product"]' ).each( function () {
				chip( this, shown[ 0 ], shown[ 2 ] );
			} );
		}
	}

	function stockHelp( model ) {
		var variable = 'variable' === config.type;
		var text = {
			shared: __( 'Shared stock across the network. Sales and refunds on any store are sent to the others as + / − changes. Typing a new quantity here sets the stock on every store, after any changes still on their way.', D ),
			source_authoritative: copy
				? sprintf( __( 'Stock comes from %s: its quantity replaces the one here, and sales on this store are not sent to other stores.', D ), config.source )
				: __( 'Copies on other stores take their stock from this store. Their own sales are not sent back here.', D ),
			independent: __( 'Each store keeps its own stock for this product. Stock is not synced.', D ),
			mixed: __( 'Stock is shared with some stores and kept separately on others, as each store’s rules say.', D ),
		}[ model ];
		if ( ! text ) {
			return;
		}
		$( '._stock_field .svmp-help' ).remove();
		$( '._stock_field' ).append( el( 'span', 'description svmp-help', text + ( variable ? ' ' + __( 'Set stock per variation in the Variations tab.', D ) : '' ) ) );
	}

	function statusLabel( d ) {
		if ( 'retrying' === d.key && d.attempt ) {
			return sprintf( __( 'Retrying %1$d of %2$d', D ), Math.max( 1, d.attempt[ 0 ] ), Math.max( d.attempt[ 0 ], d.attempt[ 1 ] ) );
		}
		return STATUS[ d.key ] || d.key;
	}

	function copies( n ) {
		var box = document.querySelector( '[data-svmp-copies]' );
		if ( ! box ) {
			return;
		}
		box.textContent = '';
		if ( ! ( n.stores || [] ).length ) {
			box.appendChild( el( 'span', 'description', __( 'This store does not send products to other stores yet.', D ) ) );
			return;
		}
		n.stores.forEach( function ( d ) {
			var row = el( 'span', 'svmp-copy' );
			row.appendChild( el( 'span', '', d.name ) );
			row.appendChild( el( 'span', 'svmp-st ' + d.cls, statusLabel( d ) ) );
			box.appendChild( row );
		} );
	}

	/** The store list under "Only to selected stores" when the page had none to show yet. */
	function picker( stores ) {
		var pick = document.querySelector( '[data-svmp-pick]' );
		var empty = document.querySelector( '[data-svmp-pick-empty]' );
		if ( ! pick || ! empty || ! stores.length ) {
			return;
		}
		empty.remove();
		stores.forEach( function ( s ) {
			var label = el( 'label' );
			var known = el( 'input' );
			known.type = 'hidden';
			known.name = 'svmp_sync_known[]';
			known.value = s.site_id;
			var box = el( 'input' );
			box.type = 'checkbox';
			box.name = 'svmp_sync_to[]';
			box.value = s.site_id;
			box.checked = true;
			box.disabled = ! config.canOperate;
			label.appendChild( known );
			label.appendChild( box );
			label.appendChild( document.createTextNode( ' ' + s.name ) );
			pick.appendChild( label );
		} );
	}

	function detail( text ) {
		var node = document.querySelector( '[data-svmp-detail]' );
		if ( node ) {
			node.textContent = text;
		}
	}

	function renderLog( n ) {
		var box = document.querySelector( '[data-svmp-log]' );
		if ( ! box ) {
			return;
		}
		var rows = n.log || [];
		box.textContent = '';
		box.hidden = ! rows.length;
		if ( ! rows.length ) {
			return;
		}
		var actions = {
			created: __( 'Created', D ),
			updated: __( 'Updated', D ),
			deleted: __( 'Deleted', D ),
			trashed: __( 'Moved to trash', D ),
			restored: __( 'Restored', D ),
			stock: __( 'Stock changed', D ),
		};
		box.appendChild( el( 'strong', '', __( 'Activity', D ) ) );
		rows.forEach( function ( row ) {
			var action = actions[ row.action ] || __( 'Updated', D );
			var text = 'failed' === row.state
				? sprintf( __( '%1$s · %2$s pushed · %3$s did not receive it', D ), action, row.from || __( 'this website', D ), row.to )
				: 'retrying' === row.state || 'sending' === row.state
					? sprintf( __( '%1$s · %2$s pushed · %3$s is receiving it', D ), action, row.from || __( 'this website', D ), row.to )
					: sprintf( __( '%1$s · %2$s pushed · %3$s received it', D ), action, row.from || __( 'this website', D ), row.to );
			var line = el( 'span', 'svmp-log-row' );
			line.appendChild( el( 'span', '', text + ( row.at ? ' · ' + ago( row.at ) : '' ) + ( row.error ? ' · ' + row.error : '' ) ) );
			if ( 'failed' === row.state && config.canOperate ) {
				var retry = el( 'button', 'button-link' );
				retry.type = 'button';
				retry.textContent = __( 'Retry', D );
				retry.addEventListener( 'click', function () {
					var button = document.querySelector( '[data-svmp-resync]' );
					if ( button ) {
						resync( button );
					}
				} );
				line.appendChild( retry );
			}
			box.appendChild( line );
		} );
	}

	var watching = false;
	function watch() {
		if ( watching ) {
			return;
		}
		watching = true;
		var left = 8;
		( function poll() {
			window.setTimeout( function () {
				if ( config.canOperate ) {
					wp.apiFetch( { path: '/svmp/v1/admin/run', method: 'POST' } ).catch( function () {} );
				}
				load( true ).finally( function () {
					if ( --left > 0 && document.querySelector( '[data-svmp-chip].pend, [data-svmp-chip].svmp-st.pend' ) ) {
						poll();
					} else {
						watching = false;
					}
				} );
			}, 2000 );
		} )();
	}

	function show( data ) {
		var p = ( data.products || {} )[ config.id ];
		var n = p && p.network;
		if ( ! p ) {
			return;
		}
		if ( ! n ) {
			if ( p.gpid && data.error ) {
				detail( 'unreachable' === data.error ? __( 'The Hub did not answer, so the network status is not shown. It is tried again when you reload.', D ) : __( 'This store is not connected to a Hub.', D ) );
				$( '[data-svmp-copies]' ).text( __( 'The Hub did not answer.', D ) );
			}
			return;
		}
		var state = 'copy' === n.role ? copyState( n, p ) : primaryState( n, p );
		renderLog( n );
		if ( 'pend' === state[ 0 ] ) {
			watch();
		}
		var boxChip = document.querySelector( '[data-svmp-chip]' );
		if ( boxChip ) {
			chip( boxChip, state[ 0 ], state[ 1 ] );
		}
		detail( state[ 3 ] );
		shown = state;
		variations();
		if ( n.stock ) {
			stockHelp( n.stock );
		}
		if ( 'copy' === n.role ) {
			if ( config.source !== n.source.name ) {
				config.source = n.source.name;
				lock();
				categoriesHelp();
			}
			$( '[data-svmp-source-name]' ).text( n.source.name );
			var link = document.querySelector( '[data-svmp-source-link]' );
			if ( link && n.source.edit_url ) {
				link.href = n.source.edit_url;
				link.textContent = sprintf( __( 'Edit on %s ↗', D ), n.source.name );
				link.hidden = false;
			}
			var source = document.querySelector( '[data-svmp-source]' );
			if ( source ) {
				source.textContent = n.source.name + ( n.source.local_id ? ' · ' + sprintf( __( 'product ID %d', D ), n.source.local_id ) : '' );
				if ( n.source.edit_url ) {
					var open = el( 'a', '', __( 'open ↗', D ) );
					open.href = n.source.edit_url;
					open.target = '_blank';
					open.rel = 'noopener';
					source.appendChild( document.createTextNode( ' · ' ) );
					source.appendChild( open );
				}
			}
			var applied = document.querySelector( '[data-svmp-applied]' );
			if ( applied ) {
				applied.textContent = n.last_synced_at ? ' · ' + sprintf( __( 'applied %s', D ), when( n.last_synced_at ) ) : '';
			}
			return;
		}
		copiesCount = n.summary.copies;
		var line = document.querySelector( '[data-svmp-line]' );
		if ( line && state[ 4 ] ) {
			line.textContent = '';
			line.appendChild( el( 'strong', '', __( 'Primary', D ) ) );
			line.appendChild( document.createTextNode( ' ' + sprintf( _n( 'on this store · sent to %d store', 'on this store · sent to %d stores', state[ 4 ], D ), state[ 4 ] ) ) );
		}
		copies( n );
		picker( data.stores || [] );
	}

	function load( fresh ) {
		return wp.apiFetch( { path: '/svmp/v1/admin/store/products?detail=1&ids=' + config.id + ( fresh ? '&fresh=1' : '' ) } ).then( show );
	}

	/* ---------------------------------------------------------------- Actions */

	function message( text, error ) {
		var node = document.querySelector( '[data-svmp-msg]' );
		if ( node ) {
			node.textContent = text;
			node.className = 'svmp-box-msg' + ( error ? ' is-error' : '' );
			node.hidden = false;
		}
	}

	function resync( button ) {
		button.disabled = true;
		message( __( 'Asking the Hub…', D ) );
		wp.apiFetch( { path: '/svmp/v1/admin/store/products/resync', method: 'POST', data: { ids: [ config.id ] } } )
			.then( function ( r ) {
				message( r.queued ? ( copy ? __( 'Sending the source’s current version to this store now.', D ) : sprintf( _n( 'Sending to %d store now.', 'Sending to %d stores now.', r.queued, D ), r.queued ) ) : __( 'Nothing to send: every copy already has this version.', D ) );
				// Follow the copies for a minute.
				var left = 6;
				( function poll() {
					window.setTimeout( function () {
						load( true ).finally( function () {
							if ( --left > 0 ) {
								poll();
							} else {
								button.disabled = false;
							}
						} );
					}, 5000 );
				} )();
			} )
			.catch( function ( e ) {
				message( ( e && e.message ) || __( 'The Hub did not answer. Try again in a moment.', D ), true );
				button.disabled = false;
			} );
	}

	function unlink( radio ) {
		var keep = document.querySelector( 'input[name="svmp_updates"][value="keep"]' );
		var name = ( document.getElementById( 'title' ) || {} ).value || '';
		var typed = window.prompt( sprintf( __( 'Stop updates from %1$s?\n\nThis product stays on this store as a normal product and no longer changes when %1$s changes it. This cannot be undone here.\n\nType the product name to confirm: %2$s', D ), config.source, name ), '' );
		if ( null === typed || typed.trim() !== name.trim() ) {
			keep.checked = true;
			if ( null !== typed ) {
				window.alert( __( 'The name did not match, so the product stays linked.', D ) );
			}
			return;
		}
		radio.disabled = true;
		keep.disabled = true;
		wp.apiFetch( { path: '/svmp/v1/admin/store/products/unlink', method: 'POST', data: { id: config.id } } )
			.then( function () {
				window.location.reload();
			} )
			.catch( function ( e ) {
				window.alert( ( e && e.message ) || __( 'The Hub did not confirm. The product stays linked; try again in a moment.', D ) );
				keep.checked = true;
				radio.disabled = false;
				keep.disabled = false;
			} );
	}

	$( function () {
		if ( config.connected && config.gpid ) {
			load( false ).catch( function () {
				detail( __( 'The Hub did not answer, so the network status is not shown. It is tried again when you reload.', D ) );
			} );
			// Variations load later.
			$( document.body ).on( 'woocommerce_variations_loaded', variations );
		}
		if ( copy ) {
			lock();
			lockVariations();
			// WooCommerce re-renders panels (attributes, variations) after load and on tab switches.
			$( document.body ).on( 'woocommerce_variations_loaded wc_meta_boxes_product_panels_loaded reload', function () {
				lock();
				lockVariations();
			} );
			window.setTimeout( lock, 1500 );
		}
		categoriesHelp();
		$( document ).on( 'click', '[data-svmp-resync]', function () {
			resync( this );
		} );
		$( document ).on( 'change', 'input[data-svmp-unlink]', function () {
			if ( this.checked ) {
				unlink( this );
			}
		} );
		$( document ).on( 'change', 'input[name="svmp_sync_mode"]', function () {
			if ( 'none' === this.value && copiesCount && ! window.confirm( sprintf( _n( 'Existing copies on %d store are kept but stop receiving updates.', 'Existing copies on %d stores are kept but stop receiving updates.', copiesCount, D ), copiesCount ) ) ) {
				$( 'input[name="svmp_sync_mode"]' ).filter( function () {
					return this.defaultChecked;
				} ).prop( 'checked', true );
				$( '[data-svmp-pick]' ).prop( 'hidden', ! $( 'input[name="svmp_sync_mode"][value="some"]' ).prop( 'checked' ) );
				return;
			}
			$( '[data-svmp-pick]' ).prop( 'hidden', 'some' !== this.value );
		} );
	} );
} )( window.jQuery, window.wp );
