/**
 * Websites, Health and Performance on the Hub (design mockups Websites.dc.html, Health.dc.html and
 * Performance.dc.html): the connected stores and their network map, how each store answers right
 * now, and the limits that keep every store safe.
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
	var Fragment = S.Fragment;

	/** Memory share above which the Hub halves its speed (Aimd::MEMORY_HARD_PCT). */
	var MEMORY_HARD = 85;

	/* ------------------------------------------------------------------ shared */

	/** 380 → "0.4 s". */
	function secs( ms ) {
		return null === ms || undefined === ms ? '—' : sprintf( __( '%s s', 'svmpforge-product-sync-for-woocommerce' ), ( ms / 1000 ).toFixed( 1 ) );
	}

	/** 120 → "2 minutes", 3600 → "1 hour". */
	function span( total ) {
		if ( total >= 3600 && 0 === total % 3600 ) {
			return S.plural( total / 3600, __( '%s hour', 'svmpforge-product-sync-for-woocommerce' ), __( '%s hours', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		if ( total >= 60 && 0 === total % 60 ) {
			return S.plural( total / 60, __( '%s minute', 'svmpforge-product-sync-for-woocommerce' ), __( '%s minutes', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		return S.plural( total, __( '%s second', 'svmpforge-product-sync-for-woocommerce' ), __( '%s seconds', 'svmpforge-product-sync-for-woocommerce' ) );
	}

	function bare( url ) {
		return String( url || '' )
			.replace( /^https?:\/\//, '' )
			.replace( /\/$/, '' );
	}

	function ordinal( n ) {
		var tens = n % 100;
		var suffix = tens >= 11 && tens <= 13 ? 'th' : { 1: 'st', 2: 'nd', 3: 'rd' }[ n % 10 ] || 'th';
		return n + suffix;
	}

	function nameOf( s ) {
		return s.site_id === S.boot.siteId ? sprintf( __( '%s (this website)', 'svmpforge-product-sync-for-woocommerce' ), s.name ) : s.name;
	}

	function runnerLabel( state ) {
		return (
			{
				cron_loop: __( 'Server cron', 'svmpforge-product-sync-for-woocommerce' ),
				daemon: __( 'Server worker', 'svmpforge-product-sync-for-woocommerce' ),
				wp_cron: __( 'WP-Cron only', 'svmpforge-product-sync-for-woocommerce' ),
			}[ state ] || __( 'Unknown', 'svmpforge-product-sync-for-woocommerce' )
		);
	}

	/** Batch, parallel requests and their ceilings, from a Health or a Performance row. */
	function capOf( s ) {
		var c = s.capacity;
		return c ? { b: c.batch, c: c.concurrency, mb: c.max_batch, mc: c.max_concurrency } : { b: s.batch_size, c: s.concurrency, mb: s.max_batch, mc: s.max_concurrency };
	}

	/** Whether the adaptive control cut this store's speed and it has not recovered yet. */
	function slowed( s ) {
		var ch = s.change;
		if ( s.backoff ) {
			return true;
		}
		if ( ! ch ) {
			return false;
		}
		var cap = capOf( s );
		var before = ch.from[ 0 ] * ch.from[ 1 ];
		return ch.to[ 0 ] * ch.to[ 1 ] < before && cap.b * cap.c < before;
	}

	/** Why the speed changed: "503, memory 88%". */
	function changeWhy( ch ) {
		var why = [];
		if ( ! ch ) {
			return '';
		}
		if ( ch.to[ 0 ] * ch.to[ 1 ] >= ch.from[ 0 ] * ch.from[ 1 ] ) {
			return __( 'healthy batches', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 429 === ch.http || 503 === ch.http ) {
			why.push( String( ch.http ) );
		}
		if ( null !== ch.mem && undefined !== ch.mem && ch.mem > MEMORY_HARD ) {
			why.push( sprintf( __( 'memory %d%%', 'svmpforge-product-sync-for-woocommerce' ), ch.mem ) );
		}
		if ( ! why.length ) {
			why.push( 'soft' === ch.why ? __( 'incomplete batches', 'svmpforge-product-sync-for-woocommerce' ) : __( 'slow responses', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		return why.join( ', ' );
	}

	/** "11:20: batch 25 → 10, parallel 3 → 1 (503, memory 88%)". */
	function changeText( ch ) {
		if ( ! ch ) {
			return __( 'None in 24 h', 'svmpforge-product-sync-for-woocommerce' );
		}
		var parts = [];
		if ( ch.from[ 0 ] !== ch.to[ 0 ] ) {
			parts.push( sprintf( __( 'batch %1$d → %2$d', 'svmpforge-product-sync-for-woocommerce' ), ch.from[ 0 ], ch.to[ 0 ] ) );
		}
		if ( ch.from[ 1 ] !== ch.to[ 1 ] ) {
			parts.push( sprintf( __( 'parallel %1$d → %2$d', 'svmpforge-product-sync-for-woocommerce' ), ch.from[ 1 ], ch.to[ 1 ] ) );
		}
		return S.hm( ch.at ) + ': ' + parts.join( ', ' ) + ' (' + changeWhy( ch ) + ')';
	}

	/** What a refusal means, without the HTTP status ("connection key revoked"). */
	function refusalWords( s ) {
		return S.authReason( Object.assign( {}, s, { last_http_status: 0 } ) );
	}

	/** Health-screen state: Healthy, Slowed down, Offline, Blocked, Paused by admin… */
	function healthOf( s ) {
		if ( 'pending' === s.status ) {
			return { cls: 'pend', label: __( 'Connecting', 'svmpforge-product-sync-for-woocommerce' ), key: 'pending' };
		}
		if ( 'paused' === s.lane_state ) {
			return { cls: 'paus', label: 'pause_all' === s.hold_reason ? __( 'Paused (all stores)', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Paused by admin', 'svmpforge-product-sync-for-woocommerce' ), key: 'paused' };
		}
		if ( 'held' === s.lane_state && 'auth' === s.hold_reason ) {
			return { cls: 'dead', label: sprintf( __( 'Blocked: %s', 'svmpforge-product-sync-for-woocommerce' ), refusalWords( s ) ), key: 'auth' };
		}
		if ( 'offline' === s.status || 'open' === s.circuit_state || 'held' === s.lane_state ) {
			return { cls: 'fail', label: __( 'Offline', 'svmpforge-product-sync-for-woocommerce' ), key: 'offline' };
		}
		if ( 'half_open' === s.circuit_state ) {
			return { cls: 'pend', label: __( 'Recovering', 'svmpforge-product-sync-for-woocommerce' ), key: 'recovering' };
		}
		if ( slowed( s ) ) {
			return { cls: 'pend', label: __( 'Slowed down', 'svmpforge-product-sync-for-woocommerce' ), key: 'slowed' };
		}
		return { cls: 'ok', label: __( 'Healthy', 'svmpforge-product-sync-for-woocommerce' ), key: 'ok' };
	}

	/** Websites-screen state: Online, Offline 18 min, Key revoked, Paused… */
	function stateOf( s ) {
		if ( 'paused' === s.lane_state && 'pending' !== s.status ) {
			return { cls: 'paus', label: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ), key: 'paused' };
		}
		return S.siteState( s );
	}

	var LINE = { ok: '#00a32a', fail: '#d63638', dead: '#d63638', pend: '#dba617', paus: '#a7aaad', excl: '#a7aaad' };

	function Row( props ) {
		return html`<div style="display: flex; justify-content: space-between; gap: 8px; font-size: 12.5px"><span>${ props.k }</span><span class=${ 'st ' + props.cls }>${ props.v }</span></div>`;
	}

	/** Results of a connection test: one line per check. */
	function TestBox( props ) {
		var t = props.test;
		if ( ! t ) {
			return null;
		}
		return html`<div style="border: 1px solid #dcdcde; padding: 10px 12px; display: flex; flex-direction: column; gap: 6px" role="status">
			<strong>${ t.running ? __( 'Connection test · running…', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( 'Connection test · %s', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( t.tested_at ) ) }</strong>
			${ t.running
				? html`<${ Row } k=${ __( 'Signed request to the store', 'svmpforge-product-sync-for-woocommerce' ) } v=${ __( 'Waiting for the answer…', 'svmpforge-product-sync-for-woocommerce' ) } cls="proc" />`
				: ( t.checks || [] ).map( function ( c ) {
						return html`<${ Row } key=${ c.key } k=${ c.label } v=${ c.value } cls=${ c.state } />`;
				  } ) }
		</div>`;
	}

	/** Run the signed test against a store; `set( result )` receives `{ running }` first. */
	function runTest( siteId, set, done ) {
		set( { running: true } );
		S.post( '/admin/sites/' + siteId + '/test', {} )
			.then( function ( result ) {
				set( result );
				if ( done ) {
					done();
				}
			} )
			.catch( function ( error ) {
				set( { ok: false, tested_at: new Date().toISOString(), checks: [ { key: 'reach', label: __( 'Test', 'svmpforge-product-sync-for-woocommerce' ), state: 'fail', value: error.message } ] } );
			} );
	}

	/* ------------------------------------------------------------------ Websites */

	var BUCKET = {
		ok: [ '#00a32a', 100 ],
		degraded: [ '#dba617', 70 ],
		failing: [ '#d63638', 100 ],
		paused: [ '#c3c4c7', 40 ],
		quiet: [ '#dcdcde', 40 ],
	};

	function healthAria( buckets ) {
		var bad = 0;
		var warn = 0;
		var paused = 0;
		buckets.forEach( function ( b ) {
			bad += 'failing' === b.health ? 1 : 0;
			warn += 'degraded' === b.health ? 1 : 0;
			paused += 'paused' === b.health ? 1 : 0;
		} );
		if ( ! bad && ! warn && ! paused ) {
			return __( 'Last 24 hours: no failures', 'svmpforge-product-sync-for-woocommerce' );
		}
		return sprintf( __( 'Last 24 hours: %1$d failing, %2$d degraded and %3$d paused hours', 'svmpforge-product-sync-for-woocommerce' ), bad, warn, paused );
	}

	var DIRECTION = {
		both: __( 'Sends + receives', 'svmpforge-product-sync-for-woocommerce' ),
		sends: __( 'Sends only', 'svmpforge-product-sync-for-woocommerce' ),
		receives: __( 'Receives only', 'svmpforge-product-sync-for-woocommerce' ),
		none: __( 'No relationship yet', 'svmpforge-product-sync-for-woocommerce' ),
	};

	function envOf( s ) {
		var parts = [];
		if ( s.wc_version ) {
			parts.push( 'WC ' + s.wc_version );
		} else if ( s.wp_version ) {
			parts.push( 'WP ' + s.wp_version );
		}
		if ( s.php ) {
			parts.push( 'PHP ' + s.php );
		}
		return parts.join( ' · ' ) || __( 'Versions not reported yet', 'svmpforge-product-sync-for-woocommerce' );
	}

	/** What is wrong with a store, in one sentence (or null). */
	function problemOf( s ) {
		var st = stateOf( s );
		var message = String( s.last_error || '' ).slice( 0, 160 );
		if ( 'auth' === st.key ) {
			return { kind: 'error', text: sprintf( __( 'Signed sync requests are rejected: %1$s (%2$s). Reconnect the store; the %3$s held changes then go out automatically.', 'svmpforge-product-sync-for-woocommerce' ), refusalWords( s ), s.last_error_code || 'SVMP-E2001', S.n( s.held ) ) };
		}
		if ( 'offline' === st.key ) {
			var why = s.last_http_status ? s.last_http_status + ( message ? ' · ' + message : '' ) : message || __( 'no answer', 'svmpforge-product-sync-for-woocommerce' );
			return { kind: 'error', text: sprintf( __( 'Not answering (%1$s). %2$s changes are held and will be delivered in order when it is back.', 'svmpforge-product-sync-for-woocommerce' ), why, S.n( s.held ) ) };
		}
		if ( 'suspect' === s.identity_state ) {
			return { kind: 'warning', text: __( 'This store’s address changed since it connected (a moved domain or a copied staging site). Sync to it waits until you reconnect it.', 'svmpforge-product-sync-for-woocommerce' ) };
		}
		if ( 'pending' === s.status ) {
			return { kind: 'info', text: __( 'The store has not confirmed the connection yet. This usually takes a few seconds; reconnect it if it stays like this.', 'svmpforge-product-sync-for-woocommerce' ) };
		}
		return null;
	}

	function Stat( props ) {
		return html`<div><div class="muted" style="font-size: 12px">${ props.label }</div><div style=${ 'font-size: ' + ( props.big ? 18 : 15 ) + 'px' + ( props.color ? '; color: ' + props.color : '' ) }>${ props.value }</div></div>`;
	}

	function Toggle( props ) {
		return html`<label style="display: inline-flex; gap: 8px; align-items: center; font-size: 12.5px"><button type="button" class=${ 'toggle' + ( props.on ? ' on' : '' ) } role="switch" aria-checked=${ props.on ? 'true' : 'false' } aria-label=${ props.label } disabled=${ props.disabled } onClick=${ props.onClick }></button>${ props.text }</label>`;
	}

	var UNLINK = html`<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#cc1818" stroke-width="1.8" stroke-linecap="round" aria-hidden="true"><path d="M9 7 7 9a4 4 0 0 0 5.7 5.7l.6-.6"></path><path d="m15 17 2-2a4 4 0 0 0-5.7-5.7l-.6.6"></path><path d="M4 4l16 16"></path></svg>`;

	function SiteCard( props ) {
		var s = props.site;
		var st = stateOf( s );
		var caps = S.boot.caps;
		var problem = problemOf( s );
		var buckets = s.buckets || [];
		var reconnect = 'auth' === st.key || 'suspect' === s.identity_state || 'pending' === s.status;
		return html`<article class="card" style="display: flex; flex-direction: column">
			<div class="card-h" style="align-items: flex-start">
				<div style="min-width: 0"><h2>${ s.name }</h2><p class="mono">${ bare( s.url ) } · ${ s.site_id }</p></div>
				<span class=${ 'st ' + st.cls }>${ st.label }</span>
			</div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 12px; flex: 1">
				<div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px">
					<${ Stat } big=${ true } label=${ __( 'Primary', 'svmpforge-product-sync-for-woocommerce' ) } value=${ S.n( s.primary ) } />
					<${ Stat } big=${ true } label=${ __( 'Synced copies', 'svmpforge-product-sync-for-woocommerce' ) } value=${ S.n( s.copies ) } />
					<${ Stat } big=${ true } label=${ __( 'Success', 'svmpforge-product-sync-for-woocommerce' ) } value=${ null === s.success ? '—' : s.success + '%' } />
					<${ Stat } label=${ __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) } value=${ S.n( s.pending ) } />
					<${ Stat } label=${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) } value=${ S.n( s.failed ) } color=${ s.failed > 0 ? '#b32d2e' : '#1d2327' } />
					<${ Stat } label=${ __( 'Heartbeat', 'svmpforge-product-sync-for-woocommerce' ) } value=${ S.timeAgo( s.last_heartbeat_at ) } />
				</div>
				<div class="health" role="img" aria-label=${ healthAria( buckets ) }>${ buckets.map( function ( b, i ) {
					var look = BUCKET[ b.health ] || BUCKET.quiet;
					return html`<span key=${ i } title=${ sprintf( __( '%1$s · %2$d synced, %3$d failed', 'svmpforge-product-sync-for-woocommerce' ), S.hourLabel( b.t ), b.succeeded, b.failed ) } style=${ 'height: ' + look[ 1 ] + '%; background: ' + look[ 0 ] }></span>`;
				} ) }</div>
				<div class="row" style="gap: 6px"><span class="tag">${ sprintf( __( 'Plugin %s', 'svmpforge-product-sync-for-woocommerce' ), s.plugin_version || '?' ) }</span><span class="tag">${ envOf( s ) }</span><span class="tag">${ DIRECTION[ s.direction ] || DIRECTION.none }</span>${ s.outdated ? html`<span class="st pend">${ __( 'Plugin update available', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</div>
				<div class="muted" style="font-size: 12px">${ s.last_success_at ? sprintf( __( 'Last successful sync %s', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( s.last_success_at ) ) : __( 'No successful sync yet', 'svmpforge-product-sync-for-woocommerce' ) }</div>
				${ problem ? html`<div class=${ 'notice notice-' + problem.kind }><p>${ problem.text }</p></div>` : null }
				<${ TestBox } test=${ props.test } />
			</div>
			<div class="card-f" style="padding-left: 16px; padding-right: 16px; gap: 6px">
				${ caps.operate ? html`<button type="button" class="components-button is-secondary is-small" disabled=${ props.test && props.test.running } onClick=${ props.onTest }>${ __( 'Test connection', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }
				${ reconnect && caps.connect ? html`<button type="button" class="components-button is-primary is-small" onClick=${ props.onReconnect }>${ __( 'Reconnect', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }
				<a class="components-button is-tertiary is-small" href=${ '#/queue/dest/' + s.site_id }>${ __( 'Logs', 'svmpforge-product-sync-for-woocommerce' ) }</a>
				<a class="components-button is-tertiary is-small" href=${ '#/settings/' + s.site_id }>${ __( 'Settings', 'svmpforge-product-sync-for-woocommerce' ) }</a>
				<span style="margin-left: auto; display: inline-flex; gap: 6px; align-items: center">
					${ caps.operate ? html`<${ Toggle } on=${ 'paused' !== s.lane_state } disabled=${ props.flipping } label=${ sprintf( __( 'Sync enabled for %s', 'svmpforge-product-sync-for-woocommerce' ), s.name ) } text=${ __( 'Sync', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ props.onFlip } />` : null }
					${ caps.connect ? html`<button type="button" class="components-button has-icon-only is-small" aria-label=${ sprintf( __( 'Disconnect %s', 'svmpforge-product-sync-for-woocommerce' ), s.name ) } title=${ __( 'Disconnect', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ props.onDisconnect }>${ UNLINK }</button>` : null }
				</span>
			</div>
		</article>`;
	}

	function MapBox( props ) {
		var t = props.site;
		var st = stateOf( t );
		var color = LINE[ st.cls ] || LINE.ok;
		var line = html`<div class="svmp-netmap__line" style=${ 'width: 44px; flex: none; border-top: 2px ' + ( 'ok' === st.cls ? 'solid' : 'dashed' ) + ' ' + color }></div>`;
		var box = html`<div style="flex: 1; min-width: 0; border: 1px solid #dcdcde; border-radius: 2px; padding: 8px 12px; display: flex; justify-content: space-between; gap: 8px; align-items: center"><strong style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">${ t.name }</strong><span class=${ 'st ' + st.cls }>${ st.label }</span></div>`;
		return html`<div style="display: flex; align-items: center">${ props.left ? html`<${ Fragment }>${ box }${ line }</${ Fragment }>` : html`<${ Fragment }>${ line }${ box }</${ Fragment }>` }</div>`;
	}

	function NetworkMap( props ) {
		var hub = props.hub;
		var sites = props.sites;
		var n = sites.length;
		var shops = n + ( hub.self_store ? 1 : 0 );
		var mesh = ( shops * ( shops - 1 ) ) / 2;
		var count = S.plural( n, __( '%s connection', 'svmpforge-product-sync-for-woocommerce' ), __( '%s connections', 'svmpforge-product-sync-for-woocommerce' ) );
		var lead = ! n
			? __( 'No stores connected yet. Each store connects once, to this hub.', 'svmpforge-product-sync-for-woocommerce' )
			: mesh > n
			? sprintf( __( '%1$s instead of %2$s store-to-store links. A %3$s store adds one more connection.', 'svmpforge-product-sync-for-woocommerce' ), count, S.n( mesh ), ordinal( n + 1 ) )
			: sprintf( __( '%1$s. A %2$s store adds one more connection.', 'svmpforge-product-sync-for-woocommerce' ), count, ordinal( n + 1 ) );
		var half = Math.ceil( n / 2 );
		var runner = hub.runner || {};
		var cron = runner.healthy ? __( 'Server cron: on ✓', 'svmpforge-product-sync-for-woocommerce' ) : 'wp_cron' === runner.mode || 'unknown' === runner.mode ? __( 'Server cron: off (WP-Cron)', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Server cron: not running now', 'svmpforge-product-sync-for-woocommerce' );
		return html`<section class="card" aria-label=${ __( 'Network map', 'svmpforge-product-sync-for-woocommerce' ) }>
			<div class="card-h"><div><h2>${ __( 'Network map', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ lead }</p></div><div class="legend"><span><i class="sw" style="background: #00a32a"></i>${ __( 'Healthy', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #d63638"></i>${ __( 'Failing', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #a7aaad"></i>${ __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ) }</span></div></div>
			<div class="card-b svmp-netmap">
				<div style="display: flex; flex-direction: column; gap: 10px">${ n
					? sites.slice( 0, half ).map( function ( t ) {
							return html`<${ MapBox } key=${ t.site_id } site=${ t } left=${ true } />`;
					  } )
					: S.boot.caps.connect
					? html`<div style="display: flex; align-items: center"><button type="button" onClick=${ props.onConnect } style="flex: 1; min-width: 0; border: 1px dashed #949494; border-radius: 2px; padding: 8px 12px; background: #fff; font: inherit; color: #2271b1; cursor: pointer; text-align: left">${ __( '+ Connect a store', 'svmpforge-product-sync-for-woocommerce' ) }</button><div class="svmp-netmap__line" style="width: 44px; flex: none; border-top: 2px dashed #c3c4c7"></div></div>`
					: null }</div>
				<div style="background: #1d2327; color: #fff; border-radius: 2px; padding: 16px 12px; text-align: center; display: flex; flex-direction: column; gap: 4px"><strong>${ hub.name }</strong><span style="font-size: 12px; color: #c3c4c7">${ __( 'This site · Hub role', 'svmpforge-product-sync-for-woocommerce' ) }</span><span style="font-size: 12px; color: #a7aaad">${ 'WP ' + ( hub.wp || '?' ) + ' · WC ' + ( hub.wc || '?' ) + ' · PHP ' + ( hub.php || '?' ) }</span><span style="font-size: 12px; color: #a7aaad">${ cron }</span>${ hub.self_store ? html`<span style="font-size: 12px; color: #a7aaad">${ sprintf( __( 'Its own shop syncs too: %1$s primary · %2$s copies', 'svmpforge-product-sync-for-woocommerce' ), S.n( hub.primary ), S.n( hub.copies ) ) }</span>` : null }</div>
				<div style="display: flex; flex-direction: column; gap: 10px">${ sites.slice( half ).map( function ( t ) {
					return html`<${ MapBox } key=${ t.site_id } site=${ t } left=${ false } />`;
				} ) }</div>
			</div>
		</section>`;
	}

	function DisconnectDialog( props ) {
		var s = props.site;
		var how = useState( 'keep' );
		var typed = useState( '' );
		var busy = useState( false );
		var err = useState( null );
		var ok = typed[ 0 ].trim() === s.name;
		function run() {
			busy[ 1 ]( true );
			err[ 1 ]( null );
			S.post( '/admin/sites/' + s.site_id + '/disconnect', { confirm_name: typed[ 0 ].trim(), products: how[ 0 ] } )
				.then( function ( result ) {
					props.onDone( result );
				} )
				.catch( function ( error ) {
					busy[ 1 ]( false );
					err[ 1 ]( error );
				} );
		}
		var footer = html`<${ Fragment }><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ props.onClose }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary is-destructive" disabled=${ ! ok || busy[ 0 ] } onClick=${ run }>${ busy[ 0 ] ? __( 'Disconnecting…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Disconnect store', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`;
		return html`<${ S.Dialog } title=${ sprintf( __( 'Disconnect %s?', 'svmpforge-product-sync-for-woocommerce' ), s.name ) } busy=${ busy[ 0 ] } onClose=${ props.onClose } footer=${ footer }>
			<p style="margin: 0">${ __( 'The store stops sending and receiving changes. Choose what happens to its products:', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			<label style="display: flex; gap: 8px; align-items: flex-start"><input type="radio" name="svmp-dc" checked=${ 'keep' === how[ 0 ] } onChange=${ function () {
				how[ 1 ]( 'keep' );
			} } style="margin-top: 3px" /><span><strong>${ __( 'Keep received products as normal products', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ __( '(recommended). They stay on the store, unlinked.', 'svmpforge-product-sync-for-woocommerce' ) }</span></label>
			<label style="display: flex; gap: 8px; align-items: flex-start"><input type="radio" name="svmp-dc" checked=${ 'draft' === how[ 0 ] } onChange=${ function () {
				how[ 1 ]( 'draft' );
			} } style="margin-top: 3px" /><span><strong>${ __( 'Set received products to Draft', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ __( 'on that store', 'svmpforge-product-sync-for-woocommerce' ) }</span></label>
			<div class="notice notice-error"><p>${ s.pending > 0
				? sprintf( __( 'Its %s pending changes are cancelled and recorded in the audit log. Copies of its products on other stores remain, but will no longer be updated.', 'svmpforge-product-sync-for-woocommerce' ), S.n( s.pending ) )
				: __( 'Copies of its products on other stores remain, but will no longer be updated. The disconnection is recorded in the audit log.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			<div class="field"><label for="svmp-dc-name">${ __( 'Type the store name to confirm', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-dc-name" type="text" autocomplete="off" placeholder=${ s.name } value=${ typed[ 0 ] } onInput=${ function ( e ) {
				typed[ 1 ]( e.target.value );
			} } onKeyDown=${ function ( e ) {
				if ( 'Enter' === e.key && ok && ! busy[ 0 ] ) {
					run();
				}
			} } /></div>
			${ err[ 0 ] ? html`<div class="notice notice-error"><p>${ err[ 0 ].message }</p></div>` : null }
		</${ S.Dialog }>`;
	}

	function Websites( props ) {
		var sub = props.route[ 1 ] || '';
		var caps = S.boot.caps;
		var view = useState( S.pref( 'websites.view', 'cards' ) );
		var connect = useState( 'connect' === sub || 'new' === sub ? { url: '' } : null );
		var tests = useState( {} );
		var flipping = useState( {} );
		var disc = useState( null );
		var flash = useState( null );
		var poll = S.usePoll(
			function () {
				return S.get( '/admin/websites' );
			},
			10000,
			[]
		);
		var data = poll.data;
		var sites = ( data && data.sites ) || [];

		function setIn( state, id, value ) {
			state[ 1 ]( function ( prev ) {
				var next = Object.assign( {}, prev );
				next[ id ] = value;
				return next;
			} );
		}
		function show( which ) {
			view[ 1 ]( which );
			S.setPref( 'websites.view', which );
		}
		function test( s ) {
			show( 'cards' );
			runTest(
				s.site_id,
				function ( result ) {
					setIn( tests, s.site_id, result );
				},
				poll.reload
			);
		}
		function flip( s ) {
			var on = 'paused' !== s.lane_state;
			setIn( flipping, s.site_id, true );
			S.post( '/admin/lanes/' + s.site_id + ( on ? '/pause' : '/resume' ), {} )
				.then( function () {
					flash[ 1 ]( { kind: on ? 'warning' : 'success', text: on ? sprintf( __( 'Sync paused for %s. Its changes wait in the queue; nothing is lost.', 'svmpforge-product-sync-for-woocommerce' ), s.name ) : sprintf( __( 'Sync resumed for %s. Waiting changes go out now.', 'svmpforge-product-sync-for-woocommerce' ), s.name ) } );
				} )
				.catch( function ( error ) {
					flash[ 1 ]( { kind: 'error', text: error.message } );
				} )
				.then( function () {
					setIn( flipping, s.site_id, false );
					poll.reload();
				} );
		}
		function openConnect( url ) {
			connect[ 1 ]( { url: url || '' } );
		}
		function closeConnect() {
			connect[ 1 ]( null );
			poll.reload();
			if ( 'connect' === sub || 'new' === sub ) {
				window.location.hash = '#/' + props.route[ 0 ];
			}
		}
		function disconnected( s, result ) {
			disc[ 1 ]( null );
			var text = sprintf( __( '%s is disconnected.', 'svmpforge-product-sync-for-woocommerce' ), s.name );
			if ( result.cancelled ) {
				text += ' ' + sprintf( __( '%s pending changes were cancelled.', 'svmpforge-product-sync-for-woocommerce' ), S.n( result.cancelled ) );
			}
			if ( result.unpublish ) {
				text +=
					' ' +
					( result.unpublish.ok
						? sprintf( __( '%s received products are being set to Draft there.', 'svmpforge-product-sync-for-woocommerce' ), S.n( result.unpublish.count ) )
						: __( 'The store could not be reached to set its received products to Draft; they stay as they are.', 'svmpforge-product-sync-for-woocommerce' ) );
			}
			flash[ 1 ]( { kind: 'success', text: text } );
			poll.reload();
		}

		var cards = 'list' !== view[ 0 ];
		return html`<div class="wrap">
			<div class="head">
				<div><h2 class="wp-heading-inline">${ __( 'Websites', 'svmpforge-product-sync-for-woocommerce' ) }</h2>${ caps.connect ? html`<button type="button" class="page-title-action" onClick=${ function () {
					openConnect( '' );
				} }>${ __( 'Connect website', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }<p class="desc">${ __( 'Each store connects once, to this hub. Adding a store never changes the other connections.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
				<div class="row"><ul class="subsubsub"><li><a href="#" class=${ cards ? 'current' : '' } aria-current=${ cards ? 'page' : undefined } onClick=${ function ( e ) {
					e.preventDefault();
					show( 'cards' );
				} }>${ __( 'Cards', 'svmpforge-product-sync-for-woocommerce' ) }</a></li><li><a href="#" class=${ cards ? '' : 'current' } aria-current=${ cards ? undefined : 'page' } onClick=${ function ( e ) {
					e.preventDefault();
					show( 'list' );
				} }>${ __( 'List', 'svmpforge-product-sync-for-woocommerce' ) }</a></li></ul></div>
			</div>
			${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : null }
			${ flash[ 0 ] ? html`<div class=${ 'notice notice-' + flash[ 0 ].kind } role="status"><p>${ flash[ 0 ].text } <a href="#" onClick=${ function ( e ) {
				e.preventDefault();
				flash[ 1 ]( null );
			} }>${ __( 'Dismiss', 'svmpforge-product-sync-for-woocommerce' ) }</a></p></div>` : null }
			${ ! data
				? html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
				: html`<${ Fragment }>
					<${ NetworkMap } hub=${ data.hub } sites=${ sites } onConnect=${ function () {
						openConnect( '' );
					} } />
					${ cards
						? html`<section class="grid g-3">
							${ sites.map( function ( s ) {
								return html`<${ SiteCard } key=${ s.site_id } site=${ s } test=${ tests[ 0 ][ s.site_id ] } flipping=${ !! flipping[ 0 ][ s.site_id ] } onTest=${ function () {
									test( s );
								} } onFlip=${ function () {
									flip( s );
								} } onReconnect=${ function () {
									openConnect( s.url );
								} } onDisconnect=${ function () {
									disc[ 1 ]( s );
								} } />`;
							} ) }
							${ caps.connect
								? html`<button type="button" onClick=${ function () {
										openConnect( '' );
								  } } class="card" style="border: 0; box-shadow: inset 0 0 0 1px #949494; background: #fff; display: flex; flex-direction: column; gap: 8px; align-items: center; justify-content: center; min-height: 280px; cursor: pointer; font: inherit; color: #1e1e1e; border-radius: 2px">
									<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2271b1" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"></path></svg>
									<strong>${ sites.length ? __( 'Connect another store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Connect your first store', 'svmpforge-product-sync-for-woocommerce' ) }</strong><span class="muted" style="max-width: 260px; text-align: center">${ __( 'Install Product Sync on the store, create a connection code there, then enter the store’s address and the code here.', 'svmpforge-product-sync-for-woocommerce' ) }</span>
								</button>`
								: null }
						</section>`
						: html`<div class="tbl-wrap"><table class="widefat">
							<thead><tr><th scope="col">${ __( 'Website', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Site ID', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Status', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Plugin', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Environment', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Heartbeat', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Primary', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Synced', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Success', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Last sync', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
							<tbody>${ sites.length
								? sites.map( function ( s ) {
										var st = stateOf( s );
										return html`<tr key=${ s.site_id }><td class="column-primary"><strong><a href="#" onClick=${ function ( e ) {
											e.preventDefault();
											show( 'cards' );
										} }>${ s.name }</a></strong><div class="muted mono">${ bare( s.url ) }</div><div class="row-actions">${ caps.operate
											? html`<span><a href="#" onClick=${ function ( e ) {
													e.preventDefault();
													test( s );
											  } }>${ __( 'Test', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>`
											: null }<span><a href=${ '#/queue/dest/' + s.site_id }>${ __( 'Logs', 'svmpforge-product-sync-for-woocommerce' ) }</a></span><span><a href=${ '#/settings/' + s.site_id }>${ __( 'Settings', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>${ caps.connect
											? html`<span class="delete"><a href="#" onClick=${ function ( e ) {
													e.preventDefault();
													disc[ 1 ]( s );
											  } }>${ __( 'Disconnect', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>`
											: null }</div></td><td class="mono">${ s.site_id }</td><td><span class=${ 'st ' + st.cls }>${ st.label }</span></td><td>${ s.plugin_version || '—' }${ s.outdated ? html` <span class="st pend">${ __( 'Update', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</td><td>${ envOf( s ) }</td><td>${ S.timeAgo( s.last_heartbeat_at ) }</td><td>${ S.n( s.primary ) }</td><td>${ S.n( s.copies ) }</td><td>${ S.n( s.pending ) }</td><td style=${ s.failed > 0 ? 'color: #b32d2e' : '' }>${ S.n( s.failed ) }</td><td>${ null === s.success ? '—' : s.success + '%' }</td><td>${ S.timeAgo( s.last_success_at ) }</td></tr>`;
								  } )
								: html`<tr><td colspan="12" class="muted">${ __( 'No stores connected yet.', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>` }</tbody>
						</table></div>` }
				</${ Fragment }>` }
			${ connect[ 0 ] && S.ConnectFlow
				? html`<${ S.ConnectFlow } modal=${ true } title=${ connect[ 0 ].url ? __( 'Reconnect a store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Connect a store', 'svmpforge-product-sync-for-woocommerce' ) } url=${ connect[ 0 ].url } onClose=${ closeConnect } onConnected=${ poll.reload } />`
				: null }
			${ disc[ 0 ]
				? html`<${ DisconnectDialog } site=${ disc[ 0 ] } onClose=${ function () {
						disc[ 1 ]( null );
				  } } onDone=${ function ( result ) {
						disconnected( disc[ 0 ], result );
				  } } />`
				: null }
		</div>`;
	}

	/* -------------------------------------------- connect with a code */

	function HubCode() {
		var url = useState( '' );
		var code = useState( '' );
		var readopt = useState( false );
		var busy = useState( false );
		var err = useState( null );
		var accepted = useState( null );
		S.useHeader( { crumbs: [ { label: __( 'Websites', 'svmpforge-product-sync-for-woocommerce' ), href: '#/websites' }, { label: __( 'Connect with a code', 'svmpforge-product-sync-for-woocommerce' ) } ] } );

		var watch = S.usePoll(
			function () {
				return accepted[ 0 ] ? S.get( '/admin/sites' ) : Promise.resolve( { sites: [] } );
			},
			3000,
			[ accepted[ 0 ] ? accepted[ 0 ].site_id : '' ]
		);
		var active = !! accepted[ 0 ] && ( ( watch.data && watch.data.sites ) || [] ).some( function ( s ) {
			return s.site_id === accepted[ 0 ].site_id && 'active' === s.status;
		} );

		function submit() {
			err[ 1 ]( null );
			busy[ 1 ]( true );
			S.post( '/admin/sites', { url: url[ 0 ].trim(), code: code[ 0 ].trim(), mode: readopt[ 0 ] ? 're_adopt' : 'new' } )
				.then( function ( result ) {
					busy[ 1 ]( false );
					code[ 1 ]( '' );
					accepted[ 1 ]( result );
				} )
				.catch( function ( error ) {
					busy[ 1 ]( false );
					err[ 1 ]( error );
				} );
		}

		return html`<div class="wrap">
			<div class="head"><div><h2 class="wp-heading-inline">${ __( 'Connect with a code', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ __( 'Paste a one-time connection code created on the store’s Product Sync screen.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			<section class="card" style="max-width: 720px">
				${ accepted[ 0 ]
					? html`<div class="card-b" style="display: flex; flex-direction: column; gap: 6px">
						<strong>${ sprintf( __( 'Connecting %s', 'svmpforge-product-sync-for-woocommerce' ), accepted[ 0 ].name || bare( accepted[ 0 ].url ) ) }</strong>
						<${ Row } k=${ __( 'Code accepted by the store', 'svmpforge-product-sync-for-woocommerce' ) } v=${ __( 'Done', 'svmpforge-product-sync-for-woocommerce' ) } cls="ok" />
						<${ Row } k=${ __( 'Store confirms the secure handshake', 'svmpforge-product-sync-for-woocommerce' ) } v=${ active ? __( 'Done', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Waiting…', 'svmpforge-product-sync-for-woocommerce' ) } cls=${ active ? 'ok' : 'proc' } />
						${ active ? html`<div class="notice notice-success"><p>${ __( 'Connected. Products can now sync with this store.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
					</div>
					<div class="card-f"><a class="components-button is-tertiary" href="#/websites">${ __( 'Back to websites', 'svmpforge-product-sync-for-woocommerce' ) }</a><span class="spacer"></span>${ active ? html`<a class="components-button is-primary" href="#/jobs/new">${ __( 'Set up the first sync', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }</div>`
					: html`<div class="card-b" style="display: flex; flex-direction: column; gap: 12px">
						<p style="margin: 0">${ __( 'On the store you want to connect: install and activate', 'svmpforge-product-sync-for-woocommerce' ) } <strong>Svmpforge Product Sync</strong>, ${ __( 'open', 'svmpforge-product-sync-for-woocommerce' ) } <strong>${ __( 'Product Sync → Website Connections', 'svmpforge-product-sync-for-woocommerce' ) }</strong>, ${ __( 'and create a one-time connection code.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
						<div class="field"><label for="svmp-cc-url">${ __( 'Store URL', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-cc-url" type="url" placeholder="https://your-store.com" value=${ url[ 0 ] } onInput=${ function ( e ) {
							url[ 1 ]( e.target.value );
						} } /><span class="help">${ __( 'The site address from Settings → General on that store. HTTPS is recommended.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
						<div class="field"><label for="svmp-cc-code">${ __( 'One-time connection code', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-cc-code" type="text" class="mono" autocomplete="off" spellcheck="false" value=${ code[ 0 ] } onInput=${ function ( e ) {
							code[ 1 ]( e.target.value );
						} } /><span class="help">${ __( 'Valid for 15 minutes and usable once. It is exchanged for a signing key, which is stored encrypted and never shown again. No WooCommerce REST API keys are needed.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
						<label style="display: flex; gap: 8px; align-items: center"><input type="checkbox" class="cb" checked=${ readopt[ 0 ] } onChange=${ function ( e ) {
							readopt[ 1 ]( e.target.checked );
						} } />${ __( 'This store was connected before: keep its site ID', 'svmpforge-product-sync-for-woocommerce' ) }</label>
						${ err[ 0 ] ? html`<div class="notice notice-error"><p>${ err[ 0 ].message }</p></div>` : null }
					</div>
					<div class="card-f"><a class="components-button is-tertiary" href="#/websites">${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</a><span class="spacer"></span><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] || ! url[ 0 ].trim() || ! code[ 0 ].trim() } onClick=${ submit }>${ busy[ 0 ] ? __( 'Connecting…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Connect', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>` }
			</section>
		</div>`;
	}

	function WebsitesRouter( props ) {
		return 'code' === props.route[ 1 ] ? html`<${ HubCode } />` : html`<${ Websites } route=${ props.route } />`;
	}

	/* ------------------------------------------------------------------ Health */

	var WINDOWS = [
		[ '15m', __( 'Last 15 minutes', 'svmpforge-product-sync-for-woocommerce' ), __( 'Latency, last 15 min', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ '1h', __( 'Last hour', 'svmpforge-product-sync-for-woocommerce' ), __( 'Latency, last hour', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ '24h', __( 'Last 24 hours', 'svmpforge-product-sync-for-woocommerce' ), __( 'Latency, last 24 h', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	function hintText( s, h ) {
		var l = s.load || {};
		var parts = [];
		if ( undefined !== l.q ) {
			parts.push( 'q=' + S.n( l.q ) );
		}
		if ( undefined !== l.t ) {
			parts.push( 't=' + S.n( l.t ) + ' ms' );
		}
		if ( undefined !== l.m ) {
			parts.push( 'm=' + l.m + '%' );
		}
		if ( parts.length ) {
			return parts.join( '; ' );
		}
		return 'offline' === h.key ? __( 'none (unreachable)', 'svmpforge-product-sync-for-woocommerce' ) : __( 'none yet', 'svmpforge-product-sync-for-woocommerce' );
	}

	function contactOf( s, h ) {
		if ( 'offline' === h.key ) {
			return sprintf( __( 'No contact for %s', 'svmpforge-product-sync-for-woocommerce' ), S.since( s.last_contact_at || s.last_heartbeat_at, true ) ) + ( s.probe ? ' · ' + ( s.probe.ok ? __( 'probe OK', 'svmpforge-product-sync-for-woocommerce' ) : __( 'probe failed', 'svmpforge-product-sync-for-woocommerce' ) ) : '' );
		}
		if ( 'recovering' === h.key && s.probe ) {
			return sprintf( __( 'Probe OK %s', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( s.probe.at ) );
		}
		return s.last_heartbeat_at ? sprintf( __( 'Heartbeat %s', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( s.last_heartbeat_at ) ) : __( 'No heartbeat yet', 'svmpforge-product-sync-for-woocommerce' );
	}

	function errorsOf( s ) {
		if ( ! s.requests ) {
			return { text: '—', bad: false };
		}
		var pct = ( 100 * s.errors ) / s.requests;
		var codes = ( s.codes || [] )
			.map( function ( c ) {
				return ( c.http || __( 'no answer', 'svmpforge-product-sync-for-woocommerce' ) ) + ( c.n > 1 ? ' ×' + c.n : '' );
			} )
			.join( ', ' );
		return { text: pct.toFixed( 1 ) + '%' + ( codes ? ' (' + codes + ')' : '' ), bad: pct >= 1 };
	}

	function capacityOf( s, h ) {
		var cap = capOf( s );
		if ( 'paused' === h.key || 'offline' === h.key ) {
			return { text: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ), w: 0, bar: LINE[ h.cls ] };
		}
		if ( 'auth' === h.key ) {
			return { text: __( 'Blocked', 'svmpforge-product-sync-for-woocommerce' ), w: 0, bar: LINE.dead };
		}
		return {
			text: sprintf( __( '%1$d · %2$d of %3$d · %4$d', 'svmpforge-product-sync-for-woocommerce' ), cap.b, cap.c, cap.mb, cap.mc ),
			w: Math.round( ( 100 * cap.b * cap.c ) / Math.max( 1, cap.mb * cap.mc ) ),
			bar: 'slowed' === h.key || 'recovering' === h.key || 'pending' === h.key ? '#dba617' : '#00a32a',
		};
	}

	function loadOf( s ) {
		var l = s.load || {};
		var parts = [];
		if ( l.m > 0 ) {
			parts.push( sprintf( __( 'memory %d%%', 'svmpforge-product-sync-for-woocommerce' ), l.m ) );
		}
		if ( undefined !== l.q ) {
			parts.push( sprintf( __( 'queue %s', 'svmpforge-product-sync-for-woocommerce' ), S.n( l.q ) ) );
		}
		return parts.join( ' · ' ) || '—';
	}

	function circuitOf( s, h ) {
		var c = s.circuit || {};
		var b = s.breaker || { failures: 5, probe_s: 120 };
		if ( 'auth' === h.key ) {
			return __( 'Held (permanent error)', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'open' === c.state || 'offline' === h.key ) {
			return sprintf( __( 'Open since %1$s · probe every %2$s', 'svmpforge-product-sync-for-woocommerce' ), S.hm( s.down_since || s.last_contact_at ), span( b.probe_s ) );
		}
		if ( 'half_open' === c.state ) {
			return __( 'Half-open: one test request at a time', 'svmpforge-product-sync-for-woocommerce' );
		}
		return c.failures > 0 ? sprintf( __( 'Closed (%1$d of %2$d failures)', 'svmpforge-product-sync-for-woocommerce' ), c.failures, b.failures ) : __( 'Closed', 'svmpforge-product-sync-for-woocommerce' );
	}

	function clockText( skew ) {
		if ( null === skew || undefined === skew ) {
			return '—';
		}
		return 0 === skew ? __( 'under 1 s', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%d s', 'svmpforge-product-sync-for-woocommerce' ), Math.abs( skew ) );
	}

	function todoOf( s, h ) {
		var waiting = s.backlog.live + s.backlog.bulk + s.backlog.reconcile;
		switch ( h.key ) {
			case 'slowed':
				return { cls: 'notice-warning', text: __( 'The hub has slowed down to protect this store. If it stays slow, raise its PHP memory_limit or set quiet hours for bulk jobs on the Performance screen. Speed recovers on its own after 5 healthy batches.', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'offline':
				return { cls: 'notice-error', text: sprintf( __( 'Nothing is lost. %s items are held and will be sent in order when the store responds. Check the store’s hosting or maintenance mode.', 'svmpforge-product-sync-for-woocommerce' ), S.n( waiting ) ) };
			case 'auth':
				return { cls: 'notice-error', text: __( 'Reconnect the store (Websites → Reconnect). Held items then replay automatically.', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'paused':
				return 'pause_all' === s.hold_reason
					? { cls: 'notice-info', text: sprintf( __( 'All deliveries are paused from the Sync queue. Resume them there; %s changes are waiting for this store.', 'svmpforge-product-sync-for-woocommerce' ), S.n( waiting ) ) }
					: { cls: 'notice-info', text: sprintf( __( 'Resume the store when maintenance is done. %s changes are waiting.', 'svmpforge-product-sync-for-woocommerce' ), S.n( waiting ) ) };
			case 'recovering':
				return { cls: 'notice-warning', text: __( 'The store answered again. The hub sends one request at a time until it is sure, then speeds up.', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'pending':
				return { cls: 'notice-info', text: __( 'The store has not confirmed the connection yet. Reconnect it from Websites if it stays like this.', 'svmpforge-product-sync-for-woocommerce' ) };
			default:
				return { cls: 'notice-success', text: s.backlog.bulk > 0 ? sprintf( __( 'Nothing. %s bulk items are going out at full speed, with a slot kept free for live changes.', 'svmpforge-product-sync-for-woocommerce' ), S.n( s.backlog.bulk ) ) : __( 'Nothing. The store is healthy.', 'svmpforge-product-sync-for-woocommerce' ) };
		}
	}

	function Spark( props ) {
		var slots = props.spark || [];
		return html`<div class="health" style="width: 120px" role="img" aria-label=${ sprintf( __( '%s latency trend', 'svmpforge-product-sync-for-woocommerce' ), props.name ) }>${ slots.map( function ( b, i ) {
			if ( ! b ) {
				return html`<span key=${ i } style="height: 8%; background: #f0f0f1"></span>`;
			}
			var h = Math.min( 100, Math.max( b.err ? 60 : 10, Math.round( Math.sqrt( b.ms / 10000 ) * 100 ) ) );
			return html`<span key=${ i } title=${ secs( b.ms ) } style=${ 'height: ' + h + '%; background: ' + ( b.err ? '#d63638' : b.ms > 5000 ? '#dba617' : '#72aee6' ) }></span>`;
		} ) }</div>`;
	}

	function Health() {
		var win = useState( S.pref( 'health.window', '15m' ) );
		var sel = useState( null );
		var test = useState( {} );
		var busy = useState( false );
		var poll = S.usePoll(
			function () {
				return S.get( '/admin/health?window=' + win[ 0 ] );
			},
			5000,
			[ win[ 0 ] ]
		);
		var data = poll.data;
		var sites = ( data && data.sites ) || [];
		var picked =
			sites.filter( function ( s ) {
				return s.site_id === sel[ 0 ];
			} )[ 0 ] ||
			sites.filter( function ( s ) {
				return 'ok' !== healthOf( s ).key;
			} )[ 0 ] ||
			sites[ 0 ] ||
			null;
		var w =
			WINDOWS.filter( function ( x ) {
				return x[ 0 ] === win[ 0 ];
			} )[ 0 ] || WINDOWS[ 0 ];

		function resume( s ) {
			busy[ 1 ]( true );
			S.post( '/admin/lanes/' + s.site_id + '/resume', {} )
				.catch( function ( error ) {
					window.alert( error.message );
				} )
				.then( function () {
					busy[ 1 ]( false );
					poll.reload();
				} );
		}

		var d = picked;
		var dh = d ? healthOf( d ) : null;
		var dcap = d ? capOf( d ) : null;
		var todo = d ? todoOf( d, dh ) : null;
		var t = d ? test[ 0 ][ d.site_id ] : null;

		return html`<div class="wrap">
			<div class="head"><div><h2 class="wp-heading-inline">${ __( 'Destination health', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ __( 'How each store is responding, how much it can take right now, and what is waiting for it.', 'svmpforge-product-sync-for-woocommerce' ) } ${ data ? html`<span class="live"><i></i>${ sprintf( __( 'Updated %s from the server', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( data.server_time ) ) }</span>` : null }</p></div>
				<div class="row"><select class="wp-input" aria-label=${ __( 'Time window', 'svmpforge-product-sync-for-woocommerce' ) } style="min-height: 36px" value=${ win[ 0 ] } onChange=${ function ( e ) {
					win[ 1 ]( e.target.value );
					S.setPref( 'health.window', e.target.value );
				} }>${ WINDOWS.map( function ( x ) {
					return html`<option key=${ x[ 0 ] } value=${ x[ 0 ] }>${ x[ 1 ] }</option>`;
				} ) }</select></div></div>
			${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : null }

			<div class="tbl-wrap">
				<table class="widefat">
					<thead><tr><th scope="col">${ __( 'Store', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Connection', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Response time p50 / p95', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Errors', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Capacity now', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Store load', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Backlog: live / bulk / reconcile', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Last success', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ w[ 2 ] }</th></tr></thead>
					<tbody>${ ! data
						? html`<tr><td colspan="9" class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>`
						: sites.length
						? sites.map( function ( s ) {
								var h = healthOf( s );
								var e = errorsOf( s );
								var cap = capacityOf( s, h );
								return html`<tr key=${ s.site_id } class=${ picked && picked.site_id === s.site_id ? 'sel' : '' }>
									<td class="column-primary"><strong><a href="#" onClick=${ function ( ev ) {
										ev.preventDefault();
										sel[ 1 ]( s.site_id );
									} }>${ nameOf( s ) }</a></strong><div class="muted">${ runnerLabel( s.runner_state ) }</div></td>
									<td><span class=${ 'st ' + h.cls }>${ h.label }</span><div class="muted" style="font-size: 12px; margin-top: 3px">${ contactOf( s, h ) }</div></td>
									<td>${ null === s.p50_ms ? '—' : secs( s.p50_ms ) + ' / ' + secs( s.p95_ms ) }</td><td style=${ 'color: ' + ( e.bad ? '#b32d2e' : '#1d2327' ) }>${ e.text }</td>
									<td>${ cap.text }<div class="prog" style="margin-top: 4px; width: 90px"><span style=${ 'width: ' + cap.w + '%; background: ' + cap.bar }></span></div></td>
									<td>${ loadOf( s ) }</td><td>${ S.n( s.backlog.live ) } / ${ S.n( s.backlog.bulk ) } / ${ S.n( s.backlog.reconcile ) }</td><td style="white-space: nowrap">${ S.timeAgo( s.last_success_at ) }</td>
									<td><${ Spark } spark=${ s.spark } name=${ s.name } /></td>
								</tr>`;
						  } )
						: html`<tr><td colspan="9" class="muted">${ __( 'No stores connected yet.', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/websites">${ __( 'Connect a store', 'svmpforge-product-sync-for-woocommerce' ) }</a></td></tr>` }</tbody>
				</table>
			</div>

			${ d
				? html`<section class="card">
					<div class="card-h"><div><h2>${ sprintf( __( '%s: details', 'svmpforge-product-sync-for-woocommerce' ), nameOf( d ) ) }</h2><p>${ __( 'Why the hub is sending at this speed', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><span class=${ 'st ' + dh.cls }>${ dh.label }</span></div>
					<div class="card-b grid g-2">
						<dl class="kv"><dt>${ __( 'Circuit', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ circuitOf( d, dh ) }</dd><dt>${ __( 'Batch · parallel', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ sprintf( __( '%1$d · %2$d (limits: %3$d · %4$d)', 'svmpforge-product-sync-for-woocommerce' ), dcap.b, dcap.c, dcap.mb, dcap.mc ) }</dd><dt>${ __( 'Latest speed change', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ changeText( d.change ) }</dd><dt>${ __( 'Load hints from the store', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ hintText( d, dh ) }</dd><dt>${ __( 'Background runner on the store', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ runnerLabel( d.runner_state ) }</dd><dt>${ __( 'Clock difference', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ clockText( d.clock_skew ) }</dd></dl>
						<div style="display: flex; flex-direction: column; gap: 10px"><div class=${ 'notice ' + todo.cls } style="margin: 0"><p><strong>${ __( 'What to do:', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ todo.text }</p></div>
							<div class="row">${ S.boot.caps.operate
								? html`<button type="button" class="components-button is-secondary is-small" disabled=${ t && t.running } onClick=${ function () {
										runTest(
											d.site_id,
											function ( result ) {
												test[ 1 ]( function ( prev ) {
													var next = Object.assign( {}, prev );
													next[ d.site_id ] = result;
													return next;
												} );
											},
											poll.reload
										);
								  } }>${ __( 'Run connection test', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
								: null }${ S.boot.caps.operate && 'paused' === dh.key && 'pause_all' !== d.hold_reason ? html`<button type="button" class="components-button is-primary is-small" disabled=${ busy[ 0 ] } onClick=${ function () {
								resume( d );
							} }>${ __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }${ 'auth' === dh.key ? html`<a class="components-button is-primary is-small" href="#/websites">${ __( 'Reconnect', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }<a class="components-button is-tertiary is-small" href="#/performance">${ __( 'Change limits', 'svmpforge-product-sync-for-woocommerce' ) }</a><a class="components-button is-tertiary is-small" href=${ '#/failures/dest/' + d.site_id }>${ __( 'View failures', 'svmpforge-product-sync-for-woocommerce' ) }</a></div>
							<${ TestBox } test=${ t } />
						</div>
					</div>
				</section>`
				: null }
		</div>`;
	}

	/* ------------------------------------------------------------------ Performance */

	var PRESET_LABEL = {
		shared: __( 'Shared hosting', 'svmpforge-product-sync-for-woocommerce' ),
		managed: __( 'Managed WordPress', 'svmpforge-product-sync-for-woocommerce' ),
		vps: __( 'VPS / dedicated', 'svmpforge-product-sync-for-woocommerce' ),
		custom: __( 'Custom', 'svmpforge-product-sync-for-woocommerce' ),
	};
	var DEFAULTS = {
		priorities: { reserve: '1', media: 'separate', reconcile: 'any' },
		hub_concurrency: 8,
		apply_batch_budget: { time_ms: 20000, memory_pct: 75 },
		intake_rate: 20,
		adaptive: true,
	};

	function presetLabel( id ) {
		return PRESET_LABEL[ id ] || S.label( id );
	}

	function presetText( p ) {
		var parallel =
			1 === p.concurrency
				? __( '1 request at a time', 'svmpforge-product-sync-for-woocommerce' )
				: p.max_concurrency > p.concurrency
				? sprintf( __( '%1$d parallel (up to %2$d)', 'svmpforge-product-sync-for-woocommerce' ), p.concurrency, p.max_concurrency )
				: sprintf( __( '%d parallel', 'svmpforge-product-sync-for-woocommerce' ), p.concurrency );
		return sprintf( __( 'Batch %1$d · %2$s · %3$d per minute', 'svmpforge-product-sync-for-woocommerce' ), p.batch, parallel, p.rpm );
	}

	/** Options of a select, adding the current value when it is not one of them (set from WP-CLI). */
	function options( list, current, label ) {
		var values = list.slice();
		if ( values.indexOf( current ) < 0 ) {
			values.push( current );
		}
		return values.map( function ( v ) {
			return html`<option key=${ String( v ) } value=${ String( v ) }>${ label( v ) }</option>`;
		} );
	}

	function perfState( s, adaptive ) {
		var h = healthOf( s );
		if ( 'ok' === h.key ) {
			return { cls: 'ok', label: __( 'Full speed', 'svmpforge-product-sync-for-woocommerce' ) };
		}
		if ( 'slowed' === h.key ) {
			return adaptive ? { cls: 'pend', label: sprintf( __( 'Slowed down (%s)', 'svmpforge-product-sync-for-woocommerce' ), changeWhy( s.change ) || __( 'waiting', 'svmpforge-product-sync-for-woocommerce' ) ) } : { cls: 'pend', label: __( 'Fixed limits (adaptive off)', 'svmpforge-product-sync-for-woocommerce' ) };
		}
		if ( 'offline' === h.key ) {
			return { cls: 'fail', label: __( 'Paused: offline', 'svmpforge-product-sync-for-woocommerce' ) };
		}
		return h;
	}

	function QuietDialog( props ) {
		var s = props.store;
		var rows = useState(
			( s.windows || [] ).length
				? s.windows.map( function ( x ) {
						return { from: x.from, to: x.to };
				  } )
				: [ { from: '', to: '' } ]
		);
		var busy = useState( false );
		var err = useState( null );
		function edit( i, key, value ) {
			rows[ 1 ](
				rows[ 0 ].map( function ( r, j ) {
					if ( j !== i ) {
						return r;
					}
					var next = Object.assign( {}, r );
					next[ key ] = value;
					return next;
				} )
			);
		}
		function save() {
			busy[ 1 ]( true );
			err[ 1 ]( null );
			var list = rows[ 0 ].filter( function ( r ) {
				return r.from && r.to;
			} );
			S.api( '/admin/lanes/' + s.site_id, { method: 'PATCH', data: { windows: list } } )
				.then( function () {
					props.onDone();
				} )
				.catch( function ( error ) {
					busy[ 1 ]( false );
					err[ 1 ]( error );
				} );
		}
		var footer = html`<${ Fragment }><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ props.onClose }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ save }>${ busy[ 0 ] ? __( 'Saving…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Save quiet hours', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`;
		return html`<${ S.Dialog } title=${ sprintf( __( 'Quiet hours for %s', 'svmpforge-product-sync-for-woocommerce' ), s.name ) } busy=${ busy[ 0 ] } onClose=${ props.onClose } footer=${ footer }>
			<p style="margin: 0">${ __( 'During these hours bulk jobs and repairs for this store wait (site time zone). Live product changes and images still go out.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			${ rows[ 0 ].map( function ( r, i ) {
				return html`<div key=${ i } class="row"><label class="sr" for=${ 'svmp-q-from-' + i }>${ __( 'From', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id=${ 'svmp-q-from-' + i } type="time" class="wp-input" style="min-height: 36px" value=${ r.from } onChange=${ function ( e ) {
					edit( i, 'from', e.target.value );
				} } /><span>–</span><label class="sr" for=${ 'svmp-q-to-' + i }>${ __( 'To', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id=${ 'svmp-q-to-' + i } type="time" class="wp-input" style="min-height: 36px" value=${ r.to } onChange=${ function ( e ) {
					edit( i, 'to', e.target.value );
				} } /><button type="button" class="components-button is-tertiary is-small" onClick=${ function () {
					rows[ 1 ](
						rows[ 0 ].filter( function ( x, j ) {
							return j !== i;
						} )
					);
				} }>${ __( 'Remove', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>`;
			} ) }
			${ rows[ 0 ].length < 3
				? html`<div><button type="button" class="components-button is-secondary is-small" onClick=${ function () {
						rows[ 1 ]( rows[ 0 ].concat( [ { from: '', to: '' } ] ) );
				  } }>${ __( 'Add a window', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>`
				: null }
			${ err[ 0 ] ? html`<div class="notice notice-error"><p>${ err[ 0 ].message }</p></div>` : null }
		</${ S.Dialog }>`;
	}

	function RunnerCard( props ) {
		var r = props.runner || {};
		var st = 'running' === r.state && 'worker' === r.kind
			? { cls: 'ok', label: __( 'Healthy', 'svmpforge-product-sync-for-woocommerce' ) }
			: 'running' === r.state && 'cron' === r.kind
			? { cls: 'pend', label: __( 'WP-Cron only', 'svmpforge-product-sync-for-woocommerce' ) }
			: 'running' === r.state
			? { cls: 'pend', label: __( 'Console only', 'svmpforge-product-sync-for-woocommerce' ) }
			: 'stopped' === r.state
			? { cls: 'fail', label: __( 'Stopped', 'svmpforge-product-sync-for-woocommerce' ) }
			: { cls: 'pend', label: __( 'Not seen yet', 'svmpforge-product-sync-for-woocommerce' ) };
		var kind;
		if ( 'worker' === r.kind && 'daemon' === r.mode ) {
			kind = html`<${ Fragment }><code>wp svmp worker</code> ${ __( 'under systemd (recommended for hubs)', 'svmpforge-product-sync-for-woocommerce' ) }</${ Fragment }>`;
		} else if ( 'worker' === r.kind ) {
			kind = html`<${ Fragment }><code>wp svmp worker</code> ${ __( 'from the server cron, every minute', 'svmpforge-product-sync-for-woocommerce' ) }</${ Fragment }>`;
		} else if ( 'cron' === r.kind ) {
			kind = __( 'WP-Cron with Action Scheduler: runs when the site gets visits', 'svmpforge-product-sync-for-woocommerce' );
		} else if ( 'console' === r.kind ) {
			kind = __( 'Only this admin screen while it is open (no background runner seen)', 'svmpforge-product-sync-for-woocommerce' );
		} else {
			kind = __( 'None seen yet', 'svmpforge-product-sync-for-woocommerce' );
		}
		var path = r.path || '/var/www/hub';
		var code = '[Service]\nExecStart=/usr/bin/wp svmp worker --max-runtime=300 \\\n  --memory-limit=256M --path=' + path + '\nRestart=always\n# Shared/managed hosting (cron loop mode):\n# * * * * * flock -n /tmp/svmp.lock wp svmp worker --max-runtime=55 --path=' + path;
		return html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Background runner on this hub', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Sync depends on a runner that works without anyone visiting the site', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><span class=${ 'st ' + st.cls }>${ st.label }</span></div>
			<div class="card-b grid g-2">
				<dl class="kv">
					<dt>${ __( 'Runner', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ kind }</dd>
					<dt>${ __( 'Last run', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ r.last_at ? S.timeAgo( r.last_at ) : '—' }</dd>
					<dt>WP-Cron</dt><dd>${ r.wp_cron_disabled
						? html`<${ Fragment }>${ __( 'Disabled', 'svmpforge-product-sync-for-woocommerce' ) } (<code>DISABLE_WP_CRON</code>). ${ __( 'A system cron must run', 'svmpforge-product-sync-for-woocommerce' ) } <code>wp cron event run --due-now</code> ${ __( 'every minute for other plugins.', 'svmpforge-product-sync-for-woocommerce' ) }</${ Fragment }>`
						: __( 'Enabled: runs when the site gets visits.', 'svmpforge-product-sync-for-woocommerce' ) }</dd>
					<dt>Action Scheduler</dt><dd>${ r.action_scheduler ? sprintf( __( '%1$s · batch %2$d · time limit %3$d s per request', 'svmpforge-product-sync-for-woocommerce' ), r.action_scheduler, r.as_batch, r.as_time_limit ) : __( 'Not loaded', 'svmpforge-product-sync-for-woocommerce' ) }</dd>
					<dt>${ __( 'Watchdog', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ sprintf( __( '%1$s · stalled jobs recovered today: %2$d', 'svmpforge-product-sync-for-woocommerce' ), 60 === r.watchdog_s ? __( 'Every minute', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( 'Every %s', 'svmpforge-product-sync-for-woocommerce' ), span( r.watchdog_s || 60 ) ), r.stalled_today || 0 ) }${ r.watchdog_at ? ' · ' + sprintf( __( 'last check %s', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( r.watchdog_at ) ) : '' }</dd>
				</dl>
				<div><div class="code">${ code }</div><p class="help">${ __( 'Shared hosting without a server cron still works, but only when the site gets traffic. Latency targets don’t apply then. See the installation guide.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			</div>
		</section>`;
	}

	function Performance() {
		var can = !! S.boot.caps.rules;
		var poll = S.usePoll(
			function () {
				return S.get( '/admin/performance' );
			},
			15000,
			[]
		);
		var draft = useState( {} );
		var stores = useState( {} );
		var busy = useState( false );
		var note = useState( null );
		var quiet = useState( null );
		var data = poll.data;
		if ( ! data ) {
			return html`<div class="wrap">${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>`;
		}

		var d = draft[ 0 ];
		function pick( key, value ) {
			draft[ 1 ]( function ( prev ) {
				var next = Object.assign( {}, prev );
				next[ key ] = value;
				return next;
			} );
			note[ 1 ]( null );
		}
		var prio = Object.assign( {}, data.priorities, d.priorities || {} );
		var budget = Object.assign( {}, data.apply_batch_budget, d.apply_batch_budget || {} );
		var adaptive = undefined !== d.adaptive ? d.adaptive : data.adaptive;
		var hubConc = undefined !== d.hub_concurrency ? d.hub_concurrency : data.hub_concurrency;
		var intake = undefined !== d.intake_rate ? d.intake_rate : data.intake.rate;
		var presets = {};
		( data.presets || [] ).forEach( function ( p ) {
			presets[ p.id ] = p;
		} );
		var dirty = Object.keys( d ).length > 0 || Object.keys( stores[ 0 ] ).length > 0;

		function setStore( s, patch ) {
			stores[ 1 ]( function ( prev ) {
				var next = Object.assign( {}, prev );
				var base = prev[ s.site_id ] || { preset: s.preset, max_batch: s.max_batch, max_concurrency: s.max_concurrency, rpm_limit: s.rpm_limit };
				next[ s.site_id ] = Object.assign( {}, base, patch );
				if ( next[ s.site_id ].preset === s.preset && 'custom' !== s.preset ) {
					delete next[ s.site_id ];
				}
				return next;
			} );
			note[ 1 ]( null );
		}

		function save() {
			busy[ 1 ]( true );
			note[ 1 ]( null );
			var calls = Object.keys( stores[ 0 ] ).map( function ( id ) {
				var x = stores[ 0 ][ id ];
				var body = 'custom' === x.preset ? { max_batch: Number( x.max_batch ), max_concurrency: Number( x.max_concurrency ), rpm_limit: Number( x.rpm_limit ) } : { preset: x.preset };
				return S.api( '/admin/lanes/' + id, { method: 'PATCH', data: body } );
			} );
			if ( Object.keys( d ).length ) {
				calls.push( S.api( '/admin/performance', { method: 'PATCH', data: d } ) );
			}
			Promise.all( calls )
				.then( function () {
					draft[ 1 ]( {} );
					stores[ 1 ]( {} );
					note[ 1 ]( { kind: 'success', text: __( 'Settings saved. The hub uses them from the next batch.', 'svmpforge-product-sync-for-woocommerce' ) } );
				} )
				.catch( function ( error ) {
					note[ 1 ]( { kind: 'error', text: error.message } );
				} )
				.then( function () {
					busy[ 1 ]( false );
					poll.reload();
				} );
		}

		function reset() {
			draft[ 1 ]( Object.assign( {}, DEFAULTS ) );
			note[ 1 ]( { kind: 'info', text: __( 'Default priorities, budgets and speed control restored on this screen. Save to apply them; each store keeps its own limits.', 'svmpforge-product-sync-for-woocommerce' ) } );
		}

		var reserveC = 3;
		var reserved = 'half' === prio.reserve ? Math.ceil( reserveC / 2 ) : Number( prio.reserve );
		var choices = Object.keys( data.intake.choices || {} )
			.map( Number )
			.sort( function ( a, b ) {
				return ( 20 === b ) - ( 20 === a ) || ( 0 === a ) - ( 0 === b ) || a - b;
			} );
		var rules = data.rules || {};
		var breaker = rules.breaker || { failures: 5, window_s: 600, probe_s: 120 };

		return html`<div class="wrap">
			<div class="head"><div><h2 class="wp-heading-inline">${ __( 'Performance controls', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ __( 'Protect every store from overload. The hub never sends more than these limits, and it slows down on its own when a store shows signs of strain.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : null }

			<${ RunnerCard } runner=${ data.runner } />

			<section class="card">
				<div class="card-h"><div><h2>${ __( 'Priorities', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Live product changes always come before bulk jobs', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
				<div class="card-b grid g-3">
					<div class="field"><label for="svmp-p-reserve">${ __( 'Reserved for live changes', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-p-reserve" disabled=${ ! can } value=${ prio.reserve } onChange=${ function ( e ) {
						pick( 'priorities', Object.assign( {}, prio, { reserve: e.target.value } ) );
					} }><option value="1">${ __( 'At least 1 parallel slot per store (default)', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="2">${ __( 'At least 2 slots per store', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="half">${ __( 'Half of the slots', 'svmpforge-product-sync-for-woocommerce' ) }</option></select><span class="help">${ sprintf( __( 'With %1$d slots, bulk jobs use at most %2$d; the rest always stays free for live changes.', 'svmpforge-product-sync-for-woocommerce' ), reserveC, Math.max( 1, reserveC - reserved ) ) }</span></div>
					<div class="field"><label for="svmp-p-media">${ __( 'Media', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-p-media" disabled=${ ! can } value=${ prio.media } onChange=${ function ( e ) {
						pick( 'priorities', Object.assign( {}, prio, { media: e.target.value } ) );
					} }><option value="separate">${ __( 'Separate phase, half of the bulk slots at most (default)', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="same">${ __( 'Same as fields', 'svmpforge-product-sync-for-woocommerce' ) }</option></select><span class="help">${ __( 'Images never hold up product fields.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
					<div class="field"><label for="svmp-p-rec">${ __( 'Reconciliation', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-p-rec" disabled=${ ! can } value=${ prio.reconcile } onChange=${ function ( e ) {
						pick( 'priorities', Object.assign( {}, prio, { reconcile: e.target.value } ) );
					} }><option value="quiet">${ __( 'Lowest priority, quiet hours only', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="any">${ __( 'Lowest priority, any time (default)', 'svmpforge-product-sync-for-woocommerce' ) }</option></select><span class="help">${ sprintf( __( 'Quiet hours of the network: %1$s–%2$s, site time.', 'svmpforge-product-sync-for-woocommerce' ), data.network_quiet.from, data.network_quiet.to ) }</span></div>
				</div>
			</section>

			<section class="card">
				<div class="card-h"><div><h2>${ __( 'Per-store limits', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Choose a preset that matches the hosting, or set your own limits. “Now” shows the speed the adaptive control is currently using.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><${ Toggle } on=${ adaptive } disabled=${ ! can } label=${ __( 'Adaptive speed control', 'svmpforge-product-sync-for-woocommerce' ) } text=${ __( 'Adaptive speed control', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function () {
					pick( 'adaptive', ! adaptive );
				} } /></div>
				<div class="card-b"><div class="tbl-wrap"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'Store', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Preset', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Batch size (max · now)', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Parallel requests (max · now)', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Requests / min', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Quiet hours (bulk paused)', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Status', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
					<tbody>${ ( data.stores || [] ).length
						? data.stores.map( function ( s ) {
								var x = stores[ 0 ][ s.site_id ];
								var preset = x ? x.preset : s.preset;
								var p = presets[ preset ];
								var custom = 'custom' === preset;
								var mb = custom ? ( x ? x.max_batch : s.max_batch ) : p ? p.max_batch : s.max_batch;
								var mc = custom ? ( x ? x.max_concurrency : s.max_concurrency ) : p ? p.max_concurrency : s.max_concurrency;
								var rpm = custom ? ( x ? x.rpm_limit : s.rpm_limit ) : p ? p.rpm : s.rpm_limit;
								var st = perfState( s, adaptive );
								var num = function ( key, value, min, max ) {
									return html`<input type="number" class="wp-input" style="width: 64px" min=${ min } max=${ max } value=${ value } aria-label=${ key } onChange=${ function ( e ) {
										var patch = {};
										patch[ key ] = Math.max( min, Math.min( max, parseInt( e.target.value, 10 ) || min ) );
										setStore( s, patch );
									} } />`;
								};
								var windows = ( s.windows || [] )
									.map( function ( w ) {
										return w.from + '–' + w.to;
									} )
									.join( ', ' );
								return html`<tr key=${ s.site_id }>
									<th scope="row"><strong>${ nameOf( s ) }</strong><div class="muted" style="font-weight: 400">${ bare( s.url ) }</div></th>
									<td><select class="wp-input" disabled=${ ! can } aria-label=${ sprintf( __( 'Preset for %s', 'svmpforge-product-sync-for-woocommerce' ), s.name ) } value=${ preset } onChange=${ function ( e ) {
										setStore( s, 'custom' === e.target.value ? { preset: 'custom', max_batch: mb, max_concurrency: mc, rpm_limit: rpm } : { preset: e.target.value } );
									} }>${ Object.keys( presets )
										.concat( [ 'custom' ] )
										.map( function ( id ) {
											return html`<option key=${ id } value=${ id }>${ presetLabel( id ) }</option>`;
										} ) }</select></td>
									<td>${ custom && can ? num( 'max_batch', mb, 5, 50 ) : mb } · <strong>${ s.batch_size }</strong></td>
									<td>${ custom && can ? num( 'max_concurrency', mc, 1, 8 ) : mc } · <strong>${ s.concurrency }</strong></td>
									<td>${ custom && can ? num( 'rpm_limit', rpm, 10, 1200 ) : rpm }</td>
									<td>${ can
										? html`<a href="#" onClick=${ function ( e ) {
												e.preventDefault();
												quiet[ 1 ]( s );
										  } }>${ windows || __( 'None', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
										: windows || __( 'None', 'svmpforge-product-sync-for-woocommerce' ) }</td>
									<td><span class=${ 'st ' + st.cls }>${ st.label }</span></td>
								</tr>`;
						  } )
						: html`<tr><td colspan="7" class="muted">${ __( 'No stores connected yet.', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>` }</tbody>
				</table></div>
				<div class="grid g-3" style="margin-top: 14px">${ ( data.presets || [] ).map( function ( p ) {
					return html`<div key=${ p.id } style="border: 1px solid #dcdcde; padding: 10px 12px"><strong>${ presetLabel( p.id ) }</strong><div class="help">${ presetText( p ) }</div></div>`;
				} ) }</div></div>
			</section>

			<section class="grid g-2">
				<div class="card">
					<div class="card-h"><div><h2>${ __( 'Adaptive speed control', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'How the hub reacts to each store', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>${ adaptive ? null : html`<span class="st paus">${ __( 'Off', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }</div>
					<div class="card-b"><ul style="margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 6px">
						<li><strong>${ __( 'Slows down at once', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ sprintf( __( '(halves batch size and parallel requests) on HTTP 429 or 503, a timeout, slow responses (p95 above %1$d s), or a store reporting memory above %2$d%%.', 'svmpforge-product-sync-for-woocommerce' ), Math.round( ( rules.p95_hard_ms || 10000 ) / 1000 ), rules.memory_hard_pct || MEMORY_HARD ) }</li>
						<li><strong>${ __( 'Speeds up gradually', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ sprintf( __( '(+5 items, then +1 request) after %d healthy batches in a row, never beyond the store’s limits above.', 'svmpforge-product-sync-for-woocommerce' ), rules.healthy_to_grow || 5 ) }</li>
						<li><strong>${ __( 'Pauses a store', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ sprintf( __( 'after %1$d failures in %2$s and checks it every %3$s. Other stores are not affected.', 'svmpforge-product-sync-for-woocommerce' ), breaker.failures, span( breaker.window_s ), span( breaker.probe_s ) ) }</li>
						<li>${ __( 'Honours', 'svmpforge-product-sync-for-woocommerce' ) } <code>Retry-After</code> ${ sprintf( __( 'from the store, up to %s.', 'svmpforge-product-sync-for-woocommerce' ), span( rules.retry_after_cap || 3600 ) ) }</li>
					</ul></div>
				</div>
				<div class="card">
					<div class="card-h"><div><h2>${ __( 'Safety budgets on each store', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Enforced by the plugin on the receiving store', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
					<div class="card-b grid g-2" style="gap: 12px">
						<div class="field"><label for="svmp-b-time">${ __( 'Time per request', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-b-time" disabled=${ ! can } value=${ String( budget.time_ms ) } onChange=${ function ( e ) {
							pick( 'apply_batch_budget', Object.assign( {}, budget, { time_ms: Number( e.target.value ) } ) );
						} }>${ options( [ 20000, 10000, 15000 ], budget.time_ms, function ( v ) {
							return 20000 === v ? __( '20 seconds (default)', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%d seconds', 'svmpforge-product-sync-for-woocommerce' ), Math.round( v / 1000 ) );
						} ) }</select><span class="help">${ __( 'The store stops early and returns what it finished. It never hits the PHP time limit.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
						<div class="field"><label for="svmp-b-mem">${ __( 'Memory per request', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-b-mem" disabled=${ ! can } value=${ String( budget.memory_pct ) } onChange=${ function ( e ) {
							pick( 'apply_batch_budget', Object.assign( {}, budget, { memory_pct: Number( e.target.value ) } ) );
						} }>${ options( [ 75, 60 ], budget.memory_pct, function ( v ) {
							return 75 === v ? __( 'Stop at 75% of memory_limit', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( 'Stop at %d%%', 'svmpforge-product-sync-for-woocommerce' ), v );
						} ) }</select></div>
						<div class="field"><label for="svmp-b-hub">${ __( 'Hub outbound requests (total)', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-b-hub" disabled=${ ! can } value=${ String( hubConc ) } onChange=${ function ( e ) {
							pick( 'hub_concurrency', Number( e.target.value ) );
						} }>${ options( [ 8, 4, 16 ], hubConc, function ( v ) {
							return 8 === v ? __( '8 at a time', 'svmpforge-product-sync-for-woocommerce' ) : String( v );
						} ) }</select></div>
						<div class="field"><label for="svmp-b-in">${ __( 'Incoming events per store', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-b-in" disabled=${ ! can } value=${ String( intake ) } onChange=${ function ( e ) {
							pick( 'intake_rate', Number( e.target.value ) );
						} }>${ choices.map( function ( rate ) {
							return html`<option key=${ rate } value=${ String( rate ) }>${ 0 === rate ? __( 'No limit', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%1$d per second, bursts of %2$d', 'svmpforge-product-sync-for-woocommerce' ), rate, data.intake.choices[ rate ] ) }</option>`;
						} ) }</select><span class="help">${ __( 'Above it the store waits and sends again; nothing is lost.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
					</div>
				</div>
			</section>
			${ note[ 0 ] ? html`<div class=${ 'notice notice-' + note[ 0 ].kind } role="status"><p>${ note[ 0 ].text }</p></div>` : null }
			${ can
				? html`<div class="row" style="justify-content: flex-end"><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ reset }>${ __( 'Reset to defaults', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] || ! dirty } onClick=${ save }>${ busy[ 0 ] ? __( 'Saving…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Save settings', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>`
				: html`<p class="help">${ __( 'You can view these settings. Changing them needs the permission to manage rules.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }
			${ quiet[ 0 ]
				? html`<${ QuietDialog } store=${ quiet[ 0 ] } onClose=${ function () {
						quiet[ 1 ]( null );
				  } } onDone=${ function () {
						quiet[ 1 ]( null );
						note[ 1 ]( { kind: 'success', text: __( 'Quiet hours saved.', 'svmpforge-product-sync-for-woocommerce' ) } );
						poll.reload();
				  } } />`
				: null }
		</div>`;
	}

	S.screens.websites = WebsitesRouter;
	S.screens.health = Health;
	S.screens.performance = Performance;
} )( window.svmp );
