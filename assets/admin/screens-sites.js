/**
 * The store-side screens (S30/S31).
 *
 * @package Svmpforge\ProductSync
 */
( function ( S ) {
	'use strict';

	var el = S.el;
	var __ = S.__;
	var sprintf = S.sprintf;

	/* ---------------------------------------------------------------- Store (Node, S30/S31) */

	function minutesLeft( iso ) {
		var ms = new Date( iso ).getTime() - Date.now();
		return Math.max( 0, Math.ceil( ms / 60000 ) );
	}

	S.IdentityNotice = IdentityNotice;
	function IdentityNotice( props ) {
		if ( 'suspect' !== props.state || ! S.boot.caps.connect ) {
			return 'suspect' === props.state ? el( S.Notice, { kind: 'warning' }, __( 'This site’s address changed since it was paired. An administrator must confirm the move before sync continues.', 'svmpforge-product-sync-for-woocommerce' ) ) : null;
		}
		return el(
			S.Card,
			{ title: __( 'Did this site move?', 'svmpforge-product-sync-for-woocommerce' ) },
			el( 'p', null, __( 'The site address changed since pairing (moved domain, or a copied staging site). Sync is paused until you choose:', 'svmpforge-product-sync-for-woocommerce' ) ),
			el(
				'div',
				{ className: 'svmp-row-actions' },
				el( S.Action, { path: '/admin/connection/identity', data: { action: 'confirm_move' }, done: props.reload, variant: 'primary', confirm: __( 'Confirm that this is the same store at a new address?', 'svmpforge-product-sync-for-woocommerce' ) }, __( 'Yes, we moved', 'svmpforge-product-sync-for-woocommerce' ) ),
				el( S.Action, { path: '/admin/connection/identity', data: { action: 'repair' }, done: props.reload, confirm: __( 'Treat this as a copy: forget the connection so it can be paired again?', 'svmpforge-product-sync-for-woocommerce' ) }, __( 'This is a copy — disconnect it', 'svmpforge-product-sync-for-woocommerce' ) )
			)
		);
	}

	function ConnectedPanel( props ) {
		var data = props.data;
		var test = S.useState( null );
		return el(
			S.Card,
			{ title: __( 'Hub connection', 'svmpforge-product-sync-for-woocommerce' ) },
			props.justPaired ? el( S.Notice, { kind: 'success' }, __( 'Connected! This store is now part of the network.', 'svmpforge-product-sync-for-woocommerce' ) ) : null,
			el(
				'dl',
				{ className: 'svmp-facts' },
				el( 'dt', null, __( 'Hub', 'svmpforge-product-sync-for-woocommerce' ) ),
				el( 'dd', null, data.hub.url ),
				el( 'dt', null, __( 'Paired', 'svmpforge-product-sync-for-woocommerce' ) ),
				el( 'dd', null, S.timeAgo( data.hub.paired_at ) ),
				el( 'dt', null, __( 'Key', 'svmpforge-product-sync-for-woocommerce' ) ),
				el( 'dd', null, el( 'code', { className: 'svmp-code' }, data.hub.key_id ) )
			),
			test[ 0 ] ? el( S.Notice, { kind: test[ 0 ].ok ? 'success' : 'error' }, test[ 0 ].ok ? sprintf( __( 'The Hub answered in %d ms.', 'svmpforge-product-sync-for-woocommerce' ), test[ 0 ].latency_ms ) : __( 'The Hub did not answer the signed test call.', 'svmpforge-product-sync-for-woocommerce' ) ) : null,
			el(
				'div',
				{ className: 'svmp-row-actions' },
				S.boot.caps.operate
					? el( S.Button, { onClick: function () {
							S.post( '/admin/connection/test' ).then( function ( result ) {
								test[ 1 ]( result );
							}, function () {
								test[ 1 ]( { ok: false } );
							} );
					  } }, __( 'Test connection', 'svmpforge-product-sync-for-woocommerce' ) )
					: null,
				S.boot.caps.connect
					? el( S.Action, { path: '/admin/connection/disconnect', danger: true, confirm: __( 'Disconnect this store from its Hub? Synced copies stay but stop updating, and reconnecting needs a new code.', 'svmpforge-product-sync-for-woocommerce' ), done: function () {
							window.location.reload();
					  } }, __( 'Disconnect', 'svmpforge-product-sync-for-woocommerce' ) )
					: null
			)
		);
	}

	function HubSteps() {
		return el(
			'ol',
			{ className: 'svmp-steps' },
			el( 'li', null, __( 'Open the Hub site’s admin and go to Product Sync → Websites.', 'svmpforge-product-sync-for-woocommerce' ) ),
			el( 'li', null, __( 'Click “Connect website” and enter this store’s address.', 'svmpforge-product-sync-for-woocommerce' ) ),
			el( 'li', null, __( 'Paste the connection code, then click Connect.', 'svmpforge-product-sync-for-woocommerce' ) ),
			el( 'li', null, __( 'Leave this page open — it finishes the secure handshake and confirms by itself.', 'svmpforge-product-sync-for-woocommerce' ) )
		);
	}

	function ConnectFlow( props ) {
		var data = props.data;
		var fresh = props.fresh;
		var err = S.useState( null );
		var busy = S.useState( false );

		if ( ! S.boot.caps.connect ) {
			return el( S.Notice, { kind: 'info' }, __( 'Ask an administrator to connect this store to your Hub.', 'svmpforge-product-sync-for-woocommerce' ) );
		}

		function createCode() {
			err[ 1 ]( null );
			busy[ 1 ]( true );
			S.post( '/admin/connection/code', { allow_re_adopt: !! props.readopt } )
				.then( function ( result ) {
					busy[ 1 ]( false );
					fresh[ 1 ]( result );
				} )
				.catch( function ( error ) {
					busy[ 1 ]( false );
					err[ 1 ]( error );
				} );
		}

		function cancelCode() {
			S.api( '/admin/connection/code', { method: 'DELETE' } ).then( function () {
				fresh[ 1 ]( null );
				props.reload();
			}, function ( error ) {
				err[ 1 ]( error );
			} );
		}

		var state = data.code; // null | {status: active|pending_confirm, expires_at}

		// The code only exists in this tab's memory, right after it was created.
		if ( fresh[ 0 ] ) {
			var waiting = state && 'pending_confirm' === state.status;
			// From the code's own expiry, not the poll: right after creation the poll data predates the code.
			var expired = ! waiting && new Date( fresh[ 0 ].expires_at ).getTime() <= Date.now();
			return el(
				S.Card,
				{ title: __( 'Connect to your Hub', 'svmpforge-product-sync-for-woocommerce' ) },
				expired
					? el( S.Notice, { kind: 'warning' }, __( 'The code expired before the Hub used it. Create a new one.', 'svmpforge-product-sync-for-woocommerce' ) )
					: el(
							'div',
							null,
							el(
								'div',
								{ className: 'svmp-copyrow' },
								el( 'div', null, el( 'span', { className: 'svmp-copyrow__label' }, __( 'Connection code', 'svmpforge-product-sync-for-woocommerce' ) ), el( 'code', { className: 'svmp-bigcode', id: 'svmp-code-text' }, fresh[ 0 ].code ) ),
								el( S.Copy, { text: fresh[ 0 ].code } )
							),
							el(
								'div',
								{ className: 'svmp-copyrow' },
								el( 'div', null, el( 'span', { className: 'svmp-copyrow__label' }, __( 'This store’s address', 'svmpforge-product-sync-for-woocommerce' ) ), el( 'code', { className: 'svmp-code' }, S.boot.homeUrl ) ),
								el( S.Copy, { text: S.boot.homeUrl } )
							),
							el( 'p', { className: 'svmp-muted' }, sprintf( __( 'The code works once and expires in %d minutes. It is only shown now — treat it like a password.', 'svmpforge-product-sync-for-woocommerce' ), minutesLeft( fresh[ 0 ].expires_at ) ) ),
							el( HubSteps ),
							el(
								'p',
								{ className: 'svmp-wait' },
								el( 'span', { className: 'spinner is-active svmp-spinner-inline' } ),
								waiting
									? __( 'The Hub reached this store — finishing the secure handshake…', 'svmpforge-product-sync-for-woocommerce' )
									: __( 'Waiting for the Hub to use the code…', 'svmpforge-product-sync-for-woocommerce' )
							)
				  ),
				err[ 0 ] ? el( S.Notice, { kind: 'error' }, err[ 0 ].message ) : null,
				el(
					'div',
					{ className: 'svmp-row-actions' },
					expired
						? el( S.Button, { variant: 'primary', busy: busy[ 0 ], onClick: createCode }, __( 'Create a new code', 'svmpforge-product-sync-for-woocommerce' ) )
						: el( S.Button, { onClick: cancelCode }, __( 'Cancel this code', 'svmpforge-product-sync-for-woocommerce' ) )
				)
			);
		}

		if ( state && 'pending_confirm' === state.status ) {
			return el(
				S.Card,
				{ title: __( 'Connect to your Hub', 'svmpforge-product-sync-for-woocommerce' ) },
				el( 'p', { className: 'svmp-wait' }, el( 'span', { className: 'spinner is-active svmp-spinner-inline' } ), __( 'The Hub reached this store — finishing the secure handshake…', 'svmpforge-product-sync-for-woocommerce' ) )
			);
		}

		if ( state && 'active' === state.status ) {
			return el(
				S.Card,
				{ title: __( 'Connect to your Hub', 'svmpforge-product-sync-for-woocommerce' ) },
				el( 'p', null, sprintf( __( 'A connection code is active and expires in %d minutes. For safety a code is shown only once, when it is created — if you no longer have it, create a new one (the old one stops working).', 'svmpforge-product-sync-for-woocommerce' ), minutesLeft( state.expires_at ) ) ),
				err[ 0 ] ? el( S.Notice, { kind: 'error' }, err[ 0 ].message ) : null,
				el(
					'div',
					{ className: 'svmp-row-actions' },
					el( S.Button, { variant: 'primary', busy: busy[ 0 ], onClick: createCode }, __( 'Create a new code', 'svmpforge-product-sync-for-woocommerce' ) ),
					el( S.Button, { onClick: cancelCode }, __( 'Cancel the code', 'svmpforge-product-sync-for-woocommerce' ) )
				)
			);
		}

		return el(
			S.Card,
			{ title: __( 'Connect to your Hub', 'svmpforge-product-sync-for-woocommerce' ) },
			el( 'p', null, props.readopt
				? __( 'Create a reconnection code, then enter it on your Hub. This store keeps its site ID and its products.', 'svmpforge-product-sync-for-woocommerce' )
				: __( 'Create a one-time connection code, then enter it on your Hub. The two sites exchange keys over a secure handshake — no copying of passwords or API keys.', 'svmpforge-product-sync-for-woocommerce' ) ),
			err[ 0 ] ? el( S.Notice, { kind: 'error' }, err[ 0 ].message ) : null,
			el(
				'div',
				{ className: 'svmp-row-actions' },
				el( S.Button, { variant: 'primary', busy: busy[ 0 ], onClick: createCode }, props.readopt ? __( 'Create reconnection code', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Create connection code', 'svmpforge-product-sync-for-woocommerce' ) )
			)
		);
	}

	function Store() {
		var fresh = S.useState( null );
		var poll = S.usePoll( function () {
			return S.get( '/admin/connection' );
		}, 4000, [] );
		var data = poll.data;
		if ( ! data ) {
			return poll.error ? el( S.Notice, { kind: 'error' }, poll.error.message ) : el( S.Spinner );
		}

		// Pairing an unconfigured site sets its role to `node`; reload so menus and boot data match.
		if ( data.paired && ! S.boot.isNode && ! window.svmpReloading ) {
			window.svmpReloading = true;
			window.setTimeout( function () {
				window.location.reload();
			}, 1200 );
		}

		return el(
			'div',
			null,
			el( S.PageHead, {
				title: __( 'This store', 'svmpforge-product-sync-for-woocommerce' ),
				description: data.paired
					? sprintf( __( 'Connected to %s. Products with a source elsewhere follow it; your own products can be sent to other stores through the Hub.', 'svmpforge-product-sync-for-woocommerce' ), data.hub && data.hub.url ? data.hub.url : __( 'the Hub', 'svmpforge-product-sync-for-woocommerce' ) )
					: __( 'Connect this store to the website that runs your network (the Hub).', 'svmpforge-product-sync-for-woocommerce' ),
			} ),
			el(
				'div',
				{ className: 'svmp-kpis' },
				el( S.Kpi, { label: __( 'Connection', 'svmpforge-product-sync-for-woocommerce' ), value: data.paired ? __( 'Connected', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Not connected', 'svmpforge-product-sync-for-woocommerce' ), bad: ! data.paired } ),
				el( S.Kpi, { label: __( 'Site ID', 'svmpforge-product-sync-for-woocommerce' ), value: data.site_id || '—' } ),
				el( S.Kpi, { label: __( 'Identity', 'svmpforge-product-sync-for-woocommerce' ), value: S.label( data.identity_state || 'ok' ), warn: 'ok' !== ( data.identity_state || 'ok' ) } )
			),
			el( IdentityNotice, { state: data.identity_state || 'ok', reload: poll.reload } ),
			data.paired ? el( ConnectedPanel, { data: data, justPaired: !! fresh[ 0 ] } ) : el( ConnectIntro ),
			el( S.Updated, { at: new Date().toISOString(), error: poll.error } )
		);
	}

	/** The unpaired store's one next step: create a connection code for the Hub. */
	function ConnectIntro() {
		if ( ! S.boot.caps.connect ) {
			return el( S.Notice, { kind: 'info' }, __( 'Ask an administrator to connect this store to your Hub.', 'svmpforge-product-sync-for-woocommerce' ) );
		}
		return el(
			S.Card,
			{ title: __( 'Connect to your Hub', 'svmpforge-product-sync-for-woocommerce' ) },
			el( 'p', null, __( 'Create a one-time connection code on this store, then enter this store’s address and the code on your Hub. The two sites exchange signing keys — no passwords or API keys.', 'svmpforge-product-sync-for-woocommerce' ) ),
			el(
				'div',
				{ className: 'svmp-row-actions' },
				el( S.Button, { variant: 'primary', onClick: function () {
					S.go( 'connections/code' );
				} }, __( 'Create a connection code', 'svmpforge-product-sync-for-woocommerce' ) ),
				el( 'a', { className: 'svmp-muted', href: '#/connections/new' }, __( 'Start from a website address', 'svmpforge-product-sync-for-woocommerce' ) )
			)
		);
	}

	/** Create (or recreate) a connection code. A paired store can issue a reconnection code. */
	S.CodeConnect = function () {
		var fresh = S.useState( null );
		var poll = S.usePoll( function () {
			return S.get( '/admin/connection' );
		}, 4000, [] );
		var data = poll.data;
		if ( ! data ) {
			return poll.error ? el( S.Notice, { kind: 'error' }, poll.error.message ) : el( S.Spinner );
		}
		if ( data.paired && ! S.boot.isNode && ! window.svmpReloading ) {
			window.svmpReloading = true;
			window.setTimeout( function () {
				window.location.reload();
			}, 1200 );
		}
		return el(
			'div',
			null,
			el( S.PageHead, {
				title: data.paired ? __( 'Reconnect with a code', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Connect with a code', 'svmpforge-product-sync-for-woocommerce' ),
				description: __( 'Create a one-time code on this store, then enter it on your Hub.', 'svmpforge-product-sync-for-woocommerce' ),
			} ),
			el( ConnectFlow, { data: data, fresh: fresh, reload: poll.reload, readopt: !! data.paired } )
		);
	};

	/* ---------------------------------------------------------------- Setup (unconfigured, S29) */

	/** After a reset: when, by whom, and that the products are still there. */
	function resetNote() {
		var last = S.boot.lastReset;
		if ( ! last || ! last.at ) {
			return null;
		}
		return el(
			S.Notice,
			{ kind: 'info' },
			'hub' === last.by
				? sprintf( __( 'Product Sync was reset by your Hub (%1$s) %2$s. Your products are still here. Connect this website again to start syncing.', 'svmpforge-product-sync-for-woocommerce' ), last.hub || '', S.timeAgo( last.at ) )
				: sprintf( __( 'Product Sync was reset %1$s by %2$s. Your products are still here. Connect your websites again to start syncing.', 'svmpforge-product-sync-for-woocommerce' ), S.timeAgo( last.at ), last.by || __( 'an administrator', 'svmpforge-product-sync-for-woocommerce' ) )
		);
	}

	function Setup() {
		var poll = S.usePoll( function () {
			return S.get( '/admin/setup' );
		}, 15000, [] );
		var data = poll.data;
		if ( ! data ) {
			return poll.error ? el( S.Notice, { kind: 'error' }, poll.error.message ) : el( S.Spinner );
		}

		var canManage = S.boot.caps.connect;

		return el(
			'div',
			{ className: 'wrap' },
			el( S.PageHead, {
				title: __( 'Set up Product Sync', 'svmpforge-product-sync-for-woocommerce' ),
				description: __( 'Connect this website to your other website. Roles and keys are set up on each site by its own administrator.', 'svmpforge-product-sync-for-woocommerce' ),
			} ),
			resetNote(),
			canManage ? null : el( S.Notice, { kind: 'info' }, __( 'Ask an administrator to finish the setup — your account can view but not change connections.', 'svmpforge-product-sync-for-woocommerce' ) ),
			canManage
				? el(
						S.Card,
						{ title: __( 'Connect your websites', 'svmpforge-product-sync-for-woocommerce' ), className: 'svmp-conn-empty' },
						el( 'p', null, __( 'Install this plugin on both websites, then connect them from here: enter the other site’s address, create a one-time connection code on the store, and paste it on the Hub.', 'svmpforge-product-sync-for-woocommerce' ) ),
						el( S.Button, { variant: 'primary', onClick: function () {
							S.go( 'connections/new' );
						} }, __( 'Connect website', 'svmpforge-product-sync-for-woocommerce' ) )
				  )
				: null,
			el( S.ResetCard, { onlyWithData: true } ),
			el(
				'p',
				{ className: 'svmp-muted' },
				sprintf( __( 'This site: %1$s · WordPress %2$s · WooCommerce %3$s · Plugin %4$s', 'svmpforge-product-sync-for-woocommerce' ), S.boot.homeUrl, data.versions.wp, data.versions.wc || '—', data.versions.plugin ),
				data.https ? null : ' · ' + __( 'Served over http — fine for testing, use https in production.', 'svmpforge-product-sync-for-woocommerce' )
			)
		);
	}

	if ( S.boot.isHub ) {
		if ( S.boot.isNode ) {
			S.screens.store = Store;
		}
	} else if ( S.boot.isNode ) {
		S.screens[ '' ] = Store;
		S.screens.connection = Store;
	} else {
		S.screens[ '' ] = Setup;
		S.screens.setup = Setup;
		S.screens.connection = Store;
	}
} )( window.svmp );
