/**
 * Product Sync admin app: shell, router, polling and shared components.
 *
 * Plain JavaScript on WordPress's bundled React (`wp.element`) — no build step. Screens register
 * themselves in `svmp.screens`; `boot.js` mounts the shell once all screen files have loaded.
 *
 * @package Svmpforge\ProductSync
 */
( function ( wp ) {
	'use strict';

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useCallback = wp.element.useCallback;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	var S = ( window.svmp = {
		el: el,
		Fragment: Fragment,
		useState: useState,
		useEffect: useEffect,
		useRef: useRef,
		__: __,
		sprintf: sprintf,
		screens: {},
		boot: window.svmpBoot || { role: 'unconfigured', caps: {} },
	} );

	/**
	 * HTML-like markup for screens (vendored htm): `S.html\`<div class="card">${ x }</div>\``.
	 * Attribute names follow the design mockups' HTML; this maps them to React's names, and turns
	 * inline style strings into style objects.
	 */
	function camel( name ) {
		return name.replace( /-([a-z])/g, function ( m, c ) {
			return c.toUpperCase();
		} );
	}
	var RENAME = { class: 'className', for: 'htmlFor', readonly: 'readOnly', tabindex: 'tabIndex', colspan: 'colSpan', rowspan: 'rowSpan', maxlength: 'maxLength', autocomplete: 'autoComplete', autofocus: 'autoFocus' };
	function styleObject( text ) {
		var out = {};
		text.split( ';' ).forEach( function ( decl ) {
			var at = decl.indexOf( ':' );
			if ( at > 0 ) {
				var key = decl.slice( 0, at ).trim();
				out[ 0 === key.indexOf( '--' ) ? key : camel( key ) ] = decl.slice( at + 1 ).trim();
			}
		} );
		return out;
	}
	S.html = window.htm.bind( function ( type, props ) {
		var children = Array.prototype.slice.call( arguments, 2 );
		if ( props ) {
			var next = {};
			Object.keys( props ).forEach( function ( key ) {
				var value = props[ key ];
				var name = RENAME[ key ] || ( key.indexOf( '-' ) > 0 && 0 !== key.indexOf( 'aria-' ) && 0 !== key.indexOf( 'data-' ) ? camel( key ) : key );
				next[ name ] = 'style' === name && 'string' === typeof value ? styleObject( value ) : value;
			} );
			props = next;
		}
		return el.apply( null, [ type, props ].concat( children ) );
	} );

	/**
	 * REST call; errors become Error objects with the server's message. With `parse: false`,
	 * api-fetch rejects every answer that is not 2xx (a 304 "not modified" included) with the raw
	 * response and skips its own nonce refresh, so both are handled here: a 304 resolves as
	 * `notModified`, and a page left open past its login nonce gets a fresh one and tries again.
	 */
	S.api = function ( path, options ) {
		options = options || {};
		function send() {
			return wp
				.apiFetch( {
					path: '/svmp/v1' + path,
					method: options.method || 'GET',
					data: options.data,
					parse: false,
					headers: options.headers || {},
				} )
				.catch( function ( response ) {
					if ( response && 'number' === typeof response.status && response.headers ) {
						return response;
					}
					throw response;
				} );
		}
		function refreshNonce() {
			if ( ! wp.apiFetch.nonceEndpoint || ! wp.apiFetch.nonceMiddleware ) {
				return Promise.reject( new Error( 'no nonce endpoint' ) );
			}
			return window
				.fetch( wp.apiFetch.nonceEndpoint, { credentials: 'same-origin' } )
				.then( function ( r ) {
					return r.ok ? r.text() : Promise.reject( new Error( 'nonce' ) );
				} )
				.then( function ( nonce ) {
					wp.apiFetch.nonceMiddleware.nonce = nonce;
				} );
		}
		function read( response, retried ) {
			if ( 304 === response.status ) {
				return { notModified: true };
			}
			return response
				.json()
				.catch( function () {
					return {};
				} )
				.then( function ( body ) {
					if ( 403 === response.status && body && 'rest_cookie_invalid_nonce' === body.code && ! retried ) {
						return refreshNonce().then(
							function () {
								return send().then( function ( again ) {
									return read( again, true );
								} );
							},
							function () {
								return read( response, true );
							}
						);
					}
					if ( response.status >= 400 ) {
						var error = new Error( ( body && body.message ) || sprintf( __( 'Request failed (HTTP %d).', 'svmpforge-product-sync-for-woocommerce' ), response.status ) );
						error.code = body && body.code;
						error.status = response.status;
						throw error;
					}
					return { body: body, etag: response.headers.get( 'ETag' ) };
				} );
		}
		return send().then( function ( response ) {
			return read( response, false );
		} );
	};
	S.get = function ( path ) {
		return S.api( path ).then( function ( r ) {
			return r.body;
		} );
	};
	S.post = function ( path, data ) {
		return S.api( path, { method: 'POST', data: data || {} } ).then( function ( r ) {
			return r.body;
		} );
	};

	/**
	 * Poll a loader: immediately, then every `ms` while the tab is visible (canonical §19).
	 * The loader receives the previous data and may return undefined to keep it (ETag 304).
	 */
	S.usePoll = function ( loader, ms, deps ) {
		var state = useState( { data: null, error: null, loading: true } );
		var tick = useState( 0 );
		var ref = useRef( { data: null, alive: true } );
		useEffect(
			function () {
				var cancelled = false;
				// A slow host answers after the next tick: never stack requests behind it.
				var busy = false;
				ref.current.alive = true;
				function run() {
					if ( busy ) {
						return;
					}
					busy = true;
					Promise.resolve()
						.then( function () {
							return loader( ref.current.data );
						} )
						.then( function ( data ) {
							if ( cancelled ) {
								return;
							}
							if ( undefined !== data ) {
								ref.current.data = data;
							}
							state[ 1 ]( { data: ref.current.data, error: null, loading: false } );
						} )
						.catch( function ( error ) {
							if ( ! cancelled ) {
								state[ 1 ]( { data: ref.current.data, error: error, loading: false } );
							}
						} )
						.then( function () {
							busy = false;
						} );
				}
				run();
				var timer = window.setInterval( function () {
					if ( ! document.hidden ) {
						run();
					}
				}, ms );
				function onVisible() {
					if ( ! document.hidden ) {
						run();
					}
				}
				document.addEventListener( 'visibilitychange', onVisible );
				return function () {
					cancelled = true;
					window.clearInterval( timer );
					document.removeEventListener( 'visibilitychange', onVisible );
				};
			},
			( deps || [] ).concat( [ tick[ 0 ] ] )
		);
		return {
			data: state[ 0 ].data,
			error: state[ 0 ].error,
			loading: state[ 0 ].loading,
			reload: function () {
				tick[ 1 ]( function ( n ) {
					return n + 1;
				} );
			},
		};
	};

	/** Current hash route as segments, re-rendering on change. */
	S.useRoute = function () {
		var parse = function () {
			return window.location.hash.replace( /^#\/?/, '' ).split( '/' ).filter( Boolean );
		};
		var state = useState( parse() );
		useEffect( function () {
			function onChange() {
				state[ 1 ]( parse() );
			}
			window.addEventListener( 'hashchange', onChange );
			return function () {
				window.removeEventListener( 'hashchange', onChange );
			};
		}, [] );
		return state[ 0 ];
	};
	S.go = function ( route ) {
		window.location.hash = '#/' + route;
	};

	/* ---------------------------------------------------------------- formatting */

	S.timeAgo = function ( iso ) {
		if ( ! iso ) {
			return '—';
		}
		var seconds = Math.max( 0, Math.round( ( Date.now() - Date.parse( iso ) ) / 1000 ) );
		if ( seconds < 60 ) {
			return sprintf( __( '%d s ago', 'svmpforge-product-sync-for-woocommerce' ), seconds );
		}
		if ( seconds < 3600 ) {
			return sprintf( __( '%d min ago', 'svmpforge-product-sync-for-woocommerce' ), Math.round( seconds / 60 ) );
		}
		if ( seconds < 172800 ) {
			return sprintf( __( '%d h ago', 'svmpforge-product-sync-for-woocommerce' ), Math.round( seconds / 3600 ) );
		}
		return iso.slice( 0, 10 );
	};
	S.duration = function ( totalSeconds ) {
		if ( null === totalSeconds || undefined === totalSeconds ) {
			return __( 'Calculating…', 'svmpforge-product-sync-for-woocommerce' );
		}
		var h = Math.floor( totalSeconds / 3600 );
		var m = Math.round( ( totalSeconds % 3600 ) / 60 );
		return h > 0 ? sprintf( __( '%1$d h %2$d min', 'svmpforge-product-sync-for-woocommerce' ), h, m ) : sprintf( __( '%d min', 'svmpforge-product-sync-for-woocommerce' ), Math.max( 1, m ) );
	};
	S.n = function ( value ) {
		return 'number' === typeof value ? value.toLocaleString() : value;
	};
	/** sprintf with the singular or plural form: S.plural( n, '%s item', '%s items' ). */
	S.plural = function ( n, one, many ) {
		return sprintf( 1 === n ? one : many, S.n( n ) );
	};

	/* Times are shown in the site's time zone (Settings → General), as WordPress does. */
	var LOCALE = document.documentElement.lang || 'en-US';
	var OFFSET = ( S.boot.tzOffset || 0 ) * 1000;
	function pad( n ) {
		return String( n ).padStart( 2, '0' );
	}
	function siteDate( value ) {
		var ms = 'number' === typeof value ? value : Date.parse( /^\d{4}-\d{2}-\d{2}$/.test( value ) ? value + 'T00:00:00Z' : value );
		return new Date( ms + ( 'string' === typeof value && /^\d{4}-\d{2}-\d{2}$/.test( value ) ? 0 : OFFSET ) );
	}
	function monthDay( date, withYear ) {
		var parts = { month: 'short', day: 'numeric', timeZone: 'UTC' };
		if ( withYear ) {
			parts.year = 'numeric';
		}
		try {
			return new Intl.DateTimeFormat( LOCALE, parts ).format( date );
		} catch ( e ) {
			return date.toISOString().slice( 0, 10 );
		}
	}
	/** 14:32:07 */
	S.clock = function ( iso ) {
		if ( ! iso ) {
			return '';
		}
		var d = siteDate( iso );
		return pad( d.getUTCHours() ) + ':' + pad( d.getUTCMinutes() ) + ':' + pad( d.getUTCSeconds() );
	};
	/** 14:00 */
	S.hourLabel = function ( iso ) {
		return pad( siteDate( iso ).getUTCHours() ) + ':00';
	};
	/** Oct 3 */
	S.dayLabel = function ( value ) {
		return monthDay( siteDate( value ), false );
	};
	/** Oct 3, 2026, 14:32 */
	S.dateTime = function ( iso ) {
		if ( ! iso ) {
			return '—';
		}
		var d = siteDate( iso );
		return monthDay( d, true ) + ', ' + pad( d.getUTCHours() ) + ':' + pad( d.getUTCMinutes() );
	};
	/** 09:02 */
	S.hm = function ( iso ) {
		if ( ! iso ) {
			return '—';
		}
		var d = siteDate( iso );
		return pad( d.getUTCHours() ) + ':' + pad( d.getUTCMinutes() );
	};
	/** Today 09:02 · Yesterday 21:00 · Tomorrow 01:00 · Oct 14 21:00 */
	S.when = function ( iso ) {
		if ( ! iso ) {
			return '—';
		}
		var d = siteDate( iso );
		var now = siteDate( Date.now() );
		var day = function ( x ) {
			return Date.UTC( x.getUTCFullYear(), x.getUTCMonth(), x.getUTCDate() );
		};
		var diff = Math.round( ( day( d ) - day( now ) ) / 86400000 );
		var hm = pad( d.getUTCHours() ) + ':' + pad( d.getUTCMinutes() );
		if ( 0 === diff ) {
			return sprintf( __( 'Today %s', 'svmpforge-product-sync-for-woocommerce' ), hm );
		}
		if ( -1 === diff ) {
			return sprintf( __( 'Yesterday %s', 'svmpforge-product-sync-for-woocommerce' ), hm );
		}
		if ( 1 === diff ) {
			return sprintf( __( 'Tomorrow %s', 'svmpforge-product-sync-for-woocommerce' ), hm );
		}
		return monthDay( d, d.getUTCFullYear() !== now.getUTCFullYear() ) + ' ' + hm;
	};
	/** Oct 10–16, 2026 · Sep 17 – Oct 16, 2026 */
	S.dateSpan = function ( fromMs, toMs ) {
		var a = siteDate( fromMs );
		var b = siteDate( toMs );
		if ( a.getUTCFullYear() !== b.getUTCFullYear() ) {
			return monthDay( a, true ) + ' – ' + monthDay( b, true );
		}
		if ( a.getUTCMonth() === b.getUTCMonth() ) {
			return monthDay( a, false ) + '–' + b.getUTCDate() + ', ' + b.getUTCFullYear();
		}
		return monthDay( a, false ) + ' – ' + monthDay( b, true );
	};
	/** 1 s · 2 min 5 s · 1 h 4 min */
	S.seconds = function ( total ) {
		total = Math.max( 0, Math.round( total ) );
		if ( total < 60 ) {
			return sprintf( __( '%d s', 'svmpforge-product-sync-for-woocommerce' ), total );
		}
		if ( total < 3600 ) {
			return total % 60 ? sprintf( __( '%1$d min %2$d s', 'svmpforge-product-sync-for-woocommerce' ), Math.floor( total / 60 ), total % 60 ) : sprintf( __( '%d min', 'svmpforge-product-sync-for-woocommerce' ), total / 60 );
		}
		return sprintf( __( '%1$d h %2$d min', 'svmpforge-product-sync-for-woocommerce' ), Math.floor( total / 3600 ), Math.round( ( total % 3600 ) / 60 ) );
	};
	/** Time left until an ISO time: "3 min 40 s", or "now". */
	S.until = function ( iso ) {
		var left = Math.round( ( Date.parse( iso ) - Date.now() ) / 1000 );
		return left > 0 ? S.seconds( left ) : __( 'now', 'svmpforge-product-sync-for-woocommerce' );
	};
	/** How long since an ISO time: "18 minutes" (or "18 min" when short). */
	S.since = function ( iso, short ) {
		if ( ! iso ) {
			return short ? '—' : __( 'a while', 'svmpforge-product-sync-for-woocommerce' );
		}
		var s = Math.max( 0, Math.round( ( Date.now() - Date.parse( iso ) ) / 1000 ) );
		var m = Math.round( s / 60 );
		var h = Math.round( s / 3600 );
		var d = Math.round( s / 86400 );
		if ( short ) {
			return s < 60 ? sprintf( __( '%d s', 'svmpforge-product-sync-for-woocommerce' ), s ) : s < 3600 ? sprintf( __( '%d min', 'svmpforge-product-sync-for-woocommerce' ), m ) : s < 172800 ? sprintf( __( '%d h', 'svmpforge-product-sync-for-woocommerce' ), h ) : sprintf( __( '%d d', 'svmpforge-product-sync-for-woocommerce' ), d );
		}
		if ( s < 120 ) {
			return __( 'a minute', 'svmpforge-product-sync-for-woocommerce' );
		}
		return s < 3600 ? sprintf( __( '%d minutes', 'svmpforge-product-sync-for-woocommerce' ), m ) : s < 172800 ? sprintf( __( '%d hours', 'svmpforge-product-sync-for-woocommerce' ), h ) : sprintf( __( '%d days', 'svmpforge-product-sync-for-woocommerce' ), d );
	};

	/** October 16, 2026 */
	S.fullDate = function ( iso ) {
		if ( ! iso ) {
			return '—';
		}
		try {
			return new Intl.DateTimeFormat( LOCALE, { month: 'long', day: 'numeric', year: 'numeric', timeZone: 'UTC' } ).format( siteDate( iso ) );
		} catch ( e ) {
			return iso.slice( 0, 10 );
		}
	};
	/** Whether an ISO time falls on today's date (site time zone). */
	S.isToday = function ( iso ) {
		return !! iso && siteDate( iso ).toISOString().slice( 0, 10 ) === siteDate( Date.now() ).toISOString().slice( 0, 10 );
	};

	/** Product thumbnail stand-in, as in the mockups: initials on the source website's colour. */
	var THUMB_COLORS = [ '#2271b1', '#996800', '#007017', '#00678a', '#8a2424', '#6250d6', '#3c434a' ];
	S.thumb = function ( name, siteId ) {
		var words = String( name || '' )
			.replace( /\([^)]*\)/g, ' ' )
			.split( /\s+/ )
			.filter( function ( w ) {
				return /^[A-Za-zÀ-ÿ]/.test( w ) && w.length > 2;
			} );
		var ab = words.length > 1 ? words[ 0 ][ 0 ] + words[ words.length - 1 ][ 0 ] : String( words[ 0 ] || name || '?' ).slice( 0, 2 );
		var hash = 0;
		String( siteId || '' ).split( '' ).forEach( function ( c ) {
			hash = ( hash * 31 + c.charCodeAt( 0 ) ) % 9973;
		} );
		return { ab: ab.toUpperCase(), color: THUMB_COLORS[ hash % THUMB_COLORS.length ] };
	};

	/** Download rows (arrays of cells) as a CSV file. */
	S.csv = function ( name, rows ) {
		var text = rows
			.map( function ( r ) {
				return r
					.map( function ( v ) {
						var s = String( undefined === v || null === v ? '' : v );
						return /[",\n]/.test( s ) ? '"' + s.replace( /"/g, '""' ) + '"' : s;
					} )
					.join( ',' );
			} )
			.join( '\n' );
		var link = document.createElement( 'a' );
		link.href = window.URL.createObjectURL( new window.Blob( [ '﻿' + text ], { type: 'text/csv;charset=utf-8' } ) );
		link.download = name;
		document.body.appendChild( link );
		link.click();
		document.body.removeChild( link );
	};

	/** Per-browser preferences (screen options); storage may be unavailable, so failures are ignored. */
	S.pref = function ( key, fallback ) {
		try {
			var raw = window.localStorage.getItem( 'svmp.' + key );
			return null === raw ? fallback : JSON.parse( raw );
		} catch ( e ) {
			return fallback;
		}
	};
	S.setPref = function ( key, value ) {
		try {
			window.localStorage.setItem( 'svmp.' + key, JSON.stringify( value ) );
		} catch ( e ) {}
	};

	/** Why a store refuses the Hub's requests, from its last error code (and HTTP status). */
	S.authReason = function ( site ) {
		var code = String( site.last_error_code || '' ).slice( -5 );
		var reason =
			{
				E2001: __( 'signature not accepted', 'svmpforge-product-sync-for-woocommerce' ),
				E2002: __( 'clocks out of sync', 'svmpforge-product-sync-for-woocommerce' ),
				E2003: __( 'connection key revoked', 'svmpforge-product-sync-for-woocommerce' ),
				E2004: __( 'this Hub is not recognised', 'svmpforge-product-sync-for-woocommerce' ),
				E2006: __( 'permission denied', 'svmpforge-product-sync-for-woocommerce' ),
				E2007: __( 'website disabled', 'svmpforge-product-sync-for-woocommerce' ),
				E2008: __( 'website identity changed', 'svmpforge-product-sync-for-woocommerce' ),
			}[ code ] || __( 'authentication failed', 'svmpforge-product-sync-for-woocommerce' );
		return ( site.last_http_status ? site.last_http_status + ': ' : '' ) + reason;
	};

	/** A website's status pill: class and label (Online, Offline 18 min, Key revoked, Paused…). */
	S.siteState = function ( s ) {
		if ( 'revoked' === s.status ) {
			return { cls: 'excl', label: __( 'Disconnected', 'svmpforge-product-sync-for-woocommerce' ), key: 'revoked' };
		}
		if ( 'paused' === s.status ) {
			return { cls: 'paus', label: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ), key: 'paused' };
		}
		if ( 'held' === s.lane_state && 'auth' === s.hold_reason ) {
			return { cls: 'dead', label: /E2003$/.test( s.last_error_code || '' ) ? __( 'Key revoked', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Rejects requests', 'svmpforge-product-sync-for-woocommerce' ), key: 'auth' };
		}
		if ( 'offline' === s.status || 'open' === s.circuit_state ) {
			return { cls: 'fail', label: sprintf( __( 'Offline %s', 'svmpforge-product-sync-for-woocommerce' ), S.since( s.down_since || s.last_contact_at || s.last_heartbeat_at, true ) ), key: 'offline' };
		}
		if ( 'pending' === s.status ) {
			return { cls: 'pend', label: __( 'Connecting', 'svmpforge-product-sync-for-woocommerce' ), key: 'pending' };
		}
		if ( 'half_open' === s.circuit_state ) {
			return { cls: 'pend', label: __( 'Recovering', 'svmpforge-product-sync-for-woocommerce' ), key: 'recovering' };
		}
		return { cls: 'ok', label: __( 'Online', 'svmpforge-product-sync-for-woocommerce' ), key: 'online' };
	};

	/* ---------------------------------------------------------------- components */

	var PILLS = {
		// tone: good | warn | bad | info | muted.
		succeeded: 'good',
		completed: 'good',
		active: 'good',
		in_sync: 'good',
		online: 'good',
		ok: 'good',
		open: 'good',
		linked: 'good',
		running: 'info',
		processing: 'info',
		pending: 'muted',
		queued: 'muted',
		draft: 'muted',
		skipped: 'muted',
		skipped_stale: 'muted',
		excluded: 'muted',
		cancelled: 'muted',
		quiet: 'muted',
		paused: 'warn',
		retry_scheduled: 'warn',
		retrying: 'warn',
		held: 'warn',
		degraded: 'warn',
		drift: 'warn',
		modified: 'warn',
		stalled: 'warn',
		awaiting_approval: 'warn',
		conflict: 'warn',
		completed_with_errors: 'warn',
		needs_admin: 'bad',
		failed: 'bad',
		failed_perm: 'bad',
		failing: 'bad',
		offline: 'bad',
		partial: 'bad',
		missing: 'bad',
	};
	S.label = function ( value ) {
		return String( value || '' ).replace( /_/g, ' ' ).replace( /^./, function ( c ) {
			return c.toUpperCase();
		} );
	};
	S.Pill = function ( props ) {
		var tone = PILLS[ props.status ] || 'muted';
		return el( 'span', { className: 'svmp-pill svmp-pill--' + tone }, props.label || S.label( props.status ) );
	};

	S.Notice = function ( props ) {
		return el(
			'div',
			{ className: 'notice notice-' + ( props.kind || 'info' ) + ' svmp-notice', role: 'error' === props.kind ? 'alert' : 'status' },
			el( 'p', null, props.children )
		);
	};

	S.Spinner = function () {
		return el( 'span', { className: 'spinner is-active svmp-spinner', 'aria-hidden': 'true' } );
	};

	/** Classic list table. columns: [{key, label, render?, className?}] */
	S.Table = function ( props ) {
		var columns = props.columns;
		var rows = props.rows || [];
		return el(
			'table',
			{ className: 'widefat striped svmp-table' },
			el(
				'thead',
				null,
				el(
					'tr',
					null,
					columns.map( function ( column ) {
						return el( 'th', { key: column.key, scope: 'col', className: column.className || '' }, column.label );
					} )
				)
			),
			el(
				'tbody',
				null,
				rows.length
					? rows.map( function ( row, index ) {
							return el(
								'tr',
								{ key: row.id || row.delivery_id || row.job_id || row.site_id || index },
								columns.map( function ( column ) {
									return el( 'td', { key: column.key, className: column.className || '' }, column.render ? column.render( row ) : row[ column.key ] );
								} )
							);
					  } )
					: el( 'tr', null, el( 'td', { colSpan: columns.length, className: 'svmp-empty' }, props.empty || __( 'Nothing here yet.', 'svmpforge-product-sync-for-woocommerce' ) ) )
			)
		);
	};

	/** subsubsub view links. views: [{key, label, count?}] */
	S.Views = function ( props ) {
		return el(
			'ul',
			{ className: 'subsubsub svmp-views' },
			props.views.map( function ( view, index ) {
				return el(
					'li',
					{ key: view.key },
					el(
						'a',
						{
							href: '#',
							className: view.key === props.active ? 'current' : '',
							'aria-current': view.key === props.active ? 'page' : undefined,
							onClick: function ( event ) {
								event.preventDefault();
								props.onChange( view.key );
							},
						},
						view.label,
						undefined !== view.count ? el( 'span', { className: 'count' }, ' (' + S.n( view.count ) + ')' ) : null
					),
					index < props.views.length - 1 ? ' |' : null
				);
			} )
		);
	};

	S.Button = function ( props ) {
		var classes = 'button' + ( 'primary' === props.variant ? ' button-primary' : '' ) + ( 'link' === props.variant ? ' button-link' : '' ) + ( props.danger ? ' svmp-danger' : '' );
		return el( 'button', { type: 'button', className: classes, disabled: props.disabled || props.busy, onClick: props.onClick }, props.busy ? __( 'Working…', 'svmpforge-product-sync-for-woocommerce' ) : props.children );
	};

	/** A button that copies `props.text` to the clipboard, with a fallback for plain-http admins. */
	S.Copy = function ( props ) {
		var done = useState( false );
		var copy = useCallback( function () {
			var mark = function () {
				done[ 1 ]( true );
				window.setTimeout( function () {
					done[ 1 ]( false );
				}, 1600 );
			};
			if ( window.navigator.clipboard && window.isSecureContext ) {
				window.navigator.clipboard.writeText( props.text ).then( mark, function () {
					fallbackCopy( props.text ) && mark();
				} );
				return;
			}
			fallbackCopy( props.text ) && mark();
		}, [ props.text ] );
		return el( 'button', { type: 'button', className: 'button svmp-copy', onClick: copy, 'aria-label': __( 'Copy to clipboard', 'svmpforge-product-sync-for-woocommerce' ) }, done[ 0 ] ? __( 'Copied ✓', 'svmpforge-product-sync-for-woocommerce' ) : ( props.label || __( 'Copy', 'svmpforge-product-sync-for-woocommerce' ) ) );
	};

	function fallbackCopy( text ) {
		var area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.left = '-9999px';
		document.body.appendChild( area );
		area.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		document.body.removeChild( area );
		return ok;
	}

	/** A row action that posts, confirms when asked, and reloads on success. */
	S.Action = function ( props ) {
		var busy = useState( false );
		var run = useCallback( function () {
			if ( props.confirm && ! window.confirm( props.confirm ) ) {
				return;
			}
			busy[ 1 ]( true );
			S.post( props.path, props.data )
				.then( function () {
					busy[ 1 ]( false );
					if ( props.done ) {
						props.done();
					}
				} )
				.catch( function ( error ) {
					busy[ 1 ]( false );
					window.alert( error.message );
				} );
		}, [ props.path ] );
		return el( S.Button, { onClick: run, busy: busy[ 0 ], variant: props.variant, danger: props.danger, disabled: props.disabled }, props.children );
	};

	/** A small accessible dialog: focus moves in, Escape or the backdrop closes it, focus returns. */
	S.Modal = function ( props ) {
		var ref = useRef( null );
		var busy = !! props.busy;
		var close = props.onClose;
		useEffect( function () {
			var previous = document.activeElement;
			var node = ref.current;
			var first = node ? node.querySelector( '.button-primary' ) || node.querySelector( 'button' ) : null;
			if ( first ) {
				first.focus();
			}
			function onKey( event ) {
				if ( 'Escape' === event.key && close && ! busy ) {
					close();
				}
			}
			document.addEventListener( 'keydown', onKey );
			return function () {
				document.removeEventListener( 'keydown', onKey );
				if ( previous && previous.focus ) {
					previous.focus();
				}
			};
		}, [ busy ] );
		return el(
			'div',
			{
				className: 'svmp-modal-backdrop',
				onMouseDown: function ( event ) {
					if ( event.target === event.currentTarget && close && ! busy ) {
						close();
					}
				},
			},
			el(
				'div',
				{ className: 'svmp-modal', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': 'svmp-modal-title', ref: ref },
				el( 'h2', { id: 'svmp-modal-title', className: 'svmp-modal__title' }, props.title ),
				el( 'div', { className: 'svmp-modal__body' }, props.children ),
				el( 'div', { className: 'svmp-modal__actions' }, props.actions )
			)
		);
	};

	S.Card = function ( props ) {
		return el(
			'div',
			{ className: 'svmp-card' + ( props.className ? ' ' + props.className : '' ) },
			props.title ? el( 'h2', { className: 'svmp-card__title' }, props.title, props.meta ? el( 'span', { className: 'svmp-card__meta' }, props.meta ) : null ) : null,
			props.children
		);
	};

	S.Kpi = function ( props ) {
		var body = el(
			Fragment,
			null,
			el( 'span', { className: 'svmp-kpi__value' + ( props.bad ? ' is-bad' : '' ) + ( props.warn ? ' is-warn' : '' ) }, S.n( props.value ) ),
			el( 'span', { className: 'svmp-kpi__label' }, props.label ),
			props.sub ? el( 'span', { className: 'svmp-kpi__sub' }, props.sub ) : null
		);
		return props.href
			? el( 'a', { className: 'svmp-kpi', href: props.href }, body )
			: el( 'div', { className: 'svmp-kpi' }, body );
	};

	S.PageHead = function ( props ) {
		return el(
			'div',
			{ className: 'svmp-page-head' },
			el( 'div', null, el( 'h1', { className: 'svmp-h1' }, props.title ), props.description ? el( 'p', { className: 'svmp-desc' }, props.description ) : null ),
			el( 'div', { className: 'svmp-page-head__actions' }, props.actions || null )
		);
	};

	S.Updated = function ( props ) {
		return el( 'p', { className: 'svmp-updated' }, props.error ? el( 'span', { className: 'svmp-error-text' }, props.error.message ) : sprintf( __( 'Updated %s from the server. Work continues when this page is closed.', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( props.at ) ) );
	};

	/**
	 * A dialog in the design mockups' markup (`.modal-bg` / `.modal`): focus moves in, Escape or the
	 * backdrop closes it (unless busy), focus returns afterwards.
	 */
	S.Dialog = function ( props ) {
		var ref = useRef( null );
		var busy = !! props.busy;
		var close = props.onClose;
		useEffect(
			function () {
				var previous = document.activeElement;
				var node = ref.current;
				var first = node ? node.querySelector( 'input, select, textarea' ) || node.querySelector( '.modal-f .is-primary' ) || node.querySelector( 'button' ) : null;
				if ( first ) {
					first.focus();
				}
				function onKey( event ) {
					if ( 'Escape' === event.key && close && ! busy ) {
						close();
					}
				}
				document.addEventListener( 'keydown', onKey );
				return function () {
					document.removeEventListener( 'keydown', onKey );
					if ( previous && previous.focus ) {
						previous.focus();
					}
				};
			},
			[ busy ]
		);
		return S.html`<div class="modal-bg" onMouseDown=${ function ( event ) {
			if ( event.target === event.currentTarget && close && ! busy ) {
				close();
			}
		} }><div class="modal" role="dialog" aria-modal="true" aria-labelledby="svmp-dialog-title" ref=${ ref } style=${ props.wide ? 'width: min(720px, 100%)' : '' }>
			<div class="modal-h"><h2 id="svmp-dialog-title">${ props.title }</h2><button type="button" class="components-button has-icon-only" aria-label=${ __( 'Close', 'svmpforge-product-sync-for-woocommerce' ) } disabled=${ busy } onClick=${ close }><svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"></path></svg></button></div>
			<div class="modal-b">${ props.children }</div>
			${ props.footer ? S.html`<div class="modal-f">${ props.footer }</div>` : null }
		</div></div>`;
	};

	/**
	 * Start over: disconnect and delete every Product Sync record on this website (a Hub resets its
	 * stores too); products stay. On the Hub's Settings, a store's connection screen and, when old
	 * data is left (`onlyWithData`), the first-run screen.
	 */
	S.ResetCard = function ( props ) {
		var preview = useState( null );
		var open = useState( false );
		var word = useState( '' );
		var busy = useState( false );
		var problem = useState( null );
		var result = useState( null );
		useEffect( function () {
			if ( S.boot.caps.reset ) {
				S.get( '/admin/reset' ).then( preview[ 1 ], function () {} );
			}
		}, [] );
		var p = preview[ 0 ];
		if ( ! S.boot.caps.reset || ! p || ( props.onlyWithData && ! p.has_data ) ) {
			return null;
		}
		var html = S.html;
		var sites = p.websites || [];
		var names = sites
			.map( function ( s ) {
				return s.name;
			} )
			.join( ', ' );
		var summary = sites.length
			? sprintf( __( 'Disconnects all %d connected websites and resets them too, then deletes all Product Sync data on this website: jobs, queue, failures, history and logs, rules and settings.', 'svmpforge-product-sync-for-woocommerce' ), sites.length )
			: p.hub
			? sprintf( __( 'Disconnects this website from its Hub (%s) and deletes all Product Sync data on this website: queue, history and logs, and settings.', 'svmpforge-product-sync-for-woocommerce' ), p.hub )
			: __( 'Deletes all Product Sync data on this website: connections, jobs, queue, history and logs, rules and settings.', 'svmpforge-product-sync-for-woocommerce' );
		function close() {
			if ( ! busy[ 0 ] ) {
				open[ 1 ]( false );
				word[ 1 ]( '' );
				problem[ 1 ]( null );
			}
		}
		function run() {
			busy[ 1 ]( true );
			problem[ 1 ]( null );
			S.post( '/admin/reset', { confirm: word[ 0 ].trim() } )
				.then( result[ 1 ] )
				.catch( function ( error ) {
					problem[ 1 ]( error.message );
				} )
				.then( function () {
					busy[ 1 ]( false );
				} );
		}
		function restart() {
			window.scrollTo( 0, 0 );
			window.location.hash = '#/';
			window.location.reload();
		}
		var r = result[ 0 ];
		var ready = 'RESET' === word[ 0 ].trim();
		return html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Reset Product Sync', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Start over with a clean slate', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			<div class="card-b"><p style="margin: 0">${ summary } ${ __( 'Products, images and categories stay.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			<div class="card-f"><span class="spacer"></span><button type="button" class="components-button is-secondary is-destructive" onClick=${ function () {
				open[ 1 ]( true );
			} }>${ __( 'Reset everything…', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
			${ open[ 0 ] && r
				? html`<${ S.Dialog } title=${ __( 'Product Sync was reset', 'svmpforge-product-sync-for-woocommerce' ) } onClose=${ restart } footer=${ html`<button type="button" class="components-button is-primary" onClick=${ restart }>${ __( 'Start again', 'svmpforge-product-sync-for-woocommerce' ) }</button>` }>
						<div class="notice notice-success"><p>${ __( 'Everything was reset on this website. Products were kept.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
						${ ( r.websites || [] ).length
							? html`<ul style="margin: 10px 0 0; padding-left: 18px; display: flex; flex-direction: column; gap: 4px">${ r.websites.map( function ( w, i ) {
									return html`<li key=${ i }>${ w.reset ? sprintf( __( '%s was disconnected and reset.', 'svmpforge-product-sync-for-woocommerce' ), w.name ) : sprintf( __( '%s did not answer: it is disconnected here; reset it on that website too (Product Sync → Reset everything).', 'svmpforge-product-sync-for-woocommerce' ), w.name ) }</li>`;
							  } ) }</ul>`
							: null }
						${ r.hub ? html`<p style="margin: 10px 0 0">${ r.hub.told ? sprintf( __( 'The Hub (%s) removed this website.', 'svmpforge-product-sync-for-woocommerce' ), r.hub.url ) : sprintf( __( 'The Hub (%s) did not answer: disconnect this website there too (Websites → Disconnect).', 'svmpforge-product-sync-for-woocommerce' ), r.hub.url ) }</p>` : null }
					</${ S.Dialog }>`
				: open[ 0 ]
				? html`<${ S.Dialog } title=${ __( 'Reset everything?', 'svmpforge-product-sync-for-woocommerce' ) } busy=${ busy[ 0 ] } onClose=${ close } footer=${ html`<${ Fragment }><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ close }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary is-destructive" disabled=${ busy[ 0 ] || ! ready } onClick=${ run }>${ busy[ 0 ] ? __( 'Resetting…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Reset everything', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>` }>
						<p style="margin: 0"><strong>${ __( 'This cannot be undone.', 'svmpforge-product-sync-for-woocommerce' ) }</strong></p>
						<ul style="margin: 8px 0 0; padding-left: 18px; display: flex; flex-direction: column; gap: 6px">
							${ sites.length ? html`<li>${ sprintf( __( 'Disconnects and resets %1$d websites: %2$s. They need to be connected again.', 'svmpforge-product-sync-for-woocommerce' ), sites.length, names ) }</li>` : null }
							${ p.hub ? html`<li>${ sprintf( __( 'Disconnects this website from its Hub: %s.', 'svmpforge-product-sync-for-woocommerce' ), p.hub ) }</li>` : null }
							<li>${ __( 'Deletes jobs, the queue, failures, history and all logs, rules, settings and connection keys of Product Sync.', 'svmpforge-product-sync-for-woocommerce' ) }</li>
							<li>${ __( 'Keeps every product, image and category. They stay as normal WooCommerce products; a new sync links them again by SKU, without duplicates.', 'svmpforge-product-sync-for-woocommerce' ) }</li>
						</ul>
						<div class="field" style="margin-top: 12px"><label for="svmp-reset-word">${ __( 'Type RESET to confirm', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-reset-word" type="text" autocomplete="off" value=${ word[ 0 ] } disabled=${ busy[ 0 ] } onInput=${ function ( e ) {
							word[ 1 ]( e.target.value );
						} } /></div>
						${ busy[ 0 ] ? html`<p class="muted" style="margin: 8px 0 0">${ sites.length ? __( 'Resetting the connected websites first, then this one…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Resetting…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
						${ problem[ 0 ] ? html`<div class="notice notice-error"><p>${ problem[ 0 ] }</p></div>` : null }
					</${ S.Dialog }>`
				: null }
		</section>`;
	};

	/**
	 * While `active`, keep asking the Hub to run a slice of background work, so a job moves even
	 * where WP-Cron is slow (the request is cheap and locked server-side).
	 */
	S.driving = 0;
	S.useDrive = function ( active ) {
		useEffect(
			function () {
				if ( ! active || ! S.boot.caps.operate ) {
					return undefined;
				}
				var stopped = false;
				var timer = null;
				S.driving++;
				function loop() {
					if ( stopped ) {
						return;
					}
					if ( document.hidden ) {
						timer = window.setTimeout( loop, 2000 );
						return;
					}
					S.post( '/admin/run', {} )
						.catch( function () {} )
						.then( function ( r ) {
							if ( stopped ) {
								return;
							}
							if ( r && ( r.sent > 0 || r.steps > 0 ) ) {
								timer = window.setTimeout( loop, 250 ); // Straight on while there is work.
								return;
							}
							// Nothing to do: wait until the next retry is due (the server says when), so an
							// open page does not keep the website's PHP workers busy for nothing.
							var wait = r && 'number' === typeof r.next_in ? r.next_in * 1000 : 1500;
							timer = window.setTimeout( loop, Math.max( 1500, Math.min( 15000, wait ) ) );
						} );
				}
				timer = window.setTimeout( loop, 200 );
				return function () {
					stopped = true;
					S.driving--;
					window.clearTimeout( timer );
				};
			},
			[ active ]
		);
	};

	/* ---------------------------------------------------------------- shell */

	/** Screens set their breadcrumb trail and header (design mockups: Jobs / Initial sync #24). */
	var header = { set: null };
	S.useHeader = function ( config ) {
		var key = JSON.stringify( config ? { crumbs: config.crumbs, nav: config.nav, exit: config.exit, pill: config.pill } : null );
		useEffect(
			function () {
				if ( header.set ) {
					header.set( config );
				}
				return function () {
					if ( header.set ) {
						header.set( null );
					}
				};
			},
			[ key ]
		);
	};

	/** Sections, as in the design mockups' section bar. */
	function tabs() {
		if ( S.boot.isHub ) {
			return [
				{ route: '', label: __( 'Overview', 'svmpforge-product-sync-for-woocommerce' ) },
				{ route: 'jobs', label: __( 'Jobs', 'svmpforge-product-sync-for-woocommerce' ), badge: 'jobs_active' },
				{ route: 'queue', label: __( 'Queue', 'svmpforge-product-sync-for-woocommerce' ) },
				{ route: 'failures', label: __( 'Failures', 'svmpforge-product-sync-for-woocommerce' ), badge: 'attention', red: true },
				{ route: 'reconciliation', label: __( 'Reconciliation', 'svmpforge-product-sync-for-woocommerce' ) },
				{ route: 'products', label: __( 'Products', 'svmpforge-product-sync-for-woocommerce' ), badge: 'conflicts_open', amber: true },
				{ route: 'websites', label: __( 'Websites', 'svmpforge-product-sync-for-woocommerce' ) },
				{ route: 'health', label: __( 'Health', 'svmpforge-product-sync-for-woocommerce' ) },
				{ route: 'relationships', label: __( 'Relationships & rules', 'svmpforge-product-sync-for-woocommerce' ) },
				{ route: 'performance', label: __( 'Performance', 'svmpforge-product-sync-for-woocommerce' ) },
				{ route: 'settings', label: __( 'Settings', 'svmpforge-product-sync-for-woocommerce' ) },
			];
		}
		return [];
	}

	/** Section names for the breadcrumb, including routes that are not tabs. */
	var CRUMBS = { connections: __( 'Websites', 'svmpforge-product-sync-for-woocommerce' ), setup: __( 'Set up', 'svmpforge-product-sync-for-woocommerce' ) };

	function Shell() {
		var route = S.useRoute();
		var badges = useState( {} );
		var custom = useState( null );
		header.set = custom[ 1 ];
		useEffect( function () {
			if ( ! S.boot.isHub ) {
				return undefined;
			}
			var load = function () {
				S.get( '/admin/dashboard/metrics?badges=1' )
					.then( function ( data ) {
						badges[ 1 ]( data.kpis || {} );
					} )
					.catch( function () {} );
			};
			load();
			var timer = window.setInterval( function () {
				if ( ! document.hidden ) {
					load();
				}
			}, 15000 );
			return function () {
				window.clearInterval( timer );
			};
		}, [] );

		useEffect( function () {
			if ( ( ! S.boot.isHub && ! S.boot.isNode ) || ! S.boot.caps.operate ) {
				return undefined;
			}
			// Every screen keeps background work moving a little; a page that drives a job does more.
			var busy = false;
			var timer = window.setInterval( function () {
				if ( document.hidden || busy || S.driving > 0 ) {
					return;
				}
				busy = true;
				S.post( '/admin/run', {} )
					.catch( function () {} )
					.then( function () {
						busy = false;
					} );
			}, 12000 );
			return function () {
				window.clearInterval( timer );
			};
		}, [] );

		var section = route[ 0 ] || '';
		var screen = S.screens[ section ] || S.screens[ '' ];
		var list = tabs();
		var current = list.filter( function ( tab ) {
			return tab.route === section;
		} )[ 0 ];
		var crumb = current ? current.label : CRUMBS[ section ] || ( S.boot.isNode && ! S.boot.isHub ? __( 'Website Connections', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Set up', 'svmpforge-product-sync-for-woocommerce' ) );
		var html = S.html;
		var role = S.boot.isHub ? __( 'Hub', 'svmpforge-product-sync-for-woocommerce' ) : S.boot.isNode ? __( 'Store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Not set up', 'svmpforge-product-sync-for-woocommerce' );
		var conf = custom[ 0 ];
		var trail = conf && conf.crumbs && conf.crumbs.length ? conf.crumbs : [ { label: crumb } ];
		var showNav = ! conf || false !== conf.nav;

		return html`<div class="svmp-shell">
			<header class="wc-header">
				<h1><span class="bc">${ __( 'Product Sync', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="bc">/</span>${ trail.map( function ( c, i ) {
					return i < trail.length - 1
						? html`<${ Fragment } key=${ i }>${ c.href ? html`<a href=${ c.href } class="bc">${ c.label }</a>` : html`<span class="bc">${ c.label }</span>` }<span class="bc">/</span></${ Fragment }>`
						: html`<${ Fragment } key=${ i }>${ c.label }</${ Fragment }>`;
				} ) }</h1>
				<div class="hdr-r">
					${ conf && conf.exit
						? html`<a href=${ conf.exit.href } class="components-button is-tertiary">${ conf.exit.label }</a>`
						: html`<${ Fragment }>
							<span class="role-pill">${ __( 'Role:', 'svmpforge-product-sync-for-woocommerce' ) } <b>${ role }</b>${ conf && conf.pill ? ' · ' + conf.pill : S.boot.siteName ? ' · ' + S.boot.siteName : '' }</span>
							<span class="muted">${ S.boot.version }</span>
						</${ Fragment }>` }
				</div>
			</header>
			${ showNav && list.length > 1
				? html`<nav class="svmp-nav" aria-label=${ __( 'Product Sync sections', 'svmpforge-product-sync-for-woocommerce' ) }>
					${ list.map( function ( tab ) {
						var count = tab.badge ? badges[ 0 ][ tab.badge ] : 0;
						return html`<a key=${ tab.route } href=${ '#/' + tab.route } class=${ section === tab.route ? 'active' : '' } aria-current=${ section === tab.route ? 'page' : undefined }>
							${ tab.label }${ count ? html` <span class=${ 'count' + ( tab.red ? ' red' : tab.amber ? ' amb' : '' ) }>${ S.n( count ) }</span>` : null }
						</a>`;
					} ) }
				</nav>`
				: null }
			${ screen ? el( screen, { key: route.join( '/' ), route: route } ) : html`<div class="wrap"><div class="notice notice-warning"><p>${ __( 'This screen is not available.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>` }
		</div>`;
	}

	S.mount = function () {
		var root = document.getElementById( 'svmp-admin-root' );
		if ( ! root ) {
			return;
		}
		if ( wp.element.createRoot ) {
			wp.element.createRoot( root ).render( el( Shell ) );
		} else {
			wp.element.render( el( Shell ), root );
		}
	};
} )( window.wp );
