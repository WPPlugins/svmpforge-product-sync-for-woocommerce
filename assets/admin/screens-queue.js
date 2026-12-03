/**
 * Sync queue and Failures (design mockups Monitor.dc.html and Failures.dc.html): every change per
 * destination website with its live status, and the open failures with what to do about them.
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
	var Fragment = S.Fragment;

	/* ================================================================ shared */

	var TYPE_LABELS = {
		simple: __( 'Simple', 'svmpforge-product-sync-for-woocommerce' ),
		variable: __( 'Variable', 'svmpforge-product-sync-for-woocommerce' ),
		grouped: __( 'Grouped', 'svmpforge-product-sync-for-woocommerce' ),
		external: __( 'External/Affiliate', 'svmpforge-product-sync-for-woocommerce' ),
		variation: __( 'Variation', 'svmpforge-product-sync-for-woocommerce' ),
	};

	var JOB_TYPES = {
		initial_sync: __( 'Initial sync', 'svmpforge-product-sync-for-woocommerce' ),
		resync: __( 'Resync', 'svmpforge-product-sync-for-woocommerce' ),
		reconcile: __( 'Reconciliation', 'svmpforge-product-sync-for-woocommerce' ),
		apply_rules: __( 'Apply rules', 'svmpforge-product-sync-for-woocommerce' ),
	};

	function shortId( id ) {
		id = String( id || '' );
		return id.length > 14 ? id.slice( 0, 10 ) + '…' + id.slice( -2 ) : id;
	}

	function shortCode( code ) {
		return String( code || '' ).replace( /^SVMP-/, '' );
	}

	/** An error message without the transport's prefix ("http_request_failed: cURL error 7: …"). */
	function cleanMessage( message ) {
		return String( message || '' ).replace( /^http_request_failed:\s*/, '' ).replace( /^cURL error \d+:\s*/, '' );
	}

	function secs( ms ) {
		return ( ( ms || 0 ) / 1000 ).toFixed( 1 ).replace( /\.0$/, '' ) + ' s';
	}

	function typeText( r ) {
		if ( r.is_variation ) {
			return TYPE_LABELS.variation;
		}
		var label = TYPE_LABELS[ r.product_type ] || S.label( r.product_type || '' ) || '-';
		return 'variable' === r.product_type && null !== r.variations && undefined !== r.variations ? label + ' (' + r.variations + ')' : label;
	}

	/** Status pill (class and label) of a change, from its status and its website's lane. */
	function statusOf( r ) {
		var lane = r.lane || {};
		var auth = 'held' === lane.state && 'auth' === lane.hold_reason;
		var refused = /E2003$/.test( ( r.error && r.error.code ) || '' ) ? __( 'Held · key revoked', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Held · connection refused', 'svmpforge-product-sync-for-woocommerce' );
		switch ( r.status ) {
			case 'processing':
				return { cls: 'proc', label: __( 'Processing', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'retry_scheduled':
				return 'held' === lane.state && ! auth ? { cls: 'pend', label: __( 'Held · website offline', 'svmpforge-product-sync-for-woocommerce' ) } : { cls: 'pend', label: __( 'Retry scheduled', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'needs_admin':
				return { cls: 'dead', label: __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'held':
				return auth || /E20\d\d$/.test( ( r.error && r.error.code ) || '' ) ? { cls: 'dead', label: refused } : { cls: 'pend', label: __( 'Held · website offline', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'pending':
				if ( 'paused' === lane.state ) {
					return { cls: 'paus', label: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ) };
				}
				if ( 'held' === lane.state ) {
					return auth ? { cls: 'dead', label: refused } : { cls: 'pend', label: __( 'Held · website offline', 'svmpforge-product-sync-for-woocommerce' ) };
				}
				return { cls: 'pend', label: __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'awaiting_approval':
				return { cls: 'pend', label: __( 'Awaiting approval', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'conflict':
				return { cls: 'conf', label: __( 'Conflict', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'paused':
				return { cls: 'paus', label: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'succeeded':
				return r.attempts > 1 ? { cls: 'ok', label: sprintf( __( 'Succeeded (retry %d)', 'svmpforge-product-sync-for-woocommerce' ), r.attempts - 1 ) } : { cls: 'ok', label: __( 'Succeeded', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'partial':
				return { cls: 'part', label: __( 'Partially applied', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'excluded':
				return { cls: 'excl', label: __( 'Excluded', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'cancelled':
				return { cls: 'excl', label: __( 'Cancelled', 'svmpforge-product-sync-for-woocommerce' ) };
			case 'skipped_stale':
				return { cls: 'excl', label: __( 'Superseded', 'svmpforge-product-sync-for-woocommerce' ) };
			default:
				return { cls: 'pend', label: S.label( r.status ) };
		}
	}

	/** When the change goes out next. */
	function nextOf( r ) {
		var lane = r.lane || {};
		switch ( r.status ) {
			case 'retry_scheduled':
				if ( 'held' === lane.state && 'auth' !== lane.hold_reason ) {
					return __( 'When online', 'svmpforge-product-sync-for-woocommerce' );
				}
				return r.next_attempt_at ? sprintf( __( 'in %s', 'svmpforge-product-sync-for-woocommerce' ), S.until( r.next_attempt_at ) ) + ( /E1004$/.test( ( r.error && r.error.code ) || '' ) ? ' ' + __( '(Retry-After)', 'svmpforge-product-sync-for-woocommerce' ) : '' ) : __( 'Soon', 'svmpforge-product-sync-for-woocommerce' );
			case 'needs_admin':
				return __( 'Not retried', 'svmpforge-product-sync-for-woocommerce' );
			case 'held':
				return 'auth' === lane.hold_reason ? __( 'When reconnected', 'svmpforge-product-sync-for-woocommerce' ) : __( 'When online', 'svmpforge-product-sync-for-woocommerce' );
			case 'pending':
				if ( 'paused' === lane.state ) {
					return __( 'On resume', 'svmpforge-product-sync-for-woocommerce' );
				}
				if ( 'held' === lane.state ) {
					return 'auth' === lane.hold_reason ? __( 'When reconnected', 'svmpforge-product-sync-for-woocommerce' ) : __( 'When online', 'svmpforge-product-sync-for-woocommerce' );
				}
				return r.position ? sprintf( __( 'Queued (position %s)', 'svmpforge-product-sync-for-woocommerce' ), S.n( r.position ) ) : __( 'Queued', 'svmpforge-product-sync-for-woocommerce' );
			case 'awaiting_approval':
				return __( 'Approve or reject', 'svmpforge-product-sync-for-woocommerce' );
			case 'conflict':
				return __( 'Held until resolved', 'svmpforge-product-sync-for-woocommerce' );
			case 'paused':
				return __( 'On resume', 'svmpforge-product-sync-for-woocommerce' );
			default:
				return '-';
		}
	}

	function attemptsOf( r ) {
		return [ 'conflict', 'excluded', 'awaiting_approval', 'cancelled', 'skipped_stale' ].indexOf( r.status ) >= 0 ? '-' : sprintf( __( '%1$d of %2$d', 'svmpforge-product-sync-for-woocommerce' ), r.attempts, r.max_attempts );
	}

	function lastOf( r ) {
		return ( S.isToday( r.updated_at ) ? S.clock( r.updated_at ) : S.when( r.updated_at ) ) + ( r.duration_ms ? ' · ' + secs( r.duration_ms ) : '' );
	}

	var FAILING = [ 'retry_scheduled', 'needs_admin', 'partial', 'held' ];

	function errorOf( r ) {
		var e = r.error;
		if ( 'excluded' === r.status ) {
			return ( e && e.message ) || __( 'Excluded by a rule', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'conflict' === r.status ) {
			return __( 'Edited on two websites at the same time', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'awaiting_approval' === r.status ) {
			return __( 'Deletion waits for approval', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( ! e || ! e.code ) {
			return '-';
		}
		if ( 'succeeded' === r.status ) {
			return sprintf( __( 'Recovered after %s', 'svmpforge-product-sync-for-woocommerce' ), shortCode( e.code ) );
		}
		return e.code + ( e.http >= 300 ? ' · HTTP ' + e.http : '' );
	}

	function listFields( fields ) {
		if ( fields.length <= 3 ) {
			return fields.join( ', ' );
		}
		return sprintf( __( '%1$s +%2$d more', 'svmpforge-product-sync-for-woocommerce' ), fields.slice( 0, 3 ).join( ', ' ), fields.length - 3 );
	}

	/** The line under the event code: which fields, how much stock, how many images. */
	function changeOf( r ) {
		var images = r.media_total ? ' · ' + S.plural( r.media_total, __( '%s image', 'svmpforge-product-sync-for-woocommerce' ), __( '%s images', 'svmpforge-product-sync-for-woocommerce' ) ) : '';
		if ( 'media' === r.phase ) {
			return sprintf( __( 'Images: %1$d of %2$d copied', 'svmpforge-product-sync-for-woocommerce' ), r.media_done, r.media_total );
		}
		if ( 'reset' === r.reason ) {
			return __( 'Reset to source: all synced fields', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'resync' === r.reason ) {
			return __( 'Resync: all synced fields', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( 'reconcile' === r.reason ) {
			return __( 'Repair after reconciliation', 'svmpforge-product-sync-for-woocommerce' );
		}
		if ( r.job && 'export' === r.origin ) {
			return sprintf( __( '%1$s #%2$d · all fields', 'svmpforge-product-sync-for-woocommerce' ), JOB_TYPES[ r.job.type ] || S.label( r.job.type ), r.job.number ) + images;
		}
		switch ( r.event_type ) {
			case 'stock.adjusted':
				return null === r.stock_delta ? __( 'Stock change', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( 'stock %s', 'svmpforge-product-sync-for-woocommerce' ), ( r.stock_delta > 0 ? '+' : '−' ) + Math.abs( r.stock_delta ) ) + ( r.order_id ? ' · ' + sprintf( __( 'order #%s', 'svmpforge-product-sync-for-woocommerce' ), r.order_id ) : '' );
			case 'stock.set':
				return null === r.stock_set ? __( 'Stock correction', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( 'stock set to %s', 'svmpforge-product-sync-for-woocommerce' ), S.n( r.stock_set ) );
			case 'product.trashed':
				return 'awaiting_approval' === r.status ? __( 'Deletion policy: ask for approval', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Moved to the trash', 'svmpforge-product-sync-for-woocommerce' );
			case 'product.restored':
				return __( 'Restored from the trash', 'svmpforge-product-sync-for-woocommerce' );
			case 'product.deleted':
			case 'variation.deleted':
				return __( 'Deleted permanently', 'svmpforge-product-sync-for-woocommerce' );
			case 'product.created':
			case 'variation.created':
				return __( 'All fields', 'svmpforge-product-sync-for-woocommerce' ) + images;
			default:
				return r.changed_fields.length ? listFields( r.changed_fields ) + images : __( 'Fields that changed', 'svmpforge-product-sync-for-woocommerce' ) + images;
		}
	}

	function localOf( r ) {
		if ( r.local_id ) {
			return '#' + r.local_id;
		}
		return 'processing' === r.status && /created$/.test( r.event_type ) ? __( 'creating…', 'svmpforge-product-sync-for-woocommerce' ) : '-';
	}

	/** The main row action: [label, kind, value] — kind is `post` (bulk action) or `href`. */
	function actionOf( r ) {
		switch ( r.status ) {
			case 'retry_scheduled':
			case 'held':
			case 'partial':
			case 'cancelled':
				return [ __( 'Retry now', 'svmpforge-product-sync-for-woocommerce' ), 'post', 'retry' ];
			case 'needs_admin':
				return [ __( 'Diagnose', 'svmpforge-product-sync-for-woocommerce' ), 'href', '#/failures/' + r.delivery_id ];
			case 'succeeded':
			case 'skipped_stale':
				return r.local_id ? [ __( 'Resync', 'svmpforge-product-sync-for-woocommerce' ), 'post', 'resync' ] : null;
			case 'conflict':
				return [ __( 'Resolve', 'svmpforge-product-sync-for-woocommerce' ), 'href', '#/products/' + r.product_gpid ];
			case 'paused':
				return [ __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ), 'post', 'resume' ];
			case 'excluded':
				return [ __( 'View rule', 'svmpforge-product-sync-for-woocommerce' ), 'href', '#/relationships' ];
			case 'awaiting_approval':
				return [ __( 'Approve', 'svmpforge-product-sync-for-woocommerce' ), 'post', 'approve' ];
			default:
				return null;
		}
	}

	var PAUSABLE = [ 'pending', 'retry_scheduled', 'held' ];
	var CANCELLABLE = [ 'pending', 'retry_scheduled', 'held', 'needs_admin', 'paused', 'conflict', 'awaiting_approval' ];

	/** What a bulk action did, as one sentence. */
	function bulkMessage( action, out ) {
		var verb = {
			retry: __( 'queued again', 'svmpforge-product-sync-for-woocommerce' ),
			resync: __( 'queued to resynchronize', 'svmpforge-product-sync-for-woocommerce' ),
			pause: __( 'paused', 'svmpforge-product-sync-for-woocommerce' ),
			resume: __( 'resumed', 'svmpforge-product-sync-for-woocommerce' ),
			cancel: __( 'cancelled', 'svmpforge-product-sync-for-woocommerce' ),
			approve: __( 'approved', 'svmpforge-product-sync-for-woocommerce' ),
		}[ action ];
		var text =
			'reconcile' === action
				? sprintf( __( '%1$s checked on the destination websites; %2$s repairs queued.', 'svmpforge-product-sync-for-woocommerce' ), S.n( out.report ? out.report.checked : out.done ), S.n( out.report ? out.report.queued : 0 ) )
				: sprintf( 1 === out.done ? __( '%1$s change %2$s.', 'svmpforge-product-sync-for-woocommerce' ) : __( '%1$s changes %2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.n( out.done ), verb );
		if ( out.skipped ) {
			text += ' ' + sprintf( 1 === out.skipped ? __( '%s was skipped:', 'svmpforge-product-sync-for-woocommerce' ) : __( '%s were skipped:', 'svmpforge-product-sync-for-woocommerce' ), S.n( out.skipped ) ) + ' ' + out.reasons.join( ' ' );
		}
		return { kind: out.done ? ( out.skipped ? 'warning' : 'success' ) : 'warning', text: text };
	}

	/** One change's attempt history as list items (mockup Failures.dc.html). */
	function historyItems( d ) {
		var out = [];
		if ( 'retry_scheduled' === d.status && d.next_attempt_at ) {
			out.push( { t: sprintf( __( 'Attempt %d scheduled', 'svmpforge-product-sync-for-woocommerce' ), d.attempts + 1 ), s: sprintf( __( 'in %s ± 20%%', 'svmpforge-product-sync-for-woocommerce' ), S.until( d.next_attempt_at ) ), at: S.clock( d.next_attempt_at ), c: '#dba617' } );
		}
		if ( 'needs_admin' === d.status && d.advice && d.advice.fix ) {
			out.push( { t: __( 'Not retried', 'svmpforge-product-sync-for-woocommerce' ), s: __( 'a retry would fail the same way', 'svmpforge-product-sync-for-woocommerce' ), at: S.clock( d.updated_at ), c: '#a7aaad' } );
		}
		if ( 'succeeded' === d.status && d.completed_at ) {
			out.push( { t: __( 'Applied', 'svmpforge-product-sync-for-woocommerce' ), s: d.local_id ? sprintf( __( 'product #%s on the destination', 'svmpforge-product-sync-for-woocommerce' ), d.local_id ) : '', at: S.clock( d.completed_at ), c: '#00a32a' } );
		}
		( d.history || [] ).forEach( function ( h ) {
			var t = {
				ok: __( 'Attempt %d sent', 'svmpforge-product-sync-for-woocommerce' ),
				failed: __( 'Attempt %d failed', 'svmpforge-product-sync-for-woocommerce' ),
				partial: __( 'Attempt %d partial', 'svmpforge-product-sync-for-woocommerce' ),
				rate: __( 'Attempt %d rate limited', 'svmpforge-product-sync-for-woocommerce' ),
				not_sent: __( 'Attempt %d not sent', 'svmpforge-product-sync-for-woocommerce' ),
			}[ h.outcome ];
			var s;
			if ( 'ok' === h.outcome ) {
				s = h.http + ' ' + sprintf( __( 'after %s', 'svmpforge-product-sync-for-woocommerce' ), secs( h.ms ) );
			} else if ( h.http >= 300 ) {
				s = h.http + ' ' + sprintf( __( 'after %s', 'svmpforge-product-sync-for-woocommerce' ), secs( h.ms ) );
			} else {
				s = ( h.code ? shortCode( h.code ) + ': ' : '' ) + cleanMessage( h.message ).slice( 0, 110 );
			}
			out.push( { t: sprintf( t || __( 'Attempt %d', 'svmpforge-product-sync-for-woocommerce' ), h.n ), s: s, at: S.clock( h.at ), c: 'ok' === h.outcome ? '#00a32a' : 'failed' === h.outcome || 'not_sent' === h.outcome ? '#d63638' : '#dba617' } );
		} );
		if ( d.created_at ) {
			out.push( { t: __( 'Queued', 'svmpforge-product-sync-for-woocommerce' ), s: d.job ? sprintf( '%1$s #%2$d', JOB_TYPES[ d.job.type ] || S.label( d.job.type ), d.job.number ) : __( 'live change', 'svmpforge-product-sync-for-woocommerce' ), at: S.clock( d.created_at ), c: '#a7aaad' } );
		}
		return out;
	}

	function History( props ) {
		var items = historyItems( props.d );
		return html`<ol style="list-style: none; margin: 0; padding: 0">${ items.map( function ( h, i ) {
			return html`<li key=${ i } style="display: grid; grid-template-columns: 14px minmax(0, 1fr) auto; gap: 10px; padding: 5px 0; font-size: 12.5px; border-bottom: 1px solid #f0f0f1"><span style=${ 'width: 10px; height: 10px; border-radius: 50%; background: ' + h.c + '; margin-top: 4px' }></span><span><strong>${ h.t }</strong> <span class="muted">${ h.s }</span></span><span class="muted mono">${ h.at }</span></li>`;
		} ) }</ol>`;
	}

	/* ================================================================ Queue */

	var TABS = [
		[ 'all', __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'pend', __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'proc', __( 'Processing', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'ok', __( 'Succeeded (24 h)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'fail', __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'conf', __( 'Conflicts', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'paus', __( 'Paused & excluded', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	var COLUMNS = [
		[ 'type', __( 'Type', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'ids', __( 'Source ID / Local ID', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'retry', __( 'Attempts', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'last', __( 'Last activity', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'next', __( 'Next retry', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'err', __( 'Error', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	/** Deep links from the Overview tiles and feed: #/queue/pending opens the Pending tab. */
	var TAB_ROUTES = { all: 'all', pending: 'pend', processing: 'proc', succeeded: 'ok', failed: 'fail', conflicts: 'conf', paused: 'paus' };

	var BULK = [
		[ 'retry', __( 'Retry now', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'resync', __( 'Resynchronize', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'pause', __( 'Pause', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'resume', __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'cancel', __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'reconcile', __( 'Reconcile with destinations', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'export', __( 'Export selected', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	/** Lane card state: pill class, label and bar colour (mockup Monitor.dc.html). */
	function laneOf( l ) {
		if ( 'paused' === l.state ) {
			return { cls: 'paus', label: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ), bar: '#a7aaad' };
		}
		if ( 'held' === l.state && 'auth' === l.hold_reason ) {
			return { cls: 'dead', label: /E2003$/.test( l.error_code || '' ) ? __( 'Blocked: key revoked', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Blocked: connection refused', 'svmpforge-product-sync-for-woocommerce' ), bar: '#d63638' };
		}
		if ( 'held' === l.state || l.offline ) {
			return { cls: 'fail', label: __( 'Held: offline', 'svmpforge-product-sync-for-woocommerce' ), bar: '#d63638' };
		}
		if ( l.backoff ) {
			return { cls: 'pend', label: __( 'Slowed down', 'svmpforge-product-sync-for-woocommerce' ), bar: '#dba617' };
		}
		return { cls: 'ok', label: __( 'Flowing', 'svmpforge-product-sync-for-woocommerce' ), bar: '#2271b1' };
	}

	function csvRows( items ) {
		return [ [ 'Delivery', 'Event', 'Product', 'SKU', 'Type', 'Change', 'Details', 'Source', 'Destination', 'Source ID', 'Local ID', 'Status', 'Attempts', 'Last activity', 'Next retry', 'Error', 'Error message' ] ].concat(
			items.map( function ( r ) {
				return [ r.delivery_id, r.event_id, r.name, r.sku, typeText( r ), r.event_type, changeOf( r ), r.source_name, r.dest_name, r.source_id || '', r.local_id || '', statusOf( r ).label, attemptsOf( r ), r.updated_at, nextOf( r ), r.error ? r.error.code : '', r.error ? r.error.message : '' ];
			} )
		);
	}

	function PauseDialog( props ) {
		var reason = useState( '' );
		var busy = useState( false );
		var error = useState( null );
		function pause() {
			busy[ 1 ]( true );
			S.post( '/admin/queue/pause-all', { reason: reason[ 0 ] } )
				.then( function () {
					busy[ 1 ]( false );
					props.done();
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					error[ 1 ]( e.message );
				} );
		}
		return html`<${ S.Dialog } title=${ __( 'Pause synchronization for all websites?', 'svmpforge-product-sync-for-woocommerce' ) } busy=${ busy[ 0 ] } onClose=${ props.onClose } footer=${ html`<${ Fragment }><button type="button" class="components-button is-tertiary" onClick=${ props.onClose } disabled=${ busy[ 0 ] }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary is-destructive" onClick=${ pause } disabled=${ busy[ 0 ] }>${ busy[ 0 ] ? __( 'Pausing…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Pause synchronization', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>` }>
			<p style="margin: 0">${ __( 'No changes are sent until you resume. Changes keep being recorded on every website, so nothing is lost, but copies will be out of date in the meantime.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			${ props.open ? html`<div class="notice notice-warning"><p>${ sprintf( 1 === props.open ? __( '%s change is queued or running. Requests already in progress finish first.', 'svmpforge-product-sync-for-woocommerce' ) : __( '%s changes are queued or running. Requests already in progress finish first.', 'svmpforge-product-sync-for-woocommerce' ), S.n( props.open ) ) }</p></div>` : null }
			${ error[ 0 ] ? html`<div class="notice notice-error"><p>${ error[ 0 ] }</p></div>` : null }
			<div class="field"><label for="svmp-pause-reason">${ __( 'Reason (saved in the audit log)', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-pause-reason" type="text" value=${ reason[ 0 ] } placeholder=${ __( 'For example: planned maintenance', 'svmpforge-product-sync-for-woocommerce' ) } onInput=${ function ( e ) {
				reason[ 1 ]( e.target.value );
			} } onKeyDown=${ function ( e ) {
				if ( 'Enter' === e.key ) {
					pause();
				}
			} } /></div>
		</${ S.Dialog }>`;
	}

	/** One change's history and diagnostics ("Log" row action). */
	function LogDialog( props ) {
		var detail = S.usePoll(
			function () {
				return S.get( '/admin/queue/' + props.id );
			},
			10000,
			[ props.id ]
		);
		var d = detail.data;
		return html`<${ S.Dialog } wide=${ true } title=${ d ? sprintf( __( 'Change log: %1$s → %2$s', 'svmpforge-product-sync-for-woocommerce' ), d.name || __( 'Product', 'svmpforge-product-sync-for-woocommerce' ), d.dest_name ) : __( 'Change log', 'svmpforge-product-sync-for-woocommerce' ) } onClose=${ props.onClose } footer=${ html`<${ Fragment }>${ d ? html`<a class="components-button is-tertiary" href=${ '#/failures/' + d.delivery_id }>${ __( 'Open in Failures', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }<button type="button" class="components-button is-secondary" onClick=${ props.onClose }>${ __( 'Close', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>` }>
			${ detail.error ? html`<div class="notice notice-error"><p>${ detail.error.message }</p></div>` : null }
			${ ! d
				? html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
				: html`<${ Fragment }>
					<dl class="kv">
						<dt>${ __( 'Status', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd><span class=${ 'st ' + statusOf( d ).cls }>${ statusOf( d ).label }</span></dd>
						<dt>${ __( 'Change', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd><code>${ d.event_type }</code> ${ changeOf( d ) }</dd>
						<dt>${ __( 'Event ID', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd class="mono">${ d.event_id }</dd>
						<dt>${ __( 'Source → destination', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd><span class="tag src">${ d.source_name }</span> #${ d.source_id } → <span class="tag">${ d.dest_name }</span> ${ localOf( d ) }</dd>
						<dt>${ __( 'Attempts', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ attemptsOf( d ) }</dd>
						${ d.error && d.error.message ? html`<${ Fragment }><dt>${ __( 'Last error', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd style="color: #b32d2e">${ d.error.code ? d.error.code + ' · ' : '' }${ cleanMessage( d.error.message ) }</dd></${ Fragment }>` : null }
					</dl>
					<div><h3 style="font-size: 13px; margin: 0 0 6px">${ __( 'History', 'svmpforge-product-sync-for-woocommerce' ) }</h3><${ History } d=${ d } /></div>
					${ d.error && d.error.code ? html`<div><div class="row" style="justify-content: space-between"><h3 style="font-size: 13px; margin: 0">${ __( 'Diagnostics', 'svmpforge-product-sync-for-woocommerce' ) }</h3><span class="help">${ __( 'Keys and signatures are always redacted', 'svmpforge-product-sync-for-woocommerce' ) }</span></div><div class="code" style="margin-top: 6px">${ d.diagnostics }</div></div>` : null }
				</${ Fragment }>` }
		</${ S.Dialog }>`;
	}

	function Queue( props ) {
		var operate = !! S.boot.caps.operate;
		var only = 'dest' === props.route[ 1 ] ? props.route[ 2 ] || '' : '';
		var product = 'product' === props.route[ 1 ] ? props.route[ 2 ] || '' : '';
		var tab = useState( TAB_ROUTES[ props.route[ 1 ] ] || 'all' );
		var draft = useState( { q: product, source: '', dest: only, event: '', ptype: '' } );
		var applied = useState( { q: product, source: '', dest: only, event: '', ptype: '' } );
		var page = useState( 1 );
		var pageInput = useState( '1' );
		var sort = useState( { by: 'activity', order: 'desc' } );
		var cols = useState( S.pref( 'queue.cols', { type: true, ids: true, retry: true, last: true, next: true, err: true } ) );
		var perPage = useState( S.pref( 'queue.perPage', 25 ) );
		var perDraft = useState( String( S.pref( 'queue.perPage', 25 ) ) );
		var colsOpen = useState( false );
		var selected = useState( {} );
		var bulk = useState( '' );
		var message = useState( null );
		var confirm = useState( false );
		var log = useState( null );
		var busy = useState( false );

		S.useHeader( { crumbs: [ { label: __( 'Sync queue', 'svmpforge-product-sync-for-woocommerce' ) } ] } );

		var params = applied[ 0 ];
		var query = '/admin/queue?' + [ 'tab=' + tab[ 0 ], 'page=' + page[ 0 ], 'per_page=' + perPage[ 0 ], 'orderby=' + sort[ 0 ].by, 'order=' + sort[ 0 ].order ]
			.concat(
				Object.keys( params )
					.filter( function ( k ) {
						return params[ k ];
					} )
					.map( function ( k ) {
						return k + '=' + encodeURIComponent( params[ k ] );
					} )
			)
			.join( '&' );
		var list = S.usePoll(
			function () {
				return S.get( query );
			},
			5000,
			[ query ]
		);
		var data = list.data;
		useEffect(
			function () {
				if ( data && data.page !== page[ 0 ] ) {
					page[ 1 ]( data.page );
				}
				if ( data ) {
					pageInput[ 1 ]( String( data.page ) );
				}
			},
			[ data && data.page, data && data.pages ]
		);

		// Live search while typing (debounced), as in the mockup.
		var typed = useRef( draft[ 0 ].q );
		useEffect(
			function () {
				if ( typed.current === draft[ 0 ].q ) {
					return undefined;
				}
				typed.current = draft[ 0 ].q;
				var timer = window.setTimeout( function () {
					applied[ 1 ]( Object.assign( {}, applied[ 0 ], { q: draft[ 0 ].q } ) );
					page[ 1 ]( 1 );
				}, 450 );
				return function () {
					window.clearTimeout( timer );
				};
			},
			[ draft[ 0 ].q ]
		);

		var items = ( data && data.items ) || [];
		var counts = ( data && data.counts ) || {};
		var lanes = ( data && data.lanes ) || [];
		var sel = selected[ 0 ];
		var selIds = Object.keys( sel ).filter( function ( k ) {
			return sel[ k ];
		} );
		var allSel =
			items.length > 0 &&
			items.every( function ( r ) {
				return sel[ r.delivery_id ];
			} );
		var maxDepth = Math.max.apply(
			null,
			[ 1 ].concat(
				lanes.map( function ( l ) {
					return l.queued;
				} )
			)
		);
		var pausedAll = data && data.paused_all;
		var c = cols[ 0 ];

		function reset( keepMessage ) {
			selected[ 1 ]( {} );
			if ( ! keepMessage ) {
				message[ 1 ]( null );
			}
		}

		function setTab( key ) {
			tab[ 1 ]( key );
			page[ 1 ]( 1 );
			reset();
		}

		function setPage( n ) {
			if ( ! data ) {
				return;
			}
			page[ 1 ]( Math.max( 1, Math.min( data.pages, n ) ) );
		}

		function setSort( by ) {
			sort[ 1 ]( {
				by: by,
				order: sort[ 0 ].by === by ? ( 'desc' === sort[ 0 ].order ? 'asc' : 'desc' ) : 'product' === by ? 'asc' : 'desc',
			} );
			page[ 1 ]( 1 );
		}

		function run( action, ids ) {
			if ( 'export' === action ) {
				S.csv(
					'sync-queue-selected.csv',
					csvRows(
						items.filter( function ( r ) {
							return ids.indexOf( r.delivery_id ) >= 0;
						} )
					)
				);
				return Promise.resolve();
			}
			if ( 'cancel' === action && ! window.confirm( sprintf( 1 === ids.length ? __( 'Cancel %d change? It will not be sent to its website.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Cancel %d changes? They will not be sent to their websites.', 'svmpforge-product-sync-for-woocommerce' ), ids.length ) ) ) {
				return Promise.resolve();
			}
			busy[ 1 ]( true );
			return S.post( '/admin/queue/bulk', { action: action, delivery_ids: ids } )
				.then( function ( out ) {
					busy[ 1 ]( false );
					message[ 1 ]( bulkMessage( action, out ) );
					selected[ 1 ]( {} );
					list.reload();
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					message[ 1 ]( { kind: 'error', text: e.message } );
				} );
		}

		function exportAll() {
			var base = query.replace( /([?&])page=\d+/, '$1page=PAGE' ).replace( /([?&])per_page=\d+/, '$1per_page=200' );
			var pages = Math.min( 5, Math.ceil( ( ( data && data.total ) || 0 ) / 200 ) || 1 );
			var all = [];
			var chain = Promise.resolve();
			for ( var p = 1; p <= pages; p++ ) {
				( function ( n ) {
					chain = chain.then( function () {
						return S.get( base.replace( 'page=PAGE', 'page=' + n ) ).then( function ( out ) {
							all = all.concat( out.items || [] );
						} );
					} );
				} )( p );
			}
			chain
				.then( function () {
					S.csv( 'sync-queue.csv', csvRows( all ) );
				} )
				.catch( function ( e ) {
					message[ 1 ]( { kind: 'error', text: e.message } );
				} );
		}

		function resumeAll() {
			S.post( '/admin/queue/resume-all', {} )
				.then( function () {
					message[ 1 ]( { kind: 'success', text: __( 'Synchronization resumed. Queued changes are delivered in order.', 'svmpforge-product-sync-for-woocommerce' ) } );
					list.reload();
				} )
				.catch( function ( e ) {
					message[ 1 ]( { kind: 'error', text: e.message } );
				} );
		}

		function applyCols() {
			var n = Math.max( 5, Math.min( 200, parseInt( perDraft[ 0 ], 10 ) || 25 ) );
			perPage[ 1 ]( n );
			perDraft[ 1 ]( String( n ) );
			S.setPref( 'queue.perPage', n );
			S.setPref( 'queue.cols', cols[ 0 ] );
			colsOpen[ 1 ]( false );
			page[ 1 ]( 1 );
		}

		function sortHead( key, label ) {
			var on = sort[ 0 ].by === key;
			return html`<th scope="col" class=${ on ? 'sorted' + ( 'asc' === sort[ 0 ].order ? ' asc' : '' ) : 'sortable' } aria-sort=${ on ? ( 'asc' === sort[ 0 ].order ? 'ascending' : 'descending' ) : undefined }><a href="#" onClick=${ function ( e ) {
				e.preventDefault();
				setSort( key );
			} }>${ label }</a></th>`;
		}

		function select( name ) {
			return function ( e ) {
				var next = Object.assign( {}, draft[ 0 ] );
				next[ name ] = e.target.value;
				draft[ 1 ]( next );
			};
		}

		var sites = ( data && data.sites ) || [];
		var total = data ? data.total : 0;
		var pages = data ? data.pages : 1;
		var at = data ? data.page : 1;
		var empty = data && ! items.length;

		return html`<div class="wrap">
			<div class="screen-meta-links"><button type="button" aria-expanded=${ colsOpen[ 0 ] ? 'true' : 'false' } onClick=${ function () {
				colsOpen[ 1 ]( ! colsOpen[ 0 ] );
			} }>${ __( 'Screen Options', 'svmpforge-product-sync-for-woocommerce' ) } ▾</button></div>
			${ colsOpen[ 0 ]
				? html`<div class="screen-meta">
					<fieldset style="border: 0; margin: 0; padding: 0"><legend style="font-weight: 600; margin-bottom: 8px">${ __( 'Columns', 'svmpforge-product-sync-for-woocommerce' ) }</legend>
						<div class="row" style="gap: 6px 18px">${ COLUMNS.map( function ( col ) {
							return html`<label key=${ col[ 0 ] } style="display: inline-flex; gap: 6px; align-items: center"><input type="checkbox" class="cb" checked=${ !! c[ col[ 0 ] ] } onChange=${ function () {
								var next = Object.assign( {}, c );
								next[ col[ 0 ] ] = ! next[ col[ 0 ] ];
								cols[ 1 ]( next );
								S.setPref( 'queue.cols', next );
							} } />${ col[ 1 ] }</label>`;
						} ) }</div>
					</fieldset>
					<div class="row" style="margin-top: 10px"><label>${ __( 'Number of items per page:', 'svmpforge-product-sync-for-woocommerce' ) } <input type="number" class="wp-input" min="5" max="200" value=${ perDraft[ 0 ] } onInput=${ function ( e ) {
						perDraft[ 1 ]( e.target.value );
					} } style="width: 70px" /></label><button type="button" class="button button-primary" onClick=${ applyCols }>${ __( 'Apply', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
				</div>`
				: null }

			${ pausedAll
				? html`<div class="notice notice-warning" role="status"><p><strong>${ __( 'Synchronization is paused for all websites.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ __( 'Changes are still recorded and queued. Nothing is lost. Resume to deliver them in order.', 'svmpforge-product-sync-for-woocommerce' ) }${ pausedAll.user || pausedAll.reason ? ' ' + sprintf( __( 'Paused %1$s%2$s%3$s.', 'svmpforge-product-sync-for-woocommerce' ), S.when( pausedAll.at_iso ), pausedAll.user ? ' ' + sprintf( __( 'by %s', 'svmpforge-product-sync-for-woocommerce' ), pausedAll.user ) : '', pausedAll.reason ? ': ' + pausedAll.reason : '' ) : '' }</p>${ operate ? html`<div class="acts"><button type="button" class="button button-primary" onClick=${ resumeAll }>${ __( 'Resume synchronization', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>` : null }</div>`
				: null }

			<div class="head">
				<div><h2 class="wp-heading-inline">${ __( 'Sync queue', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ __( 'One row per change per destination website.', 'svmpforge-product-sync-for-woocommerce' ) } <span class="live"><i></i>${ __( 'Updates automatically', 'svmpforge-product-sync-for-woocommerce' ) }</span></p></div>
				<div class="row"><button type="button" class="components-button is-secondary" onClick=${ exportAll } disabled=${ ! total }>${ __( 'Export CSV', 'svmpforge-product-sync-for-woocommerce' ) }</button>${ operate ? html`<button type="button" class="components-button is-destructive" disabled=${ !! pausedAll } onClick=${ function () {
					confirm[ 1 ]( true );
				} }>${ pausedAll ? __( 'Synchronization paused', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Pause all synchronization', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }</div>
			</div>
			${ list.error ? html`<div class="notice notice-error"><p>${ list.error.message }</p></div>` : null }
			${ message[ 0 ] ? html`<div class=${ 'notice notice-' + message[ 0 ].kind } role="status"><p>${ message[ 0 ].text }</p><div class="acts"><button type="button" class="components-button is-small is-tertiary" onClick=${ function () {
				message[ 1 ]( null );
			} }>${ __( 'Dismiss', 'svmpforge-product-sync-for-woocommerce' ) }</button></div></div>` : null }

			<section class="card">
				<div class="card-h"><div><h2>${ __( 'Queues by destination', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Each website has its own queue, so a slow or offline website never blocks the others', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><span class="muted" style="font-size: 12px">${ data ? html`${ sprintf( __( 'Up to %d parallel requests per website', 'svmpforge-product-sync-for-woocommerce' ), data.max_concurrency || 3 ) } · ${ __( 'Action Scheduler group', 'svmpforge-product-sync-for-woocommerce' ) } <code>${ data.group }</code>` : null }</span></div>
				<div class="card-b grid" style="grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr)); gap: 12px">
					${ lanes.map( function ( l ) {
						var st = laneOf( l );
						return html`<div key=${ l.site_id } style="border: 1px solid #dcdcde; border-radius: 2px; padding: 10px 12px; display: flex; flex-direction: column; gap: 8px">
							<div style="display: flex; justify-content: space-between; gap: 8px; align-items: center"><strong>${ l.name }</strong><span class=${ 'st ' + st.cls }>${ st.label }</span></div>
							<div class="prog" role="img" aria-label=${ sprintf( __( '%1$s: %2$s queued', 'svmpforge-product-sync-for-woocommerce' ), l.name, S.n( l.queued ) ) }><span style=${ 'width: ' + Math.min( 100, Math.round( ( l.queued / maxDepth ) * 100 ) ) + '%; background: ' + st.bar }></span></div>
							<div style="display: flex; justify-content: space-between; font-size: 12px; color: #50575e"><span>${ sprintf( __( '%1$s queued · %2$s running', 'svmpforge-product-sync-for-woocommerce' ), S.n( l.queued ), S.n( l.running ) ) }</span><span>${ null === l.success ? __( 'No deliveries in 24 h', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%s%% success', 'svmpforge-product-sync-for-woocommerce' ), l.success ) }</span></div>
						</div>`;
					} ) }
					${ data && ! lanes.length ? html`<p class="muted" style="margin: 0">${ __( 'No websites are connected yet.', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/websites">${ __( 'Connect a website', 'svmpforge-product-sync-for-woocommerce' ) }</a></p>` : null }
				</div>
			</section>

			<div class="row" style="justify-content: space-between; align-items: flex-end">
				<ul class="subsubsub" aria-label=${ __( 'Filter by status', 'svmpforge-product-sync-for-woocommerce' ) }>${ TABS.map( function ( t ) {
					return html`<li key=${ t[ 0 ] }><a href="#" class=${ tab[ 0 ] === t[ 0 ] ? 'current' : '' } aria-current=${ tab[ 0 ] === t[ 0 ] ? 'page' : 'false' } onClick=${ function ( e ) {
						e.preventDefault();
						setTab( t[ 0 ] );
					} }>${ t[ 1 ] } <span class="count">(${ S.n( counts[ t[ 0 ] ] || 0 ) })</span></a></li>`;
				} ) }</ul>
				<div class="row"><label class="sr" for="svmp-q">${ __( 'Search changes', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-q" type="search" class="wp-input" placeholder=${ __( 'Product, SKU, ID or event ID', 'svmpforge-product-sync-for-woocommerce' ) } value=${ draft[ 0 ].q } onInput=${ select( 'q' ) } onKeyDown=${ function ( e ) {
					if ( 'Enter' === e.key ) {
						typed.current = draft[ 0 ].q;
						applied[ 1 ]( Object.assign( {}, applied[ 0 ], { q: draft[ 0 ].q } ) );
						page[ 1 ]( 1 );
					}
				} } style="width: 260px" /><button type="button" class="button" onClick=${ function () {
					typed.current = draft[ 0 ].q;
					applied[ 1 ]( Object.assign( {}, applied[ 0 ], { q: draft[ 0 ].q } ) );
					page[ 1 ]( 1 );
				} }>${ __( 'Search', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
			</div>

			<div class="tablenav">
				${ operate
					? html`<${ Fragment }><label class="sr" for="svmp-bulk">${ __( 'Select bulk action', 'svmpforge-product-sync-for-woocommerce' ) }</label>
					<select id="svmp-bulk" class="wp-input" value=${ bulk[ 0 ] } onChange=${ function ( e ) {
						bulk[ 1 ]( e.target.value );
					} }><option value="">${ __( 'Bulk actions', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ BULK.map( function ( b ) {
						return html`<option key=${ b[ 0 ] } value=${ b[ 0 ] }>${ b[ 1 ] }</option>`;
					} ) }</select>
					<button type="button" class="button" disabled=${ ! selIds.length || ! bulk[ 0 ] || busy[ 0 ] } onClick=${ function () {
						run( bulk[ 0 ], selIds );
					} }>${ __( 'Apply', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`
					: null }
				<select class="wp-input" aria-label=${ __( 'Filter by source website', 'svmpforge-product-sync-for-woocommerce' ) } value=${ draft[ 0 ].source } onChange=${ select( 'source' ) }><option value="">${ __( 'All sources', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ sites.map( function ( s ) {
					return html`<option key=${ s.site_id } value=${ s.site_id }>${ s.name }</option>`;
				} ) }</select>
				<select class="wp-input" aria-label=${ __( 'Filter by destination website', 'svmpforge-product-sync-for-woocommerce' ) } value=${ draft[ 0 ].dest } onChange=${ select( 'dest' ) }><option value="">${ __( 'All destinations', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ sites.map( function ( s ) {
					return html`<option key=${ s.site_id } value=${ s.site_id }>${ s.name }</option>`;
				} ) }</select>
				<select class="wp-input" aria-label=${ __( 'Filter by event type', 'svmpforge-product-sync-for-woocommerce' ) } value=${ draft[ 0 ].event } onChange=${ select( 'event' ) }><option value="">${ __( 'All event types', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ ( ( data && data.event_types ) || [] ).map( function ( t ) {
					return html`<option key=${ t } value=${ t }>${ t }</option>`;
				} ) }</select>
				<select class="wp-input" aria-label=${ __( 'Filter by product type', 'svmpforge-product-sync-for-woocommerce' ) } value=${ draft[ 0 ].ptype } onChange=${ select( 'ptype' ) }><option value="">${ __( 'All product types', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ ( ( data && data.product_types ) || [] ).map( function ( t ) {
					return html`<option key=${ t } value=${ t }>${ TYPE_LABELS[ t ] || t }</option>`;
				} ) }</select>
				<button type="button" class="button" onClick=${ function () {
					applied[ 1 ]( Object.assign( {}, draft[ 0 ] ) );
					typed.current = draft[ 0 ].q;
					page[ 1 ]( 1 );
					reset();
				} }>${ __( 'Filter', 'svmpforge-product-sync-for-woocommerce' ) }</button>
				<div class="tablenav-pages"><span>${ sprintf( __( '%1$s of %2$s items', 'svmpforge-product-sync-for-woocommerce' ), S.n( items.length ), S.n( total ) ) }</span>
					<a class=${ 'pg' + ( at <= 1 ? ' dis' : '' ) } href="#" aria-disabled=${ at <= 1 ? 'true' : 'false' } aria-label=${ __( 'First page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function ( e ) {
						e.preventDefault();
						setPage( 1 );
					} }>«</a><a class=${ 'pg' + ( at <= 1 ? ' dis' : '' ) } href="#" aria-disabled=${ at <= 1 ? 'true' : 'false' } aria-label=${ __( 'Previous page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function ( e ) {
						e.preventDefault();
						setPage( at - 1 );
					} }>‹</a>
					<span><input class="wp-input" value=${ pageInput[ 0 ] } aria-label=${ __( 'Current page', 'svmpforge-product-sync-for-woocommerce' ) } style="width: 40px; text-align: center" onInput=${ function ( e ) {
						pageInput[ 1 ]( e.target.value );
					} } onKeyDown=${ function ( e ) {
						if ( 'Enter' === e.key ) {
							setPage( parseInt( pageInput[ 0 ], 10 ) || 1 );
						}
					} } /> ${ sprintf( __( 'of %s', 'svmpforge-product-sync-for-woocommerce' ), S.n( pages ) ) }</span>
					<a class=${ 'pg' + ( at >= pages ? ' dis' : '' ) } href="#" aria-disabled=${ at >= pages ? 'true' : 'false' } aria-label=${ __( 'Next page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function ( e ) {
						e.preventDefault();
						setPage( at + 1 );
					} }>›</a><a class=${ 'pg' + ( at >= pages ? ' dis' : '' ) } href="#" aria-disabled=${ at >= pages ? 'true' : 'false' } aria-label=${ __( 'Last page', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function ( e ) {
						e.preventDefault();
						setPage( pages );
					} }>»</a></div>
			</div>
			${ selIds.length
				? html`<div class="notice notice-info" style="margin: 0"><p>${ sprintf( 1 === selIds.length ? __( '%s change selected. Choose a bulk action above and click Apply.', 'svmpforge-product-sync-for-woocommerce' ) : __( '%s changes selected. Choose a bulk action above and click Apply.', 'svmpforge-product-sync-for-woocommerce' ), S.n( selIds.length ) ) } <button type="button" class="button-link-delete" style="color: #2271b1" onClick=${ function () {
						selected[ 1 ]( {} );
					} }>${ __( 'Clear selection', 'svmpforge-product-sync-for-woocommerce' ) }</button></p></div>`
				: null }

			<div class="tbl-wrap">
				<table class="widefat">
					<thead><tr>
						${ operate
							? html`<td class="check-column"><input type="checkbox" class="cb" aria-label=${ __( 'Select all', 'svmpforge-product-sync-for-woocommerce' ) } checked=${ allSel } onChange=${ function () {
									var next = Object.assign( {}, sel );
									items.forEach( function ( r ) {
										next[ r.delivery_id ] = ! allSel;
									} );
									selected[ 1 ]( next );
							  } } /></td>`
							: null }
						${ sortHead( 'product', __( 'Product', 'svmpforge-product-sync-for-woocommerce' ) ) }
						${ c.type ? html`<th scope="col">${ __( 'Type', 'svmpforge-product-sync-for-woocommerce' ) }</th>` : null }
						<th scope="col">${ __( 'Change', 'svmpforge-product-sync-for-woocommerce' ) }</th>
						<th scope="col" style="white-space: normal">${ __( 'Source → Destination', 'svmpforge-product-sync-for-woocommerce' ) }</th>
						${ c.ids ? html`<th scope="col" style="white-space: normal">${ __( 'Source ID / Local ID', 'svmpforge-product-sync-for-woocommerce' ) }</th>` : null }
						${ sortHead( 'status', __( 'Status', 'svmpforge-product-sync-for-woocommerce' ) ) }
						${ c.retry ? sortHead( 'attempts', __( 'Attempts', 'svmpforge-product-sync-for-woocommerce' ) ) : null }
						${ c.last ? sortHead( 'activity', __( 'Last activity', 'svmpforge-product-sync-for-woocommerce' ) ) : null }
						${ c.next ? html`<th scope="col">${ __( 'Next retry', 'svmpforge-product-sync-for-woocommerce' ) }</th>` : null }
						${ c.err ? html`<th scope="col">${ __( 'Error', 'svmpforge-product-sync-for-woocommerce' ) }</th>` : null }
					</tr></thead>
					<tbody>
						${ items.map( function ( r ) {
							var st = statusOf( r );
							var th = S.thumb( r.name, r.source_site );
							var act = actionOf( r );
							var on = !! sel[ r.delivery_id ];
							var name = r.name || __( '(product removed)', 'svmpforge-product-sync-for-woocommerce' );
							return html`<tr key=${ r.delivery_id } class=${ on ? 'sel' : '' }>
								${ operate
									? html`<th scope="row" class="check-column"><input type="checkbox" class="cb" aria-label=${ sprintf( __( 'Select %1$s to %2$s', 'svmpforge-product-sync-for-woocommerce' ), name, r.dest_name ) } checked=${ on } onChange=${ function () {
											var next = Object.assign( {}, sel );
											next[ r.delivery_id ] = ! on;
											selected[ 1 ]( next );
									  } } /></th>`
									: null }
								<td class="column-primary"><div class="pcell"><span class="thumb" style=${ 'background: ' + th.color } aria-hidden="true">${ th.ab }</span><div><strong><a href=${ '#/products/' + r.product_gpid }>${ name }</a></strong><div class="muted mono">${ r.sku || '—' } · ${ shortId( r.event_id ) }</div>
									<div class="row-actions"><span><a href=${ '#/products/' + r.product_gpid }>${ __( 'View', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>${ act && ( 'href' === act[ 1 ] || operate )
										? html`<span><a href=${ 'href' === act[ 1 ] ? act[ 2 ] : '#' } onClick=${ 'post' === act[ 1 ]
												? function ( e ) {
														e.preventDefault();
														run( act[ 2 ], [ r.delivery_id ] );
												  }
												: undefined }>${ act[ 0 ] }</a></span>`
										: null }${ operate && PAUSABLE.indexOf( r.status ) >= 0
										? html`<span><a href="#" onClick=${ function ( e ) {
												e.preventDefault();
												run( 'pause', [ r.delivery_id ] );
										  } }>${ __( 'Pause', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>`
										: null }<span><a href="#" onClick=${ function ( e ) {
										e.preventDefault();
										log[ 1 ]( r.delivery_id );
									} }>${ __( 'Log', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>${ operate && CANCELLABLE.indexOf( r.status ) >= 0
										? html`<span class="trash"><a href="#" onClick=${ function ( e ) {
												e.preventDefault();
												run( 'cancel', [ r.delivery_id ] );
										  } }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>`
										: null }</div></div></div></td>
								${ c.type ? html`<td>${ typeText( r ) }</td>` : null }
								<td><code>${ r.event_type }</code><div class="muted" style="font-size: 12px">${ changeOf( r ) }</div></td>
								<td style="white-space: nowrap"><span class="tag src">${ r.source_name }</span> → <span class="tag">${ r.dest_name }</span></td>
								${ c.ids ? html`<td class="mono" style="white-space: nowrap">#${ r.source_id || '-' } / ${ localOf( r ) }</td>` : null }
								<td><span class=${ 'st ' + st.cls }>${ st.label }</span></td>
								${ c.retry ? html`<td>${ attemptsOf( r ) }</td>` : null }
								${ c.last ? html`<td style="white-space: nowrap">${ lastOf( r ) }</td>` : null }
								${ c.next ? html`<td style="white-space: nowrap">${ nextOf( r ) }</td>` : null }
								${ c.err ? html`<td style=${ 'max-width: 260px; color: ' + ( FAILING.indexOf( r.status ) >= 0 ? '#b32d2e' : '#50575e' ) } title=${ r.error && r.error.message ? r.error.message : undefined }>${ errorOf( r ) }</td>` : null }
							</tr>`;
						} ) }
					</tbody>
				</table>
				${ ! data && list.loading ? html`<div style="padding: 40px 16px; text-align: center"><p class="muted">${ __( 'Loading the queue…', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
				${ empty
					? html`<div style="padding: 40px 16px; text-align: center"><p><strong>${ __( 'No changes found.', 'svmpforge-product-sync-for-woocommerce' ) }</strong></p><p class="muted">${ __( 'Try a different search or', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#" onClick=${ function ( e ) {
							e.preventDefault();
							var none = { q: '', source: '', dest: '', event: '', ptype: '' };
							draft[ 1 ]( none );
							applied[ 1 ]( none );
							typed.current = '';
							tab[ 1 ]( 'all' );
							page[ 1 ]( 1 );
					  } }>${ __( 'show all changes', 'svmpforge-product-sync-for-woocommerce' ) }</a>.</p></div>`
					: null }
			</div>
			<p class="help">${ __( 'Finished changes stay listed for 24 hours. Every change keeps its event ID, so a website never applies the same change twice.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			${ confirm[ 0 ]
				? html`<${ PauseDialog } open=${ data ? data.open : 0 } onClose=${ function () {
						confirm[ 1 ]( false );
				  } } done=${ function () {
						confirm[ 1 ]( false );
						message[ 1 ]( null );
						list.reload();
				  } } />`
				: null }
			${ log[ 0 ]
				? html`<${ LogDialog } id=${ log[ 0 ] } onClose=${ function () {
						log[ 1 ]( null );
				  } } />`
				: null }
		</div>`;
	}

	/* ================================================================ Failures */

	/** Deep links from the Overview: #/failures/needs-admin opens that kind. */
	var KIND_ROUTES = { temporary: 'temp', 'needs-admin': 'admin', partial: 'part' };

	var KINDS = [
		[ 'all', __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'temp', __( 'Temporary', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'admin', __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'part', __( 'Partial', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	function kindOf( kind ) {
		return (
			{
				temp: { cls: 'pend', label: __( 'Temporary', 'svmpforge-product-sync-for-woocommerce' ) },
				admin: { cls: 'dead', label: __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ) },
				part: { cls: 'part', label: __( 'Partial', 'svmpforge-product-sync-for-woocommerce' ) },
			}[ kind ] || { cls: 'paus', label: __( 'Resolved', 'svmpforge-product-sync-for-woocommerce' ) }
		);
	}

	function failureNext( f ) {
		if ( 'retry_scheduled' === f.status ) {
			return nextOf( f );
		}
		return 'partial' === f.status ? __( 'Not retried', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Waiting for admin', 'svmpforge-product-sync-for-woocommerce' );
	}

	function codeShortOf( f ) {
		return f.error && f.error.code ? shortCode( f.error.code ) + ( f.error.http >= 300 ? ' · ' + f.error.http : '' ) : '-';
	}

	function attemptsLong( d ) {
		var base = sprintf( __( '%1$d of %2$d', 'svmpforge-product-sync-for-woocommerce' ), d.attempts, d.max_attempts );
		if ( 'retry_scheduled' === d.status && d.next_attempt_at ) {
			return base + ' · ' + sprintf( __( 'next wait %s', 'svmpforge-product-sync-for-woocommerce' ), S.until( d.next_attempt_at ) );
		}
		if ( 'needs_admin' === d.status ) {
			return base + ' · ' + ( d.advice && d.advice.fix ? __( 'not retried (permanent error)', 'svmpforge-product-sync-for-woocommerce' ) : __( 'automatic retries used up', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		if ( 'held' === d.status ) {
			return base + ' · ' + __( 'held until the website accepts the Hub again', 'svmpforge-product-sync-for-woocommerce' );
		}
		return base;
	}

	function RetryAllDialog( props ) {
		var e = props.eligible;
		var busy = useState( false );
		var error = useState( null );
		function go() {
			busy[ 1 ]( true );
			S.post( '/admin/failures/retry-all', {} )
				.then( function ( out ) {
					busy[ 1 ]( false );
					props.done( out );
				} )
				.catch( function ( err ) {
					busy[ 1 ]( false );
					error[ 1 ]( err.message );
				} );
		}
		return html`<${ S.Dialog } title=${ sprintf( 1 === e.total ? __( 'Retry %s eligible change now?', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Retry %s eligible changes now?', 'svmpforge-product-sync-for-woocommerce' ), S.n( e.total ) ) } busy=${ busy[ 0 ] } onClose=${ props.onClose } footer=${ html`<${ Fragment }><button type="button" class="components-button is-tertiary" onClick=${ props.onClose } disabled=${ busy[ 0 ] }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" onClick=${ go } disabled=${ busy[ 0 ] }>${ busy[ 0 ] ? __( 'Retrying…', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( 1 === e.total ? __( 'Retry %s change', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Retry %s changes', 'svmpforge-product-sync-for-woocommerce' ), S.n( e.total ) ) }</button></${ Fragment }>` }>
			<p style="margin: 0">${ __( 'Only temporary failures are included.', 'svmpforge-product-sync-for-woocommerce' ) } ${ props.admin ? sprintf( 1 === props.admin ? __( 'The %s change that needs an admin stays as it is until you fix its cause.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'The %s changes that need an admin stay as they are until you fix their cause.', 'svmpforge-product-sync-for-woocommerce' ), S.n( props.admin ) ) : '' }</p>
			<dl class="kv" style="background: #f6f7f7; border: 1px solid #dcdcde; padding: 12px">${ e.sites.map( function ( s ) {
				var n = S.plural( s.count, __( '%s change', 'svmpforge-product-sync-for-woocommerce' ), __( '%s changes', 'svmpforge-product-sync-for-woocommerce' ) );
				return html`<${ Fragment } key=${ s.site_id }><dt>${ s.name }</dt><dd>${ s.offline ? n + '. ' + __( 'Still offline, so they will be held again.', 'svmpforge-product-sync-for-woocommerce' ) : n }</dd></${ Fragment }>`;
			} ) }</dl>
			<div class="notice notice-info"><p>${ __( 'Retries reuse the original event ID. A website that already applied a change ignores the repeat, so no duplicate products are created.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			${ error[ 0 ] ? html`<div class="notice notice-error"><p>${ error[ 0 ] }</p></div>` : null }
		</${ S.Dialog }>`;
	}

	function FailureDetail( props ) {
		var operate = !! S.boot.caps.operate;
		var d = props.d;
		var busy = useState( false );
		var th = S.thumb( d.name, d.source_site );
		var kind = kindOf( d.kind );
		var advice = d.advice || {};
		var fix = advice.fix;
		var canRetry = operate && advice.retry && [ 'retry_scheduled', 'needs_admin', 'held', 'partial' ].indexOf( d.status ) >= 0;
		var name = d.name || __( '(product removed)', 'svmpforge-product-sync-for-woocommerce' );

		function act( path, done ) {
			busy[ 1 ]( true );
			S.post( path, {} )
				.then( function ( out ) {
					busy[ 1 ]( false );
					props.changed( done( out ) );
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					props.changed( { kind: 'error', text: e.message } );
				} );
		}
		function retry() {
			act( '/admin/deliveries/' + d.delivery_id + '/retry', function () {
				return { kind: 'success', text: sprintf( __( 'The change for %1$s (%2$s) was queued again and goes out with the next batch.', 'svmpforge-product-sync-for-woocommerce' ), d.dest_name, shortId( d.event_id ) ) };
			} );
		}
		function cancel() {
			if ( ! window.confirm( __( 'Cancel this change? It will not be sent to this website. Later changes to the product are still sent.', 'svmpforge-product-sync-for-woocommerce' ) ) ) {
				return;
			}
			act( '/admin/deliveries/' + d.delivery_id + '/cancel', function () {
				return { kind: 'success', text: sprintf( __( 'The change for %s was cancelled.', 'svmpforge-product-sync-for-woocommerce' ), d.dest_name ) };
			} );
		}
		function link() {
			act( '/admin/failures/' + d.delivery_id + '/link', function ( out ) {
				return { kind: 'success', text: sprintf( __( 'Product #%1$s on %2$s is now the copy of %3$s. The change was queued again and updates that product.', 'svmpforge-product-sync-for-woocommerce' ), out.local_id, d.dest_name, name ) };
			} );
		}

		var fixButton = null;
		if ( fix && operate ) {
			if ( fix.action ) {
				fixButton = html`<button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ link }>${ fix.label }</button>`;
			} else if ( fix.url ) {
				fixButton = html`<a class="components-button is-primary" href=${ fix.url } target="_blank" rel="noopener">${ fix.label }</a>`;
			} else {
				fixButton = html`<a class="components-button is-primary" href=${ '#/' + fix.route }>${ fix.label }</a>`;
			}
		}

		return html`<aside class="panel card" style="flex: 1 1 440px" aria-label=${ __( 'Failure details', 'svmpforge-product-sync-for-woocommerce' ) }>
			<div class="card-h">
				<div style="display: flex; gap: 12px; align-items: center"><span class="thumb" style=${ 'background: ' + th.color + '; width: 44px; height: 44px' } aria-hidden="true">${ th.ab }</span><div><h2>${ name }</h2><p class="mono">${ d.sku || '—' } · ${ shortId( d.event_id ) }</p></div></div>
				<span class=${ 'st ' + kind.cls }>${ kind.label }</span>
			</div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 14px">
				${ advice.text ? html`<div class=${ 'notice ' + ( 'info' === advice.tone ? 'notice-info' : 'notice-warning' ) }><div><p><strong>${ __( 'Recommended action', 'svmpforge-product-sync-for-woocommerce' ) }</strong></p><p>${ advice.text }</p></div></div>` : null }
				<dl class="kv">
					<dt>${ __( 'Source website', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd><span class="tag src">${ d.source_name }</span> ${ d.source_id ? sprintf( __( 'product #%s', 'svmpforge-product-sync-for-woocommerce' ), d.source_id ) : '' }</dd>
					<dt>${ __( 'Destination', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd><span class="tag">${ d.dest_name }</span> ${ d.local_id ? sprintf( __( 'local #%s', 'svmpforge-product-sync-for-woocommerce' ), d.local_id ) : d.holder_id ? sprintf( __( 'blocked by unlinked product #%s', 'svmpforge-product-sync-for-woocommerce' ), d.holder_id ) : __( 'not created yet', 'svmpforge-product-sync-for-woocommerce' ) }</dd>
					<dt>${ __( 'Failed operation', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd><code>${ d.event_type }</code>${ 'media' === d.phase ? ' · ' + __( 'images', 'svmpforge-product-sync-for-woocommerce' ) : '' }</dd>
					<dt>${ __( 'Failed at', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ sprintf( __( '%1$s at %2$s', 'svmpforge-product-sync-for-woocommerce' ), S.fullDate( d.updated_at ), S.clock( d.updated_at ) ) }</dd>
					<dt>${ __( 'Category', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ d.category_label }</dd>
					<dt>${ __( 'Error', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd style="color: #b32d2e">${ cleanMessage( d.error && d.error.message ) || '-' }</dd>
					<dt>${ __( 'Code', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd><code>${ d.error && d.error.code ? d.error.code + ( d.error.http >= 300 ? ' · HTTP ' + d.error.http : '' ) : '-' }</code></dd>
					<dt>${ __( 'Attempts', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ attemptsLong( d ) }</dd>
					<dt>${ __( 'Last successful sync', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ d.last_ok_at ? S.when( d.last_ok_at ) : d.linked ? __( 'Never', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Never (new product)', 'svmpforge-product-sync-for-woocommerce' ) }</dd>
				</dl>
				<div>
					<h3 style="font-size: 13px; margin: 0 0 6px">${ __( 'Attempt history', 'svmpforge-product-sync-for-woocommerce' ) }</h3>
					<${ History } d=${ d } />
				</div>
				<div>
					<div class="row" style="justify-content: space-between"><h3 style="font-size: 13px; margin: 0">${ __( 'Diagnostics', 'svmpforge-product-sync-for-woocommerce' ) }</h3><span class="help">${ __( 'Keys and signatures are always redacted', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
					<div class="code" style="margin-top: 6px">${ d.diagnostics }</div>
				</div>
			</div>
			<div class="card-f">
				${ fixButton
					? html`<${ Fragment }>${ fixButton }${ canRetry && ! fix.action ? html`<button type="button" class="components-button is-secondary" disabled=${ busy[ 0 ] } onClick=${ retry }>${ __( 'Retry after fixing', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }</${ Fragment }>`
					: canRetry
					? html`<button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ retry }>${ __( 'Retry now', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }
				<a class="components-button is-tertiary" href=${ '#/products/' + d.product_gpid }>${ __( 'View product sync', 'svmpforge-product-sync-for-woocommerce' ) }</a>
				<span class="spacer"></span>
				${ operate && CANCELLABLE.indexOf( d.status ) >= 0 ? html`<button type="button" class="components-button is-tertiary" style="color: #cc1818" disabled=${ busy[ 0 ] } onClick=${ cancel }>${ __( 'Cancel this change', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }
			</div>
		</aside>`;
	}

	function Failures( props ) {
		var operate = !! S.boot.caps.operate;
		var kind = useState( KIND_ROUTES[ props.route[ 1 ] ] || 'all' );
		var only = 'dest' === props.route[ 1 ] ? props.route[ 2 ] || '' : '';
		var draft = useState( { category: '', job: '', dest: only } );
		var applied = useState( { category: '', job: '', dest: only } );
		var picked = useState( /^dlv_/.test( props.route[ 1 ] || '' ) ? props.route[ 1 ] : null );
		var toast = useState( null );
		var confirm = useState( false );

		var params = applied[ 0 ];
		var query =
			'/admin/failures?' +
			[ 'kind=' + ( 'all' === kind[ 0 ] ? '' : kind[ 0 ] ) ]
				.concat(
					Object.keys( params ).map( function ( k ) {
						return k + '=' + encodeURIComponent( params[ k ] );
					} )
				)
				.join( '&' );
		var list = S.usePoll(
			function () {
				return S.get( query );
			},
			10000,
			[ query ]
		);
		var data = list.data;
		var items = ( data && data.items ) || [];
		var current =
			picked[ 0 ] ||
			( items[ 0 ] && items[ 0 ].delivery_id ) ||
			null;
		var detail = S.usePoll(
			function () {
				return current ? S.get( '/admin/queue/' + current ) : Promise.resolve( null );
			},
			10000,
			[ current ]
		);

		function pick( id ) {
			picked[ 1 ]( id );
			try {
				window.history.replaceState( null, '', '#/failures/' + id );
			} catch ( e ) {}
		}
		function changed( note ) {
			toast[ 1 ]( note );
			list.reload();
			detail.reload();
		}

		var s = ( data && data.summary ) || {};
		var counts = ( data && data.counts ) || {};
		var cats = ( data && data.categories ) || [];
		var total = ( data && data.total ) || 0;
		var eligible = ( data && data.eligible ) || { total: 0, sites: [] };
		var d = detail.data && detail.data.delivery_id === current ? detail.data : null;

		function exportCsv() {
			S.csv(
				'failures.csv',
				[ [ 'Delivery', 'Event', 'Product', 'SKU', 'Source', 'Destination', 'Kind', 'Category', 'Code', 'HTTP', 'Message', 'Attempts', 'Next retry', 'Failed at' ] ].concat(
					items.map( function ( f ) {
						return [ f.delivery_id, f.event_id, f.name, f.sku, f.source_name, f.dest_name, kindOf( f.kind ).label, ( cats.filter( function ( c ) {
							return c.id === f.category;
						} )[ 0 ] || {} ).label || f.category, f.error ? f.error.code : '', f.error ? f.error.http : '', f.error ? f.error.message : '', f.attempts + '/' + f.max_attempts, failureNext( f ), f.updated_at ];
					} )
				)
			);
		}

		var horizon = s.horizon_s ? S.seconds( s.horizon_s ) : '';
		return html`<div class="wrap">
			${ toast[ 0 ]
				? html`<div class=${ 'notice notice-' + ( toast[ 0 ].kind || 'success' ) } role="status"><p>${ toast[ 0 ].text }</p><div class="acts"><button type="button" class="components-button is-small is-tertiary" onClick=${ function () {
						toast[ 1 ]( null );
				  } }>${ __( 'Dismiss', 'svmpforge-product-sync-for-woocommerce' ) }</button></div></div>`
				: null }

			<div class="head">
				<div><h2 class="wp-heading-inline">${ __( 'Failures', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ total
					? sprintf( 1 === total ? __( '%1$s open failure on %2$s.', 'svmpforge-product-sync-for-woocommerce' ) : __( '%1$s open failures on %2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.n( total ), S.plural( data.websites, __( '%s website', 'svmpforge-product-sync-for-woocommerce' ), __( '%s websites', 'svmpforge-product-sync-for-woocommerce' ) ) ) + ' '
					: data ? __( 'No open failures.', 'svmpforge-product-sync-for-woocommerce' ) + ' ' : '' }${ __( 'Temporary failures retry on their own. Permanent ones wait for you to fix the cause.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
				<div class="row"><button type="button" class="components-button is-secondary" disabled=${ ! items.length } onClick=${ exportCsv }>${ __( 'Export CSV', 'svmpforge-product-sync-for-woocommerce' ) }</button>${ operate ? html`<button type="button" class="components-button is-primary" disabled=${ ! eligible.total } onClick=${ function () {
					confirm[ 1 ]( true );
				} }>${ sprintf( __( 'Retry all eligible (%s)', 'svmpforge-product-sync-for-woocommerce' ), S.n( eligible.total ) ) }</button>` : null }</div>
			</div>
			${ list.error ? html`<div class="notice notice-error"><p>${ list.error.message }</p></div>` : null }

			<section class="summary" aria-label=${ __( 'Failure summary', 'svmpforge-product-sync-for-woocommerce' ) }>
				<div class="it"><span class="lbl"><span class="st pend">${ __( 'Retrying automatically', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( s.retrying || 0 ) }</span><span class="sub">${ sprintf( __( 'Up to %1$d attempts over about %2$s, with exponential backoff', 'svmpforge-product-sync-for-woocommerce' ), s.max_attempts || 8, horizon ) }${ s.retrying_partial ? ' ' + sprintf( __( '(includes %s partial)', 'svmpforge-product-sync-for-woocommerce' ), S.n( s.retrying_partial ) ) : '' }</span></div>
				<div class=${ 'it' + ( s.needs_admin ? ' bad' : '' ) }><span class="lbl"><span class="st dead">${ __( 'Needs admin', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( s.needs_admin || 0 ) }</span><span class="sub">${ __( 'Permanent errors are never retried blindly', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st part">${ __( 'Partially applied', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( s.partial || 0 ) }</span><span class="sub">${ __( 'Product saved, some images missing', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st ok">${ __( 'Recovered today', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( s.recovered_today || 0 ) }</span><span class="sub">${ null === s.recovered_pct || undefined === s.recovered_pct ? __( 'Changes that succeeded after a retry', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%s%% recovered without manual action', 'svmpforge-product-sync-for-woocommerce' ), s.recovered_pct ) }</span></div>
			</section>

			<div class="row" style="justify-content: space-between">
				<ul class="subsubsub" aria-label=${ __( 'Filter by kind', 'svmpforge-product-sync-for-woocommerce' ) }>${ KINDS.map( function ( k ) {
					return html`<li key=${ k[ 0 ] }><a href="#" class=${ kind[ 0 ] === k[ 0 ] ? 'current' : '' } aria-current=${ kind[ 0 ] === k[ 0 ] ? 'page' : 'false' } onClick=${ function ( e ) {
						e.preventDefault();
						kind[ 1 ]( k[ 0 ] );
						picked[ 1 ]( null );
					} }>${ k[ 1 ] } <span class="count">(${ S.n( counts[ k[ 0 ] ] || 0 ) })</span></a></li>`;
				} ) }</ul>
				<div class="tablenav">
					<label class="sr" for="svmp-cat">${ __( 'Failure category', 'svmpforge-product-sync-for-woocommerce' ) }</label>
					<select id="svmp-cat" class="wp-input" value=${ draft[ 0 ].category } onChange=${ function ( e ) {
						draft[ 1 ]( Object.assign( {}, draft[ 0 ], { category: e.target.value } ) );
					} }><option value="">${ sprintf( __( 'All categories (%s)', 'svmpforge-product-sync-for-woocommerce' ), S.n( total ) ) }</option>${ cats.map( function ( cat ) {
						return html`<option key=${ cat.id } value=${ cat.id }>${ cat.label } (${ S.n( cat.count ) })</option>`;
					} ) }</select>
					<select class="wp-input" aria-label=${ __( 'Job', 'svmpforge-product-sync-for-woocommerce' ) } value=${ draft[ 0 ].job } onChange=${ function ( e ) {
						draft[ 1 ]( Object.assign( {}, draft[ 0 ], { job: e.target.value } ) );
					} }><option value="">${ __( 'All sources (live changes and jobs)', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="live">${ sprintf( __( 'Live changes only (%s)', 'svmpforge-product-sync-for-woocommerce' ), S.n( ( data && data.live ) || 0 ) ) }</option>${ ( ( data && data.jobs ) || [] ).map( function ( j ) {
						return html`<option key=${ j.job_id } value=${ j.job_id }>${ sprintf( __( 'Job: %1$s #%2$d (%3$s)', 'svmpforge-product-sync-for-woocommerce' ), JOB_TYPES[ j.type ] || S.label( j.type ), j.number, S.n( j.count ) ) }</option>`;
					} ) }</select>
					<select class="wp-input" aria-label=${ __( 'Destination', 'svmpforge-product-sync-for-woocommerce' ) } value=${ draft[ 0 ].dest } onChange=${ function ( e ) {
						draft[ 1 ]( Object.assign( {}, draft[ 0 ], { dest: e.target.value } ) );
					} }><option value="">${ __( 'All destinations', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ ( ( data && data.dests ) || [] ).map( function ( x ) {
						return html`<option key=${ x.site_id } value=${ x.site_id }>${ x.name }</option>`;
					} ) }</select>
					<button type="button" class="button" onClick=${ function () {
						applied[ 1 ]( Object.assign( {}, draft[ 0 ] ) );
						picked[ 1 ]( null );
					} }>${ __( 'Filter', 'svmpforge-product-sync-for-woocommerce' ) }</button>
				</div>
			</div>

			<div class="split">
				<section class="panel" style="flex: 1 1 560px">
					<div class="tbl-wrap">
						<table class="widefat">
							<thead><tr><th scope="col">${ __( 'Product', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Destination', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Category', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Attempts', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Next retry', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
							<tbody>
								${ items.map( function ( f ) {
									var th = S.thumb( f.name, f.source_site );
									var on = f.delivery_id === current;
									var k = kindOf( f.kind );
									var label = ( cats.filter( function ( cat ) {
										return cat.id === f.category;
									} )[ 0 ] || {} ).label;
									return html`<tr key=${ f.delivery_id } class=${ on ? 'sel' : '' }>
										<td class="column-primary"><div class="pcell" style="min-width: 200px"><span class="thumb" style=${ 'background: ' + th.color } aria-hidden="true">${ th.ab }</span><div><strong><a href="#" aria-current=${ on ? 'true' : 'false' } onClick=${ function ( e ) {
											e.preventDefault();
											pick( f.delivery_id );
										} }>${ f.name || __( '(product removed)', 'svmpforge-product-sync-for-woocommerce' ) }</a></strong><div class="muted mono">${ f.event_type } · ${ S.isToday( f.updated_at ) ? S.clock( f.updated_at ) : S.when( f.updated_at ) }</div></div></div></td>
										<td><span class="tag">${ f.dest_name }</span></td>
										<td><span class=${ 'st ' + k.cls }>${ label || f.category }</span><div class="muted mono" style="margin-top: 3px">${ codeShortOf( f ) }</div></td>
										<td>${ sprintf( __( '%1$d of %2$d', 'svmpforge-product-sync-for-woocommerce' ), f.attempts, f.max_attempts ) }</td>
										<td>${ failureNext( f ) }</td>
									</tr>`;
								} ) }
							</tbody>
						</table>
						${ data && ! items.length ? html`<div style="padding: 40px 16px; text-align: center"><p><strong>${ __( 'No failures in this view.', 'svmpforge-product-sync-for-woocommerce' ) }</strong></p><p class="muted">${ __( 'Everything of this kind has been resolved.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
						${ ! data && list.loading ? html`<div style="padding: 40px 16px; text-align: center"><p class="muted">${ __( 'Loading failures…', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
					</div>
					<p class="muted" style="margin: 8px 2px">${ data ? sprintf( __( 'Showing %1$s of %2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.n( items.length ), S.n( data.matching ) ) + ' ' + __( 'Failures with the same root cause can be retried together with Retry all eligible.', 'svmpforge-product-sync-for-woocommerce' ) : '' }</p>
				</section>

				${ d
					? html`<${ FailureDetail } key=${ d.delivery_id } d=${ d } changed=${ changed } />`
					: html`<aside class="panel card" style="flex: 1 1 440px" aria-label=${ __( 'Failure details', 'svmpforge-product-sync-for-woocommerce' ) }><div class="card-b"><p class="muted" style="margin: 0">${ detail.error ? detail.error.message : current ? __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Nothing has failed. When a change cannot be delivered, it appears here with what happened and what to do.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></aside>` }
			</div>
			${ confirm[ 0 ]
				? html`<${ RetryAllDialog } eligible=${ eligible } admin=${ s.needs_admin || 0 } onClose=${ function () {
						confirm[ 1 ]( false );
				  } } done=${ function ( out ) {
						confirm[ 1 ]( false );
						var held = ( out.held || [] )
							.map( function ( h ) {
								return sprintf( 1 === h.count ? __( 'The %1$s change for %2$s stays held until the website is back online.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'The %1$s changes for %2$s stay held until the website is back online.', 'svmpforge-product-sync-for-woocommerce' ), S.n( h.count ), h.name );
							} )
							.join( ' ' );
						changed( { kind: 'success', text: sprintf( 1 === out.retried ? __( '%s change was queued again.', 'svmpforge-product-sync-for-woocommerce' ) : __( '%s changes were queued again.', 'svmpforge-product-sync-for-woocommerce' ), S.n( out.retried ) ) + ( held ? ' ' + held : '' ) } );
				  } } />`
				: null }
		</div>`;
	}

	if ( S.boot.isHub ) {
		S.screens.queue = Queue;
		S.screens.failures = Failures;
	}
} )( window.svmp );
