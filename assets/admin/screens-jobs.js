/**
 * Jobs (design mockups Jobs.dc.html, JobDetail.dc.html and SetupWizard.dc.html): the background
 * job monitor, a job's persistent detail page, and the five-step sync setup wizard.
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

	var ACTIVE = [ 'queued', 'running', 'retrying', 'paused', 'stalled' ];

	function typeLabel( type ) {
		return (
			{
				initial_sync: __( 'Initial sync', 'svmpforge-product-sync-for-woocommerce' ),
				resync: __( 'Resync', 'svmpforge-product-sync-for-woocommerce' ),
				reconcile: __( 'Reconciliation', 'svmpforge-product-sync-for-woocommerce' ),
				apply_rules: __( 'Apply rules to existing copies', 'svmpforge-product-sync-for-woocommerce' ),
			}[ type ] || S.label( type )
		);
	}

	/** State pill class, label and progress bar colour (mockup Jobs.dc.html). */
	function stateOf( job ) {
		return (
			{
				queued: { cls: 'pend', label: __( 'Queued', 'svmpforge-product-sync-for-woocommerce' ), bar: '#dba617' },
				running: { cls: 'proc', label: __( 'Running', 'svmpforge-product-sync-for-woocommerce' ), bar: '#2271b1' },
				retrying: { cls: 'pend', label: __( 'Retrying', 'svmpforge-product-sync-for-woocommerce' ), bar: '#dba617' },
				paused: { cls: 'paus', label: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ), bar: '#a7aaad' },
				stalled: { cls: 'fail', label: __( 'Stalled, awaiting recovery', 'svmpforge-product-sync-for-woocommerce' ), bar: '#d63638' },
				completed_with_errors: { cls: 'part', label: __( 'Completed with errors', 'svmpforge-product-sync-for-woocommerce' ), bar: '#dba617' },
				completed: { cls: 'ok', label: __( 'Completed', 'svmpforge-product-sync-for-woocommerce' ), bar: '#00a32a' },
				failed: { cls: 'fail', label: __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ), bar: '#d63638' },
				cancelled: { cls: 'paus', label: __( 'Cancelled', 'svmpforge-product-sync-for-woocommerce' ), bar: '#a7aaad' },
			}[ job.state ] || { cls: 'pend', label: S.label( job.state ), bar: '#a7aaad' }
		);
	}

	function destText( job ) {
		var targets = job.targets || [];
		return 1 === targets.length ? targets[ 0 ].name : sprintf( __( '%d stores', 'svmpforge-product-sync-for-woocommerce' ), targets.length );
	}

	function jobName( job ) {
		switch ( job.type ) {
			case 'initial_sync':
				return sprintf( __( 'Initial sync: %1$s → %2$s', 'svmpforge-product-sync-for-woocommerce' ), job.source_name, destText( job ) );
			case 'resync':
				return sprintf( __( 'Resync: %s', 'svmpforge-product-sync-for-woocommerce' ), destText( job ) );
			case 'apply_rules':
				return sprintf( __( 'Apply rules to existing copies: %s', 'svmpforge-product-sync-for-woocommerce' ), destText( job ) );
			default:
				return job.created_by ? __( 'Reconciliation', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Nightly reconciliation', 'svmpforge-product-sync-for-woocommerce' );
		}
	}

	function shortTitle( job ) {
		return typeLabel( job.type ) + ( job.number ? ' #' + job.number : '' );
	}

	function routeText( job ) {
		var names = ( job.targets || [] ).map( function ( t ) {
			return t.name;
		} );
		if ( 'reconcile' === job.type ) {
			return sprintf( __( 'Hub ↔ %s', 'svmpforge-product-sync-for-woocommerce' ), names.join( ', ' ) );
		}
		return job.source_name + ' → ' + names.join( ', ' );
	}

	var PHASE_TEXT = {
		discover: __( 'Finding the products to sync', 'svmpforge-product-sync-for-woocommerce' ),
		link: __( 'Matching existing products by SKU', 'svmpforge-product-sync-for-woocommerce' ),
		transfer: __( 'Copying products', 'svmpforge-product-sync-for-woocommerce' ),
		wait: __( 'Finishing the last items', 'svmpforge-product-sync-for-woocommerce' ),
		verify: __( 'Checking every copy', 'svmpforge-product-sync-for-woocommerce' ),
	};

	/** The line under the state pill. */
	function reasonOf( job ) {
		var t = job.totals || {};
		var note = job.note || {};
		switch ( job.state ) {
			case 'running':
				return job.slowed && job.slowed.length ? sprintf( __( '%s at reduced speed', 'svmpforge-product-sync-for-woocommerce' ), job.slowed.join( ', ' ) ) : PHASE_TEXT[ job.phase ] || '';
			case 'retrying':
				return job.error ? sprintf( __( 'Retrying: %s', 'svmpforge-product-sync-for-woocommerce' ), job.error.message ) : __( 'Retrying', 'svmpforge-product-sync-for-woocommerce' );
			case 'paused':
				if ( 'admin' !== job.pause_reason && job.pause_reason ) {
					return sprintf( __( 'Auto-paused: %s', 'svmpforge-product-sync-for-woocommerce' ), S.label( job.pause_reason ) );
				}
				return ( note.user ? sprintf( __( 'By %s', 'svmpforge-product-sync-for-woocommerce' ), note.user ) : __( 'Paused by an admin', 'svmpforge-product-sync-for-woocommerce' ) ) + ( note.note ? ': ' + note.note : '' );
			case 'queued':
				return job.start_after && Date.parse( job.start_after ) > Date.now()
					? sprintf( __( 'Scheduled for %s, in the quiet hours', 'svmpforge-product-sync-for-woocommerce' ), S.when( job.start_after ) )
					: __( 'Starts within a minute', 'svmpforge-product-sync-for-woocommerce' );
			case 'stalled':
				return sprintf( __( 'No progress for %s; resumes automatically', 'svmpforge-product-sync-for-woocommerce' ), S.since( job.last_progress_at || job.started_at, true ) );
			case 'completed_with_errors':
				return S.plural( t.failed_perm || 0, __( '%s item needs an admin', 'svmpforge-product-sync-for-woocommerce' ), __( '%s items need an admin', 'svmpforge-product-sync-for-woocommerce' ) );
			case 'completed':
				return 'reconcile' === job.type ? __( 'Every copy checked', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( 1 === ( t.succeeded || 0 ) + ( t.skipped || 0 ) ? __( '%s item synced', 'svmpforge-product-sync-for-woocommerce' ) : __( '%s items synced', 'svmpforge-product-sync-for-woocommerce' ), S.n( ( t.succeeded || 0 ) + ( t.skipped || 0 ) ) );
			case 'failed':
				return job.error ? sprintf( __( '%1$s (%2$s); can be resumed', 'svmpforge-product-sync-for-woocommerce' ), job.error.message, String( job.error.code || '' ).replace( /^SVMP-/, '' ) ) : __( 'Can be resumed', 'svmpforge-product-sync-for-woocommerce' );
			case 'cancelled':
				return note.user ? sprintf( __( 'By %1$s%2$s', 'svmpforge-product-sync-for-woocommerce' ), note.user, note.note ? ': ' + note.note : '' ) : __( 'Cancelled', 'svmpforge-product-sync-for-woocommerce' );
			default:
				return '';
		}
	}

	/** The row action next to "View", as in the mockup: [label, control]. */
	function mainAction( job ) {
		switch ( job.state ) {
			case 'running':
			case 'retrying':
				return [ __( 'Pause', 'svmpforge-product-sync-for-woocommerce' ), 'pause' ];
			case 'queued':
				return job.start_after && Date.parse( job.start_after ) > Date.now() ? [ __( 'Run now', 'svmpforge-product-sync-for-woocommerce' ), 'start' ] : [ __( 'Pause', 'svmpforge-product-sync-for-woocommerce' ), 'pause' ];
			case 'paused':
				return [ __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ), 'resume' ];
			case 'stalled':
				return [ __( 'Retry now', 'svmpforge-product-sync-for-woocommerce' ), 'recover' ];
			case 'completed_with_errors':
				return [ __( 'Retry failed', 'svmpforge-product-sync-for-woocommerce' ), 'restart' ];
			case 'failed':
				return [ __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ), 'restart' ];
			case 'cancelled':
				return [ __( 'Start again', 'svmpforge-product-sync-for-woocommerce' ), 'restart' ];
			default:
				return [ __( 'View report', 'svmpforge-product-sync-for-woocommerce' ), 'view' ];
		}
	}

	function control( job, action, reason ) {
		return S.post( '/admin/jobs/' + job.job_id + '/' + action, reason ? { reason: reason } : {} );
	}

	/** Poll with the server's ETag: a 304 keeps the previous data. */
	function etagPoll( path ) {
		return function ( previous ) {
			return S.api( path, { headers: previous && previous.__etag ? { 'If-None-Match': previous.__etag } : {} } ).then( function ( result ) {
				if ( result.notModified ) {
					return undefined;
				}
				var body = result.body || {};
				body.__etag = result.etag;
				return body;
			} );
		};
	}

	/** Seconds since the last successful poll, updated every second. */
	function useAge( data ) {
		var at = useRef( Date.now() );
		var tick = useState( 0 );
		useEffect(
			function () {
				at.current = Date.now();
			},
			[ data ]
		);
		useEffect( function () {
			var timer = window.setInterval( function () {
				tick[ 1 ]( function ( n ) {
					return n + 1;
				} );
			}, 1000 );
			return function () {
				window.clearInterval( timer );
			};
		}, [] );
		return Math.max( 0, Math.round( ( Date.now() - at.current ) / 1000 ) );
	}

	/* ================================================================ Jobs list */

	var VIEWS = [
		[ 'all', __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'queued', __( 'Queued', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'running', __( 'Running', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'paused', __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'stalled', __( 'Stalled', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'completed_with_errors', __( 'Completed with errors', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'completed', __( 'Completed', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'failed', __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'cancelled', __( 'Cancelled', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	function inView( job, view ) {
		return 'all' === view || job.state === view || ( 'running' === view && 'retrying' === job.state );
	}

	function runnerLine( runner ) {
		var r = runner || {};
		var ago = r.last_at ? S.timeAgo( r.last_at ) : '';
		switch ( r.kind ) {
			case 'worker':
				return html`<${ Fragment }><code>wp svmp worker</code> · ${ sprintf( __( 'last heartbeat %s', 'svmpforge-product-sync-for-woocommerce' ), ago ) }</${ Fragment }>`;
			case 'cron':
				return sprintf( __( 'Action Scheduler · last run %s', 'svmpforge-product-sync-for-woocommerce' ), ago );
			case 'console':
				return sprintf( __( 'This console keeps work moving · last run %s', 'svmpforge-product-sync-for-woocommerce' ), ago );
			default:
				return __( 'No background runner seen yet', 'svmpforge-product-sync-for-woocommerce' );
		}
	}

	function runnerPill( runner, active ) {
		var r = runner || {};
		if ( 'running' === r.state ) {
			return html`<span class="st ok">${ __( 'Running', 'svmpforge-product-sync-for-woocommerce' ) }</span>`;
		}
		return active > 0 ? html`<span class="st fail">${ __( 'Not running', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : html`<span class="st paus">${ __( 'Idle', 'svmpforge-product-sync-for-woocommerce' ) }</span>`;
	}

	function WorkerStrip( props ) {
		var o = props.overview;
		if ( ! o ) {
			return null;
		}
		var j = o.jobs || {};
		var q = o.queue || {};
		var parts = [ sprintf( __( '%d running', 'svmpforge-product-sync-for-woocommerce' ), j.running || 0 ), sprintf( __( '%d paused', 'svmpforge-product-sync-for-woocommerce' ), j.paused || 0 ) ];
		if ( j.queued ) {
			parts.push( sprintf( __( '%d queued', 'svmpforge-product-sync-for-woocommerce' ), j.queued ) );
		}
		if ( j.stalled ) {
			parts.push( sprintf( __( '%d stalled', 'svmpforge-product-sync-for-woocommerce' ), j.stalled ) );
		}
		return html`<section class="summary" aria-label=${ __( 'Worker status', 'svmpforge-product-sync-for-woocommerce' ) }>
			<div class="it"><span class="lbl">${ __( 'Background runner', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val" style="font-size: 18px">${ runnerPill( o.runner, j.active || 0 ) }</span><span class="sub">${ runnerLine( o.runner ) }</span></div>
			<div class="it"><span class="lbl">${ __( 'Active jobs', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( j.active || 0 ) }</span><span class="sub">${ parts.join( ' · ' ) }</span></div>
			<div class="it"><span class="lbl">${ __( 'Queued items', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( q.total || 0 ) }</span><span class="sub">${ sprintf( __( 'realtime %1$s · bulk %2$s · reconcile %3$s', 'svmpforge-product-sync-for-woocommerce' ), S.n( q.realtime || 0 ), S.n( q.bulk || 0 ), S.n( q.reconcile || 0 ) ) }</span></div>
			<div class="it"><span class="lbl">${ __( 'Realtime latency now', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ null === o.realtime_p95_s || undefined === o.realtime_p95_s ? '—' : S.seconds( o.realtime_p95_s ) }</span><span class="sub">${ o.realtime_n ? __( 'p95 over 5 min · not slowed by bulk jobs', 'svmpforge-product-sync-for-woocommerce' ) : __( 'No live changes in the last 5 min', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
			<div class="it"><span class="lbl">${ __( 'Throughput', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( Math.round( o.throughput_per_min || 0 ) ) }</span><span class="sub">${ __( 'items per minute, all jobs', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
		</section>`;
	}

	function Jobs() {
		var view = useState( 'all' );
		var typeDraft = useState( '' );
		var type = useState( '' );
		var bulk = useState( '' );
		var selected = useState( {} );
		var message = useState( null );
		var list = S.usePoll( etagPoll( '/admin/jobs?state=all' ), 5000, [] );
		var overview = S.usePoll(
			function () {
				return S.get( '/admin/jobs/overview' );
			},
			5000,
			[]
		);
		var age = useAge( list.data );
		var operate = S.boot.caps.operate;
		var jobs = ( ( list.data && list.data.jobs ) || [] ).filter( function ( job ) {
			return ! job.dry_run;
		} );
		var typed = jobs.filter( function ( job ) {
			return ! type[ 0 ] || job.type === type[ 0 ];
		} );
		var rows = typed.filter( function ( job ) {
			return inView( job, view[ 0 ] );
		} );
		var picked = rows.filter( function ( job ) {
			return selected[ 0 ][ job.job_id ];
		} );

		function act( job, action ) {
			if ( 'view' === action ) {
				S.go( 'jobs/' + job.job_id );
				return;
			}
			if ( 'cancel' === action && ! window.confirm( __( 'Cancel this job? Items in progress finish; products already synced stay on the stores.', 'svmpforge-product-sync-for-woocommerce' ) ) ) {
				return;
			}
			control( job, action )
				.then( function () {
					message[ 1 ]( null );
					list.reload();
					overview.reload();
				} )
				.catch( function ( error ) {
					message[ 1 ]( { kind: 'error', text: error.message } );
				} );
		}

		function applyBulk() {
			var action = bulk[ 0 ];
			if ( ! action || ! picked.length ) {
				return;
			}
			var allowed = {
				pause: [ 'queued', 'running', 'retrying', 'stalled' ],
				resume: [ 'paused' ],
				cancel: ACTIVE,
			}[ action ];
			var todo = picked.filter( function ( job ) {
				return allowed.indexOf( job.state ) >= 0;
			} );
			if ( 'cancel' === action && todo.length && ! window.confirm( sprintf( __( 'Cancel %d jobs?', 'svmpforge-product-sync-for-woocommerce' ), todo.length ) ) ) {
				return;
			}
			var done = 0;
			todo.reduce( function ( chain, job ) {
				return chain.then( function () {
					return control( job, action ).then( function () {
						done++;
					} );
				} );
			}, Promise.resolve() )
				.catch( function () {} )
				.then( function () {
					message[ 1 ]( { kind: done === picked.length ? 'success' : 'warning', text: sprintf( __( '%1$d of %2$d selected jobs changed. The others are not in a state that allows it.', 'svmpforge-product-sync-for-woocommerce' ), done, picked.length ) } );
					selected[ 1 ]( {} );
					list.reload();
					overview.reload();
				} );
		}

		var allChecked = rows.length > 0 && picked.length === rows.length;
		return html`<div class="wrap">
			<div class="head">
				<div><h2 class="wp-heading-inline">${ __( 'Background jobs', 'svmpforge-product-sync-for-woocommerce' ) }</h2>${ S.boot.caps.rules ? html`<a class="page-title-action" href="#/jobs/new">${ __( 'New sync', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }<p class="desc">${ __( "Initial syncs, resyncs and reconciliations run on the hub's background workers, not in your browser.", 'svmpforge-product-sync-for-woocommerce' ) } <span class="live"><i></i>${ sprintf( __( 'Updated %d s ago from the server', 'svmpforge-product-sync-for-woocommerce' ), age ) }</span></p></div>
			</div>
			${ list.error ? html`<div class="notice notice-error"><p>${ list.error.message }</p></div>` : null }
			${ message[ 0 ] ? html`<div class=${ 'notice notice-' + message[ 0 ].kind }><p>${ message[ 0 ].text }</p></div>` : null }

			<${ WorkerStrip } overview=${ overview.data } />

			<ul class="subsubsub" aria-label=${ __( 'Filter jobs by state', 'svmpforge-product-sync-for-woocommerce' ) }>${ VIEWS.map( function ( v ) {
				var n = typed.filter( function ( job ) {
					return inView( job, v[ 0 ] );
				} ).length;
				return html`<li key=${ v[ 0 ] }><a href="#" class=${ view[ 0 ] === v[ 0 ] ? 'current' : '' } aria-current=${ view[ 0 ] === v[ 0 ] ? 'page' : undefined } onClick=${ function ( event ) {
					event.preventDefault();
					view[ 1 ]( v[ 0 ] );
					selected[ 1 ]( {} );
				} }>${ v[ 1 ] } <span class="count">(${ S.n( n ) })</span></a></li>`;
			} ) }</ul>

			<div class="tablenav">
				${ operate
					? html`<${ Fragment }><select class="wp-input" aria-label=${ __( 'Bulk actions', 'svmpforge-product-sync-for-woocommerce' ) } value=${ bulk[ 0 ] } onChange=${ function ( e ) {
							bulk[ 1 ]( e.target.value );
						} }><option value="">${ __( 'Bulk actions', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="pause">${ __( 'Pause', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="resume">${ __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="cancel">${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</option></select><button type="button" class="button" disabled=${ ! bulk[ 0 ] || ! picked.length } onClick=${ applyBulk }>${ __( 'Apply', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`
					: null }
				<select class="wp-input" aria-label=${ __( 'Job type', 'svmpforge-product-sync-for-woocommerce' ) } value=${ typeDraft[ 0 ] } onChange=${ function ( e ) {
					typeDraft[ 1 ]( e.target.value );
				} }><option value="">${ __( 'All job types', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="initial_sync">${ typeLabel( 'initial_sync' ) }</option><option value="resync">${ typeLabel( 'resync' ) }</option><option value="apply_rules">${ typeLabel( 'apply_rules' ) }</option><option value="reconcile">${ typeLabel( 'reconcile' ) }</option></select><button type="button" class="button" onClick=${ function () {
					type[ 1 ]( typeDraft[ 0 ] );
					selected[ 1 ]( {} );
				} }>${ __( 'Filter', 'svmpforge-product-sync-for-woocommerce' ) }</button>
				<div class="tablenav-pages"><span>${ sprintf( 1 === rows.length ? __( '%d item', 'svmpforge-product-sync-for-woocommerce' ) : __( '%d items', 'svmpforge-product-sync-for-woocommerce' ), rows.length ) }</span></div>
			</div>
			<div class="tbl-wrap">
				<table class="widefat">
					<thead><tr><td class="check-column"><input type="checkbox" class="cb" aria-label=${ __( 'Select all', 'svmpforge-product-sync-for-woocommerce' ) } checked=${ allChecked } onChange=${ function () {
						var next = {};
						if ( ! allChecked ) {
							rows.forEach( function ( job ) {
								next[ job.job_id ] = true;
							} );
						}
						selected[ 1 ]( next );
					} } /></td><th scope="col">${ __( 'Job', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Source → destinations', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'State', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col" style="min-width: 220px">${ __( 'Progress', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Rate', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Started', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Last progress', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
					<tbody>
						${ rows.map( function ( job ) {
							var st = stateOf( job );
							var t = job.totals || {};
							var done = ( t.succeeded || 0 ) + ( t.skipped || 0 ) + ( t.failed_perm || 0 );
							var main = mainAction( job );
							var name = jobName( job );
							var running = 'running' === job.state || 'retrying' === job.state;
							var scheduled = 'queued' === job.state && job.start_after && Date.parse( job.start_after ) > Date.now();
							return html`<tr key=${ job.job_id } class=${ selected[ 0 ][ job.job_id ] ? 'sel' : '' }>
								<th scope="row" class="check-column"><input type="checkbox" class="cb" aria-label=${ sprintf( __( 'Select %s', 'svmpforge-product-sync-for-woocommerce' ), name ) } checked=${ !! selected[ 0 ][ job.job_id ] } onChange=${ function () {
									var next = Object.assign( {}, selected[ 0 ] );
									next[ job.job_id ] = ! next[ job.job_id ];
									selected[ 1 ]( next );
								} } /></th>
								<td class="column-primary"><strong><a href=${ '#/jobs/' + job.job_id }>${ name }</a></strong><div class="muted">${ typeLabel( job.type ) } · <code>${ job.job_id.slice( 0, 12 ) }…</code></div>
									<div class="row-actions"><span><a href=${ '#/jobs/' + job.job_id }>${ __( 'View', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>${ operate && 'view' !== main[ 1 ] ? html`<span><a href="#" onClick=${ function ( e ) {
										e.preventDefault();
										act( job, main[ 1 ] );
									} }>${ main[ 0 ] }</a></span>` : null }${ operate && ACTIVE.indexOf( job.state ) >= 0 ? html`<span class="trash"><a href="#" onClick=${ function ( e ) {
										e.preventDefault();
										act( job, 'cancel' );
									} }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</a></span>` : null }</div></td>
								<td>${ routeText( job ) }</td>
								<td><span class=${ 'st ' + st.cls }>${ st.label }</span><div class="muted" style="font-size: 12px; margin-top: 3px">${ reasonOf( job ) }</div></td>
								<td><div class="row" style="justify-content: space-between; font-size: 12px"><span>${ t.eligible ? sprintf( 1 === t.eligible ? __( '%1$s of %2$s item', 'svmpforge-product-sync-for-woocommerce' ) : __( '%1$s of %2$s items', 'svmpforge-product-sync-for-woocommerce' ), S.n( done ), S.n( t.eligible ) ) : '-' }</span><strong>${ ( job.percent || 0 ).toFixed( 1 ).replace( /\.0$/, '' ) }%</strong></div><div class="prog" style="margin-top: 4px"><span style=${ 'width: ' + ( job.percent || 0 ) + '%; background: ' + st.bar }></span></div></td>
								<td>${ running && null !== job.rate_per_min ? S.n( Math.round( job.rate_per_min ) ) + '/min' : '-' }</td>
								<td style="white-space: nowrap">${ scheduled ? S.when( job.start_after ) : S.when( job.started_at || job.created_at ) }</td>
								<td style="white-space: nowrap">${ running ? S.timeAgo( job.last_progress_at ) : job.last_progress_at ? S.when( job.last_progress_at ).replace( /^Today /, '' ) : '-' }</td>
							</tr>`;
						} ) }
					</tbody>
				</table>
				${ ! rows.length && list.data
					? html`<div style="padding: 40px 16px; text-align: center"><p><strong>${ __( 'No jobs in this state.', 'svmpforge-product-sync-for-woocommerce' ) }</strong></p><p class="muted">${ __( 'Start an initial sync from', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/jobs/new">${ __( 'New sync', 'svmpforge-product-sync-for-woocommerce' ) }</a>. ${ __( 'Day-to-day product changes don’t need a job: they sync automatically.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
					: null }
			</div>
			<p class="help">${ __( 'Progress comes from counters saved on the hub. If a worker stops, for example after a server restart or a PHP time limit, the watchdog marks the job “Stalled” within 3 minutes and resumes it from its last checkpoint once a worker is available.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
		</div>`;
	}

	/* ================================================================ Job detail */

	var LINE_COLORS = [ '#2271b1', '#eb6834', '#1baf7a', '#6250d6', '#dba617', '#d63638' ];

	var SKIP_LABELS = {
		type: __( 'Unsupported product type', 'svmpforge-product-sync-for-woocommerce' ),
		excluded: __( 'Copies from another website', 'svmpforge-product-sync-for-woocommerce' ),
		too_large: __( 'Too large to sync', 'svmpforge-product-sync-for-woocommerce' ),
		type_filter: __( 'Product type not selected', 'svmpforge-product-sync-for-woocommerce' ),
		status: __( 'Draft or private', 'svmpforge-product-sync-for-woocommerce' ),
		category: __( 'Excluded category', 'svmpforge-product-sync-for-woocommerce' ),
		tag: __( 'Excluded tag', 'svmpforge-product-sync-for-woocommerce' ),
		brand: __( 'Excluded brand', 'svmpforge-product-sync-for-woocommerce' ),
		ids: __( 'Excluded product ID', 'svmpforge-product-sync-for-woocommerce' ),
		sku: __( 'Excluded SKU', 'svmpforge-product-sync-for-woocommerce' ),
		filter: __( 'Outside the selection', 'svmpforge-product-sync-for-woocommerce' ),
	};

	function phases( job ) {
		var order = [ 'discover', 'link', 'transfer', 'wait', 'verify', 'done' ];
		var at = order.indexOf( job.phase );
		var final = [ 'completed', 'completed_with_errors' ].indexOf( job.state ) >= 0;
		var stopped = [ 'failed', 'cancelled' ].indexOf( job.state ) >= 0;
		var st = stateOf( job );
		var opts = job.options || {};
		var target = ( job.targets || [] )[ 0 ] || {};
		var linkUsed = 'initial_sync' === job.type && false !== opts.link_existing;
		var verifyUsed = false !== opts.verify && ! job.dry_run;
		var linked = 0;
		var review = 0;
		( job.targets || [] ).forEach( function ( t ) {
			linked += ( t.dry_run ? t.dry_run.would_link : t.linked ) || 0;
			review += t.needs_review || 0;
		} );
		function done( p ) {
			return Object.assign( p, { state: __( 'Done', 'svmpforge-product-sync-for-woocommerce' ), cls: 'ok', color: '#00a32a' } );
		}
		function waiting( p ) {
			return Object.assign( p, { state: stopped ? __( 'Not run', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Waiting', 'svmpforge-product-sync-for-woocommerce' ), cls: 'paus', color: '#dcdcde' } );
		}
		function current( p ) {
			return Object.assign( p, { state: st.label, cls: st.cls, color: stopped ? '#d63638' : '#2271b1' } );
		}
		function step( n, name, from, to, note ) {
			var p = { n: n, name: name, note: note };
			if ( final || at > to ) {
				return done( p );
			}
			if ( at >= from && at <= to ) {
				return current( p );
			}
			return waiting( p );
		}
		function parallel( n, name, note, live ) {
			var p = { n: n, name: name, note: note };
			if ( final || at >= 4 || null === live ) {
				return done( p );
			}
			if ( at >= 2 && ! stopped ) {
				return Object.assign( p, { state: live, cls: 'proc', color: '#72aee6' } );
			}
			return waiting( p );
		}
		var tot = job.totals || {};
		// Every product's fields are on its store; only images (or the check) are left.
		var fieldsDone = 3 === at && 0 === ( tot.pending || 0 ) + ( tot.processing || 0 ) + ( tot.retrying || 0 );
		var images = ( tot.media_done || 0 ) + ( tot.media_pending || 0 ) + ( tot.media_failed || 0 );
		var mediaNote = images
			? sprintf( __( '%1$s of %2$s images copied', 'svmpforge-product-sync-for-woocommerce' ), S.n( tot.media_done || 0 ), S.n( images ) ) + ( tot.media_failed ? ' · ' + sprintf( __( '%s could not be copied', 'svmpforge-product-sync-for-woocommerce' ), S.n( tot.media_failed ) ) : '' )
			: __( 'Lower share, never blocks fields', 'svmpforge-product-sync-for-woocommerce' );
		var media = tot.media_pending > 0 ? __( 'Copying images', 'svmpforge-product-sync-for-woocommerce' ) : fieldsDone ? null : __( 'Running in parallel', 'svmpforge-product-sync-for-woocommerce' );
		return [
			step( 1, __( 'Discover', 'svmpforge-product-sync-for-woocommerce' ), 0, 0, sprintf( __( '%s found', 'svmpforge-product-sync-for-woocommerce' ), S.n( job.discovered || 0 ) ) ),
			linkUsed
				? step( 2, __( 'Link existing', 'svmpforge-product-sync-for-woocommerce' ), 1, 1, sprintf( __( '%1$s linked by SKU, %2$s need review', 'svmpforge-product-sync-for-woocommerce' ), S.n( linked ), S.n( review ) ) )
				: { n: 2, name: __( 'Link existing', 'svmpforge-product-sync-for-woocommerce' ), state: __( 'Not used', 'svmpforge-product-sync-for-woocommerce' ), cls: 'excl', color: '#dcdcde', note: __( 'This job type does not link', 'svmpforge-product-sync-for-woocommerce' ) },
			fieldsDone
				? done( { n: 3, name: __( 'Fields', 'svmpforge-product-sync-for-woocommerce' ), note: __( 'All batches finished', 'svmpforge-product-sync-for-woocommerce' ) } )
				: step( 3, __( 'Fields', 'svmpforge-product-sync-for-woocommerce' ), 2, 3, final ? __( 'All batches finished', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( '%s of items', 'svmpforge-product-sync-for-woocommerce' ), ( job.percent || 0 ).toFixed( 1 ) + '%' ) ),
			parallel( 4, __( 'Media', 'svmpforge-product-sync-for-woocommerce' ), mediaNote, media ),
			parallel( 5, __( 'Catch-up', 'svmpforge-product-sync-for-woocommerce' ), __( 'Changes during the job go as realtime updates', 'svmpforge-product-sync-for-woocommerce' ), __( 'Continuous', 'svmpforge-product-sync-for-woocommerce' ) ),
			verifyUsed
				? step( 6, __( 'Verify', 'svmpforge-product-sync-for-woocommerce' ), 4, 4, target.verify ? sprintf( __( '%1$s checked, %2$s missing', 'svmpforge-product-sync-for-woocommerce' ), S.n( target.verify.checked || 0 ), S.n( target.verify.missing || 0 ) ) : __( 'Digest comparison per store', 'svmpforge-product-sync-for-woocommerce' ) )
				: { n: 6, name: __( 'Verify', 'svmpforge-product-sync-for-woocommerce' ), state: __( 'Not used', 'svmpforge-product-sync-for-woocommerce' ), cls: 'excl', color: '#dcdcde', note: job.dry_run ? __( 'A dry run writes nothing to check', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Switched off for this job', 'svmpforge-product-sync-for-woocommerce' ) },
		];
	}

	function historyLine( h ) {
		var d = h.details || {};
		var who = h.user || __( 'an admin', 'svmpforge-product-sync-for-woocommerce' );
		switch ( h.action ) {
			case 'job.create':
				return [ d.dry_run ? sprintf( __( 'Dry run created by %s from the setup wizard', 'svmpforge-product-sync-for-woocommerce' ), who ) : sprintf( __( 'Job created by %s', 'svmpforge-product-sync-for-woocommerce' ), who ) + ( d.start_after ? ' ' + sprintf( __( '(starts %s)', 'svmpforge-product-sync-for-woocommerce' ), S.when( d.start_after ) ) : '' ), '#2271b1' ];
			case 'job.discovered':
				return [ sprintf( __( 'Discovery finished: %1$s, %2$s eligible, %3$s skipped', 'svmpforge-product-sync-for-woocommerce' ), S.plural( d.discovered || 0, __( '%s product', 'svmpforge-product-sync-for-woocommerce' ), __( '%s products', 'svmpforge-product-sync-for-woocommerce' ) ), S.plural( d.eligible || 0, __( '%s item', 'svmpforge-product-sync-for-woocommerce' ), __( '%s items', 'svmpforge-product-sync-for-woocommerce' ) ), S.n( d.skipped || 0 ) ), '#00a32a' ];
			case 'job.linked':
				return [ sprintf( __( 'Linking finished: %s existing products matched by SKU', 'svmpforge-product-sync-for-woocommerce' ), S.n( d.linked || 0 ) ) + ( d.needs_review ? ', ' + sprintf( __( '%s need review', 'svmpforge-product-sync-for-woocommerce' ), S.n( d.needs_review ) ) : '' ), '#00a32a' ];
			case 'job.transferred':
				return [ __( 'Every product was handed to the delivery queue', 'svmpforge-product-sync-for-woocommerce' ), '#00a32a' ];
			case 'job.verified':
				return [ sprintf( __( 'Verification: %1$s missing, %2$s outdated; %3$s queued again', 'svmpforge-product-sync-for-woocommerce' ), S.n( d.missing || 0 ), S.n( d.behind || 0 ), S.n( d.queued || 0 ) ), '#00a32a' ];
			case 'job.finished':
				if ( d.dry_run ) {
					return [ __( 'Dry run finished: nothing was written to any store', 'svmpforge-product-sync-for-woocommerce' ), '#00a32a' ];
				}
				if ( 'completed' === d.state ) {
					return [ S.plural( ( d.succeeded || 0 ) + ( d.skipped || 0 ), __( 'Finished: %s item synced', 'svmpforge-product-sync-for-woocommerce' ), __( 'Finished: %s items synced', 'svmpforge-product-sync-for-woocommerce' ) ), '#00a32a' ];
				}
				return [
					[
						d.failed ? S.plural( d.failed, __( 'Finished with errors: %s item needs an admin', 'svmpforge-product-sync-for-woocommerce' ), __( 'Finished with errors: %s items need an admin', 'svmpforge-product-sync-for-woocommerce' ) ) : S.plural( ( d.succeeded || 0 ) + ( d.skipped || 0 ), __( 'Finished with errors: %s item synced', 'svmpforge-product-sync-for-woocommerce' ), __( 'Finished with errors: %s items synced', 'svmpforge-product-sync-for-woocommerce' ) ),
						d.images_failed ? S.plural( d.images_failed, __( '%s image could not be copied', 'svmpforge-product-sync-for-woocommerce' ), __( '%s images could not be copied', 'svmpforge-product-sync-for-woocommerce' ) ) : '',
					]
						.filter( Boolean )
						.join( ', ' ),
					'#dba617',
				];
			case 'job.paused':
				return [ sprintf( __( 'Paused by %s', 'svmpforge-product-sync-for-woocommerce' ), who ) + ( d.note ? ': “' + d.note + '”' : '' ), '#dba617' ];
			case 'job.queued':
				if ( 'paused' === d.from ) {
					return [ sprintf( __( 'Resumed by %s from the checkpoint', 'svmpforge-product-sync-for-woocommerce' ), who ), '#2271b1' ];
				}
				if ( 'stalled' === d.from ) {
					return [ __( 'Recovered: queued again from its last checkpoint, nothing repeated', 'svmpforge-product-sync-for-woocommerce' ), '#2271b1' ];
				}
				return [ sprintf( __( 'Started again by %s', 'svmpforge-product-sync-for-woocommerce' ), who ), '#2271b1' ];
			case 'job.cancelled':
				return [ sprintf( __( 'Cancelled by %s', 'svmpforge-product-sync-for-woocommerce' ), who ) + ( d.note ? ': “' + d.note + '”' : '' ), '#d63638' ];
			case 'job.stalled':
				return [ __( 'Watchdog: no progress for 3 min and the lease expired → Stalled', 'svmpforge-product-sync-for-woocommerce' ) + ( h.repeats > 1 ? ' ' + sprintf( __( '(%1$s times, until %2$s)', 'svmpforge-product-sync-for-woocommerce' ), S.n( h.repeats ), S.hm( h.last_at ) ) : '' ), '#d63638' ];
			case 'job.failed':
				return [ sprintf( __( 'Failed: %s', 'svmpforge-product-sync-for-woocommerce' ), d.message || '' ), '#d63638' ];
			case 'job.start_now':
				return [ sprintf( __( 'Started now by %s instead of in the quiet hours', 'svmpforge-product-sync-for-woocommerce' ), who ), '#2271b1' ];
			default:
				return [ S.label( String( h.action ).replace( /^job\./, '' ) ), '#8c8f94' ];
		}
	}

	function Throughput( props ) {
		var targets = props.targets || [];
		var series = targets.map( function ( t ) {
			return t.throughput || [];
		} );
		var len = 0;
		var top = 0;
		series.forEach( function ( s ) {
			len = Math.max( len, s.length );
			s.forEach( function ( p ) {
				top = Math.max( top, p.n );
			} );
		} );
		var ymax = Math.max( 10, Math.ceil( ( top * 1.15 ) / 10 ) * 10 );
		var first = null;
		var last = null;
		series.forEach( function ( s ) {
			if ( s.length ) {
				first = first && first < s[ 0 ].t ? first : s[ 0 ].t;
				last = last && last > s[ s.length - 1 ].t ? last : s[ s.length - 1 ].t;
			}
		} );
		var slowed = targets.filter( function ( t ) {
			return t.lane && t.lane.slowed;
		} );
		var line = function ( s ) {
			return s
				.map( function ( p, i ) {
					return ( ( s.length <= 1 ? 0 : i / ( s.length - 1 ) ) * 600 ).toFixed( 1 ) + ',' + ( 170 - ( p.n / ymax ) * 170 ).toFixed( 1 );
				} )
				.join( ' ' );
		};
		return html`<div class="card">
			<div class="card-h"><div><h2>${ __( 'Throughput, last 60 minutes', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Items synced per minute, by store', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><div class="legend">${ targets.map( function ( t, i ) {
				return html`<span key=${ t.site_id }><i class="sw" style=${ 'background: ' + LINE_COLORS[ i % LINE_COLORS.length ] }></i>${ t.name }</span>`;
			} ) }</div></div>
			<div class="card-b">
				<div style="position: relative; height: 170px; border-bottom: 1px solid #dcdcde">
					<div class="gridlines"><div></div><div></div><div></div></div>
					<svg viewBox="0 0 600 170" preserveAspectRatio="none" width="100%" height="170" role="img" aria-label=${ targets.map( function ( t ) {
						return sprintf( __( '%1$s about %2$s items per minute', 'svmpforge-product-sync-for-woocommerce' ), t.name, S.n( Math.round( t.rate_per_min || 0 ) ) );
					} ).join( ', ' ) } style="position: absolute; inset: 0px">
						${ series.map( function ( s, i ) {
							return s.length > 1 ? html`<polyline key=${ i } points=${ line( s ) } fill="none" stroke=${ LINE_COLORS[ i % LINE_COLORS.length ] } stroke-width="2" vector-effect="non-scaling-stroke"></polyline>` : null;
						} ) }
					</svg>
					<span style="position: absolute; left: 4px; top: 2px; font-size: 11px; color: #50575e">${ ymax }/min</span>
					${ len < 2 ? html`<p class="muted" style="position: absolute; top: 70px; left: 0; right: 0; text-align: center; margin: 0">${ __( 'The chart fills in minute by minute while the job runs.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
				</div>
				<div class="xax"><span style="text-align: left">${ first ? S.hm( first ) : '' }</span><span>${ slowed.length ? sprintf( __( '%s slowed down automatically', 'svmpforge-product-sync-for-woocommerce' ), slowed.map( function ( t ) {
					return t.name;
				} ).join( ', ' ) ) : '' }</span><span style="text-align: right">${ last ? S.hm( last ) : '' }</span></div>
			</div>
		</div>`;
	}

	function DestinationCard( props ) {
		var t = props.target;
		var job = props.job;
		var lane = t.lane || {};
		var done = ( t.succeeded || 0 ) + ( t.skipped || 0 );
		var images = ( t.media_done || 0 ) + ( t.media_pending || 0 ) + ( t.media_failed || 0 );
		var existing = ( t.linked || 0 ) > 0 || ( t.dry_run && t.dry_run.existing_copies > 0 );
		var running = 'running' === job.state || 'retrying' === job.state;
		var st = running && lane.slowed ? { cls: 'pend', label: __( 'Running at reduced speed', 'svmpforge-product-sync-for-woocommerce' ) } : stateOf( { state: [ 'completed', 'completed_with_errors', 'failed', 'cancelled', 'paused', 'stalled' ].indexOf( job.state ) >= 0 ? job.state : t.state || job.state } );
		var perItem = lane.latency_p95_ms && lane.batch_size ? ( lane.latency_p95_ms / 1000 / Math.max( 1, lane.batch_size ) ).toFixed( 2 ) + ' s' : '—';
		var preset = { shared: __( 'Shared hosting preset', 'svmpforge-product-sync-for-woocommerce' ), managed: __( 'Managed WP preset', 'svmpforge-product-sync-for-woocommerce' ), vps: __( 'VPS preset', 'svmpforge-product-sync-for-woocommerce' ), custom: __( 'custom', 'svmpforge-product-sync-for-woocommerce' ) }[ lane.preset ] || lane.preset || '';
		var cap = lane.batch_size ? lane.batch_size + ' · ' + lane.concurrency + ( lane.slowed ? ' ' + sprintf( __( '(reduced from %1$d · %2$d)', 'svmpforge-product-sync-for-woocommerce' ), lane.full_batch, lane.full_concurrency ) : preset ? ' (' + preset + ')' : '' ) : '—';
		return html`<div class="card">
			<div class="card-h"><div><h2>${ t.name }</h2><p>${ ( existing ? __( 'Existing store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'New store', 'svmpforge-product-sync-for-woocommerce' ) ) + ' · ' + ( 'two_way' === t.mode ? __( 'two-way', 'svmpforge-product-sync-for-woocommerce' ) : __( 'one-way', 'svmpforge-product-sync-for-woocommerce' ) ) + ' · ' + ( existing ? __( 'linking + updating', 'svmpforge-product-sync-for-woocommerce' ) : __( 'creating products', 'svmpforge-product-sync-for-woocommerce' ) ) }</p></div><span class=${ 'st ' + st.cls }>${ st.label }</span></div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 10px">
				<div class="row" style="justify-content: space-between"><span><strong style="font-size: 18px">${ S.n( done ) }</strong> ${ sprintf( 1 === t.eligible ? __( 'of %s item', 'svmpforge-product-sync-for-woocommerce' ) : __( 'of %s items', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.eligible || 0 ) ) }</span><strong>${ ( t.percent || 0 ).toFixed( 1 ) }%</strong></div>
				<div class="prog" style="height: 10px"><span style=${ 'width: ' + ( t.percent || 0 ) + '%; background: #00a32a' }></span></div>
				<dl class="kv" style="grid-template-columns: 1fr 1fr 1fr 1fr; gap: 6px 10px; font-size: 12.5px"><dt>${ __( 'Rate', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ null === t.rate_per_min || undefined === t.rate_per_min ? '—' : S.n( Math.round( t.rate_per_min ) ) + '/min' }</dd><dt>${ __( 'Avg per item', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ perItem }</dd><dt>${ __( 'Batch · parallel', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ cap }</dd><dt>${ __( 'Retrying / failed', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ S.n( t.retrying || 0 ) } / ${ S.n( t.failed_perm || 0 ) }</dd><dt>${ __( 'Media phase', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ images ? sprintf( __( '%1$s of %2$s images', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.media_done || 0 ), S.n( images ) ) + ( t.media_failed ? ', ' + sprintf( __( '%s failed', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.media_failed ) ) : '' ) : '—' }</dd><dt>${ __( 'Checkpoint', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd class="mono">${ props.position ? sprintf( __( 'product ID > %s', 'svmpforge-product-sync-for-woocommerce' ), S.n( props.position ) ) : '—' }</dd></dl>
				${ running && lane.slowed
					? html`<div class="notice notice-warning"><p>${ sprintf( __( 'Slowed down automatically%1$s%2$s. Speed goes back up after 5 healthy batches in a row.', 'svmpforge-product-sync-for-woocommerce' ), lane.changed_at ? ' ' + sprintf( __( 'at %s', 'svmpforge-product-sync-for-woocommerce' ), S.hm( lane.changed_at ) ) : '', lane.load_hint ? ' ' + sprintf( __( 'after a load hint (%s)', 'svmpforge-product-sync-for-woocommerce' ), lane.load_hint ) : lane.error_rate > 0 ? ' ' + __( 'after errors from the store', 'svmpforge-product-sync-for-woocommerce' ) : '' ) }</p></div>`
					: null }
			</div>
		</div>`;
	}

	function JobDetail( props ) {
		var id = props.route[ 1 ];
		var moving = useState( true );
		var restSeen = useRef( 0 );
		var poll = S.usePoll(
			function () {
				return S.get( '/admin/jobs/' + id );
			},
			moving[ 0 ] ? 2000 : 8000,
			[ id, moving[ 0 ] ]
		);
		var overview = S.usePoll(
			function () {
				return S.get( '/admin/jobs/overview' );
			},
			10000,
			[]
		);
		var dialog = useState( '' );
		var reason = useState( '' );
		var busy = useState( false );
		var problem = useState( null );
		var job = poll.data;
		var age = useAge( job );
		var active = !! job && ( 'queued' === job.state || 'running' === job.state || 'retrying' === job.state || 'stalled' === job.state ) && ! ( job.start_after && Date.parse( job.start_after ) > Date.now() );
		useEffect(
			function () {
				if ( job && active !== moving[ 0 ] ) {
					moving[ 1 ]( active );
				}
			},
			[ active ]
		);
		S.useHeader( { crumbs: [ { label: __( 'Jobs', 'svmpforge-product-sync-for-woocommerce' ), href: '#/jobs' }, { label: job ? shortTitle( job ) : __( 'Job', 'svmpforge-product-sync-for-woocommerce' ) } ] } );
		S.useDrive( active );

		if ( ! job ) {
			return html`<div class="wrap">${ poll.error ? html`<div class="notice notice-error"><p>${ 404 === poll.error.status ? __( 'This job does not exist (any more).', 'svmpforge-product-sync-for-woocommerce' ) : poll.error.message }</p><div class="acts"><a class="button" href="#/jobs">${ __( 'Back to jobs', 'svmpforge-product-sync-for-woocommerce' ) }</a></div></div>` : html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>`;
		}

		function run( action, note ) {
			busy[ 1 ]( true );
			problem[ 1 ]( null );
			return control( job, action, note )
				.then( function () {
					dialog[ 1 ]( '' );
					reason[ 1 ]( '' );
					poll.reload();
				} )
				.catch( function ( error ) {
					problem[ 1 ]( error.message );
				} )
				.then( function () {
					busy[ 1 ]( false );
				} );
		}

		var st = stateOf( job );
		var t = job.totals || {};
		var targets = job.targets || [];
		var operate = S.boot.caps.operate;
		var running = 'running' === job.state || 'retrying' === job.state;
		var canPause = operate && [ 'queued', 'running', 'retrying' ].indexOf( job.state ) >= 0;
		var canResume = operate && [ 'paused', 'stalled' ].indexOf( job.state ) >= 0;
		var canCancel = operate && ACTIVE.indexOf( job.state ) >= 0;
		var notEligible = 0;
		var reasons = ( targets[ 0 ] && targets[ 0 ].skipped_by_reason ) || {};
		Object.keys( reasons ).forEach( function ( k ) {
			notEligible += reasons[ k ] || 0;
		} );
		var eligibleEach = targets.length ? targets[ 0 ].eligible || 0 : 0;
		var parallel = 0;
		targets.forEach( function ( x ) {
			parallel += ( x.lane && x.lane.concurrency ) || 0;
		} );
		var whole = Math.max( 1, t.eligible || 0 );
		var doneN = ( t.succeeded || 0 ) + ( t.skipped || 0 );
		var images = ( t.media_done || 0 ) + ( t.media_pending || 0 ) + ( t.media_failed || 0 );
		// Nothing is being sent: what is left waits for its next try. A retry going out right now
		// does not make the notice blink: it stays for 10 s.
		var resting = running && 'wait' === job.phase && !! job.next_retry_at;
		if ( resting && 0 === job.sending ) {
			restSeen.current = Date.now();
		}
		resting = resting && Date.now() - restSeen.current < 10000;
		var w = function ( n ) {
			return Math.min( 100, ( 100 * n ) / whole ).toFixed( 2 );
		};
		var eta = 'done' === job.eta_state ? __( 'Done', 'svmpforge-product-sync-for-woocommerce' ) : 'paused' === job.state ? __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ) : null === job.eta_s || undefined === job.eta_s ? __( 'Calculating…', 'svmpforge-product-sync-for-woocommerce' ) : S.duration( job.eta_s );
		var history = job.history || [];
		var lastDay = '';
		var skipRows = Object.keys( reasons )
			.filter( function ( k ) {
				return reasons[ k ] > 0;
			} )
			.map( function ( k ) {
				return { key: k, name: SKIP_LABELS[ k ] || S.label( k ), count: reasons[ k ] };
			} );
		if ( t.skipped > 0 ) {
			skipRows.push( { key: 'delivery', name: __( 'Already up to date or excluded by rules', 'svmpforge-product-sync-for-woocommerce' ), count: t.skipped } );
		}
		skipRows.sort( function ( a, b ) {
			return b.count - a.count;
		} );
		var o = overview.data || {};
		var runner = o.runner || {};
		var lease = job.lease || {};
		var leaseText = lease.until ? ( Date.parse( lease.until ) > Date.now() ? sprintf( __( 'Held by %1$s until %2$s', 'svmpforge-product-sync-for-woocommerce' ), String( lease.owner || '' ).split( ':' ).slice( 0, 2 ).join( ':' ), S.clock( lease.until ) ) : sprintf( __( 'Expired %s', 'svmpforge-product-sync-for-woocommerce' ), S.clock( lease.until ) ) ) : __( 'Free', 'svmpforge-product-sync-for-woocommerce' );
		var reserved = targets.length && targets[ 0 ].lane && targets[ 0 ].lane.concurrency ? sprintf( __( '1 of %d slots reserved for live changes on each store', 'svmpforge-product-sync-for-woocommerce' ), Math.max( 2, targets[ 0 ].lane.concurrency ) ) : __( 'One slot per store is kept for live changes', 'svmpforge-product-sync-for-woocommerce' );
		var q = o.queue || {};

		return html`<div class="wrap">
			<div class="notice notice-info"><p><strong>${ __( 'This job runs in the background on the hub.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ __( 'You can leave this page, close the browser or log out. Processing continues, and this page shows the latest saved progress whenever you come back.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			${ job.dry_run ? html`<div class="notice notice-info"><p><strong>${ __( 'This is a dry run.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ __( 'It only counted what a sync would do. Nothing was written to any store.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
			${ 'stalled' === job.state
				? html`<div class="notice notice-error" role="status"><p><strong>${ __( 'Stalled: awaiting recovery.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ sprintf( __( 'No progress for %1$s and the worker lease expired%2$s. Cause: the hub\'s background runner has not run since %3$s. The job resumes from its last checkpoint as soon as the runner is back. Nothing is lost or repeated.', 'svmpforge-product-sync-for-woocommerce' ), S.since( job.last_progress_at || job.started_at ), lease.until ? ' ' + sprintf( __( 'at %s', 'svmpforge-product-sync-for-woocommerce' ), S.clock( lease.until ) ) : '', runner.last_at ? S.hm( runner.last_at ) : __( 'a while', 'svmpforge-product-sync-for-woocommerce' ) ) }</p><div class="acts"><a class="button" href="#/performance">${ __( 'Check runner', 'svmpforge-product-sync-for-woocommerce' ) }</a>${ operate ? html`<button type="button" class="button button-primary" disabled=${ busy[ 0 ] } onClick=${ function () {
						run( 'recover' );
					} }>${ __( 'Try to recover now', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }</div></div>`
				: null }
			${ 'paused' === job.state
				? html`<div class="notice notice-warning" role="status"><p><strong>${ job.note && job.note.user ? sprintf( __( 'Paused by %1$s at %2$s', 'svmpforge-product-sync-for-woocommerce' ), job.note.user, S.hm( job.note.at ) ) : __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ) }</strong>${ job.note && job.note.note ? ': “' + job.note.note + '”' : '' }. ${ __( 'Realtime updates for already linked products keep flowing. Bulk work resumes from the checkpoint.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
				: null }
			${ resting
				? html`<div class="notice notice-info" role="status"><p><strong>${ sprintf( __( 'Waiting to try again at %s.', 'svmpforge-product-sync-for-woocommerce' ), S.clock( job.next_retry_at ) ) }</strong> ${ __( 'Items with temporary errors are tried again by themselves; the latest errors are listed under “Recent errors and retries”.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
				: null }
			${ 'completed_with_errors' === job.state
				? html`<div class="notice notice-warning" role="status"><p><strong>${ __( 'Completed with errors.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ sprintf( __( '%1$s of %2$s items synced.', 'svmpforge-product-sync-for-woocommerce' ), S.n( doneN ), S.n( t.eligible || 0 ) ) }${ t.failed_perm ? ' ' + sprintf( __( '%s items need an admin (listed under Errors).', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.failed_perm ) ) : '' }${ t.media_failed ? ' ' + sprintf( __( '%s images could not be copied.', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.media_failed ) ) : '' }${ targets[ 0 ] && targets[ 0 ].verify ? ' ' + sprintf( __( 'Verification found %s missing products.', 'svmpforge-product-sync-for-woocommerce' ), S.n( targets.reduce( function ( n, x ) {
						return n + ( ( x.verify && x.verify.missing ) || 0 );
					}, 0 ) ) ) : '' }</p><div class="acts"><a class="button" href="#/failures">${ __( 'Open failed items', 'svmpforge-product-sync-for-woocommerce' ) }</a>${ operate ? html`<button type="button" class="button" disabled=${ busy[ 0 ] } onClick=${ function () {
						run( 'restart' );
					} }>${ __( 'Retry failed items', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }</div></div>`
				: null }
			${ 'completed' === job.state && ! job.dry_run ? html`<div class="notice notice-success" role="status"><p><strong>${ __( 'Completed.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ S.plural( doneN, __( '%s item is on its store.', 'svmpforge-product-sync-for-woocommerce' ), __( '%s items are on their stores.', 'svmpforge-product-sync-for-woocommerce' ) ) } ${ __( 'From now on every change syncs automatically.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
			${ 'failed' === job.state
				? html`<div class="notice notice-error" role="status"><p><strong>${ __( 'Failed.', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ job.error ? job.error.message : '' } ${ __( 'It can be resumed from its checkpoint.', 'svmpforge-product-sync-for-woocommerce' ) }</p>${ operate ? html`<div class="acts"><button type="button" class="button button-primary" disabled=${ busy[ 0 ] } onClick=${ function () {
						run( 'restart' );
					} }>${ __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>` : null }</div>`
				: null }
			${ 'queued' === job.state && job.start_after && Date.parse( job.start_after ) > Date.now()
				? html`<div class="notice notice-info" role="status"><p><strong>${ sprintf( __( 'Scheduled for %s.', 'svmpforge-product-sync-for-woocommerce' ), S.when( job.start_after ) ) }</strong> ${ __( 'It starts in the quiet hours by itself.', 'svmpforge-product-sync-for-woocommerce' ) }</p>${ operate ? html`<div class="acts"><button type="button" class="button" disabled=${ busy[ 0 ] } onClick=${ function () {
						run( 'start' );
					} }>${ __( 'Start now', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>` : null }</div>`
				: null }
			${ problem[ 0 ] && ! dialog[ 0 ] ? html`<div class="notice notice-error"><p>${ problem[ 0 ] }</p></div>` : null }

			<div class="head">
				<div>
					<div class="row" style="gap: 8px"><h2 class="wp-heading-inline">${ jobName( job ) }</h2><span class=${ 'st ' + st.cls }>${ st.label }</span></div>
					<p class="desc">${ __( 'Job', 'svmpforge-product-sync-for-woocommerce' ) } <code>${ job.job_id.slice( 0, 12 ) }…</code> · ${ job.created_by_name ? sprintf( __( 'started by %1$s, %2$s', 'svmpforge-product-sync-for-woocommerce' ), job.created_by_name, S.dateTime( job.started_at || job.created_at ) ) : sprintf( __( 'started %s', 'svmpforge-product-sync-for-woocommerce' ), S.dateTime( job.started_at || job.created_at ) ) } · ${ __( 'priority: bulk (never delays realtime updates)', 'svmpforge-product-sync-for-woocommerce' ) } · <span class="live"><i></i>${ sprintf( __( 'Updated %d s ago from the server', 'svmpforge-product-sync-for-woocommerce' ), age ) }</span></p>
				</div>
				<div class="row">
					${ canPause ? html`<button type="button" class="components-button is-secondary" onClick=${ function () {
						dialog[ 1 ]( 'pause' );
					} }>${ __( 'Pause', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }
					${ canResume ? html`<button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ function () {
						run( 'stalled' === job.state ? 'recover' : 'resume' );
					} }>${ __( 'Resume', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }
					${ canCancel ? html`<button type="button" class="components-button is-tertiary" onClick=${ function () {
						dialog[ 1 ]( 'cancel' );
					} } style="color: #cc1818">${ __( 'Cancel job', 'svmpforge-product-sync-for-woocommerce' ) }</button>` : null }
				</div>
			</div>

			<section class="card">
				<div class="card-h"><div><h2>${ __( 'Phases', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Each phase saves checkpoints. After an interruption the job resumes, it never restarts from zero.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
				<div class="card-b"><ol style="list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px">
					${ phases( job ).map( function ( p ) {
						return html`<li key=${ p.n } style=${ 'border: 1px solid #dcdcde; border-top: 4px solid ' + p.color + '; padding: 10px 12px; display: flex; flex-direction: column; gap: 4px' }><strong>${ p.n }. ${ p.name }</strong><span class=${ 'st ' + p.cls } style="align-self: flex-start">${ p.state }</span><span class="help">${ p.note }</span></li>`;
					} ) }
				</ol></div>
			</section>

			<section class="summary" aria-label=${ __( 'Job counts', 'svmpforge-product-sync-for-woocommerce' ) }>
				<div class="it"><span class="lbl">${ __( 'Products discovered', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( job.discovered || 0 ) }</span><span class="sub">${ sprintf( __( 'On %s, by keyset scan', 'svmpforge-product-sync-for-woocommerce' ), job.source_name ) }</span></div>
				<div class="it"><span class="lbl">${ __( 'Eligible', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ S.n( eligibleEach ) }</span><span class="sub">${ targets.length > 1 ? sprintf( __( '× %1$d stores = %2$s items', 'svmpforge-product-sync-for-woocommerce' ), targets.length, S.n( t.eligible || 0 ) ) : __( 'products and variations', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st ok">${ __( 'Synced', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( t.succeeded || 0 ) }</span><span class="sub">${ sprintf( __( '%s of items', 'svmpforge-product-sync-for-woocommerce' ), ( job.percent || 0 ).toFixed( 1 ) + '%' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st proc">${ __( 'Processing', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( t.processing || 0 ) }</span><span class="sub">${ parallel ? sprintf( __( 'In up to %d parallel requests', 'svmpforge-product-sync-for-woocommerce' ), parallel ) : __( 'Sent in batches', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st pend">${ __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( t.pending || 0 ) }</span><span class="sub">${ __( 'Queued in order', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st pend">${ __( 'Waiting for retry', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( t.retrying || 0 ) }</span><span class="sub">${ t.retrying && job.next_retry_at ? sprintf( __( 'Next try at %s', 'svmpforge-product-sync-for-woocommerce' ), S.clock( job.next_retry_at ) ) : __( 'Temporary errors', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class=${ 'it' + ( t.failed_perm > 0 ? ' bad' : '' ) }><span class="lbl"><span class="st dead">${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( t.failed_perm || 0 ) }</span><span class="sub">${ __( 'Need an admin', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl"><span class="st excl">${ __( 'Skipped', 'svmpforge-product-sync-for-woocommerce' ) }</span></span><span class="val">${ S.n( notEligible + ( t.skipped || 0 ) ) }</span><span class="sub">${ __( 'products not eligible · reasons below', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl">${ __( 'Rate', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ running && null !== job.rate_per_min ? S.n( Math.round( job.rate_per_min ) ) : '0' }</span><span class="sub">${ __( 'items/min, last 5 min', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				<div class="it"><span class="lbl">${ __( 'Estimated time left', 'svmpforge-product-sync-for-woocommerce' ) }</span><span class="val">${ eta }</span><span class="sub">${ __( 'Shown once the rate is stable', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
			</section>

			<section class="card">
				<div class="card-h"><div><h2>${ __( 'Overall progress', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( '(synced + failed) ÷ eligible items, from saved counters, never estimated in the browser', 'svmpforge-product-sync-for-woocommerce' ) }</p></div><strong style="font-size: 20px">${ ( job.percent || 0 ).toFixed( 1 ) }%</strong></div>
				<div class="card-b"><div class="prog" style="height: 14px; display: flex" role="img" aria-label=${ sprintf( __( 'Progress %1$s: %2$s synced, %3$s failed, %4$s pending', 'svmpforge-product-sync-for-woocommerce' ), ( job.percent || 0 ).toFixed( 1 ) + '%', S.n( doneN ), S.n( t.failed_perm || 0 ), S.n( ( t.pending || 0 ) + ( t.retrying || 0 ) ) ) }><span style=${ 'width: ' + w( doneN ) + '%; background: #00a32a' }></span><span style=${ 'width: ' + w( t.failed_perm || 0 ) + '%; background: #d63638' }></span><span style=${ 'width: ' + w( t.processing || 0 ) + '%; background: #2271b1' }></span></div>
					<div class="legend" style="margin-top: 8px"><span><i class="sw" style="background: #00a32a"></i>${ __( 'Synced', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #d63638"></i>${ __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #2271b1"></i>${ __( 'Processing', 'svmpforge-product-sync-for-woocommerce' ) }</span><span><i class="sw" style="background: #f0f0f1; border: 1px solid #c3c4c7"></i>${ __( 'Pending', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
					${ images
						? html`<p class="help" style="margin: 10px 0 0">${ [
								sprintf( __( 'Images: %1$s of %2$s copied', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.media_done || 0 ), S.n( images ) ),
								t.media_pending ? sprintf( __( '%s still to copy', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.media_pending ) ) : '',
								t.media_failed ? sprintf( __( '%s could not be copied', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.media_failed ) ) : '',
						  ]
								.filter( Boolean )
								.join( ' · ' ) }${ t.media_pending ? '. ' + __( 'The products are on their stores already; their images follow.', 'svmpforge-product-sync-for-woocommerce' ) : '' }</p>`
						: null }</div>
			</section>

			<section class="grid g-2">
				${ targets.map( function ( target ) {
					return html`<${ DestinationCard } key=${ target.site_id } target=${ target } job=${ job } position=${ job.position } />`;
				} ) }
			</section>

			<section class="grid g-main">
				<${ Throughput } targets=${ targets } />
				<div class="card">
					<div class="card-h"><div><h2>${ __( 'Background workers', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'From the hub, not from this browser', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
					<div class="card-b"><dl class="kv">
						<dt>${ __( 'Runner', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ 'running' === runner.state ? html`<span class="st ok">${ __( 'Running', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : html`<span class="st fail">${ runner.last_at ? sprintf( __( 'Not running since %s', 'svmpforge-product-sync-for-woocommerce' ), S.hm( runner.last_at ) ) : __( 'Not seen yet', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }</dd>
						<dt>${ __( 'Type', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ 'worker' === runner.kind ? html`<${ Fragment }><code>wp svmp worker</code> · Action Scheduler</${ Fragment }>` : 'cron' === runner.kind ? __( 'Action Scheduler on WP-Cron', 'svmpforge-product-sync-for-woocommerce' ) : 'console' === runner.kind ? __( 'This console (while it is open) · Action Scheduler', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Action Scheduler', 'svmpforge-product-sync-for-woocommerce' ) }</dd>
						<dt>${ __( 'Last worker heartbeat', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ runner.last_at ? S.timeAgo( runner.last_at ) : '—' }</dd>
						<dt>${ __( 'Job lease', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ leaseText }</dd>
						<dt>${ __( 'Realtime share', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ reserved }</dd>
						<dt>${ __( 'Queue (all jobs)', 'svmpforge-product-sync-for-woocommerce' ) }</dt><dd>${ sprintf( __( 'bulk %1$s · realtime %2$s · reconcile %3$s', 'svmpforge-product-sync-for-woocommerce' ), S.n( q.bulk || 0 ), S.n( q.realtime || 0 ), S.n( q.reconcile || 0 ) ) }</dd>
					</dl></div>
				</div>
			</section>

			<section class="grid g-2">
				<div class="card">
					<div class="card-h"><div><h2>${ sprintf( __( 'Skipped products (%s)', 'svmpforge-product-sync-for-woocommerce' ), S.n( notEligible + ( t.skipped || 0 ) ) ) }</h2><p>${ __( 'Not eligible under the rules. These are not errors.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
					<div class="card-b">${ skipRows.length
						? skipRows.map( function ( r ) {
								return html`<div key=${ r.key } class="hbar"><span>${ r.name }</span><div class="hbar-t"><span style=${ 'width: ' + Math.round( ( 100 * r.count ) / skipRows[ 0 ].count ) + '%; background: #a7aaad' }></span></div><span class="hbar-v">${ S.n( r.count ) }</span></div>`;
						  } )
						: html`<p class="muted" style="margin: 0">${ __( 'Nothing was skipped.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>
				</div>
				<div class="card">
					<div class="card-h"><div><h2>${ __( 'Recent errors and retries', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Latest 5', 'svmpforge-product-sync-for-woocommerce' ) } · <a href="#/failures">${ sprintf( __( 'all %s', 'svmpforge-product-sync-for-woocommerce' ), S.n( job.open_errors || 0 ) ) }</a></p></div></div>
					<div class="card-b" style="padding-top: 4px"><div class="feed">
						${ ( job.recent_errors || [] ).length
							? job.recent_errors.map( function ( e ) {
									var retry = 'retry_scheduled' === e.status ? ', ' + sprintf( __( 'retry %1$d of %2$d scheduled', 'svmpforge-product-sync-for-woocommerce' ), e.attempts + 1, e.max_attempts ) : '';
									return html`<div key=${ e.delivery_id } class="fi"><div class="fi-t"><strong>${ e.site_name }</strong> ${ ( e.product || e.sku || e.gpid ) + ': ' + e.message + ' (' + String( e.error_code ).replace( /^SVMP-/, '' ) + ')' + retry }</div><span class="fi-time">${ S.clock( e.at ) }</span></div>`;
							  } )
							: html`<p class="muted">${ __( 'No errors or retries in this job.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }
					</div></div>
				</div>
			</section>

			<section class="card">
				<div class="card-h"><div><h2>${ __( 'Job history', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Saved on the server · visible to everyone with access', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
				<div class="card-b"><ol style="list-style: none; margin: 0; padding: 0">${ history.map( function ( h, i ) {
					var line = historyLine( h );
					var day = S.dayLabel( h.at );
					var stamp = day !== lastDay ? S.dateTime( h.at ) : S.hm( h.at );
					lastDay = day;
					return html`<li key=${ i } style="display: grid; grid-template-columns: 14px minmax(0, 1fr) auto; gap: 10px; padding: 6px 0; border-bottom: 1px solid #f0f0f1"><span style=${ 'width: 10px; height: 10px; border-radius: 50%; background: ' + line[ 1 ] + '; margin-top: 4px' }></span><span>${ line[ 0 ] }</span><span class="muted mono">${ stamp }</span></li>`;
				} ) }</ol></div>
			</section>

			${ dialog[ 0 ]
				? html`<${ S.Dialog } title=${ 'pause' === dialog[ 0 ] ? __( 'Pause this job?', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Cancel this job?', 'svmpforge-product-sync-for-woocommerce' ) } busy=${ busy[ 0 ] } onClose=${ function () {
						dialog[ 1 ]( '' );
						problem[ 1 ]( null );
					} } footer=${ html`<${ Fragment }><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ function () {
						dialog[ 1 ]( '' );
						problem[ 1 ]( null );
					} }>${ __( 'Keep running', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class=${ 'components-button is-primary' + ( 'cancel' === dialog[ 0 ] ? ' is-destructive' : '' ) } disabled=${ busy[ 0 ] } onClick=${ function () {
						run( dialog[ 0 ], reason[ 0 ] );
					} }>${ busy[ 0 ] ? __( 'Working…', 'svmpforge-product-sync-for-woocommerce' ) : 'pause' === dialog[ 0 ] ? __( 'Pause job', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Cancel job', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>` }>
						<p style="margin: 0">${ 'pause' === dialog[ 0 ]
							? __( 'Bulk processing stops after the current batches. Realtime updates for linked products continue. You can resume at any time from the saved checkpoint.', 'svmpforge-product-sync-for-woocommerce' )
							: sprintf( __( 'No new items are started. Items in progress finish. The %s products already created or updated on the stores stay there. You can start a new job later, and it will not create duplicates.', 'svmpforge-product-sync-for-woocommerce' ), S.n( doneN ) ) }</p>
						<div class="field"><label for="svmp-job-reason">${ __( 'Reason (saved in the job history)', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-job-reason" type="text" maxlength="200" value=${ reason[ 0 ] } onInput=${ function ( e ) {
							reason[ 1 ]( e.target.value );
						} } /></div>
						${ problem[ 0 ] ? html`<div class="notice notice-error"><p>${ problem[ 0 ] }</p></div>` : null }
					</${ S.Dialog }>`
				: null }
		</div>`;
	}

	/* ================================================================ Setup wizard */

	var STEP_NAMES = [ __( 'Stores', 'svmpforge-product-sync-for-woocommerce' ), __( 'Direction & mode', 'svmpforge-product-sync-for-woocommerce' ), __( 'Products', 'svmpforge-product-sync-for-woocommerce' ), __( 'Fields', 'svmpforge-product-sync-for-woocommerce' ), __( 'Review & start', 'svmpforge-product-sync-for-woocommerce' ) ];

	var FIELD_ROWS = {
		name: [ __( 'Product name', 'svmpforge-product-sync-for-woocommerce' ), __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		short: [ __( 'Short description', 'svmpforge-product-sync-for-woocommerce' ), __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		description: [ __( 'Description', 'svmpforge-product-sync-for-woocommerce' ), __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		price: [ __( 'Regular price', 'svmpforge-product-sync-for-woocommerce' ), __( 'Simple, variations', 'svmpforge-product-sync-for-woocommerce' ) ],
		sale: [ __( 'Sale price', 'svmpforge-product-sync-for-woocommerce' ), __( 'Simple, variations', 'svmpforge-product-sync-for-woocommerce' ) ],
		stock: [ __( 'Stock quantity', 'svmpforge-product-sync-for-woocommerce' ), __( 'Products and variations with Manage stock', 'svmpforge-product-sync-for-woocommerce' ) ],
		stock_status: [ __( 'Stock status', 'svmpforge-product-sync-for-woocommerce' ), __( 'All except grouped', 'svmpforge-product-sync-for-woocommerce' ) ],
		sku: [ __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ), __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		images: [ __( 'Images & gallery', 'svmpforge-product-sync-for-woocommerce' ), __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		terms: [ __( 'Categories & tags', 'svmpforge-product-sync-for-woocommerce' ), __( 'All', 'svmpforge-product-sync-for-woocommerce' ) ],
		attributes: [ __( 'Attributes & variations', 'svmpforge-product-sync-for-woocommerce' ), __( 'Variable', 'svmpforge-product-sync-for-woocommerce' ) ],
		shipping: [ __( 'Shipping class, weight & dimensions', 'svmpforge-product-sync-for-woocommerce' ), __( 'All except external & virtual', 'svmpforge-product-sync-for-woocommerce' ) ],
		tax: [ __( 'Tax status & class', 'svmpforge-product-sync-for-woocommerce' ), __( 'All except grouped', 'svmpforge-product-sync-for-woocommerce' ) ],
		external: [ __( 'Product URL & button text', 'svmpforge-product-sync-for-woocommerce' ), __( 'External only', 'svmpforge-product-sync-for-woocommerce' ) ],
	};

	var INCOMING = [
		[ 'short_description', __( 'Short description', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'description', __( 'Description', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'regular_price', __( 'Regular price', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'sale_price', __( 'Sale price', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'sku', __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'weight', __( 'Weight', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	var POLICIES = [
		[ 'protect_excluded_only', __( 'Show source fields as read-only; overwrite stray edits on the next change (recommended)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'allow_and_keep', __( 'Allow edits and keep them (field stops syncing for that product)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'allow_until_next_change', __( 'Allow edits until the source changes that field', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	var EXCLUDE_ATTRS = [
		[ 'category', __( 'Product category', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'tag', __( 'Tag', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'brand', __( 'Brand', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'ids', __( 'Product IDs', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'sku', __( 'SKU pattern', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'status', __( 'Status', 'svmpforge-product-sync-for-woocommerce' ) ],
	];

	var STATUS_LABELS = { draft: __( 'Draft', 'svmpforge-product-sync-for-woocommerce' ), pending: __( 'Pending review', 'svmpforge-product-sync-for-woocommerce' ), private: __( 'Private', 'svmpforge-product-sync-for-woocommerce' ), future: __( 'Scheduled', 'svmpforge-product-sync-for-woocommerce' ) };

	var PRESETS = { shared: __( 'Shared hosting', 'svmpforge-product-sync-for-woocommerce' ), managed: __( 'Managed WP', 'svmpforge-product-sync-for-woocommerce' ), vps: __( 'VPS', 'svmpforge-product-sync-for-woocommerce' ), custom: __( 'Custom', 'svmpforge-product-sync-for-woocommerce' ) };

	function blankPlan() {
		return {
			step: 1,
			source: '',
			dests: [],
			modes: {},
			products: { types: [ 'simple', 'variable', 'grouped' ], published_only: true, exclude_statuses: [], exclude_categories: [], exclude_tags: [], exclude_brands: [], exclude_ids: '', exclude_sku: '' },
			fields: {},
			tab: '',
			start: 'now',
		};
	}

	function productsPayload( p ) {
		return {
			types: p.types,
			published_only: p.published_only,
			exclude_statuses: p.published_only ? [] : p.exclude_statuses,
			exclude_categories: p.exclude_categories,
			exclude_tags: p.exclude_tags,
			exclude_brands: p.exclude_brands,
			exclude_ids: p.exclude_ids,
			exclude_sku: p.exclude_sku,
		};
	}

	function modeOf( plan, site ) {
		return plan.modes[ site ] || { mode: 'one_way', policy: 'protect_excluded_only', incoming: [ 'short_description' ] };
	}

	function onlineOf( site ) {
		if ( ! site ) {
			return false;
		}
		return site.this_site || ( 'active' === site.status && false !== site.healthy && ! ( 'held' === site.lane_state && 'auth' === site.hold_reason ) );
	}

	/** A store's state pill in the wizard: Online, or why it cannot take part now (as on Websites). */
	function statePill( site ) {
		if ( onlineOf( site ) ) {
			return html`<span class="st ok">${ __( 'Online', 'svmpforge-product-sync-for-woocommerce' ) }</span>`;
		}
		var st = S.siteState( site );
		return html`<span class=${ 'st ' + st.cls }>${ st.label }</span>`;
	}

	function Wizard() {
		var plan = useState( null );
		var savedAt = useState( null );
		var sites = useState( null );
		var counts = useState( {} );
		var dests = useState( {} );
		var catalog = useState( null );
		var dry = useState( { id: null, key: '', job: null, error: null, preparing: false } );
		var ack = useState( false );
		var started = useState( null );
		var error = useState( null );
		var busy = useState( false );
		var pick = useState( { attr: 'category', value: '' } );
		var tick = useState( 0 );
		var loaded = useRef( false );
		S.useHeader( { crumbs: [ { label: __( 'Jobs', 'svmpforge-product-sync-for-woocommerce' ), href: '#/jobs' }, { label: __( 'New sync', 'svmpforge-product-sync-for-woocommerce' ) } ], nav: false, exit: { label: __( 'Exit setup', 'svmpforge-product-sync-for-woocommerce' ), href: '#/jobs' } } );

		// The websites, the saved draft, and each website's product count.
		useEffect( function () {
			Promise.all( [
				S.get( '/admin/sync/sites' ),
				S.get( '/admin/sync/draft' ).catch( function () {
					return { draft: null };
				} ),
			] )
				.then( function ( res ) {
					var list = ( res[ 0 ].websites || [] ).slice().sort( function ( a, b ) {
						return ( b.this_site ? 2 : onlineOf( b ) ? 1 : 0 ) - ( a.this_site ? 2 : onlineOf( a ) ? 1 : 0 );
					} );
					sites[ 1 ]( list );
					var draft = res[ 1 ] && res[ 1 ].draft;
					var start = draft && draft.source ? Object.assign( blankPlan(), draft ) : blankPlan();
					start.step = Math.min( start.step || 1, 4 );
					if ( ! start.source && list.length ) {
						start.source = list[ 0 ].site_id;
					}
					plan[ 1 ]( start );
					savedAt[ 1 ]( res[ 1 ] && res[ 1 ].saved_at ? res[ 1 ].saved_at : null );
					loaded.current = true;
					list.filter( onlineOf ).forEach( function ( site ) {
						S.get( '/admin/sync/catalog?terms=0&site=' + site.site_id )
							.then( function ( c ) {
								counts[ 1 ]( function ( prev ) {
									var next = Object.assign( {}, prev );
									next[ site.site_id ] = c;
									return next;
								} );
							} )
							.catch( function ( e ) {
								counts[ 1 ]( function ( prev ) {
									var next = Object.assign( {}, prev );
									next[ site.site_id ] = { error: e.message };
									return next;
								} );
							} );
					} );
				} )
				.catch( function ( e ) {
					error[ 1 ]( e.message );
				} );
			var timer = window.setInterval( function () {
				tick[ 1 ]( function ( n ) {
					return n + 1;
				} );
			}, 5000 );
			return function () {
				window.clearInterval( timer );
			};
		}, [] );

		var p = plan[ 0 ];
		var planKey = p ? JSON.stringify( { s: p.source, d: p.dests, m: p.modes, p: p.products, f: p.fields } ) : '';

		// Save the draft a second after each change.
		useEffect(
			function () {
				if ( ! p || ! loaded.current || started[ 0 ] ) {
					return undefined;
				}
				var timer = window.setTimeout( function () {
					S.api( '/admin/sync/draft', { method: 'PUT', data: { draft: p } } )
						.then( function ( r ) {
							savedAt[ 1 ]( r.body && r.body.saved_at );
						} )
						.catch( function () {} );
				}, 1000 );
				return function () {
					window.clearTimeout( timer );
				};
			},
			[ planKey, p && p.step, p && p.tab, p && p.start ]
		);

		// Live product count on the source for the product step.
		var productsKey = p ? JSON.stringify( productsPayload( p.products ) ) + p.source : '';
		useEffect(
			function () {
				if ( ! p || ! p.source || 3 !== p.step ) {
					return undefined;
				}
				var cancelled = false;
				var timer = window.setTimeout( function () {
					S.get( '/admin/sync/catalog?terms=1&site=' + p.source + '&products=' + encodeURIComponent( JSON.stringify( productsPayload( p.products ) ) ) )
						.then( function ( c ) {
							if ( ! cancelled ) {
								catalog[ 1 ]( c );
							}
						} )
						.catch( function ( e ) {
							if ( ! cancelled ) {
								catalog[ 1 ]( { error: e.message } );
							}
						} );
				}, 350 );
				return function () {
					cancelled = true;
					window.clearTimeout( timer );
				};
			},
			[ productsKey, p && p.step ]
		);

		// Field rows and speed profiles per destination (steps 4 and 5).
		var destKey = p ? p.source + '|' + p.dests.join( ',' ) : '';
		var late = !! p && p.step >= 4;
		useEffect(
			function () {
				if ( ! p || ! p.dests.length || ! late ) {
					return;
				}
				S.get( '/admin/sync/destinations?source=' + p.source + '&sites=' + p.dests.join( ',' ) ).then( function ( data ) {
					var map = {};
					( data.destinations || [] ).forEach( function ( d ) {
						map[ d.site_id ] = d;
					} );
					dests[ 1 ]( map );
					plan[ 1 ]( function ( prev ) {
						var fields = Object.assign( {}, prev.fields );
						( data.destinations || [] ).forEach( function ( d ) {
							if ( ! fields[ d.site_id ] ) {
								fields[ d.site_id ] = {};
								d.fields.forEach( function ( row ) {
									fields[ d.site_id ][ row.key ] = row.value;
								} );
							}
						} );
						return Object.assign( {}, prev, { fields: fields, tab: prev.tab && prev.dests.indexOf( prev.tab ) >= 0 ? prev.tab : prev.dests[ 0 ] } );
					} );
				} );
			},
			[ destKey, late ]
		);

		// The dry run: prepared when the review step opens (or the choices changed), then driven.
		// It waits for the choices to settle (defaults may still be loading) and only the answer
		// for the current choices counts.
		var currentPlan = useRef( '' );
		var asking = useRef( '' );
		currentPlan.current = planKey;
		useEffect(
			function () {
				if ( ! p || 5 !== p.step || started[ 0 ] || asking.current === planKey || ( dry[ 0 ].key === planKey && ( dry[ 0 ].id || dry[ 0 ].error ) ) ) {
					return undefined;
				}
				var key = planKey;
				var plan = p;
				dry[ 1 ]( { id: null, key: key, job: null, error: null, preparing: true } );
				ack[ 1 ]( false );
				var timer = window.setTimeout( function () {
					asking.current = key;
					S.post( '/admin/sync/prepare', {
						source_site: plan.source,
						destinations: plan.dests.map( function ( site ) {
							var m = modeOf( plan, site );
							return { site_id: site, mode: m.mode, local_edit_policy: m.policy, incoming_fields: 'two_way' === m.mode ? m.incoming : [], fields: plan.fields[ site ] || {} };
						} ),
						products: productsPayload( plan.products ),
					} )
						.then( function ( r ) {
							asking.current = '';
							if ( currentPlan.current === key ) {
								dry[ 1 ]( { id: r.dry_job_id, key: key, job: null, error: null, preparing: false } );
							}
						} )
						.catch( function ( e ) {
							asking.current = '';
							if ( currentPlan.current === key ) {
								dry[ 1 ]( { id: null, key: key, job: null, error: e.message, preparing: false } );
							}
						} );
				}, 600 );
				return function () {
					window.clearTimeout( timer );
				};
			},
			[ p && p.step, planKey, started[ 0 ] ]
		);
		var dryJob = dry[ 0 ].job;
		var dryDone = !! dryJob && [ 'completed', 'completed_with_errors', 'failed', 'cancelled' ].indexOf( dryJob.state ) >= 0;
		S.useDrive( !! dry[ 0 ].id && ! dryDone );
		useEffect(
			function () {
				if ( ! dry[ 0 ].id || dryDone ) {
					return undefined;
				}
				var id = dry[ 0 ].id;
				var stop = false;
				var busy = false;
				function load() {
					// Not in a hidden tab, and never two at once on a slow host.
					if ( busy || ( document.hidden && dry[ 0 ].job ) ) {
						return;
					}
					busy = true;
					S.get( '/admin/jobs/' + id )
						.then( function ( job ) {
							if ( ! stop ) {
								dry[ 1 ]( function ( prev ) {
									return prev.id === id ? Object.assign( {}, prev, { job: job } ) : prev;
								} );
							}
						} )
						.catch( function () {} )
						.then( function () {
							busy = false;
						} );
				}
				load();
				var timer = window.setInterval( load, 1500 );
				return function () {
					stop = true;
					window.clearInterval( timer );
				};
			},
			[ dry[ 0 ].id, dryDone ]
		);

		if ( error[ 0 ] && ! p ) {
			return html`<div class="wrap"><div class="notice notice-error"><p>${ error[ 0 ] }</p></div></div>`;
		}
		if ( ! p || ! sites[ 0 ] ) {
			return html`<div class="wrap"><p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`;
		}
		if ( ! S.boot.caps.rules ) {
			return html`<div class="wrap"><div class="notice notice-warning"><p>${ __( 'Ask an administrator to set up a sync.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>`;
		}

		var byId = {};
		sites[ 0 ].forEach( function ( s ) {
			byId[ s.site_id ] = s;
		} );
		var source = byId[ p.source ] || { name: '' };
		function set( patch ) {
			plan[ 1 ]( function ( prev ) {
				return Object.assign( {}, prev, typeof patch === 'function' ? patch( prev ) : patch );
			} );
		}
		function setProducts( patch ) {
			set( function ( prev ) {
				return { products: Object.assign( {}, prev.products, patch ) };
			} );
		}
		function setMode( site, patch ) {
			set( function ( prev ) {
				var modes = Object.assign( {}, prev.modes );
				modes[ site ] = Object.assign( {}, modeOf( prev, site ), patch );
				return { modes: modes };
			} );
		}
		function countText( site ) {
			var c = counts[ 0 ][ site.site_id ];
			if ( ! onlineOf( site ) ) {
				return 'paused' === site.status ? __( 'paused', 'svmpforge-product-sync-for-woocommerce' ) : 'held' === site.lane_state && 'auth' === site.hold_reason ? __( 'rejects this Hub', 'svmpforge-product-sync-for-woocommerce' ) : __( 'not reachable', 'svmpforge-product-sync-for-woocommerce' );
			}
			if ( ! c ) {
				return __( 'counting…', 'svmpforge-product-sync-for-woocommerce' );
			}
			if ( c.error ) {
				return __( 'count unavailable', 'svmpforge-product-sync-for-woocommerce' );
			}
			return sprintf( 1 === c.products ? __( '%s product', 'svmpforge-product-sync-for-woocommerce' ) : __( '%s products', 'svmpforge-product-sync-for-woocommerce' ), S.n( c.products ) );
		}
		function destCountText( site ) {
			var c = counts[ 0 ][ site.site_id ];
			if ( ! c || c.error ) {
				return countText( site );
			}
			return c.products ? sprintf( __( '%s existing products', 'svmpforge-product-sync-for-woocommerce' ), S.n( c.products ) ) : __( 'new, 0 products', 'svmpforge-product-sync-for-woocommerce' );
		}
		function needsAck() {
			return ( ( dryJob && dryJob.targets ) || [] ).some( function ( t ) {
				return t.dry_run && t.dry_run.would_overwrite > 0;
			} );
		}

		var step = p.step;
		var canNext = 1 === step ? !! p.source && p.dests.length > 0 : 3 === step ? p.products.types.length > 0 : 5 === step ? dryDone && 'completed' === ( dryJob && dryJob.state ) && ( ack[ 0 ] || ! needsAck() ) && ! busy[ 0 ] : true;

		function go( n ) {
			error[ 1 ]( null );
			set( { step: n } );
			window.scrollTo( 0, 0 );
		}

		function startJob() {
			busy[ 1 ]( true );
			error[ 1 ]( null );
			S.post( '/admin/sync/launch', { dry_job_id: dry[ 0 ].id, start: p.start } )
				.then( function ( r ) {
					started[ 1 ]( r );
					busy[ 1 ]( false );
				} )
				.catch( function ( e ) {
					error[ 1 ]( e.message );
					busy[ 1 ]( false );
				} );
		}

		var steps = html`<ol class="steps" style="grid-template-columns: repeat(5, minmax(0, 1fr))">${ STEP_NAMES.map( function ( name, i ) {
			var n = i + 1;
			return html`<li key=${ n } class=${ n < step ? 'done' : n === step ? 'cur' : '' }><span></span><a href="#" onClick=${ function ( e ) {
				e.preventDefault();
				if ( started[ 0 ] ) {
					return;
				}
				if ( n < step || ( n > step && p.source && p.dests.length && p.products.types.length ) ) {
					go( n );
				}
			} } aria-current=${ n === step ? 'step' : undefined } style="text-decoration: none; color: inherit">${ n }. ${ name }</a></li>`;
		} ) }</ol>`;

		/* ---------- step 1: stores */
		var step1 = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Source and destinations', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( "The source store's products are the originals. The destinations receive copies.", 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			<div class="card-b grid g-2">
				<fieldset style="border: 0; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px"><legend style="font-weight: 600; margin-bottom: 6px">${ __( 'Source store', 'svmpforge-product-sync-for-woocommerce' ) }</legend>
					${ sites[ 0 ].map( function ( site ) {
						var on = p.source === site.site_id;
						var ok = onlineOf( site );
						return html`<label key=${ site.site_id } style=${ on ? 'display: flex; gap: 8px; align-items: center; border: 2px solid #2271b1; background: #f0f6fc; padding: 10px 12px' : 'display: flex; gap: 8px; align-items: center; border: 1px solid #dcdcde; padding: 10px 12px' + ( ok ? '' : '; opacity: .65' ) }><input type="radio" name="svmp-src" checked=${ on } disabled=${ ! ok } onChange=${ function () {
							set( function ( prev ) {
								return {
									source: site.site_id,
									dests: prev.dests.filter( function ( d ) {
										return d !== site.site_id;
									} ),
								};
							} );
						} } /><span>${ on ? html`<strong>${ site.name }</strong>` : site.name }${ site.this_site ? ' ' + __( '(this website)', 'svmpforge-product-sync-for-woocommerce' ) : '' } · ${ countText( site ) }${ on || ! ok ? html` · ${ statePill( site ) }` : null }</span></label>`;
					} ) }
				</fieldset>
				<fieldset style="border: 0; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px"><legend style="font-weight: 600; margin-bottom: 6px">${ __( 'Destination stores', 'svmpforge-product-sync-for-woocommerce' ) }</legend>
					${ sites[ 0 ]
						.filter( function ( site ) {
							return site.site_id !== p.source;
						} )
						.map( function ( site ) {
							var on = p.dests.indexOf( site.site_id ) >= 0;
							var ok = onlineOf( site );
							return html`<label key=${ site.site_id } style=${ 'display: flex; gap: 8px; align-items: center; border: 1px solid #dcdcde; padding: 10px 12px' + ( ok ? '' : '; opacity: .65' ) }><input type="checkbox" class="cb" checked=${ on } disabled=${ ! ok } onChange=${ function () {
								set( function ( prev ) {
									return {
										dests: on
											? prev.dests.filter( function ( d ) {
													return d !== site.site_id;
											  } )
											: prev.dests.concat( [ site.site_id ] ),
									};
								} );
							} } /><span>${ ok ? html`<${ Fragment }><strong>${ site.name }</strong>${ site.this_site ? ' ' + __( '(this website)', 'svmpforge-product-sync-for-woocommerce' ) : '' } · ${ destCountText( site ) } · ${ statePill( site ) }</${ Fragment }>` : html`<${ Fragment }>${ site.name } · ${ statePill( site ) } · ${ __( 'can be added later', 'svmpforge-product-sync-for-woocommerce' ) }</${ Fragment }>` }</span></label>`;
						} ) }
					${ sites[ 0 ].length < 2 ? html`<p class="help">${ __( 'Connect another website first:', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/connections/new">${ __( 'Connect website', 'svmpforge-product-sync-for-woocommerce' ) }</a></p>` : null }
				</fieldset>
			</div>
		</section>`;

		/* ---------- step 2: direction and mode */
		var step2 = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Direction and mode', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Set separately for each destination', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 14px">
				${ p.dests.map( function ( site ) {
					var d = byId[ site ] || { name: site };
					var m = modeOf( p, site );
					var one = 'one_way' === m.mode;
					return html`<div key=${ site } style="border: 1px solid #dcdcde; padding: 12px 14px; display: flex; flex-direction: column; gap: 10px">
						<div class="row" style="justify-content: space-between"><strong>${ source.name } ${ one ? '→' : '⇄' } ${ d.name }</strong><span class="tag">${ one ? __( 'One-way', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Two-way', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
						<div class="grid g-2" style="gap: 10px">
							<label style=${ 'display: flex; gap: 8px; align-items: flex-start; border: 1px solid ' + ( one ? '#2271b1' : '#dcdcde' ) + '; background: ' + ( one ? '#f0f6fc' : '#fff' ) + '; padding: 10px 12px; cursor: pointer' }><input type="radio" name=${ 'svmp-mode-' + site } checked=${ one } onChange=${ function () {
								setMode( site, { mode: 'one_way' } );
							} } style="margin-top: 3px" /><span><strong>${ __( 'One-way', 'svmpforge-product-sync-for-woocommerce' ) }</strong>: ${ sprintf( __( '%1$s is the source of truth. Edits on %2$s are never sent back.', 'svmpforge-product-sync-for-woocommerce' ), source.name, d.name ) }</span></label>
							<label style=${ 'display: flex; gap: 8px; align-items: flex-start; border: 1px solid ' + ( ! one ? '#2271b1' : '#dcdcde' ) + '; background: ' + ( ! one ? '#f0f6fc' : '#fff' ) + '; padding: 10px 12px; cursor: pointer' }><input type="radio" name=${ 'svmp-mode-' + site } checked=${ ! one } onChange=${ function () {
								setMode( site, { mode: 'two_way' } );
							} } style="margin-top: 3px" /><span><strong>${ __( 'Two-way', 'svmpforge-product-sync-for-woocommerce' ) }</strong>: ${ sprintf( __( 'selected fields edited on %1$s are sent to %2$s and then to the other stores. Includes conflict checks.', 'svmpforge-product-sync-for-woocommerce' ), d.name, source.name ) }</span></label>
						</div>
						${ one
							? html`<div class="field"><label for=${ 'svmp-policy-' + site }>${ sprintf( __( 'Local edits on %s', 'svmpforge-product-sync-for-woocommerce' ), d.name ) }</label><select id=${ 'svmp-policy-' + site } value=${ m.policy } onChange=${ function ( e ) {
									setMode( site, { policy: e.target.value } );
								} }>${ POLICIES.map( function ( o ) {
									return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
								} ) }</select></div>`
							: html`<div class="field"><span class="lab">${ sprintf( __( 'Fields %s may send back', 'svmpforge-product-sync-for-woocommerce' ), d.name ) }</span><div class="row" style="gap: 6px 16px">${ INCOMING.map( function ( f ) {
									var checked = m.incoming.indexOf( f[ 0 ] ) >= 0;
									return html`<label key=${ f[ 0 ] }><input type="checkbox" class="cb" checked=${ checked } onChange=${ function () {
										setMode( site, {
											incoming: checked
												? m.incoming.filter( function ( x ) {
														return x !== f[ 0 ];
												  } )
												: m.incoming.concat( [ f[ 0 ] ] ),
										} );
									} } /> ${ f[ 1 ] }</label>`;
								} ) }</div><span class="help">${ __( 'Stock always flows as + / − changes while stock is shared. Other fields stay one-way. Conflicts: source wins; changes within 30 s go to review.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>` }
					</div>`;
				} ) }
			</div>
		</section>`;

		/* ---------- step 3: products */
		var c = catalog[ 0 ] || {};
		var skipped = c.skipped || {};
		var pr = p.products;
		var termsFor = function ( attr ) {
			return { category: c.categories, tag: c.tags, brand: c.brands }[ attr ] || [];
		};
		var listKey = { category: 'exclude_categories', tag: 'exclude_tags', brand: 'exclude_brands' };
		var chips = [];
		[ 'category', 'tag', 'brand' ].forEach( function ( attr ) {
			( pr[ listKey[ attr ] ] || [] ).forEach( function ( term ) {
				chips.push( { attr: attr, term: term } );
			} );
		} );
		( pr.published_only ? [] : pr.exclude_statuses ).forEach( function ( st ) {
			chips.push( { attr: 'status', term: { id: st, name: STATUS_LABELS[ st ] || st } } );
		} );
		if ( pr.exclude_sku ) {
			chips.push( { attr: 'sku', term: { id: 'sku', name: sprintf( __( 'SKU %s', 'svmpforge-product-sync-for-woocommerce' ), pr.exclude_sku ) } } );
		}
		function addCondition() {
			var attr = pick[ 0 ].attr;
			var value = pick[ 0 ].value;
			if ( ! value ) {
				return;
			}
			if ( 'sku' === attr ) {
				setProducts( { exclude_sku: value } );
			} else if ( 'ids' === attr ) {
				setProducts( { exclude_ids: pr.exclude_ids ? pr.exclude_ids + ', ' + value : value } );
			} else if ( 'status' === attr ) {
				if ( pr.exclude_statuses.indexOf( value ) < 0 ) {
					setProducts( { published_only: false, exclude_statuses: pr.exclude_statuses.concat( [ value ] ) } );
				}
			} else {
				var term = termsFor( attr ).filter( function ( x ) {
					return String( x.id ) === String( value );
				} )[ 0 ];
				var key = listKey[ attr ];
				if (
					term &&
					! pr[ key ].some( function ( x ) {
						return x.id === term.id;
					} )
				) {
					var patch = {};
					patch[ key ] = pr[ key ].concat( [ { id: term.id, slug: term.slug, name: term.name } ] );
					setProducts( patch );
				}
			}
			pick[ 1 ]( { attr: attr, value: '' } );
		}
		function removeChip( chip ) {
			if ( 'status' === chip.attr ) {
				setProducts( {
					exclude_statuses: pr.exclude_statuses.filter( function ( s ) {
						return s !== chip.term.id;
					} ),
				} );
			} else if ( 'sku' === chip.attr ) {
				setProducts( { exclude_sku: '' } );
			} else {
				var patch = {};
				patch[ listKey[ chip.attr ] ] = pr[ listKey[ chip.attr ] ].filter( function ( x ) {
					return x.id !== chip.term.id;
				} );
				setProducts( patch );
			}
		}
		var skipParts = [];
		[
			[ 'category', __( '%s by category', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'tag', __( '%s by tag', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'brand', __( '%s by brand', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'type', __( '%s unsupported type', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'type_filter', __( '%s type not selected', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'status', __( '%s drafts or private', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'ids', __( '%s by product ID', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'sku', __( '%s by SKU', 'svmpforge-product-sync-for-woocommerce' ) ],
			[ 'excluded', __( '%s copies from other websites', 'svmpforge-product-sync-for-woocommerce' ) ],
		].forEach( function ( r ) {
			if ( skipped[ r[ 0 ] ] ) {
				skipParts.push( sprintf( r[ 1 ], S.n( skipped[ r[ 0 ] ] ) ) );
			}
		} );
		var otherTypes = Object.keys( c.by_type || {} ).filter( function ( ty ) {
			return ( c.supported || [] ).indexOf( ty ) < 0;
		} );
		var valueInput =
			'ids' === pick[ 0 ].attr || 'sku' === pick[ 0 ].attr
				? html`<input type="text" class="wp-input" aria-label=${ 'sku' === pick[ 0 ].attr ? __( 'SKU pattern', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Product IDs', 'svmpforge-product-sync-for-woocommerce' ) } placeholder=${ 'sku' === pick[ 0 ].attr ? 'TEST-*' : '10011, 10450-10460' } value=${ pick[ 0 ].value } onInput=${ function ( e ) {
						pick[ 1 ]( { attr: pick[ 0 ].attr, value: e.target.value } );
				  } } style="width: 200px" />`
				: html`<${ Fragment }><select class="wp-input" aria-label=${ __( 'Operator', 'svmpforge-product-sync-for-woocommerce' ) }><option>${ __( 'is any of', 'svmpforge-product-sync-for-woocommerce' ) }</option></select><select class="wp-input" aria-label=${ __( 'Value', 'svmpforge-product-sync-for-woocommerce' ) } value=${ pick[ 0 ].value } onChange=${ function ( e ) {
						pick[ 1 ]( { attr: pick[ 0 ].attr, value: e.target.value } );
				  } }><option value="">${ __( 'Choose…', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ 'status' === pick[ 0 ].attr
						? Object.keys( STATUS_LABELS ).map( function ( k ) {
								return html`<option key=${ k } value=${ k }>${ STATUS_LABELS[ k ] }</option>`;
						  } )
						: termsFor( pick[ 0 ].attr ).map( function ( x ) {
								return html`<option key=${ x.id } value=${ x.id }>${ x.name } (${ S.n( x.count ) })</option>`;
						  } ) }</select></${ Fragment }>`;
		var step3 = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Which products', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ sprintf( __( 'Counted live on %s using a lightweight ID scan', 'svmpforge-product-sync-for-woocommerce' ), source.name ) }</p></div>${ c.error ? html`<span class="tag">${ __( 'Count unavailable', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : catalog[ 0 ] ? html`<span class="tag src">${ sprintf( __( '%1$s found → %2$s eligible', 'svmpforge-product-sync-for-woocommerce' ), S.n( c.products || 0 ), S.n( c.eligible || 0 ) ) }</span>` : html`<span class="tag">${ __( 'Counting…', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }</div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 12px">
				${ c.error ? html`<div class="notice notice-warning"><p>${ c.error }</p></div>` : null }
				<div class="row" style="gap: 6px 16px"><strong>${ __( 'Types:', 'svmpforge-product-sync-for-woocommerce' ) }</strong>${ [
					[ 'simple', __( 'Simple', 'svmpforge-product-sync-for-woocommerce' ) ],
					[ 'variable', __( 'Variable', 'svmpforge-product-sync-for-woocommerce' ) ],
					[ 'grouped', __( 'Grouped', 'svmpforge-product-sync-for-woocommerce' ) ],
					[ 'external', __( 'External / Affiliate', 'svmpforge-product-sync-for-woocommerce' ) ],
				].map( function ( ty ) {
					var on = pr.types.indexOf( ty[ 0 ] ) >= 0;
					return html`<label key=${ ty[ 0 ] }><input type="checkbox" class="cb" checked=${ on } onChange=${ function () {
						setProducts( {
							types: on
								? pr.types.filter( function ( x ) {
										return x !== ty[ 0 ];
								  } )
								: pr.types.concat( [ ty[ 0 ] ] ),
						} );
					} } /> ${ ty[ 1 ] }${ c.by_type && undefined !== c.by_type[ ty[ 0 ] ] ? ' (' + S.n( c.by_type[ ty[ 0 ] ] ) + ')' : '' }</label>`;
				} ) }${ otherTypes.length ? html`<span class="muted">${ sprintf( __( '%1$s (%2$s): not supported, skipped', 'svmpforge-product-sync-for-woocommerce' ), otherTypes.join( ', ' ), S.n( skipped.type || 0 ) ) }</span>` : null }</div>
				<div class="row"><strong>${ __( 'Exclude if', 'svmpforge-product-sync-for-woocommerce' ) }</strong><select class="wp-input" aria-label=${ __( 'Condition', 'svmpforge-product-sync-for-woocommerce' ) } value=${ pick[ 0 ].attr } onChange=${ function ( e ) {
					pick[ 1 ]( { attr: e.target.value, value: '' } );
				} }>${ EXCLUDE_ATTRS.map( function ( a ) {
					return html`<option key=${ a[ 0 ] } value=${ a[ 0 ] }>${ a[ 1 ] }</option>`;
				} ) }</select>${ valueInput }${ chips.map( function ( chip ) {
					return html`<span key=${ chip.attr + chip.term.id } class="tag">${ chip.term.name } <button type="button" class="components-button is-small" style="height: auto; min-width: 0; padding: 0 2px" aria-label=${ sprintf( __( 'Remove %s', 'svmpforge-product-sync-for-woocommerce' ), chip.term.name ) } onClick=${ function () {
						removeChip( chip );
					} }>×</button></span>`;
				} ) }<button type="button" class="button" disabled=${ ! pick[ 0 ].value } onClick=${ addCondition }>${ __( '+ Add condition', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>
				<div class="row"><strong>${ __( 'Exclude product IDs', 'svmpforge-product-sync-for-woocommerce' ) }</strong><input type="text" class="wp-input" value=${ pr.exclude_ids } placeholder="10011, 10102, 10450-10460" onInput=${ function ( e ) {
					setProducts( { exclude_ids: e.target.value } );
				} } style="width: 280px" /></div>
				<div class="row"><label><input type="checkbox" class="cb" checked=${ !! pr.published_only } onChange=${ function () {
					setProducts( { published_only: ! pr.published_only } );
				} } /> ${ __( 'Skip drafts and private products', 'svmpforge-product-sync-for-woocommerce' ) }</label></div>
				<div class="notice notice-info"><p>${ skipParts.length ? sprintf( __( 'Skipped: %s.', 'svmpforge-product-sync-for-woocommerce' ), skipParts.join( ' · ' ) ) : __( 'Nothing is skipped with these choices.', 'svmpforge-product-sync-for-woocommerce' ) } ${ __( 'Skipped products are listed in the job and are not errors.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			</div>
		</section>`;

		/* ---------- step 4: fields per destination */
		var tab = p.tab && p.dests.indexOf( p.tab ) >= 0 ? p.tab : p.dests[ 0 ];
		var info = dests[ 0 ][ tab ];
		var choice = p.fields[ tab ] || {};
		var tabName = ( byId[ tab ] || {} ).name || tab;
		var step4 = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Fields per destination', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Excluded fields are never sent, so the destination keeps its own value. It is never cleared.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
				<div class="svmp-nav" style="border: 1px solid #dcdcde; padding: 0 6px" role="tablist">${ p.dests.map( function ( site ) {
					return html`<a key=${ site } href="#" class=${ site === tab ? 'active' : '' } role="tab" aria-selected=${ site === tab ? 'true' : 'false' } onClick=${ function ( e ) {
						e.preventDefault();
						set( { tab: site } );
					} }>${ ( byId[ site ] || {} ).name || site }</a>`;
				} ) }</div></div>
			<div class="card-b"><div class="tbl-wrap"><table class="widefat">
				<thead><tr><th scope="col">${ __( 'Field', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Applies to', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ sprintf( __( 'Sync to %s', 'svmpforge-product-sync-for-woocommerce' ), tabName ) }</th><th scope="col">${ __( 'Rule comes from', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
				<tbody>${ info
					? info.fields.map( function ( row ) {
							var label = FIELD_ROWS[ row.key ] || [ row.key, '' ];
							var on = row.locked ? true : false !== choice[ row.key ];
							var overridden = ! row.locked && on !== row.inherited;
							return html`<tr key=${ row.key }><th scope="row">${ label[ 0 ] }</th><td class="muted">${ label[ 1 ] }</td><td><label style="display: inline-flex; gap: 6px; align-items: center"><input type="checkbox" class="cb" checked=${ on } disabled=${ row.locked } onChange=${ function () {
								set( function ( prev ) {
									var fields = Object.assign( {}, prev.fields );
									fields[ tab ] = Object.assign( {}, fields[ tab ] );
									fields[ tab ][ row.key ] = ! on;
									return { fields: fields };
								} );
							} } />${ row.locked ? __( 'Always synced', 'svmpforge-product-sync-for-woocommerce' ) : on ? __( 'Sync', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Excluded: keep store value', 'svmpforge-product-sync-for-woocommerce' ) }</label></td><td><span class=${ 'tag' + ( overridden ? ' src' : '' ) }>${ overridden ? __( 'Overridden for this store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Inherited: network default', 'svmpforge-product-sync-for-woocommerce' ) }</span></td></tr>`;
					  } )
					: html`<tr><td colspan="4" class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>` }</tbody>
			</table></div></div>
		</section>`;

		/* ---------- step 5: review and dry run */
		var dj = dryJob;
		var dryTargets = ( dj && dj.targets ) || [];
		var overwrite = dryTargets.filter( function ( t ) {
			return t.dry_run && t.dry_run.would_overwrite > 0;
		} );
		var totalItems = 0;
		var slowest = 0;
		dryTargets.forEach( function ( t ) {
			var items = t.dry_run ? t.dry_run.would_create + t.dry_run.would_overwrite : t.eligible || 0;
			totalItems += items;
			var sp = ( dests[ 0 ][ t.site_id ] || {} ).speed || {};
			var perMin = Math.max( 30, Math.min( sp.rpm_limit || 120, ( sp.batch_size || 25 ) * ( sp.concurrency || 2 ) * 6 ) );
			slowest = Math.max( slowest, items / perMin );
		} );
		var estimate = ! dj || ! dryDone ? __( 'Calculated after the dry run', 'svmpforge-product-sync-for-woocommerce' ) : totalItems < 50 ? __( 'A few minutes. A rough guide only, not a promise.', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( 'About %1$s–%2$s (fields), media follows. A rough guide only, not a promise.', 'svmpforge-product-sync-for-woocommerce' ), S.duration( Math.round( slowest * 60 * 0.6 ) ), S.duration( Math.round( slowest * 60 * 1.5 ) ) );
		var syncedLabels = function ( site ) {
			var rows = ( dests[ 0 ][ site ] || {} ).fields || [];
			var f = p.fields[ site ] || {};
			var on = [];
			var off = [];
			rows.forEach( function ( row ) {
				var label = ( FIELD_ROWS[ row.key ] || [ row.key ] )[ 0 ].toLowerCase();
				( row.locked || false !== f[ row.key ] ? on : off ).push( label );
			} );
			return { on: on, off: off };
		};
		var step5 = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Review and dry run', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Calculated on the hub without changing any store', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>${ ( dj && ! dryDone ) || dry[ 0 ].preparing ? html`<span class="live"><i></i>${ dj ? sprintf( __( 'Dry run: %s', 'svmpforge-product-sync-for-woocommerce' ), PHASE_TEXT[ dj.phase ] || S.label( dj.phase ) ) : __( 'Preparing the dry run', 'svmpforge-product-sync-for-woocommerce' ) }</span>` : null }</div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 14px">
				${ dry[ 0 ].error
					? html`<div class="notice notice-error"><p>${ dry[ 0 ].error }</p><div class="acts"><button type="button" class="button" onClick=${ function () {
							dry[ 1 ]( { id: null, key: '', job: null, error: null, preparing: false } );
					  } }>${ __( 'Try again', 'svmpforge-product-sync-for-woocommerce' ) }</button></div></div>`
					: null }
				${ dj && 'failed' === dj.state ? html`<div class="notice notice-error"><p>${ sprintf( __( 'The dry run could not finish: %s', 'svmpforge-product-sync-for-woocommerce' ), dj.error ? dj.error.message : __( 'unknown error', 'svmpforge-product-sync-for-woocommerce' ) ) }</p></div>` : null }
				<div class="tbl-wrap"><table class="widefat">
					<thead><tr><th scope="col">${ __( 'Destination', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Mode', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Will create', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Will link by SKU', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Will update', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Need review', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Speed profile', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
					<tbody>${ p.dests.map( function ( site ) {
						var t = dryTargets.filter( function ( x ) {
							return x.site_id === site;
						} )[ 0 ];
						var d = t && t.dry_run;
						var m = modeOf( p, site );
						var sp = ( dests[ 0 ][ site ] || {} ).speed || {};
						var wait = html`<span class="muted">${ dry[ 0 ].error ? '—' : __( 'counting…', 'svmpforge-product-sync-for-woocommerce' ) }</span>`;
						return html`<tr key=${ site }><td><strong>${ ( byId[ site ] || {} ).name || site }</strong></td><td>${ 'two_way' === m.mode ? sprintf( __( 'Two-way (%d fields)', 'svmpforge-product-sync-for-woocommerce' ), m.incoming.length ) : __( 'One-way', 'svmpforge-product-sync-for-woocommerce' ) }</td><td>${ d && dryDone ? S.n( d.would_create ) : wait }</td><td>${ d && dryDone ? S.n( d.would_link ) : wait }</td><td>${ d && dryDone ? S.n( d.would_overwrite ) : wait }</td><td>${ d && dryDone ? S.n( d.needs_review ) : wait }</td><td>${ sp.preset ? sprintf( __( '%1$s (batch %2$d · %3$d parallel)', 'svmpforge-product-sync-for-woocommerce' ), PRESETS[ sp.preset ] || sp.preset, sp.batch_size, sp.concurrency ) : '—' }</td></tr>`;
					} ) }</tbody>
				</table></div>
				${ dryDone
					? overwrite.map( function ( t ) {
							var labels = syncedLabels( t.site_id );
							return html`<div key=${ t.site_id } class="notice notice-warning"><p><strong>${ sprintf( __( 'Existing data on %s will be overwritten', 'svmpforge-product-sync-for-woocommerce' ), t.name ) }</strong> ${ sprintf( __( 'for %1$s linked products: %2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.dry_run.would_overwrite ), labels.on.join( ', ' ) ) }${ labels.off.length ? html` <strong>${ __( 'Kept as they are:', 'svmpforge-product-sync-for-woocommerce' ) }</strong> ${ labels.off.join( ', ' ) } (${ __( 'excluded', 'svmpforge-product-sync-for-woocommerce' ) }).` : null } ${ ( t.dry_run.link_list || [] ).length
								? html`<a href="#" onClick=${ function ( e ) {
										e.preventDefault();
										S.csv(
											'linked-products-' + t.site_id + '.csv',
											[ [ 'local_id', 'sku', 'name' ] ].concat(
												t.dry_run.link_list.map( function ( l ) {
													return [ l.local_id, l.sku, l.name ];
												} )
											)
										);
								  } }>${ __( 'Download the list (CSV)', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
								: null }</p></div>`;
					  } )
					: null }
				${ dryDone && overwrite.length
					? html`<label style="display: flex; gap: 8px; align-items: center"><input type="checkbox" class="cb" checked=${ ack[ 0 ] } onChange=${ function () {
							ack[ 1 ]( ! ack[ 0 ] );
					  } } />${ overwrite
							.map( function ( t ) {
								return sprintf( __( 'I understand that %1$s products on %2$s will be updated.', 'svmpforge-product-sync-for-woocommerce' ), S.n( t.dry_run.would_overwrite ), t.name );
							} )
							.join( ' ' ) }</label>`
					: null }
				<div class="grid g-2"><div class="field"><label for="svmp-when">${ __( 'When', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-when" value=${ p.start } onChange=${ function ( e ) {
					set( { start: e.target.value } );
				} }><option value="now">${ __( 'Start now', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="quiet">${ __( 'Start in the next quiet hours (01:00–06:00 store time)', 'svmpforge-product-sync-for-woocommerce' ) }</option></select></div><div class="field"><label for="svmp-estimate">${ __( 'Estimated duration', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-estimate" type="text" readonly value=${ estimate } /></div></div>
				<div class="notice notice-info"><p>${ __( "The job runs on the hub's background workers. You can close this page or log out. Live product changes keep priority over this job.", 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			</div>
		</section>`;

		var savedText = savedAt[ 0 ] && tick[ 0 ] >= 0 ? sprintf( __( 'Draft saved %s', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( savedAt[ 0 ] ) ) : '';

		return html`<div class="wrap" style="max-width: 1100px; margin: 0 auto">
			<div><h2 class="wp-heading-inline">${ __( 'Set up a sync', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="desc">${ __( 'Nothing is written to any store until you start the job on the last step. Your choices are saved as a draft, so you can leave and continue later.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			${ steps }
			${ 1 === step ? step1 : null }
			${ 2 === step ? step2 : null }
			${ 3 === step ? step3 : null }
			${ 4 === step ? step4 : null }
			${ 5 === step ? step5 : null }
			${ error[ 0 ] ? html`<div class="notice notice-error"><p>${ error[ 0 ] }</p></div>` : null }
			${ started[ 0 ]
				? html`<div class="notice notice-success"><p><strong>${ started[ 0 ].started_now ? sprintf( __( 'This sync was already scheduled: Initial sync #%d.', 'svmpforge-product-sync-for-woocommerce' ), started[ 0 ].number ) : started[ 0 ].already ? sprintf( __( 'This sync is already running: Initial sync #%d.', 'svmpforge-product-sync-for-woocommerce' ), started[ 0 ].number ) : sprintf( __( 'Job created: Initial sync #%d.', 'svmpforge-product-sync-for-woocommerce' ), started[ 0 ].number ) }</strong> ${ started[ 0 ].started_now ? __( 'It starts now instead of waiting for the quiet hours.', 'svmpforge-product-sync-for-woocommerce' ) : started[ 0 ].start_after ? sprintf( __( 'It is scheduled for %s, in the quiet hours.', 'svmpforge-product-sync-for-woocommerce' ), S.when( started[ 0 ].start_after ) ) : __( 'It is queued on the hub and will start within a minute.', 'svmpforge-product-sync-for-woocommerce' ) } <a href=${ '#/jobs/' + started[ 0 ].job_id }>${ __( 'View progress', 'svmpforge-product-sync-for-woocommerce' ) }</a>. ${ __( 'You can leave this page.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
				: null }
			<div class="row" style="justify-content: space-between"><button type="button" class="components-button is-tertiary" onClick=${ function () {
				go( Math.max( 1, step - 1 ) );
			} } disabled=${ 1 === step || !! started[ 0 ] }>${ __( 'Back', 'svmpforge-product-sync-for-woocommerce' ) }</button><div class="row"><span class="help">${ savedText }</span>${ started[ 0 ]
				? html`<a class="components-button is-primary" href=${ '#/jobs/' + started[ 0 ].job_id }>${ __( 'View progress', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
				: html`<button type="button" class="components-button is-primary" onClick=${ function () {
						if ( step < 5 ) {
							go( step + 1 );
						} else {
							startJob();
						}
				  } } disabled=${ ! canNext }>${ step < 5 ? __( 'Continue', 'svmpforge-product-sync-for-woocommerce' ) : busy[ 0 ] ? __( 'Starting…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Start background job', 'svmpforge-product-sync-for-woocommerce' ) }</button>` }</div></div>
		</div>`;
	}

	function JobsRouter( props ) {
		var sub = props.route[ 1 ];
		if ( 'new' === sub ) {
			return html`<${ Wizard } />`;
		}
		if ( sub && 0 === sub.indexOf( 'job_' ) ) {
			return html`<${ JobDetail } route=${ props.route } />`;
		}
		return html`<${ Jobs } />`;
	}

	if ( S.boot.isHub ) {
		S.screens.jobs = JobsRouter;
	}
} )( window.svmp );
