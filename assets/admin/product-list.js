/**
 * WooCommerce Products list on a store (design mockup Products.dc.html): adds what the Hub knows
 * to the Product Sync column, and shows how many products need attention.
 *
 * @package Svmpforge\ProductSync
 */
( function ( wp ) {
	'use strict';

	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var apiFetch = wp.apiFetch;
	var D = 'svmpforge-product-sync-for-woocommerce';

	function ago( iso ) {
		if ( ! iso ) {
			return '';
		}
		var s = Math.max( 0, Math.round( ( Date.now() - new Date( iso ).getTime() ) / 1000 ) );
		if ( s < 90 ) {
			return __( 'just now', D );
		}
		if ( s < 5400 ) {
			return sprintf( __( '%d min ago', D ), Math.round( s / 60 ) );
		}
		if ( s < 129600 ) {
			return sprintf( __( '%d h ago', D ), Math.round( s / 3600 ) );
		}
		return sprintf( __( '%d days ago', D ), Math.round( s / 86400 ) );
	}

	/** What the column shows for one product, from this store's data and the Hub's. */
	function describe( p ) {
		var n = p.network;
		if ( ! n ) {
			return null;
		}
		if ( 'copy' === n.role ) {
			var from = sprintf( __( 'From %s', D ), n.source.name );
			if ( 'detached' === n.copy_state ) {
				return { cls: 'excl', label: __( 'Unlinked', D ), detail: from };
			}
			if ( n.failing && 'retry_scheduled' !== n.failing.status ) {
				return { cls: 'dead', label: __( 'Received · update failed', D ), detail: from + ( n.failing.code ? ' · ' + n.failing.code : '' ) };
			}
			if ( n.failing ) {
				return { cls: 'pend', label: __( 'Received · update retrying', D ), detail: from };
			}
			if ( n.applied_version < n.version ) {
				return { cls: 'pend', label: __( 'Received · update pending', D ), detail: from };
			}
			if ( n.drift ) {
				return { cls: 'mod', label: __( 'Received · changed here', D ), detail: from + ' · ' + __( 'a synced field was changed on this store', D ) };
			}
			if ( p.modified && p.modified.length ) {
				return { cls: 'mod', label: __( 'Received · modified here', D ), detail: from + ' · ' + sprintf( __( '%s edited locally', D ), p.modified_text ) };
			}
			return { cls: 'ok', label: __( 'Received · in sync', D ), detail: from + ( n.last_synced_at ? ' · ' + ago( n.last_synced_at ) : '' ) };
		}
		if ( 'source' !== n.role || p.excluded ) {
			return null;
		}
		var s = n.summary;
		if ( s.failing.length ) {
			return { cls: 'dead', label: sprintf( _n( 'Primary · %d store needs admin', 'Primary · %d stores need admin', s.failing.length, D ), s.failing.length ), detail: s.failing.join( ', ' ) };
		}
		if ( s.retrying.length ) {
			return { cls: 'pend', label: sprintf( _n( 'Primary · %d store retrying', 'Primary · %d stores retrying', s.retrying.length, D ), s.retrying.length ), detail: s.retrying.join( ', ' ) };
		}
		if ( s.pending.length ) {
			return { cls: 'pend', label: sprintf( _n( 'Primary · sending to %d store', 'Primary · sending to %d stores', s.pending.length, D ), s.pending.length ), detail: s.pending.join( ', ' ) };
		}
		if ( ! s.copies ) {
			return { cls: 'excl', label: __( 'Primary · not on other stores yet', D ), detail: '' };
		}
		var sent = sprintf( _n( 'Primary · sent to %d store', 'Primary · sent to %d stores', s.copies, D ), s.copies );
		if ( s.behind ) {
			return { cls: 'pend', label: sent, detail: sprintf( _n( '%d copy waits for the latest version', '%d copies wait for the latest version', s.behind, D ), s.behind ) };
		}
		if ( s.modified ) {
			return { cls: 'ok', label: sent, detail: sprintf( _n( '%d copy edited on its store', '%d copies edited on their stores', s.modified, D ), s.modified ) };
		}
		return { cls: 'ok', label: sent, detail: __( 'All copies in sync', D ) };
	}

	function fill( data ) {
		Object.keys( data.products || {} ).forEach( function ( id ) {
			var d = describe( data.products[ id ] );
			var chip = document.querySelector( '[data-svmp-sync="' + id + '"]' );
			var detail = document.querySelector( '[data-svmp-detail="' + id + '"]' );
			if ( ! d || ! chip ) {
				return;
			}
			chip.className = 'svmp-st ' + d.cls;
			chip.textContent = d.label;
			if ( detail ) {
				detail.textContent = d.detail;
			}
		} );
	}

	var ids = Array.prototype.map.call( document.querySelectorAll( '[data-svmp-sync]' ), function ( el ) {
		return el.getAttribute( 'data-svmp-sync' );
	} );
	if ( ids.length ) {
		apiFetch( { path: '/svmp/v1/admin/store/products?ids=' + ids.join( ',' ) } )
			.then( fill )
			.catch( function () {} );
	}

	var box = document.getElementById( 'svmp-attention' );
	if ( ! box ) {
		return;
	}
	apiFetch( { path: '/svmp/v1/admin/store/attention' } )
		.then( function ( a ) {
			if ( ! a.count || a.dismissed ) {
				return;
			}
			var p = document.createElement( 'p' );
			var strong = document.createElement( 'strong' );
			strong.textContent = __( 'Product Sync:', D ) + ' ';
			p.appendChild( strong );
			p.appendChild( document.createTextNode( sprintf( _n( '%d product on this store needs attention.', '%d products on this store need attention.', a.count, D ), a.count ) + ' ' ) );
			var view = document.createElement( 'a' );
			view.href = a.hub_url || 'edit.php?post_type=product&svmp_sync=issue';
			if ( a.hub_url ) {
				view.target = '_blank';
				view.rel = 'noopener';
			}
			view.textContent = __( 'View in Product Sync', D );
			p.appendChild( view );
			p.appendChild( document.createTextNode( '. ' + __( 'Products received from other stores are marked “Received” and can only be edited where the network rules allow it.', D ) ) );
			var dismiss = document.createElement( 'button' );
			dismiss.type = 'button';
			dismiss.className = 'button-link svmp-dismiss';
			dismiss.textContent = __( 'Dismiss', D );
			dismiss.setAttribute( 'aria-label', __( 'Dismiss this notice', D ) );
			dismiss.addEventListener( 'click', function () {
				box.hidden = true;
				apiFetch( { path: '/svmp/v1/admin/store/attention/dismiss', method: 'POST' } ).catch( function () {} );
			} );
			box.appendChild( p );
			box.appendChild( dismiss );
			box.hidden = false;
		} )
		.catch( function () {} );
} )( window.wp );
