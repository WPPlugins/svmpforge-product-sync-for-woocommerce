/**
 * Reconciliation (design mockup Reconcile.dc.html): what each store should have against what it
 * has, the findings, and repairs queued at the lowest priority.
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

	var KIND = {
		missing: { cls: 'fail', label: __( 'Missing on store', 'svmpforge-product-sync-for-woocommerce' ) },
		outdated: { cls: 'pend', label: __( 'Outdated', 'svmpforge-product-sync-for-woocommerce' ) },
		drift: { cls: 'mod', label: __( 'Changed outside sync', 'svmpforge-product-sync-for-woocommerce' ) },
		stock: { cls: 'fail', label: __( 'Stock mismatch', 'svmpforge-product-sync-for-woocommerce' ) },
		lookalike: { cls: 'excl', label: __( 'Unlinked lookalike', 'svmpforge-product-sync-for-woocommerce' ) },
	};

	var VIEWS = [
		[ 'all', __( 'All issues', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'missing', __( 'Missing', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'outdated', __( 'Outdated', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'drift', __( 'Changed outside sync', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'stock', __( 'Stock mismatch', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'lookalike', __( 'Unlinked lookalikes', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	var BULK = [
		[ 'send', __( 'Repair: send latest version', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'stock', __( 'Repair stock: set to network value', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'link', __( 'Link to existing product', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'accept', __( 'Accept store value (clear the drift flag)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'ignore', __( 'Ignore', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	function expectedOf( r ) {
		switch ( r.kind ) {
			case 'missing':
			case 'outdated':
				return sprintf( __( 'Version %d', 'svmpforge-product-sync-for-woocommerce' ), r.expected.version );
			case 'drift':
				return __( 'Values from the source', 'svmpforge-product-sync-for-woocommerce' );
			case 'stock':
				return S.n( r.expected.stock );
			case 'lookalike':
				return sprintf( __( 'Copy of %1$s #%2$d', 'svmpforge-product-sync-for-woocommerce' ), r.expected.source, r.expected.source_id );
		}
		return '';
	}

	function actualOf( r ) {
		switch ( r.kind ) {
			case 'missing':
				return r.actual.blocked ? __( 'Not found (the store rejects the Hub)', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Not found', 'svmpforge-product-sync-for-woocommerce' );
			case 'outdated':
				return sprintf( __( 'Version %d', 'svmpforge-product-sync-for-woocommerce' ), r.actual.version ) + ( r.actual.queued ? ' ' + ( 'held' === r.actual.queued ? __( '(update held)', 'svmpforge-product-sync-for-woocommerce' ) : __( '(update queued)', 'svmpforge-product-sync-for-woocommerce' ) ) : '' );
			case 'drift':
				return sprintf( __( 'Changed on the store: %s', 'svmpforge-product-sync-for-woocommerce' ), ( r.actual.fields || [] ).map( S.label ).join( ', ' ) || __( 'fields', 'svmpforge-product-sync-for-woocommerce' ) );
			case 'stock':
				return S.n( r.actual.stock );
			case 'lookalike':
				return r.actual.holder_id ? sprintf( __( 'Product #%d with the same SKU', 'svmpforge-product-sync-for-woocommerce' ), r.actual.holder_id ) : __( 'A product with the same SKU', 'svmpforge-product-sync-for-woocommerce' );
		}
		return '';
	}

	function fixOf( r ) {
		if ( 'none' === r.fix ) {
			return __( 'None needed: already queued', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'reconnect' === r.fix ) {
			return __( 'Reconnect store first', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'link' === r.fix ) {
			return __( 'Link to existing product', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'drift' === r.kind ) {
			return __( 'Send source value, or accept store value', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'stock' === r.kind ) {
			return __( 'Set stock to network value', 'svmpforge-product-sync-for-woocommerce' );
		}
		return 'lookalike' === r.kind ? __( 'Retry after linking or renaming the SKU', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Send latest version', 'svmpforge-product-sync-for-woocommerce' );
	}

	function checkedOf( s ) {
		var run = s.run;
		var when = run && run.finished_at ? S.when( run.finished_at ) : '';
		if ( 'auth' === s.skipped ) {
			return __( 'Skipped: the store rejects the Hub', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'offline' === s.skipped ) {
			return when ? sprintf( __( '%s (before outage)', 'svmpforge-product-sync-for-woocommerce' ), when ) : __( 'Skipped: offline', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( ! run ) {
			return __( 'Not checked yet', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'running' === run.state ) {
			return __( 'Checking now…', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'error' === run.state ) {
			return sprintf( __( '%s (stopped: store not readable)', 'svmpforge-product-sync-for-woocommerce' ), when );
		}
		return when + ( 'paused' === s.skipped ? ' · ' + __( 'paused', 'svmpforge-product-sync-for-woocommerce' ) : '' );
	}

	/** "Tomorrow 02:00" inside a sentence: "tomorrow 02:00" (dates keep their capitals). */
	function lower( when ) {
		return /^[A-Z][a-z]+ \d\d:\d\d$/.test( when ) ? when.charAt( 0 ).toLowerCase() + when.slice( 1 ) : when;
	}

	function lastRunText( data ) {
		var run = data.last_run;
		if ( ! run ) {
			return data.nightly_at ? sprintf( __( 'none yet (the nightly run starts %s)', 'svmpforge-product-sync-for-woocommerce' ), lower( S.when( data.nightly_at ) ) ) : __( 'none yet', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( run.running || ! run.finished_at ) {
			return sprintf( __( 'running now (started %s)', 'svmpforge-product-sync-for-woocommerce' ), S.when( run.started_at ) );
		}
		return S.when( run.started_at ) + '–' + S.hm( run.finished_at );
	}

	function RunDialog( props ) {
		var repair = useState( false );
		var busy = useState( false );
		var err = useState( null );
		var store = props.site ? props.stores.filter( function ( s ) {
			return s.site_id === props.site;
		} )[ 0 ] : null;
		var copies = store ? store.expected : Math.max.apply( null, [ 0 ].concat( props.stores.map( function ( s ) {
			return s.expected;
		} ) ) );
		var requests = Math.max( 1, Math.ceil( copies / 100 ) );
		function run() {
			busy[ 1 ]( true );
			err[ 1 ]( null );
			S.post( '/admin/reconcile/run', { site: props.site || '', repair: repair[ 0 ] } )
				.then( function ( result ) {
					props.onDone( result );
				} )
				.catch( function ( error ) {
					busy[ 1 ]( false );
					err[ 1 ]( error );
				} );
		}
		var footer = html`<${ Fragment }><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ props.onClose }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ run }>${ busy[ 0 ] ? __( 'Queueing…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Queue reconciliation', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`;
		return html`<${ S.Dialog } title=${ store ? sprintf( __( 'Run reconciliation for %s?', 'svmpforge-product-sync-for-woocommerce' ), store.name ) : __( 'Run reconciliation for all stores?', 'svmpforge-product-sync-for-woocommerce' ) } busy=${ busy[ 0 ] } onClose=${ props.onClose } footer=${ footer }>
			<p style="margin: 0">${ sprintf( __( 'The hub reads checksums from each store in pages of 100 products (about %d requests per store). Nothing is changed unless you choose repairs; repairs go out at the lowest priority, after live changes and bulk jobs.', 'svmpforge-product-sync-for-woocommerce' ), requests ) }</p>
			<label style="display: flex; gap: 8px; align-items: center"><input type="checkbox" class="cb" checked=${ repair[ 0 ] } onChange=${ function ( e ) {
				repair[ 1 ]( e.target.checked );
			} } />${ __( 'Repair outdated and missing copies automatically', 'svmpforge-product-sync-for-woocommerce' ) }</label>
			${ err[ 0 ] ? html`<div class="notice notice-error"><p>${ err[ 0 ].message }</p></div>` : null }
		</${ S.Dialog }>`;
	}

	function Reconciliation() {
		var operate = !! S.boot.caps.operate;
		var view = useState( 'all' );
		var site = useState( '' );
		var page = useState( 1 );
		var selected = useState( {} );
		var bulk = useState( '' );
		var confirm = useState( false );
		var note = useState( null );
		var busy = useState( false );

		var query = '/admin/reconcile?view=' + view[ 0 ] + '&site=' + encodeURIComponent( site[ 0 ] ) + '&page=' + page[ 0 ] + '&per_page=25';
		var poll = S.usePoll(
			function () {
				return S.get( query );
			},
			6000,
			[ query ]
		);
		var data = poll.data;
		var running = !! ( data && data.jobs && data.jobs.length );
		S.useDrive( running );

		function key( r ) {
			return r.kind + '|' + r.site_id + '|' + r.gid;
		}
		function act( action, rows ) {
			if ( ! rows.length ) {
				return;
			}
			busy[ 1 ]( true );
			note[ 1 ]( null );
			var work;
			if ( 'link' === action ) {
				work = Promise.all(
					rows.map( function ( r ) {
						return S.post( '/admin/failures/' + r.delivery_id + '/link', {} ).then(
							function () {
								return 1;
							},
							function () {
								return 0;
							}
						);
					} )
				).then( function ( results ) {
					var done = results.reduce( function ( a, b ) {
						return a + b;
					}, 0 );
					return { done: done, failed: results.length - done };
				} );
			} else {
				work = S.post( '/admin/reconcile/fix', {
					action: 'send' === action || 'stock' === action ? 'send' : 'ignore',
					items: rows.map( function ( r ) {
						return { kind: r.kind, gid: r.gid, site_id: r.site_id };
					} ),
				} );
			}
			work.then( function ( result ) {
				var text =
					'link' === action
						? sprintf( __( '%d linked.', 'svmpforge-product-sync-for-woocommerce' ), result.done )
						: 'send' === action || 'stock' === action
						? sprintf( __( '%d repairs queued at reconcile priority.', 'svmpforge-product-sync-for-woocommerce' ), result.done )
						: sprintf( __( '%d findings ignored.', 'svmpforge-product-sync-for-woocommerce' ), result.done );
				if ( result.failed ) {
					text += ' ' + sprintf( __( '%d could not be handled (already current, or the copy is gone).', 'svmpforge-product-sync-for-woocommerce' ), result.failed );
				}
				note[ 1 ]( { kind: result.failed && ! result.done ? 'warning' : 'success', text: text } );
				selected[ 1 ]( {} );
			} )
				.catch( function ( error ) {
					note[ 1 ]( { kind: 'error', text: error.message } );
				} )
				.then( function () {
					busy[ 1 ]( false );
					poll.reload();
				} );
		}

		if ( ! data ) {
			return html`<div class="wrap">${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>`;
		}
		var sum = data.summary;
		var items = data.items || [];
		var picked = items.filter( function ( r ) {
			return selected[ 0 ][ key( r ) ];
		} );
		var allOn = items.length > 0 && picked.length === items.length;

		function applyBulk() {
			var a = bulk[ 0 ];
			var rows = picked.filter( function ( r ) {
				if ( 'send' === a ) {
					return 'send' === r.fix && 'lookalike' !== r.kind;
				}
				if ( 'stock' === a ) {
					return 'stock' === r.kind && 'send' === r.fix;
				}
				if ( 'link' === a ) {
					return 'link' === r.fix;
				}
				if ( 'accept' === a ) {
					return 'drift' === r.kind;
				}
				return 'outdated' !== r.kind;
			} );
			if ( ! rows.length ) {
				note[ 1 ]( { kind: 'warning', text: __( 'None of the selected findings can take that action.', 'svmpforge-product-sync-for-woocommerce' ) } );
				return;
			}
			act( a, rows );
		}

		return html`<div class="wrap">
			<div class="head"><div><h2 class="wp-heading-inline">${ __( 'Reconciliation', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ __( 'Compares what each store should have with what it actually has, using lightweight checksums (version, field hash, stock).', 'svmpforge-product-sync-for-woocommerce' ) } ${ __( 'Last full run:', 'svmpforge-product-sync-for-woocommerce' ) } <strong>${ lastRunText( data ) }</strong>.${ data.last_run && data.nightly_at ? ' ' + sprintf( __( 'Next nightly run: %s.', 'svmpforge-product-sync-for-woocommerce' ), S.when( data.nightly_at ) ) : '' } ${ __( 'Runs at the lowest priority.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
				<div class="row"><select class="wp-input" aria-label=${ __( 'Scope', 'svmpforge-product-sync-for-woocommerce' ) } style="min-height: 36px" value=${ site[ 0 ] } onChange=${ function ( e ) {
					site[ 1 ]( e.target.value );
					page[ 1 ]( 1 );
					selected[ 1 ]( {} );
				} }><option value="">${ __( 'All stores', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ data.stores.map( function ( s ) {
					return html`<option key=${ s.site_id } value=${ s.site_id }>${ s.name }</option>`;
				} ) }</select>${ operate ? html`<button type="button" class="components-button is-primary" disabled=${ running } onClick=${ function () {
					confirm[ 1 ]( true );
				} }>${ running ? __( 'Reconciliation running…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Run reconciliation now', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }</div></div>

			${ poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : null }
			${ running
				? html`<div class="notice notice-info"><p>${ sprintf( __( 'Reconciliation is running in the background (%s).', 'svmpforge-product-sync-for-woocommerce' ), data.jobs.map( function ( j ) {
						return '#' + j.number;
				  } ).join( ', ' ) ) } <a href=${ '#/jobs/' + data.jobs[ 0 ].job_id }>${ __( 'View in Jobs', 'svmpforge-product-sync-for-woocommerce' ) }</a></p></div>`
				: null }
			${ note[ 0 ] ? html`<div class=${ 'notice notice-' + note[ 0 ].kind } role="status"><p>${ note[ 0 ].text }</p></div>` : null }

			<section class="summary" aria-label=${ __( 'Reconciliation summary', 'svmpforge-product-sync-for-woocommerce' ) }>
				<div class="it"><span class="lbl">${ __( 'Copies checked', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( sum.checked ) }</span><span class="sub">${ S.plural( sum.stores, __( 'across %s store', 'svmpforge-product-sync-for-woocommerce' ), __( 'across %s stores', 'svmpforge-product-sync-for-woocommerce' ) ) }</span></div>
				<div class="it"><span class="lbl"><span class="st ok">${ __( 'Match', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( sum.match ) }</span><span class="sub">${ null === sum.match_pct ? '—' : sum.match_pct + '%' }</span></div>
				<div class=${ 'it' + ( sum.missing ? ' bad' : '' ) }><span class="lbl"><span class="st fail">${ KIND.missing.label }</span></span><span class="val">${ S.n( sum.missing ) }</span><span class="sub">${ __( 'Expected but not found', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st pend">${ KIND.outdated.label }</span></span><span class="val">${ S.n( sum.outdated ) }</span><span class="sub">${ __( 'Store version behind source', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st mod">${ KIND.drift.label }</span></span><span class="val">${ S.n( sum.drift ) }</span><span class="sub">${ __( 'Field hash differs (drift)', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st fail">${ KIND.stock.label }</span></span><span class="val">${ S.n( sum.stock ) }</span><span class="sub">${ __( 'After all pending changes', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st excl">${ __( 'Unlinked lookalikes', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( sum.lookalike ) }</span><span class="sub">${ __( 'Same SKU, not linked', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
			</section>

			<section class="card">
				<div class="card-h"><div><h2>${ __( 'By store', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Expected = copies the Hub has linked on the store under the current rules', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
				<div class="card-b" style="padding: 0"><div class="tbl-wrap" style="border: 0; box-shadow: none"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'Store', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Expected', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Found & current', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Missing', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Outdated', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Drift', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Stock', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Checked', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
					<tbody>${ data.stores.length
						? data.stores.map( function ( s ) {
								return html`<tr key=${ s.site_id }><td><strong>${ s.name }</strong></td><td>${ S.n( s.expected ) }</td><td>${ S.n( s.current ) }</td><td>${ S.n( s.missing ) }</td><td>${ S.n( s.outdated ) }</td><td>${ S.n( s.drift ) }</td><td>${ S.n( s.stock ) }</td><td>${ checkedOf( s ) }</td></tr>`;
						  } )
						: html`<tr><td colspan="8" class="muted">${ __( 'No store has copies yet. Set up a sync first.', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>` }</tbody>
				</table></div></div>
			</section>

			<ul class="subsubsub">${ VIEWS.map( function ( v ) {
				return html`<li key=${ v[ 0 ] }><a href="#" class=${ view[ 0 ] === v[ 0 ] ? 'current' : '' } onClick=${ function ( e ) {
					e.preventDefault();
					view[ 1 ]( v[ 0 ] );
					page[ 1 ]( 1 );
					selected[ 1 ]( {} );
				} }>${ v[ 1 ] } <span class="count">(${ S.n( data.counts[ v[ 0 ] ] || 0 ) })</span></a></li>`;
			} ) }</ul>
			<div class="tablenav">
				${ operate
					? html`<${ Fragment }><select class="wp-input" aria-label=${ __( 'Bulk actions', 'svmpforge-product-sync-for-woocommerce' ) } value=${ bulk[ 0 ] } onChange=${ function ( e ) {
							bulk[ 1 ]( e.target.value );
					  } }><option value="">${ __( 'Bulk actions', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ BULK.map( function ( b ) {
							return html`<option key=${ b[ 0 ] } value=${ b[ 0 ] }>${ b[ 1 ] }</option>`;
					  } ) }</select><button type="button" class="button" disabled=${ ! bulk[ 0 ] || ! picked.length || busy[ 0 ] } onClick=${ applyBulk }>${ __( 'Apply', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`
					: null }
				<div class="tablenav-pages"><span>${ S.plural( data.total, __( '%s item', 'svmpforge-product-sync-for-woocommerce' ), __( '%s items', 'svmpforge-product-sync-for-woocommerce' ) ) }</span>${ data.pages > 1
					? html` <button type="button" class="button" disabled=${ data.page <= 1 } aria-label=${ __( 'Previous page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function () {
							page[ 1 ]( data.page - 1 );
					  } }>‹</button> <span>${ sprintf( __( '%1$d of %2$d', 'svmpforge-product-sync-for-woocommerce' ), data.page, data.pages ) }</span> <button type="button" class="button" disabled=${ data.page >= data.pages } aria-label=${ __( 'Next page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function () {
							page[ 1 ]( data.page + 1 );
					  } }>›</button>`
					: null }</div>
			</div>
			<div class="tbl-wrap"><table class="widefat">
				<thead><tr><td class="check-column">${ operate ? html`<input type="checkbox" class="cb" aria-label=${ __( 'Select all', 'svmpforge-product-sync-for-woocommerce' ) } checked=${ allOn } onChange=${ function () {
					var next = {};
					if ( ! allOn ) {
						items.forEach( function ( r ) {
							next[ key( r ) ] = true;
						} );
					}
					selected[ 1 ]( next );
				} } />` : null }</td><th scope="col">${ __( 'Product', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Store', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Issue', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Expected', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Actual', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Suggested fix', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
				<tbody>${ items.length
					? items.map( function ( r ) {
							var k = KIND[ r.kind ];
							var on = !! selected[ 0 ][ key( r ) ];
							var canFix = operate && ( 'send' === r.fix || 'link' === r.fix ) && ! busy[ 0 ];
							return html`<tr key=${ key( r ) }>
								<th scope="row" class="check-column">${ operate ? html`<input type="checkbox" class="cb" aria-label=${ sprintf( __( 'Select %s', 'svmpforge-product-sync-for-woocommerce' ), r.name || r.gid ) } checked=${ on } onChange=${ function () {
									var next = Object.assign( {}, selected[ 0 ] );
									if ( on ) {
										delete next[ key( r ) ];
									} else {
										next[ key( r ) ] = true;
									}
									selected[ 1 ]( next );
								} } />` : null }</th>
								<td class="column-primary"><strong><a href=${ '#/products/' + r.gid }>${ r.name || r.gid }</a></strong><div class="muted mono">${ r.sku || r.gid }</div><div class="row-actions">${ canFix
									? html`<span><a href="#" onClick=${ function ( e ) {
											e.preventDefault();
											act( 'link' === r.fix ? 'link' : 'send', [ r ] );
									  } }>${ fixOf( r ).split( ',' )[ 0 ] }</a></span>`
									: null }<span><a href=${ '#/products/' + r.gid }>${ __( 'Compare fields', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>${ operate && 'outdated' !== r.kind
									? html`<span><a href="#" onClick=${ function ( e ) {
											e.preventDefault();
											act( 'drift' === r.kind ? 'accept' : 'ignore', [ r ] );
									  } }>${ 'drift' === r.kind ? __( 'Accept store value', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Ignore', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>`
									: null }</div></td>
								<td>${ r.site_name }</td><td><span class=${ 'st ' + k.cls }>${ k.label }</span></td><td>${ expectedOf( r ) }</td><td>${ actualOf( r ) }</td><td>${ fixOf( r ) }</td>
							</tr>`;
					  } )
					: html`<tr><td colspan="7" class="muted">${ 'all' === view[ 0 ] ? __( 'No differences found. Every store matches what it should have.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Nothing in this view.', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>` }</tbody>
			</table></div>
			<p class="help">${ __( 'Repairs are queued at reconcile priority, after live changes and bulk jobs. Checks never change products. Outdated copies on an offline store are already queued and clear when it is back online.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			${ confirm[ 0 ]
				? html`<${ RunDialog } site=${ site[ 0 ] } stores=${ data.stores } onClose=${ function () {
						confirm[ 1 ]( false );
				  } } onDone=${ function ( result ) {
						confirm[ 1 ]( false );
						note[ 1 ]( { kind: 'success', text: ( result.repair ? __( 'Reconciliation with repairs queued at the lowest priority.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Reconciliation queued at the lowest priority. It only checks; choose repairs below when it finishes.', 'svmpforge-product-sync-for-woocommerce' ) ) + ( result.skipped && result.skipped.length ? ' ' + __( 'Some stores are already being checked.', 'svmpforge-product-sync-for-woocommerce' ) : '' ) } );
						poll.reload();
				  } } />`
				: null }
		</div>`;
	}

	S.screens.reconciliation = Reconciliation;
} )( window.svmp );
