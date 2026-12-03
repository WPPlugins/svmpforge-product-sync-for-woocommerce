/**
 * Hub Overview (design mockup Main.dc.html): network KPIs, synchronization activity, the live
 * activity feed, latency, volume, failures and website health, all from the Hub's own counters.
 *
 * @package Svmpforge\ProductSync
 */
( function ( S ) {
	'use strict';

	var html = S.html;
	var __ = S.__;
	var sprintf = S.sprintf;
	var useState = S.useState;
	var useEffect = S.useEffect;
	var useRef = S.useRef;

	var RANGES = [ '24h', '7d', '14d', '30d' ];
	var HOURS = { '24h': 24, '7d': 168, '14d': 336, '30d': 720 };

	function rangeName( key ) {
		return {
			'24h': __( 'Last 24 hours', 'svmpforge-product-sync-for-woocommerce' ),
			'7d': __( 'Last 7 days', 'svmpforge-product-sync-for-woocommerce' ),
			'14d': __( 'Last 14 days', 'svmpforge-product-sync-for-woocommerce' ),
			'30d': __( 'Last 30 days', 'svmpforge-product-sync-for-woocommerce' ),
		}[ key ];
	}

	function pct( part, whole ) {
		return whole > 0 ? ( ( 100 * part ) / whole ).toFixed( 1 ) + '%' : '—';
	}

	/* ---------------------------------------------------------------- outage notice */

	function troubled( sites ) {
		return ( sites || [] ).filter( function ( site ) {
			return 'offline' === site.status || 'open' === site.circuit_state || ( 'held' === site.lane_state && 'auth' === site.hold_reason );
		} );
	}

	function OutageNotice( props ) {
		var down = troubled( props.sites );
		if ( ! down.length ) {
			return null;
		}
		return html`<div class="notice notice-error" role="status">
			<div><p>
				<strong>${ sprintf( down.length > 1 ? __( 'Product Sync: %d websites need attention.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Product Sync: %d website needs attention.', 'svmpforge-product-sync-for-woocommerce' ), down.length ) }</strong>
				${ down.map( function ( site ) {
					var name = site.name || site.host;
					if ( 'auth' === site.hold_reason ) {
						return html`<span key=${ site.site_id }> <strong>${ name }</strong> ${ sprintf( __( 'rejects requests (%s).', 'svmpforge-product-sync-for-woocommerce' ), S.authReason( site ) ) }${ site.blocked ? ' ' + sprintf( __( 'Its %s blocked changes can be replayed after you reconnect it.', 'svmpforge-product-sync-for-woocommerce' ), S.n( site.blocked ) ) : '' }</span>`;
					}
					var since = site.down_since || site.last_contact_at || site.last_heartbeat_at;
					var http = site.last_http_status ? sprintf( __( ' (HTTP %d)', 'svmpforge-product-sync-for-woocommerce' ), site.last_http_status ) : '';
					return html`<span key=${ site.site_id }> <strong>${ name }</strong> ${ sprintf( __( 'has not responded for %1$s%2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.since( since ), http ) }${ site.pending ? ' ' + sprintf( __( '%s changes are held and will be delivered automatically when it is back.', 'svmpforge-product-sync-for-woocommerce' ), S.n( site.pending ) ) : '' }</span>`;
				} ) }
			</p></div>
			<div class="acts"><a class="button" href="#/websites">${ __( 'View websites', 'svmpforge-product-sync-for-woocommerce' ) }</a><a class="button" href="#/failures">${ __( 'View failures', 'svmpforge-product-sync-for-woocommerce' ) }</a></div>
		</div>`;
	}

	/** While nothing has been synced yet, the one thing to do next. */
	function NextStep( props ) {
		var k = props.kpis;
		if ( k.products_source > 0 || k.copies_total > 0 || k.jobs_active > 0 ) {
			return null;
		}
		var connect = 0 === k.sites_total;
		var can = connect ? S.boot.caps.connect : S.boot.caps.rules;
		return html`<div class="notice notice-info" role="status">
			<div><p><strong>${ connect ? __( 'Connect your first website.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Next step: sync your products.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ connect
				? __( 'Connect the other website, then copy products between them. Everything on this page fills in live from then on.', 'svmpforge-product-sync-for-woocommerce' )
				: __( 'Your websites are connected. Copy products from one to the other; from then on every change shows up here live.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			${ can ? html`<div class="acts"><a class="button button-primary" href=${ connect ? '#/connections/new' : '#/jobs/new' }>${ connect ? __( 'Connect website', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Sync products', 'svmpforge-product-sync-for-woocommerce' ) }</a></div>` : null }
		</div>`;
	}

	/* ---------------------------------------------------------------- header controls */

	function RangePicker( props ) {
		var open = useState( false );
		var ref = useRef( null );
		useEffect(
			function () {
				if ( ! open[ 0 ] ) {
					return undefined;
				}
				function away( event ) {
					if ( ref.current && ! ref.current.contains( event.target ) ) {
						open[ 1 ]( false );
					}
				}
				function key( event ) {
					if ( 'Escape' === event.key ) {
						open[ 1 ]( false );
					}
				}
				document.addEventListener( 'mousedown', away );
				document.addEventListener( 'keydown', key );
				return function () {
					document.removeEventListener( 'mousedown', away );
					document.removeEventListener( 'keydown', key );
				};
			},
			[ open[ 0 ] ]
		);
		var now = Date.now();
		return html`<span ref=${ ref } style="position: relative; display: inline-flex">
			<button type="button" class="components-button is-secondary" onClick=${ function () {
				open[ 1 ]( ! open[ 0 ] );
			} } aria-expanded=${ open[ 0 ] ? 'true' : 'false' } aria-haspopup="true">
				<span style="text-align: left; line-height: 1.2"><span style="display: block; font-size: 11px; color: #50575e">${ __( 'Date range', 'svmpforge-product-sync-for-woocommerce' ) }</span><b style="font-weight: 600; color: #1e1e1e">${ rangeName( props.value ) } (${ S.dateSpan( now - HOURS[ props.value ] * 3600000, now ) })</b></span>
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 9 6 6 6-6"></path></svg>
			</button>
			${ open[ 0 ]
				? html`<div class="card" role="menu" style="position: absolute; top: 44px; left: 0; z-index: 20; width: 260px; padding: 8px 0">
					${ RANGES.map( function ( key ) {
						return html`<button key=${ key } type="button" role="menuitemradio" aria-checked=${ key === props.value ? 'true' : 'false' } class="components-button" style="width: 100%; justify-content: space-between; height: 34px; padding: 0 16px" onClick=${ function () {
							open[ 1 ]( false );
							props.onChange( key );
						} }><span>${ rangeName( key ) }</span><span class="muted">${ key === props.value ? '✓' : '' }</span></button>`;
					} ) }
					<div style="border-top: 1px solid #f0f0f0; margin-top: 6px; padding: 8px 16px; font-size: 12px; color: #50575e">${ __( 'Compare to: previous period', 'svmpforge-product-sync-for-woocommerce' ) }</div>
				</div>`
				: null }
		</span>`;
	}

	/* ---------------------------------------------------------------- KPI strip */

	function Summary( props ) {
		var k = props.kpis;
		var delivered = props.delivered;
		var rate = null === k.success_rate || undefined === k.success_rate ? null : k.success_rate;
		var delta = null !== rate && null !== k.success_rate_prev && undefined !== k.success_rate_prev ? Math.round( ( rate - k.success_rate_prev ) * 10 ) / 10 : null;
		var held = k.held_top ? sprintf( __( '%1$s held for %2$s', 'svmpforge-product-sync-for-woocommerce' ), S.n( k.held_top.count ), k.held_top.name ) : __( 'Waiting to be sent', 'svmpforge-product-sync-for-woocommerce' );
		var next = k.next_retry_at ? sprintf( __( 'Next in %s', 'svmpforge-product-sync-for-woocommerce' ), S.until( k.next_retry_at ) ) : __( 'Nothing waiting', 'svmpforge-product-sync-for-woocommerce' );
		return html`<section class="summary" aria-label=${ __( 'Key metrics', 'svmpforge-product-sync-for-woocommerce' ) }>
			<a class="it" href="#/websites"><span class="lbl">${ __( 'Connected websites', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( k.sites_total ) }</span><span class="sub">${ sprintf( __( '%1$d online · %2$d offline · %3$d paused', 'svmpforge-product-sync-for-woocommerce' ), k.sites_online, k.sites_offline, k.sites_paused ) }</span></a>
			<a class="it" href="#/products"><span class="lbl"><span class="tag src">${ __( 'Source', 'svmpforge-product-sync-for-woocommerce' ) }</span>${ __( 'Primary products', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( k.products_source ) }</span><span class="sub"><span class=${ 'delta ' + ( k.products_source_new > 0 ? 'up' : '' ) }>${ ( k.products_source_new > 0 ? '+' : '' ) + S.n( k.products_source_new || 0 ) }</span> ${ __( 'in period', 'svmpforge-product-sync-for-woocommerce' ) }</span></a>
			<a class="it" href="#/products"><span class="lbl"><span class="tag cpy">${ __( 'Copy', 'svmpforge-product-sync-for-woocommerce' ) }</span>${ __( 'Synced copies', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( k.copies_total ) }</span><span class="sub">${ sprintf( __( '%1$s in sync (%2$s)', 'svmpforge-product-sync-for-woocommerce' ), S.n( k.copies_in_sync ), pct( k.copies_in_sync, k.copies_total ) ) }</span></a>
			<div class="it"><span class="lbl">${ __( 'Sync success rate', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ null === rate ? '—' : rate.toFixed( 1 ) + '%' }</span><span class="sub">${ null === delta ? null : html`<span class=${ 'delta ' + ( delta >= 0 ? 'up' : 'down' ) }>${ ( delta > 0 ? '+' : '' ) + delta.toFixed( 1 ) + ' ' + __( 'pts', 'svmpforge-product-sync-for-woocommerce' ) }</span> ` }${ sprintf( __( '%s changes delivered', 'svmpforge-product-sync-for-woocommerce' ), S.n( delivered ) ) }</span></div>
			<a class="it" href="#/queue/pending"><span class="lbl"><span class="st pend">${ __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( k.pending ) }</span><span class="sub">${ held }</span></a>
			<a class="it" href="#/queue/processing"><span class="lbl"><span class="st proc">${ __( 'Processing', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( k.processing ) }</span><span class="sub">${ __( 'Running now', 'svmpforge-product-sync-for-woocommerce' ) }</span></a>
			<a class=${ 'it' + ( k.failed > 0 ? ' bad' : '' ) } href="#/failures"><span class="lbl"><span class="st fail">${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( k.failed ) }</span><span class="sub">${ sprintf( __( '%1$s retrying · %2$s need an admin', 'svmpforge-product-sync-for-woocommerce' ), S.n( k.retry_scheduled ), S.n( k.needs_admin ) ) }</span></a>
			<a class="it" href="#/failures/temporary"><span class="lbl"><span class="st pend">${ __( 'Retry scheduled', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( k.retry_scheduled ) }</span><span class="sub">${ next }</span></a>
			<a class="it" href="#/products/conflicts"><span class="lbl"><span class="st conf">${ __( 'Conflicts', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( k.conflicts_open ) }</span><span class="sub">${ __( 'Waiting for review', 'svmpforge-product-sync-for-woocommerce' ) }</span></a>
			<a class="it" href="#/failures/needs-admin"><span class="lbl"><span class="st dead">${ __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( k.needs_admin ) }</span><span class="sub">${ __( 'Permanent errors · retries stopped', 'svmpforge-product-sync-for-woocommerce' ) }</span></a>
		</section>`;
	}

	/* ---------------------------------------------------------------- activity chart */

	function bucketLabel( t, daily ) {
		return daily ? S.dayLabel( t ) : S.hourLabel( t );
	}

	function ActivityCard( props ) {
		var hover = useState( -1 );
		var table = useState( false );
		var daily = 'h' !== props.range.slice( -1 ) || props.range !== '24h';
		var raw = ( props.series || [] ).map( function ( b ) {
			var re = Math.min( b.recovered || 0, b.succeeded );
			return { label: bucketLabel( b.t, daily ), ok: b.succeeded - re, re: re, fa: b.failed };
		} );
		var every = ! daily ? 3 : raw.length <= 7 ? 1 : raw.length <= 14 ? 2 : 5;
		var max = 0;
		raw.forEach( function ( d ) {
			max = Math.max( max, d.ok + d.re + d.fa );
		} );
		max = max > 0 ? max * 1.08 : 1;
		var h = hover[ 0 ];
		var hv = h >= 0 && h < raw.length ? raw[ h ] : null;
		var left = hv ? ( ( h + 0.5 ) / raw.length ) * 100 : 0;
		var empty = raw.every( function ( d ) {
			return 0 === d.ok + d.re + d.fa;
		} );
		var rate = function ( d ) {
			return pct( d.ok + d.re, d.ok + d.re + d.fa );
		};
		return html`<div class="card">
			<div class="card-h">
				<div><h2>${ __( 'Synchronization activity', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ sprintf( daily ? __( 'Changes delivered per day · %s', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Changes delivered per hour · %s', 'svmpforge-product-sync-for-woocommerce' ), props.siteLabel ) }</p></div>
				<div class="row"><div class="legend"><span><i class="sw" style="background: #00a32a"></i>${ __( 'Succeeded', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #dba617"></i>${ __( 'Succeeded after retry', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #d63638"></i>${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<button type="button" class="components-button is-small is-secondary" onClick=${ function () {
					table[ 1 ]( ! table[ 0 ] );
				} } aria-pressed=${ table[ 0 ] ? 'true' : 'false' }>${ table[ 0 ] ? __( 'Show chart', 'svmpforge-product-sync-for-woocommerce' ) : __( 'View as table', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
			</div>
			<div class="card-b">
				${ ! table[ 0 ]
					? html`<div class="chart" onMouseLeave=${ function () {
						hover[ 1 ]( -1 );
					} }>
						<div class="gridlines" style="bottom: 22px"><div></div><div></div><div></div><div></div></div>
						<div class="bars" style="height: 220px">
							${ raw.map( function ( d, i ) {
								return html`<div key=${ i } class="bar" onMouseEnter=${ function () {
									hover[ 1 ]( i );
								} } role="img" aria-label=${ sprintf( __( '%1$s: %2$s succeeded, %3$s after retry, %4$s failed', 'svmpforge-product-sync-for-woocommerce' ), d.label, S.n( d.ok ), S.n( d.re ), S.n( d.fa ) ) }>
									<span style=${ 'height: ' + ( ( d.ok / max ) * 100 ).toFixed( 2 ) + '%; background: #00a32a' }></span><span style=${ 'height: ' + ( ( d.re / max ) * 100 ).toFixed( 2 ) + '%; background: #dba617' }></span><span style=${ 'height: ' + ( ( d.fa / max ) * 100 ).toFixed( 2 ) + '%; background: #d63638' }></span>
								</div>`;
							} ) }
						</div>
						<div class="xax">${ raw.map( function ( d, i ) {
							return html`<span key=${ i }>${ i % every === 0 || ( daily && i === raw.length - 1 ) ? d.label : '' }</span>`;
						} ) }</div>
						${ empty ? html`<p class="muted" style="position: absolute; top: 90px; left: 0; right: 0; text-align: center; margin: 0">${ __( 'No changes delivered in this period yet. Every product change and each sync shows up here.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
						${ hv
							? html`<div class="tip" style=${ 'left: ' + left.toFixed( 2 ) + '%; top: 0px; transform: translateX(' + ( left > 70 ? -100 : left < 20 ? 0 : -50 ) + '%)' }>
								<div style="margin-bottom: 4px"><b>${ hv.label }</b></div>
								<div class="tip-r"><span>${ __( 'Succeeded', 'svmpforge-product-sync-for-woocommerce' ) }</span><b>${ S.n( hv.ok ) }</b></div><div class="tip-r"><span>${ __( 'After retry', 'svmpforge-product-sync-for-woocommerce' ) }</span><b>${ S.n( hv.re ) }</b></div><div class="tip-r"><span>${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</span><b>${ S.n( hv.fa ) }</b></div>
								<div class="tip-r" style="border-top: 1px solid #3c434a; margin-top: 4px; padding-top: 4px"><span>${ __( 'Success rate', 'svmpforge-product-sync-for-woocommerce' ) }</span><b>${ rate( hv ) }</b></div>
							</div>`
							: null }
					</div>`
					: html`<div class="tbl-wrap" style="max-height: 260px; overflow-y: auto">
						<table class="widefat"><thead><tr><th scope="col">${ __( 'Period', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Succeeded', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'After retry', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Success rate', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
						<tbody>${ raw.map( function ( d, i ) {
							return html`<tr key=${ i }><td>${ d.label }</td><td>${ S.n( d.ok ) }</td><td>${ S.n( d.re ) }</td><td>${ S.n( d.fa ) }</td><td>${ rate( d ) }</td></tr>`;
						} ) }</tbody></table>
					</div>` }
			</div>
		</div>`;
	}

	/* ---------------------------------------------------------------- live feed */

	/** How a feed item reads: the bold subject, the sentence, the pill and the route. */
	function describe( item ) {
		var hub = __( 'Hub', 'svmpforge-product-sync-for-woocommerce' );
		if ( 'site' === item.kind ) {
			var site = item.site_name;
			switch ( item.event ) {
				case 'offline':
					return { subject: site, text: __( 'missed its heartbeats · deliveries held', 'svmpforge-product-sync-for-woocommerce' ), cls: 'fail', status: __( 'Offline', 'svmpforge-product-sync-for-woocommerce' ), route: hub + ' ✕ ' + site };
				case 'failing':
					return { subject: site, text: sprintf( __( 'failed %d times in a row · sending paused until it answers', 'svmpforge-product-sync-for-woocommerce' ), item.failures || 0 ), cls: 'fail', status: __( 'Failing', 'svmpforge-product-sync-for-woocommerce' ), route: hub + ' ✕ ' + site };
				case 'auth':
					return { subject: site, text: sprintf( __( 'rejected a signed request (%s)', 'svmpforge-product-sync-for-woocommerce' ), S.authReason( { last_error_code: item.error_code } ) ), cls: 'dead', status: __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ), route: hub + ' → ' + site };
				default:
					return { subject: site, text: __( 'answers again · held changes resumed in order', 'svmpforge-product-sync-for-woocommerce' ), cls: 'ok', status: __( 'Reconnected', 'svmpforge-product-sync-for-woocommerce' ), route: hub + ' ↔ ' + site };
			}
		}
		var to = item.to_name || item.to;
		var route = ( item.from_name || hub ) + ' → ' + to;
		var subject = item.product || item.sku || item.gpid;
		var stock = 0 === String( item.type ).indexOf( 'stock.' );
		var removed = /\.(deleted|trashed)$/.test( item.type );
		var error = item.http ? sprintf( __( 'HTTP %d', 'svmpforge-product-sync-for-woocommerce' ), item.http ) : item.error_code || '';
		switch ( item.status ) {
			case 'succeeded':
				if ( item.attempts > 1 ) {
					return { subject: subject, text: sprintf( __( 'retry %d succeeded on %s', 'svmpforge-product-sync-for-woocommerce' ), item.attempts - 1, to ), cls: 'ok', status: __( 'Recovered', 'svmpforge-product-sync-for-woocommerce' ), route: route };
				}
				if ( item.media_total > 0 && 'media' === item.phase ) {
					return { subject: subject, text: sprintf( __( '%1$d images copied to %2$s', 'svmpforge-product-sync-for-woocommerce' ), item.media_done, to ), cls: 'ok', status: __( 'Media synced', 'svmpforge-product-sync-for-woocommerce' ), route: route };
				}
				if ( stock ) {
					return { subject: subject, text: sprintf( __( 'stock update applied on %s', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'ok', status: __( 'Applied', 'svmpforge-product-sync-for-woocommerce' ), route: route };
				}
				if ( removed ) {
					return { subject: subject, text: sprintf( __( 'removed on %s', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'ok', status: __( 'Applied', 'svmpforge-product-sync-for-woocommerce' ), route: route };
				}
				return { subject: subject, text: null === item.seconds ? sprintf( __( 'synced to %s', 'svmpforge-product-sync-for-woocommerce' ), to ) : item.seconds < 1 ? sprintf( __( 'synced to %s in under a second', 'svmpforge-product-sync-for-woocommerce' ), to ) : sprintf( __( 'synced to %1$s in %2$s', 'svmpforge-product-sync-for-woocommerce' ), to, S.seconds( item.seconds ) ), cls: 'ok', status: __( 'Synced', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'pending':
				return { subject: subject, text: sprintf( __( 'queued for %s', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'pend', status: __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'processing':
				return { subject: subject, text: sprintf( __( 'sending to %s', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'proc', status: __( 'Processing', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'retry_scheduled':
				return { subject: subject, text: sprintf( __( 'could not reach %1$s (%2$s) · retry %3$d of %4$d %5$s', 'svmpforge-product-sync-for-woocommerce' ), to, error || __( 'error', 'svmpforge-product-sync-for-woocommerce' ), item.attempts + 1, item.max_attempts, item.next_at ? sprintf( __( 'in %s', 'svmpforge-product-sync-for-woocommerce' ), S.until( item.next_at ) ) : __( 'soon', 'svmpforge-product-sync-for-woocommerce' ) ), cls: 'pend', status: __( 'Retry scheduled', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'held':
				return { subject: subject, text: sprintf( __( 'held until %s is back', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'pend', status: __( 'Held', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'needs_admin':
				return { subject: subject, text: sprintf( __( 'could not be applied on %1$s (%2$s)', 'svmpforge-product-sync-for-woocommerce' ), to, error || __( 'error', 'svmpforge-product-sync-for-woocommerce' ) ), cls: 'dead', status: __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'partial':
				return { subject: subject, text: sprintf( __( 'applied on %1$s · %2$d of %3$d images', 'svmpforge-product-sync-for-woocommerce' ), to, item.media_done, item.media_total ), cls: 'part', status: __( 'Partial', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'excluded':
				return { subject: subject, text: sprintf( __( 'not sent to %s (a rule excludes it)', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'excl', status: __( 'Excluded', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'skipped_stale':
				return { subject: subject, text: sprintf( __( 'skipped for %s: a newer change replaced it', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'excl', status: __( 'Skipped', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'conflict':
				return { subject: subject, text: __( 'edited on two websites at once', 'svmpforge-product-sync-for-woocommerce' ), cls: 'conf', status: __( 'Conflict', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'awaiting_approval':
				return { subject: subject, text: sprintf( __( 'deletion on %s waits for your approval', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'conf', status: __( 'Awaiting approval', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'paused':
				return { subject: subject, text: sprintf( __( 'paused for %s', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'paus', status: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			case 'cancelled':
				return { subject: subject, text: sprintf( __( 'cancelled for %s', 'svmpforge-product-sync-for-woocommerce' ), to ), cls: 'excl', status: __( 'Cancelled', 'svmpforge-product-sync-for-woocommerce' ), route: route };
			default:
				return { subject: subject, text: S.label( item.status ), cls: 'pend', status: S.label( item.status ), route: route };
		}
	}

	function FeedCard() {
		var paused = useState( false );
		var items = useState( null );
		var seen = useRef( null );
		useEffect(
			function () {
				if ( paused[ 0 ] ) {
					return undefined;
				}
				var cancelled = false;
				function load() {
					S.get( '/admin/dashboard/feed?limit=12' )
						.then( function ( data ) {
							if ( cancelled ) {
								return;
							}
							var first = null === seen.current;
							var known = seen.current || {};
							var next = {};
							items[ 1 ](
								( data.items || [] ).map( function ( item ) {
									var key = item.key + ':' + ( item.status || item.event );
									next[ key ] = true;
									return Object.assign( { anim: first || known[ key ] ? '' : 'new', uid: key }, item );
								} )
							);
							seen.current = next;
						} )
						.catch( function () {} );
				}
				load();
				var timer = window.setInterval( function () {
					if ( ! document.hidden ) {
						load();
					}
				}, 4000 );
				return function () {
					cancelled = true;
					window.clearInterval( timer );
				};
			},
			[ paused[ 0 ] ]
		);
		var list = items[ 0 ] || [];
		return html`<div class="card" style="display: flex; flex-direction: column">
			<div class="card-h">
				<div><h2>${ __( 'Activity', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Network events as they happen', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
				<div class="row">${ paused[ 0 ] ? html`<span class="st paus">${ __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : html`<span class="live"><i></i>${ __( 'Live', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }<button type="button" class="components-button is-small is-tertiary" onClick=${ function () {
					paused[ 1 ]( ! paused[ 0 ] );
				} }>${ paused[ 0 ] ? __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Pause', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
			</div>
			<div class="card-b" style="padding-top: 4px; padding-bottom: 4px; flex: 1">
				<div class="feed" aria-live="polite" style="max-height: 440px; overflow-y: auto">
					${ null === items[ 0 ]
						? html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
						: list.length
						? list.map( function ( item ) {
								var d = describe( item );
								return html`<div key=${ item.uid } class=${ 'fi ' + item.anim }>
									<div class="fi-t"><strong>${ d.subject }</strong> ${ d.text }</div>
									<span class="fi-time">${ S.clock( item.at ) }</span>
									<div class="fi-m"><span class=${ 'st ' + d.cls }>${ d.status }</span><span>${ d.route }</span><a href=${ 'site' === item.kind ? '#/websites' : item.gpid ? '#/queue/product/' + item.gpid : '#/queue' }>${ __( 'View log', 'svmpforge-product-sync-for-woocommerce' ) }</a></div>
								</div>`;
						  } )
						: html`<p class="muted">${ __( 'Every product change between your websites appears here within seconds, newest first.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }
				</div>
			</div>
			<div class="card-f"><a class="components-button is-secondary is-small" href="#/queue">${ __( 'Open sync queue', 'svmpforge-product-sync-for-woocommerce' ) }</a></div>
		</div>`;
	}

	/* ---------------------------------------------------------------- latency */

	function LatencyCard( props ) {
		var hover = useState( -1 );
		var daily = props.range !== '24h';
		var all = ( props.latency || [] ).map( function ( b ) {
			return { label: daily ? S.dayLabel( b.t ) : S.hourLabel( b.t ), p50: b.p50, p95: b.p95, n: b.n };
		} );
		var points = all.filter( function ( b ) {
			return b.n > 0;
		} );
		var top = 0;
		points.forEach( function ( b ) {
			top = Math.max( top, b.p95 );
		} );
		var lmax = Math.max( 1, Math.ceil( top * 1.1 ) );
		var x = function ( i ) {
			return ( all.length <= 1 ? 0 : ( i / ( all.length - 1 ) ) * 600 ).toFixed( 1 );
		};
		var line = function ( key ) {
			return all
				.map( function ( b, i ) {
					return b.n > 0 ? x( i ) + ',' + ( 170 - ( b[ key ] / lmax ) * 170 ).toFixed( 1 ) : null;
				} )
				.filter( Boolean )
				.join( ' ' );
		};
		var h = hover[ 0 ];
		var hv = h >= 0 && h < all.length && all[ h ].n > 0 ? all[ h ] : null;
		var left = hv ? ( all.length <= 1 ? 0 : ( h / ( all.length - 1 ) ) * 100 ) : 0;
		var last = points.length ? points[ points.length - 1 ] : null;
		return html`<div class="card">
			<div class="card-h"><div><h2>${ __( 'Sync latency', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Source save → acknowledged at destination (seconds)', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><div class="legend"><span><i class="sw" style="background: #2271b1"></i>${ __( 'Median (p50)', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #eb6834"></i>p95</span></div></div>
			<div class="card-b">
				<div class="chart" onMouseLeave=${ function () {
					hover[ 1 ]( -1 );
				} }>
					<div style="display: flex; gap: 8px">
						<div style="display: flex; flex-direction: column; justify-content: space-between; font-size: 11px; color: #50575e; height: 170px; text-align: right; width: 28px"><span>${ lmax }s</span><span>${ ( lmax / 2 ).toFixed( 1 ) }s</span><span>0s</span></div>
						<div style="position: relative; flex: 1; height: 170px; border-bottom: 1px solid #dcdcde">
							<div class="gridlines"><div></div><div></div><div></div></div>
							<svg viewBox="0 0 600 170" preserveAspectRatio="none" width="100%" height="170" role="img" aria-label=${ last ? sprintf( __( 'Sync latency line chart; latest median %1$s s, p95 %2$s s', 'svmpforge-product-sync-for-woocommerce' ), last.p50.toFixed( 1 ), last.p95.toFixed( 1 ) ) : __( 'Sync latency line chart; no deliveries in this period', 'svmpforge-product-sync-for-woocommerce' ) } style="display: block; position: absolute; inset: 0px">
								${ points.length > 1 ? html`<polyline points=${ line( 'p95' ) } fill="none" stroke="#eb6834" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round"></polyline>` : null }
								${ points.length > 1 ? html`<polyline points=${ line( 'p50' ) } fill="none" stroke="#2271b1" stroke-width="2" vector-effect="non-scaling-stroke" stroke-linejoin="round"></polyline>` : null }
								${ 1 === points.length
									? all.map( function ( b, i ) {
											return b.n > 0 ? html`<g key=${ i }><circle cx=${ x( i ) } cy=${ ( 170 - ( b.p95 / lmax ) * 170 ).toFixed( 1 ) } r="3" fill="#eb6834"></circle><circle cx=${ x( i ) } cy=${ ( 170 - ( b.p50 / lmax ) * 170 ).toFixed( 1 ) } r="3" fill="#2271b1"></circle></g>` : null;
									  } )
									: null }
							</svg>
							<div style="position: absolute; inset: 0px; display: flex">${ all.map( function ( b, i ) {
								return html`<div key=${ i } style="flex: 1" onMouseEnter=${ function () {
									hover[ 1 ]( i );
								} }></div>`;
							} ) }</div>
							${ ! points.length ? html`<p class="muted" style="position: absolute; top: 70px; left: 0; right: 0; text-align: center; margin: 0">${ __( 'No deliveries in this period yet.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
							${ hv
								? html`<div style=${ 'position: absolute; top: 0px; bottom: 0px; left: ' + left.toFixed( 2 ) + '%; width: 1px; background: #8c8f94; pointer-events: none' }></div>
									<div class="tip" style=${ 'left: ' + left.toFixed( 2 ) + '%; top: 4px; transform: translateX(' + ( left > 70 ? -100 : left < 20 ? 0 : -50 ) + '%)' }><div style="margin-bottom: 4px"><b>${ hv.label }</b></div><div class="tip-r"><span>p50</span><b>${ hv.p50.toFixed( 1 ) }s</b></div><div class="tip-r"><span>p95</span><b>${ hv.p95.toFixed( 1 ) }s</b></div></div>`
								: null }
						</div>
					</div>
					<div class="xax" style="padding-left: 36px"><span style="text-align: left">${ all.length ? all[ 0 ].label : '' }</span><span style="text-align: right">${ all.length ? all[ all.length - 1 ].label : '' }</span></div>
				</div>
				<p class="help" style="margin: 12px 0 0">${ __( 'Latency depends on the Action Scheduler runner. With a real server cron it stays in seconds. With WP-Cron only, it depends on site traffic.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			</div>
		</div>`;
	}

	/* ---------------------------------------------------------------- volume, failures, errors, retries */

	function VolumeCard( props ) {
		var rows = props.volume || [];
		var vmax = 1;
		rows.forEach( function ( v ) {
			vmax = Math.max( vmax, v.sent, v.received );
		} );
		return html`<div class="card">
			<div class="card-h"><div><h2>${ __( 'Volume by website', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ sprintf( __( 'Changes sent and received · %s', 'svmpforge-product-sync-for-woocommerce' ), rangeName( props.range ).toLowerCase() ) }</p></div><div class="legend"><span><i class="sw" style="background: #2271b1"></i>${ __( 'Sent (source)', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #1baf7a"></i>${ __( 'Received (copies)', 'svmpforge-product-sync-for-woocommerce' ) }</span></div></div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 10px">
				${ rows.length
					? rows.map( function ( v ) {
							return html`<div key=${ v.site_id } style="display: grid; grid-template-columns: minmax(120px, 150px) minmax(0, 1fr) 64px; gap: 10px; align-items: center; font-size: 12.5px">
								<span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap">${ v.name }</span>
								<div style="display: flex; flex-direction: column; gap: 3px" role="img" aria-label=${ sprintf( __( '%1$s: %2$s sent, %3$s received', 'svmpforge-product-sync-for-woocommerce' ), v.name, S.n( v.sent ), S.n( v.received ) ) }><div class="hbar-t" style="height: 8px"><span style=${ 'width: ' + ( ( v.sent / vmax ) * 100 ).toFixed( 1 ) + '%; background: #2271b1' }></span></div><div class="hbar-t" style="height: 8px"><span style=${ 'width: ' + ( ( v.received / vmax ) * 100 ).toFixed( 1 ) + '%; background: #1baf7a' }></span></div></div>
								<span class="hbar-v">${ S.n( v.sent + v.received ) }</span>
							</div>`;
					  } )
					: html`<p class="muted" style="margin: 0">${ __( 'No websites connected yet.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }
			</div>
		</div>`;
	}

	function Bars( props ) {
		var rows = props.rows || [];
		if ( ! rows.length ) {
			return html`<p class="muted" style="margin: 0">${ props.empty }</p>`;
		}
		var top = rows[ 0 ].count || 1;
		return rows.map( function ( r ) {
			return html`<div key=${ r.key } class="hbar"><span>${ r.name }</span><div class="hbar-t"><span style=${ 'width: ' + Math.round( ( r.count / top ) * 100 ) + '%; background: ' + props.color }></span></div><span class="hbar-v">${ S.n( r.count ) }</span></div>`;
		} );
	}

	function RetryCard( props ) {
		var r = props.retries || { retry1: 0, retry2: 0, retry3plus: 0, exhausted: 0, total: 0 };
		var share = function ( n ) {
			return r.total > 0 ? Math.round( ( 100 * n ) / r.total ) : 0;
		};
		var parts = [
			{ n: r.retry1, color: '#00a32a', label: __( 'Recovered on retry 1', 'svmpforge-product-sync-for-woocommerce' ) },
			{ n: r.retry2, color: '#1baf7a', label: __( 'Recovered on retry 2', 'svmpforge-product-sync-for-woocommerce' ) },
			{ n: r.retry3plus, color: '#dba617', label: __( 'Recovered on retry 3–8', 'svmpforge-product-sync-for-woocommerce' ) },
			{ n: r.exhausted, color: '#d63638', label: __( 'Retries exhausted → Needs admin', 'svmpforge-product-sync-for-woocommerce' ) },
		];
		return html`<div class="card"><div class="card-h"><div><h2>${ __( 'Retry outcomes', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Changes that needed at least one retry', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			<div class="card-b">
				<div style="display: flex; height: 16px; gap: 2px; margin: 4px 0 14px; background: #f0f0f1" role="img" aria-label=${ r.total > 0 ? parts.map( function ( p ) {
					return p.label + ': ' + share( p.n ) + '%';
				} ).join( ', ' ) : __( 'No retries in this period', 'svmpforge-product-sync-for-woocommerce' ) }>${ parts.map( function ( p, i ) {
					return share( p.n ) > 0 ? html`<span key=${ i } style=${ 'width: ' + share( p.n ) + '%; background: ' + p.color }></span>` : null;
				} ) }</div>
				<div style="display: grid; grid-template-columns: 1fr auto; gap: 7px 12px; font-size: 12.5px">${ parts.map( function ( p, i ) {
					return [ html`<span key=${ 'l' + i }><i class="sw" style=${ 'background: ' + p.color }></i> ${ p.label }</span>`, html`<b key=${ 'v' + i }>${ r.total > 0 ? share( p.n ) + '%' : '—' }</b>` ];
				} ) }</div>
				<p class="help" style="margin: 12px 0 0">${ r.total > 0 ? __( 'Permanent errors (validation, permissions, SKU conflicts) skip automatic retries.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'No change needed a retry in this period. Permanent errors (validation, permissions, SKU conflicts) skip automatic retries.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			</div></div>`;
	}

	/* ---------------------------------------------------------------- website health */

	function HealthBars( props ) {
		var buckets = props.buckets || [];
		var bad = buckets.filter( function ( b ) {
			return 'failing' === b.health;
		} ).length;
		var slow = buckets.filter( function ( b ) {
			return 'degraded' === b.health;
		} ).length;
		var aria = bad ? sprintf( __( 'Failures in %d of the last 24 hours', 'svmpforge-product-sync-for-woocommerce' ), bad ) : slow ? sprintf( __( 'Healthy, %d degraded hours', 'svmpforge-product-sync-for-woocommerce' ), slow ) : __( 'Healthy all 24 hours', 'svmpforge-product-sync-for-woocommerce' );
		return html`<div class="health" role="img" aria-label=${ aria }>${ buckets.map( function ( b ) {
			var color = 'failing' === b.health ? '#d63638' : 'degraded' === b.health ? '#dba617' : 'ok' === b.health ? '#00a32a' : '#c3c4c7';
			var height = 'degraded' === b.health ? 70 : 'quiet' === b.health ? 40 : 100;
			return html`<span key=${ b.t } title=${ S.hourLabel( b.t ) + ' · ' + sprintf( __( '%1$s delivered, %2$s failed', 'svmpforge-product-sync-for-woocommerce' ), S.n( b.succeeded ), S.n( b.failed ) ) } style=${ 'height: ' + height + '%; background: ' + color }></span>`;
		} ) }</div>`;
	}

	function HealthTable( props ) {
		var sites = props.sites || [];
		return html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Website health', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Heartbeat every 60 s · one bar per hour, last 24 hours', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><a class="components-button is-secondary is-small" href="#/websites">${ __( 'Manage websites', 'svmpforge-product-sync-for-woocommerce' ) }</a></div>
			<div class="tbl-wrap" style="border: 0; box-shadow: none">
				<table class="widefat">
					<thead><tr><th scope="col">${ __( 'Website', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Status', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Last heartbeat', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Success', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Last 24 hours', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
					<tbody>
						${ sites.length
							? sites.map( function ( s ) {
									var state = S.siteState( s );
									return html`<tr key=${ s.site_id }><td class="column-primary"><strong><a href=${ '#/websites/' + s.site_id }>${ s.name || s.host }</a></strong><div class="muted mono">${ s.host }</div></td><td><span class=${ 'st ' + state.cls }>${ state.label }</span></td><td>${ S.timeAgo( s.last_heartbeat_at ) }</td><td>${ S.n( s.pending ) }</td><td>${ S.n( s.failed ) }</td><td>${ pct( s.succeeded_24h, s.succeeded_24h + s.failed_24h ) }</td>
									<td style="min-width: 180px"><${ HealthBars } buckets=${ s.buckets_24h } /></td></tr>`;
							  } )
							: html`<tr><td colspan="7" class="muted">${ __( 'No websites connected yet.', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>` }
					</tbody>
				</table>
			</div>
		</section>`;
	}

	/* ---------------------------------------------------------------- CSV */

	function downloadCsv( data, range, siteLabel ) {
		var daily = range !== '24h';
		var rows = [ [ __( 'Period', 'svmpforge-product-sync-for-woocommerce' ), __( 'Succeeded', 'svmpforge-product-sync-for-woocommerce' ), __( 'Succeeded after retry', 'svmpforge-product-sync-for-woocommerce' ), __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ), __( 'Success rate', 'svmpforge-product-sync-for-woocommerce' ), __( 'Changes received', 'svmpforge-product-sync-for-woocommerce' ) ] ];
		( data.series || [] ).forEach( function ( b ) {
			var re = Math.min( b.recovered || 0, b.succeeded );
			rows.push( [ daily ? b.t : b.t.replace( 'T', ' ' ).replace( ':00:00Z', ':00 UTC' ), b.succeeded - re, re, b.failed, b.succeeded + b.failed > 0 ? ( ( 100 * b.succeeded ) / ( b.succeeded + b.failed ) ).toFixed( 1 ) + '%' : '', b.events ] );
		} );
		var text = [ [ __( 'Product Sync overview', 'svmpforge-product-sync-for-woocommerce' ), rangeName( range ), siteLabel ] ]
			.concat( [ [] ], rows )
			.map( function ( row ) {
				return row
					.map( function ( cell ) {
						var value = String( undefined === cell || null === cell ? '' : cell );
						return /[",\n]/.test( value ) ? '"' + value.replace( /"/g, '""' ) + '"' : value;
					} )
					.join( ',' );
			} )
			.join( '\n' );
		var blob = new window.Blob( [ '﻿' + text ], { type: 'text/csv;charset=utf-8' } );
		var link = document.createElement( 'a' );
		link.href = window.URL.createObjectURL( blob );
		link.download = 'product-sync-overview-' + range + '-' + new Date().toISOString().slice( 0, 10 ) + '.csv';
		document.body.appendChild( link );
		link.click();
		document.body.removeChild( link );
		window.setTimeout( function () {
			window.URL.revokeObjectURL( link.href );
		}, 1000 );
	}

	/* ---------------------------------------------------------------- screen */

	function Overview() {
		// The design's default is two weeks; the last choice is remembered in this browser.
		var range = useState( RANGES.indexOf( S.pref( 'overview.range', '14d' ) ) >= 0 ? S.pref( 'overview.range', '14d' ) : '14d' );
		var site = useState( 'all' );
		var poll = S.usePoll(
			function () {
				return S.get( '/admin/dashboard/metrics?range=' + range[ 0 ] + ( 'all' === site[ 0 ] ? '' : '&site=' + site[ 0 ] ) );
			},
			10000,
			[ range[ 0 ], site[ 0 ] ]
		);
		var data = poll.data;
		if ( ! data ) {
			return html`<div class="wrap">${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>`;
		}
		var k = data.kpis;
		var sites = data.by_site || [];
		var choices = ( data.volume || [] ).slice().sort( function ( a, b ) {
			return a.name.localeCompare( b.name );
		} );
		var siteLabel = 'all' === site[ 0 ]
			? __( 'All websites', 'svmpforge-product-sync-for-woocommerce' )
			: ( choices.filter( function ( c ) {
					return c.site_id === site[ 0 ];
			  } )[ 0 ] || { name: site[ 0 ] } ).name;
		var delivered = 0;
		( data.series || [] ).forEach( function ( b ) {
			delivered += b.succeeded + b.failed;
		} );
		var failing = ( data.failing || [] ).map( function ( f ) {
			return { key: f.site_id, name: f.name, count: f.count };
		} );
		var cats = ( data.errors || [] ).map( function ( e ) {
			return { key: e.category, name: e.label, count: e.count };
		} );
		return html`<div class="wrap">
			<${ OutageNotice } sites=${ sites } />
			<${ NextStep } kpis=${ k } />
			${ poll.error ? html`<div class="notice notice-warning"><p>${ sprintf( __( 'Could not refresh: %s Showing the last figures.', 'svmpforge-product-sync-for-woocommerce' ), poll.error.message ) }</p></div>` : null }

			<div class="head">
				<div><h2 class="wp-heading-inline">${ __( 'Overview', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ sprintf( 1 === k.sites_total ? __( '%1$d website in the network · times in the site time zone (%2$s)', 'svmpforge-product-sync-for-woocommerce' ) : __( '%1$d websites in the network · times in the site time zone (%2$s)', 'svmpforge-product-sync-for-woocommerce' ), k.sites_total, S.boot.tzName || 'UTC' ) }</p></div>
				<div class="row">
					<${ RangePicker } value=${ range[ 0 ] } onChange=${ function ( key ) {
						S.setPref( 'overview.range', key );
						range[ 1 ]( key );
					} } />
					<label class="sr" for="svmp-site-filter">${ __( 'Filter by website', 'svmpforge-product-sync-for-woocommerce' ) }</label>
					<select id="svmp-site-filter" class="wp-input" style="min-height: 40px; border-color: #949494; border-radius: 2px" value=${ site[ 0 ] } onChange=${ function ( event ) {
						site[ 1 ]( event.target.value );
					} }>
						<option value="all">${ __( 'All websites', 'svmpforge-product-sync-for-woocommerce' ) }</option>
						${ choices.map( function ( c ) {
							return html`<option key=${ c.site_id } value=${ c.site_id }>${ c.name }</option>`;
						} ) }
					</select>
					<button type="button" class="components-button is-tertiary" onClick=${ function () {
						downloadCsv( data, range[ 0 ], siteLabel );
					} }>${ __( 'Download CSV', 'svmpforge-product-sync-for-woocommerce' ) }</button>
				</div>
			</div>

			<${ Summary } kpis=${ k } delivered=${ delivered } />

			<section class="grid g-main">
				<${ ActivityCard } series=${ data.series } range=${ range[ 0 ] } siteLabel=${ siteLabel } />
				<${ FeedCard } />
			</section>

			<section class="grid g-2">
				<${ LatencyCard } latency=${ data.latency } range=${ range[ 0 ] } />
				<${ VolumeCard } volume=${ data.volume } range=${ range[ 0 ] } />
			</section>

			<section class="grid g-3">
				<div class="card"><div class="card-h"><div><h2>${ __( 'Most frequently failing', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Open failures by destination', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
					<div class="card-b"><${ Bars } rows=${ failing } color="#d63638" empty=${ __( 'Nothing is failing right now.', 'svmpforge-product-sync-for-woocommerce' ) } /></div>
					<div class="card-f"><a href="#/failures">${ __( 'Open failures', 'svmpforge-product-sync-for-woocommerce' ) }</a></div></div>
				<div class="card"><div class="card-h"><div><h2>${ __( 'Errors by category', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ rangeName( range[ 0 ] ) }</p></div></div>
					<div class="card-b"><${ Bars } rows=${ cats } color="#6250d6" empty=${ __( 'No errors in this period.', 'svmpforge-product-sync-for-woocommerce' ) } /></div></div>
				<${ RetryCard } retries=${ data.retries } />
			</section>

			<${ HealthTable } sites=${ sites } />
		</div>`;
	}

	if ( S.boot.isHub ) {
		S.screens[ '' ] = Overview;
	}
} )( window.svmp );
