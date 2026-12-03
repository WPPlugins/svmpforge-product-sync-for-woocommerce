/**
 * Connecting websites: enter an address, check it, then pair with a one-time connection code
 * created on the other site's own admin. Shown as the Websites dialog on the Hub (design mockup
 * Websites.dc.html) and as a page on stores, plus the store's Website Connections screen.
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
	var Fragment = S.Fragment;

	function saveState( state ) {
		try {
			window.sessionStorage.setItem( 'svmpConnect', JSON.stringify( state ) );
		} catch ( e ) {}
	}
	function loadState() {
		try {
			return JSON.parse( window.sessionStorage.getItem( 'svmpConnect' ) || 'null' );
		} catch ( e ) {
			return null;
		}
	}
	function clearState() {
		try {
			window.sessionStorage.removeItem( 'svmpConnect' );
		} catch ( e ) {}
	}
	S.connectState = { save: saveState, load: loadState, clear: clearState };

	function hostOf( url ) {
		try {
			return new URL( url ).host;
		} catch ( e ) {
			return url;
		}
	}

	/** Compare plugin versions (1.2.10 > 1.2.9); pre-release suffixes are ignored. */
	function older( a, b ) {
		var pa = String( a || '' ).split( '-' )[ 0 ].split( '.' ).map( Number );
		var pb = String( b || '' ).split( '-' )[ 0 ].split( '.' ).map( Number );
		for ( var i = 0; i < 3; i++ ) {
			if ( ( pa[ i ] || 0 ) !== ( pb[ i ] || 0 ) ) {
				return ( pa[ i ] || 0 ) < ( pb[ i ] || 0 );
			}
		}
		return false;
	}

	var STEPS = [ __( 'Website', 'svmpforge-product-sync-for-woocommerce' ), __( 'Check', 'svmpforge-product-sync-for-woocommerce' ), __( 'Connection code', 'svmpforge-product-sync-for-woocommerce' ), __( 'Connect', 'svmpforge-product-sync-for-woocommerce' ) ];

	var PROGRESS = {
		checking: [ 8, 30 ],
		checked: [ 34, 34 ],
		choose: [ 34, 34 ],
		prepare: [ 40, 54 ],
		code: [ 58, 58 ],
		finish: [ 66, 86 ],
		wait: [ 88, 96 ],
		done: [ 100, 100 ],
	};

	function Row( props ) {
		return html`<div style="display: flex; justify-content: space-between; gap: 8px; padding: 6px 0; border-bottom: 1px solid #f0f0f1"><span>${ props.k }</span><span class=${ 'st ' + props.cls }>${ props.v }</span></div>`;
	}

	/**
	 * The connect flow. Props: `modal` (render as a dialog), `url` (start with this address, for a
	 * reconnect), `onClose`, `onConnected( result )`.
	 */
	function ConnectFlow( props ) {
		var saved = loadState();
		var st = useState( {
			phase: 'url',
			url: props.url || ( saved && saved.url ) || '',
			plan: saved && saved.plan ? saved.plan : null,
			name: saved && saved.name ? saved.name : '',
			check: null,
			error: null,
			result: null,
			test: null,
			code: '',
			issued: null,
		} );
		var s = st[ 0 ];
		function set( patch ) {
			st[ 1 ]( function ( prev ) {
				return Object.assign( {}, prev, patch );
			} );
		}
		var host = s.url ? hostOf( s.url ) : '';
		var name = s.name || ( s.check && s.check.site && s.check.site.name ) || host;
		var joining = 'other_hub' === s.plan;
		var step = { url: 1, checking: 1, checked: 2, choose: 2, prepare: 2, code: 3, finish: 4, wait: 4, done: 4 }[ s.phase ] || 1;
		var working = 'checking' === s.phase || ( 'prepare' === s.phase && ! s.error ) || ( 'finish' === s.phase && ! s.error ) || 'wait' === s.phase || ( 'code' === s.phase && joining && ! s.issued && ! s.error );
		var crept = useState( 0 );
		var pick = useState( 'this_hub' );
		useEffect(
			function () {
				if ( ! working ) {
					crept[ 1 ]( 0 );
					return undefined;
				}
				crept[ 1 ]( 0 );
				var timer = window.setInterval( function () {
					crept[ 1 ]( function ( n ) {
						return n < 16 ? n + 1 : n;
					} );
				}, 700 );
				return function () {
					window.clearInterval( timer );
				};
			},
			[ s.phase, working ]
		);

		function runCheck() {
			var url = String( s.url || '' ).trim();
			if ( ! url ) {
				return;
			}
			set( { phase: 'checking', error: null } );
			S.post( '/admin/connect/check', { url: url } )
				.then( function ( result ) {
					if ( ! result.ok ) {
						set( { phase: 'url', check: result, error: { message: result.message, problem: result.problem } } );
						return;
					}
					if ( 'choose' === result.plan ) {
						pick[ 1 ]( 'this_hub' );
					}
					set( { phase: 'choose' === result.plan ? 'choose' : 'checked', check: result, url: result.url, plan: 'choose' === result.plan ? null : result.plan, name: ( result.site && result.site.name ) || hostOf( result.url ) } );
				} )
				.catch( function ( error ) {
					set( { phase: 'url', error: { message: error.message } } );
				} );
		}

		function prepare() {
			set( { phase: 'prepare', error: null } );
			S.get( '/admin/setup' )
				.then( function ( setup ) {
					return setup.dedicated_key ? { wrote: false, dedicated_key: true } : S.post( '/admin/setup/key', {} );
				} )
				.then( function ( key ) {
					if ( ! key.dedicated_key && ! key.wrote ) {
						throw Object.assign(
							new Error(
								'key_invalid' === key.reason
									? __( 'An encryption key on this site is too short for Product Sync to use.', 'svmpforge-product-sync-for-woocommerce' )
									: __( 'Product Sync could not save its encryption key. WordPress must be able to write inside wp-content, then try again.', 'svmpforge-product-sync-for-woocommerce' )
							),
							{ setupLink: true }
						);
					}
					return S.post( '/admin/setup/role', { role: 'hub' } );
				} )
				.then( function () {
					set( { phase: 'code' } );
				} )
				.catch( function ( error ) {
					set( { phase: 'prepare', error: { message: error.message, setupLink: !! error.setupLink } } );
				} );
		}

		function issueCode() {
			set( { phase: 'code', error: null, issued: null } );
			S.post( '/admin/connection/code', { expected_hub_url: s.url } )
				.then( function ( result ) {
					set( { issued: result, phase: 'wait' } );
				} )
				.catch( function ( error ) {
					set( { phase: 'code', error: { message: error.message } } );
				} );
		}

		function afterCheck() {
			var otherRole = s.check && s.check.site ? s.check.site.role : '';
			if ( 'other_hub' === s.plan && ( 'hub' !== otherRole && 'hub_node' !== otherRole ) ) {
				set( {
					error: {
						message: sprintf( __( '%s is not set up as a Hub yet. Open Product Sync there and connect from that website, choosing it as the main one. Or go back and choose this website as the Hub.', 'svmpforge-product-sync-for-woocommerce' ), name ),
					},
				} );
				return;
			}
			if ( 'this_hub' === s.plan && 'hub' !== S.boot.role && 'hub_node' !== S.boot.role ) {
				prepare();
				return;
			}
			if ( 'other_hub' === s.plan ) {
				issueCode();
				return;
			}
			set( { phase: 'code' } );
		}

		function confirmHub() {
			var chosen = 'other_hub' === pick[ 0 ] ? 'other_hub' : 'this_hub';
			set( { plan: chosen, error: null } );
			if ( 'this_hub' === chosen && 'hub' !== S.boot.role && 'hub_node' !== S.boot.role ) {
				prepare();
				return;
			}
			if ( 'other_hub' === chosen ) {
				var otherRole = s.check && s.check.site ? s.check.site.role : '';
				if ( 'hub' !== otherRole && 'hub_node' !== otherRole ) {
					set( {
						phase: 'checked',
						plan: chosen,
						error: {
							message: sprintf( __( '%s is not set up as a Hub yet. Open Product Sync there and connect from that website, choosing it as the main one. Or choose this website as the Hub.', 'svmpforge-product-sync-for-woocommerce' ), name ),
						},
					} );
					return;
				}
				issueCode();
				return;
			}
			set( { phase: 'code' } );
		}

		function connectWithCode() {
			var code = String( s.code || '' ).trim();
			if ( ! code ) {
				return;
			}
			set( { phase: 'finish', error: null } );
			saveState( { url: s.url, plan: s.plan, name: name } );
			S.post( '/admin/sites', { url: s.url, code: code, mode: 'reconnect' === s.plan ? 're_adopt' : 'new' } )
				.then( function ( result ) {
					clearState();
					if ( result && result.site_id ) {
						set( { phase: 'wait', result: result, name: result.name || name } );
						return;
					}
					set( { phase: 'finish', error: { message: result && result.message ? result.message : __( 'The connection did not start.', 'svmpforge-product-sync-for-woocommerce' ) } } );
				} )
				.catch( function ( error ) {
					set( { phase: 'finish', error: { message: error.message } } );
				} );
		}

		var waiting = 'wait' === s.phase;
		var waitPoll = S.usePoll(
			function () {
				if ( ! waiting ) {
					return Promise.resolve( {} );
				}
				if ( 'this_hub' === s.plan || 'reconnect' === s.plan ) {
					return S.get( '/admin/sites' ).then( function ( data ) {
						var mine = ( data.sites || [] ).filter( function ( site ) {
							return s.result && site.site_id === s.result.site_id;
						} )[ 0 ];
						return { connected: !! mine && 'active' === mine.status };
					} );
				}
				return S.get( '/admin/connection' ).then( function ( data ) {
					return { connected: !! data.paired };
				} );
			},
			2500,
			[ waiting, s.plan ]
		);
		useEffect(
			function () {
				if ( waiting && waitPoll.data && waitPoll.data.connected ) {
					set( { phase: 'done' } );
				}
			},
			[ waiting, waitPoll.data ]
		);

		useEffect(
			function () {
				if ( 'done' === s.phase && S.boot.isHub && s.result && s.result.site_id && ! s.test ) {
					S.post( '/admin/sites/' + s.result.site_id + '/test', {} )
						.then( function ( test ) {
							set( { test: test } );
						} )
						.catch( function () {} );
					if ( props.onConnected ) {
						props.onConnected( s.result );
					}
				}
			},
			[ s.phase ]
		);

		var body;
		var check = s.check || {};
		var site = check.site || {};
		if ( 'checking' === s.phase ) {
			body = null;
		} else if ( 1 === step ) {
			body = html`<div style="display: flex; flex-direction: column; gap: 12px">
				<p style="margin: 0">${ __( 'On the website you want to connect, install and activate', 'svmpforge-product-sync-for-woocommerce' ) } <strong>Svmpforge Product Sync</strong>. ${ __( 'Then enter its address here. You will create a one-time connection code on that website’s own Product Sync screen — no passwords or API keys to copy.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
				<div class="field"><label for="svmp-cw-url">${ __( 'Website address', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-cw-url" type="url" value=${ s.url } placeholder="https://your-other-store.com" disabled=${ 'checking' === s.phase } onInput=${ function ( e ) {
					set( { url: e.target.value } );
				} } onKeyDown=${ function ( e ) {
					if ( 'Enter' === e.key ) {
						runCheck();
					}
				} } /><span class="help">${ __( 'The address from Settings → General on that website. HTTPS is recommended.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
				${ s.error ? html`<div class="notice notice-error"><p>${ s.error.message }</p></div>` : null }
			</div>`;
		} else if ( 2 === step ) {
			var mine = S.boot.version;
			body = html`<div style="display: flex; flex-direction: column; gap: 6px">
				<strong>${ sprintf( __( 'Checking %s', 'svmpforge-product-sync-for-woocommerce' ), name ) }</strong>
				<${ Row } k=${ __( 'Website answers', 'svmpforge-product-sync-for-woocommerce' ) } v=${ host } cls="ok" />
				<${ Row } k=${ __( 'Product Sync plugin', 'svmpforge-product-sync-for-woocommerce' ) } v=${ site.version ? site.version + ( older( site.version, mine ) ? ' · ' + __( 'update recommended', 'svmpforge-product-sync-for-woocommerce' ) : ' · ' + __( 'compatible', 'svmpforge-product-sync-for-woocommerce' ) ) : __( 'active', 'svmpforge-product-sync-for-woocommerce' ) } cls=${ older( site.version, mine ) ? 'pend' : 'ok' } />
				<${ Row } k=${ __( 'HTTPS', 'svmpforge-product-sync-for-woocommerce' ) } v=${ site.https ? __( 'On', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Off (allowed, not recommended)', 'svmpforge-product-sync-for-woocommerce' ) } cls=${ site.https ? 'ok' : 'pend' } />
				<${ Row } k=${ __( 'Its role', 'svmpforge-product-sync-for-woocommerce' ) } v=${ 'hub' === site.role || 'hub_node' === site.role ? __( 'Hub', 'svmpforge-product-sync-for-woocommerce' ) : 'node' === site.role ? __( 'Store', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Not set up yet', 'svmpforge-product-sync-for-woocommerce' ) } cls="ok" />
				${ 'choose' === s.phase
					? null
					: html`<div class="notice notice-info"><p>${ 'reconnect' === s.plan
						? sprintf( __( '%s was connected to this Hub before. Create a reconnection code on it, then paste the code here: it keeps its site ID and its products.', 'svmpforge-product-sync-for-woocommerce' ), name )
						: 'this_hub' === s.plan
						? sprintf( __( 'This website is the Hub. %s connects to it as a store.', 'svmpforge-product-sync-for-woocommerce' ), name )
						: sprintf( __( '%s is the Hub. This website joins its network as a store.', 'svmpforge-product-sync-for-woocommerce' ), name ) }</p></div>` }
				${ 'prepare' === s.phase && ! s.error ? html`<div class="notice notice-info"><p>${ __( 'Preparing this website as the Hub…', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
				${ s.error
					? html`<div class="notice notice-error"><p>${ s.error.message } ${ s.error.setupLink ? html`<a href="#/setup">${ __( 'Open the setup screen', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }</p></div>`
					: null }
			</div>`;
		} else if ( 3 === step ) {
			body = joining
				? html`<div style="display: flex; flex-direction: column; gap: 10px">
					<strong>${ __( 'Create a connection code on this website', 'svmpforge-product-sync-for-woocommerce' ) }</strong>
					${ s.error ? html`<div class="notice notice-error"><p>${ s.error.message }</p></div>` : html`<p style="margin: 0">${ __( 'Creating a one-time code…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }
				</div>`
				: html`<div style="display: flex; flex-direction: column; gap: 10px">
					<strong>${ sprintf( __( 'Paste the connection code from %s', 'svmpforge-product-sync-for-woocommerce' ), host ) }</strong>
					<p style="margin: 0">${ sprintf( __( 'On %s, open Product Sync → Website Connections and create a one-time connection code. Paste the code here. It works once and expires in 15 minutes.', 'svmpforge-product-sync-for-woocommerce' ), host ) }</p>
					${ 'reconnect' === s.plan ? html`<p class="help" style="margin: 0">${ __( 'If that store is still connected, create a reconnection code there so it keeps its site ID.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
					<div class="field"><label for="svmp-cw-code">${ __( 'One-time connection code', 'svmpforge-product-sync-for-woocommerce' ) }</label><input id="svmp-cw-code" type="text" class="mono" autocomplete="off" spellcheck="false" value=${ s.code } onInput=${ function ( e ) {
						set( { code: e.target.value } );
					} } onKeyDown=${ function ( e ) {
						if ( 'Enter' === e.key ) {
							connectWithCode();
						}
					} } /></div>
					${ s.error ? html`<div class="notice notice-error"><p>${ s.error.message }</p></div>` : null }
				</div>`;
		} else {
			var t = s.test;
			var issued = s.issued;
			body = html`<div style="display: flex; flex-direction: column; gap: 6px">
				${ 'done' === s.phase ? null : html`<strong>${ sprintf( __( 'Connecting %s', 'svmpforge-product-sync-for-woocommerce' ), name ) }</strong>` }
				${ joining && issued
					? html`<div class="svmp-copyrow" style="margin: 8px 0"><div><span class="svmp-copyrow__label">${ __( 'Connection code', 'svmpforge-product-sync-for-woocommerce' ) }</span><code class="svmp-bigcode">${ issued.code }</code></div></div>
						<p style="margin: 0">${ sprintf( __( 'On %s, open Product Sync → Websites → Connect website, enter this store’s address and this code, then click Connect.', 'svmpforge-product-sync-for-woocommerce' ), host ) }</p>
						<p class="help" style="margin: 0">${ sprintf( __( 'The code works once and expires in %d minutes. Leave this page open — it finishes the handshake by itself.', 'svmpforge-product-sync-for-woocommerce' ), Math.max( 1, Math.ceil( ( new Date( issued.expires_at ).getTime() - Date.now() ) / 60000 ) ) ) }</p>`
					: html`<${ Row } k=${ __( 'Connection code', 'svmpforge-product-sync-for-woocommerce' ) } v=${ __( 'Accepted', 'svmpforge-product-sync-for-woocommerce' ) } cls="ok" />` }
				<${ Row } k=${ __( 'Signing keys exchanged', 'svmpforge-product-sync-for-woocommerce' ) } v=${ 'done' === s.phase ? __( 'Done', 'svmpforge-product-sync-for-woocommerce' ) : s.error ? __( 'Failed', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Working…', 'svmpforge-product-sync-for-woocommerce' ) } cls=${ 'done' === s.phase ? 'ok' : s.error ? 'fail' : 'proc' } />
				${ 'wait' === s.phase ? html`<${ Row } k=${ sprintf( __( 'Waiting for %s to confirm', 'svmpforge-product-sync-for-woocommerce' ), host ) } v=${ __( 'Usually a few seconds', 'svmpforge-product-sync-for-woocommerce' ) } cls="proc" />` : null }
				${ t && t.checks
					? t.checks.map( function ( c ) {
							return html`<${ Row } key=${ c.key } k=${ c.label } v=${ c.value } cls=${ c.state } />`;
					  } )
					: null }
				${ s.error ? html`<div class="notice notice-error"><p>${ s.error.message }</p></div>` : null }
				${ 'wait' === s.phase && ! s.error ? html`<p class="help" style="margin: 0">${ __( 'You can close this: the connection finishes in the background and the website appears in the list.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
				${ 'done' === s.phase
					? html`<div class="notice notice-success"><p>${ S.boot.isHub ? __( 'Products can now sync between your websites. Set up the first sync to copy products, with a dry run that changes nothing first.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'This store is connected. Changes sync automatically from now on.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
					: null }
			</div>`;
		}

		var back = null;
		var next = null;
		var busy = 'checking' === s.phase || ( 'prepare' === s.phase && ! s.error ) || ( 'finish' === s.phase && ! s.error ) || ( 'code' === s.phase && joining && ! s.issued && ! s.error );
		if ( 1 === step ) {
			next = { label: 'checking' === s.phase ? __( 'Checking…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Check website', 'svmpforge-product-sync-for-woocommerce' ), run: runCheck, disabled: ! String( s.url || '' ).trim() };
		} else if ( 2 === step ) {
			back = function () {
				set( { phase: 'url', plan: null, error: null } );
			};
			next = 'choose' === s.phase ? null : { label: s.error && 'prepare' === s.phase ? __( 'Try again', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Continue', 'svmpforge-product-sync-for-woocommerce' ), run: s.error && 'prepare' === s.phase ? prepare : afterCheck, disabled: ! s.plan };
		} else if ( 3 === step ) {
			back = function () {
				set( { phase: 'checked', error: null, issued: null } );
			};
			next = joining
				? s.error
					? { label: __( 'Try again', 'svmpforge-product-sync-for-woocommerce' ), run: issueCode }
					: null
				: { label: __( 'Connect', 'svmpforge-product-sync-for-woocommerce' ), run: connectWithCode, disabled: ! String( s.code || '' ).trim() };
		} else if ( 'done' === s.phase ) {
			back = props.onClose
				? function () {
						props.onClose( true );
				  }
				: null;
			next = S.boot.isHub ? { label: __( 'Set up the first sync', 'svmpforge-product-sync-for-woocommerce' ), run: function () {
				window.location.hash = '#/jobs/new';
			} } : null;
		} else if ( s.error ) {
			back = function () {
				clearState();
				set( { phase: 'url', error: null, result: null, issued: null, code: '' } );
			};
			next = joining ? { label: __( 'Try again', 'svmpforge-product-sync-for-woocommerce' ), run: issueCode } : { label: __( 'Try again', 'svmpforge-product-sync-for-woocommerce' ), run: connectWithCode };
		}

		var progress = null;
		if ( PROGRESS[ s.phase ] && 'choose' !== s.phase ) {
			var range = PROGRESS[ s.phase ];
			var pct = Math.min( range[ 1 ], range[ 0 ] + ( working ? crept[ 0 ] : 0 ) );
			var progressTitle = __( 'Connecting the websites', 'svmpforge-product-sync-for-woocommerce' );
			var progressHint = '';
			if ( s.error && ( 'finish' === s.phase || 'prepare' === s.phase || 'code' === s.phase ) ) {
				progressTitle = __( 'The connection stopped', 'svmpforge-product-sync-for-woocommerce' );
				progressHint = __( 'Nothing was left half-connected. Try again, or start over.', 'svmpforge-product-sync-for-woocommerce' );
			} else if ( 'checking' === s.phase ) {
				progressTitle = sprintf( __( 'Checking %s', 'svmpforge-product-sync-for-woocommerce' ), name );
				progressHint = __( 'Looking up Product Sync on that website. Stay on this page.', 'svmpforge-product-sync-for-woocommerce' );
			} else if ( 'prepare' === s.phase ) {
				progressTitle = __( 'Preparing this website', 'svmpforge-product-sync-for-woocommerce' );
				progressHint = __( 'Saving the encryption key and setting this website as the Hub.', 'svmpforge-product-sync-for-woocommerce' );
			} else if ( 'code' === s.phase ) {
				progressTitle = joining ? __( 'Creating a connection code', 'svmpforge-product-sync-for-woocommerce' ) : sprintf( __( 'Paste the code from %s', 'svmpforge-product-sync-for-woocommerce' ), host );
				progressHint = joining
					? __( 'This website creates a one-time code. You enter it on the Hub.', 'svmpforge-product-sync-for-woocommerce' )
					: __( 'Create the code on the other website’s Product Sync screen, then paste it here.', 'svmpforge-product-sync-for-woocommerce' );
			} else if ( 'finish' === s.phase ) {
				progressTitle = sprintf( __( 'Connecting %s', 'svmpforge-product-sync-for-woocommerce' ), name );
				progressHint = __( 'Exchanging signing keys. Stay on this page until this finishes.', 'svmpforge-product-sync-for-woocommerce' );
			} else if ( 'wait' === s.phase ) {
				progressTitle = __( 'Waiting for confirmation', 'svmpforge-product-sync-for-woocommerce' );
				progressHint = __( 'The other website is confirming the connection. This usually takes a few seconds.', 'svmpforge-product-sync-for-woocommerce' );
			} else if ( 'done' === s.phase ) {
				progressTitle = sprintf( __( '%s is connected', 'svmpforge-product-sync-for-woocommerce' ), name );
				progressHint = __( 'The two websites are linked.', 'svmpforge-product-sync-for-woocommerce' );
			} else {
				progressTitle = __( 'Website checked', 'svmpforge-product-sync-for-woocommerce' );
				progressHint = __( 'Review the details, then continue.', 'svmpforge-product-sync-for-woocommerce' );
			}
			var stageAt = { checking: 0, checked: 1, choose: 1, prepare: 1, code: 1, finish: 2, wait: 3, done: 4 }[ s.phase ];
			var stageNames = [
				__( 'Check the website', 'svmpforge-product-sync-for-woocommerce' ),
				__( 'Use a connection code', 'svmpforge-product-sync-for-woocommerce' ),
				__( 'Exchange signing keys', 'svmpforge-product-sync-for-woocommerce' ),
				__( 'Confirm the connection', 'svmpforge-product-sync-for-woocommerce' ),
			];
			progress = html`<div class=${ 'svmp-connect-progress' + ( working ? ' is-active' : '' ) + ( 'done' === s.phase ? ' is-done' : '' ) } role="status" aria-live="polite">
				<p class="svmp-connect-progress__label">${ progressTitle }</p>
				<div class="svmp-hero-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow=${ pct } aria-label=${ progressTitle }><div class="svmp-hero-bar__fill" style=${ 'width:' + pct + '%' }></div></div>
				<p class="svmp-connect-progress__hint">${ progressHint }</p>
				${ 'done' === s.phase ? null : html`<ol class="svmp-connect-stages">${ stageNames.map( function ( label, i ) {
					var cls = i < stageAt ? 'is-done' : i === stageAt ? ( s.error ? 'is-failed' : 'is-current' ) : '';
					return html`<li key=${ i } class=${ cls }>${ label }</li>`;
				} ) }</ol>` }
			</div>`;
		}

		var steps = html`<ol class="steps">${ STEPS.map( function ( label, i ) {
			return html`<li key=${ i } class=${ i + 1 < step || 'done' === s.phase ? 'done' : i + 1 === step ? 'cur' : '' }><span></span>${ i + 1 }. ${ label }</li>`;
		} ) }</ol>`;
		var buttons = html`<div style="display: flex; justify-content: space-between; gap: 8px; width: 100%">
			<button type="button" class="components-button is-tertiary" disabled=${ ! back || busy } onClick=${ back }>${ 'done' === s.phase ? __( 'Done', 'svmpforge-product-sync-for-woocommerce' ) : s.error && step >= 4 ? __( 'Start over', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Back', 'svmpforge-product-sync-for-woocommerce' ) }</button>
			${ next ? html`<button type="button" class="components-button is-primary" disabled=${ busy || next.disabled } onClick=${ next.run }>${ next.label }</button>` : null }
		</div>`;
		var title = props.title || __( 'Connect a website', 'svmpforge-product-sync-for-woocommerce' );
		var hubChoice = null;
		if ( 'choose' === s.phase ) {
			hubChoice = html`<${ S.Dialog } title=${ __( 'Which website is the main one?', 'svmpforge-product-sync-for-woocommerce' ) } onClose=${ function () {
				set( { phase: 'url', plan: null, error: null } );
			} } footer=${ html`<div style="display: flex; justify-content: flex-end; gap: 8px; width: 100%"><button type="button" class="components-button is-tertiary" onClick=${ function () {
				set( { phase: 'url', plan: null, error: null } );
			} }>${ __( 'Back', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" onClick=${ confirmHub }>${ __( 'Continue', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>` }><div style="display: flex; flex-direction: column; gap: 10px">
				<p style="margin: 0">${ __( 'The check has finished. Choose which website runs the sync. The other one connects to it as a store.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
				<label style="display: flex; gap: 8px; align-items: center"><input type="radio" name="svmp-cw-plan" checked=${ 'this_hub' === pick[ 0 ] } onChange=${ function () {
					pick[ 1 ]( 'this_hub' );
				} } />${ __( 'This website', 'svmpforge-product-sync-for-woocommerce' ) }</label>
				<label style="display: flex; gap: 8px; align-items: center"><input type="radio" name="svmp-cw-plan" checked=${ 'other_hub' === pick[ 0 ] } onChange=${ function () {
					pick[ 1 ]( 'other_hub' );
				} } />${ name }</label>
			</div></${ S.Dialog }>`;
		}

		if ( props.modal ) {
			return html`<${ Fragment }><${ S.Dialog } wide=${ true } title=${ title } busy=${ busy } onClose=${ function () {
				props.onClose( 'done' === s.phase );
			} } footer=${ buttons }>${ steps }${ progress }${ body }</${ S.Dialog }>${ hubChoice }</${ Fragment }>`;
		}
		return html`<${ Fragment }><section class="card">
			<div class="card-h"><div><h2>${ title }</h2></div></div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 16px">${ steps }${ progress }${ body }</div>
			<div class="card-f">${ buttons }</div>
		</section>${ hubChoice }</${ Fragment }>`;
	}
	S.ConnectFlow = ConnectFlow;

	function StoreRow( props ) {
		var data = props.data;
		var test = useState( null );
		return html`<section class="card">
			<div class="card-h" style="align-items: flex-start"><div><h2>${ __( 'Your Hub', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p class="mono">${ data.hub.url }</p></div><span class="st ok">${ __( 'Connected', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
			<div class="card-b" style="display: flex; flex-direction: column; gap: 10px">
				<p class="muted" style="margin: 0">${ __( 'Product changes on this store are sent to the Hub, and products from your other stores arrive here according to the Hub’s rules.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
				${ test[ 0 ] ? html`<div class=${ 'notice ' + ( test[ 0 ].ok ? 'notice-success' : 'notice-error' ) }><p>${ test[ 0 ].ok ? sprintf( __( 'The Hub answered in %d ms.', 'svmpforge-product-sync-for-woocommerce' ), test[ 0 ].latency_ms || 0 ) : __( 'The Hub did not answer.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` : null }
			</div>
			<div class="card-f">
				${ S.boot.caps.operate
					? html`<button type="button" class="components-button is-secondary is-small" onClick=${ function () {
							S.post( '/admin/connection/test' ).then( test[ 1 ], function () {
								test[ 1 ]( { ok: false } );
							} );
					  } }>${ __( 'Test connection', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }
				${ S.boot.caps.connect
					? html`<a class="components-button is-tertiary is-small" href="#/connections/code">${ __( 'Create a reconnection code', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
					: null }
				<span class="spacer"></span>
				${ S.boot.caps.connect
					? html`<button type="button" class="components-button is-tertiary is-small" style="color: #cc1818" onClick=${ function () {
							if ( window.confirm( __( 'Disconnect this store from its Hub? Synced products stay but stop updating.', 'svmpforge-product-sync-for-woocommerce' ) ) ) {
								S.post( '/admin/connection/disconnect' ).then( function () {
									window.location.reload();
								} );
							}
					  } }>${ __( 'Disconnect', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }
			</div>
		</section>`;
	}

	function Connections( props ) {
		if ( S.boot.isHub && S.screens.websites ) {
			return S.el( S.screens.websites, props );
		}
		var connecting = 'new' === props.route[ 1 ];
		if ( 'code' === props.route[ 1 ] && S.CodeConnect ) {
			return html`<div class="wrap">${ S.el( S.CodeConnect ) }</div>`;
		}
		var poll = S.usePoll(
			function () {
				if ( connecting ) {
					return Promise.resolve( null );
				}
				return S.get( '/admin/connection' );
			},
			10000,
			[ connecting ]
		);
		var data = poll.data;
		var paired = data && data.paired && ! ( data.hub && data.hub.site_id === S.boot.siteId );
		return html`<div class="wrap">
			<div class="head"><div><h2 class="wp-heading-inline">${ __( 'Website Connections', 'svmpforge-product-sync-for-woocommerce' ) }</h2>${ ! paired && ! connecting && S.boot.caps.connect ? html`<a class="page-title-action" href="#/connections/code">${ __( 'Connect website', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }<p class="desc">${ __( 'The Hub this store syncs with.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			${ ! connecting && poll.error ? html`<div class="notice notice-error"><p>${ poll.error.message }</p></div>` : null }
			${ data && 'suspect' === data.identity_state && S.IdentityNotice ? S.el( S.IdentityNotice, { state: 'suspect', reload: poll.reload } ) : null }
			${ connecting
				? html`<${ ConnectFlow } onClose=${ function () {
						window.location.hash = '#/connections';
						window.location.reload();
				  } } />`
				: ! data
				? html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
				: paired
				? html`<${ StoreRow } data=${ data } />`
				: html`<section class="card"><div class="card-b" style="display: flex; flex-direction: column; gap: 10px; align-items: flex-start">
					<p style="margin: 0">${ __( 'This store is not connected to your Hub yet. Create a one-time connection code here, then enter it on the Hub.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
					${ S.boot.caps.connect ? html`<a class="components-button is-primary" href="#/connections/code">${ __( 'Create a connection code', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : html`<p class="muted">${ __( 'Ask an administrator to connect one.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }
				</div></section>` }
			${ ! connecting && data ? html`<${ S.ResetCard } />` : null }
		</div>`;
	}

	S.screens.connections = Connections;
	if ( S.boot.isNode && ! S.boot.isHub ) {
		S.screens[ '' ] = Connections;
		S.screens.connection = Connections;
	}
} )( window.svmp );
