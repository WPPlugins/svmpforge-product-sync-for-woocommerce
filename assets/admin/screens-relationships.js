/**
 * Relationships & per-store rules (design mockup Relationships.dc.html): who sends updates to whom,
 * and for one relationship its direction and mode, fields, products, stock, prices and media, an
 * impact preview, and a save that can also start "Apply rules to existing copies".
 *
 * @package Svmpforge\ProductSync
 */
( function ( S ) {
	'use strict';

	if ( ! S.boot.isHub || ! S.rulesKit ) {
		return;
	}

	var html = S.html;
	var __ = S.__;
	var sprintf = S.sprintf;
	var useState = S.useState;
	var useEffect = S.useEffect;
	var useRef = S.useRef;
	var Fragment = S.Fragment;
	var K = S.rulesKit;

	var EDIT_POLICIES = [
		[ 'protect_excluded_only', __( 'Read-only source fields; stray edits are overwritten on the next source change (default)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'allow_and_keep', __( 'Allow and keep: the field stops syncing for that product', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'allow_until_next_change', __( 'Allow until the source changes that field', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var CONFLICTS = [
		[ 'source_wins', __( 'Source wins; if the source change is older, ask (default)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'manual', __( 'Always ask', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'master_wins', __( 'Master store wins', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'latest_wins', __( 'Latest change wins (not recommended)', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var INVENTORY = [
		[ 'shared', __( 'Shared stock with the network (+ / − changes)', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'source_authoritative', __( 'Copy the source quantity', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'independent', __( 'Independent: don’t sync stock', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var IMAGES = [
		[ 'gallery', __( 'Main image and gallery', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'main', __( 'Main image only', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'none', __( 'Don’t sync images', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var TERMS = [
		[ 'create', __( 'Map by slug; create missing categories and attribute terms', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'no_attr_terms', __( 'Map by slug; create missing categories; don’t create attribute terms', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'no_cats', __( 'Don’t sync categories', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var ROUNDING = [
		[ '', __( 'No rounding', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ '0.99', __( 'Round to .99', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ '0.95', __( 'Round to .95', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ '0.05', __( 'Nearest 0.05', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var SALE_KEYS = [ 'sale_price', 'date_on_sale_from_gmt', 'date_on_sale_to_gmt' ];
	var TYPES = [
		[ 'simple', __( 'Simple', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'variable', __( 'Variable', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'grouped', __( 'Grouped', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'external', __( 'External', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var TABS = [
		[ 'dir', __( 'Direction & mode', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'fields', __( 'Fields', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'products', __( 'Products', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'stock', __( 'Stock, prices & media', 'svmpforge-product-sync-for-woocommerce' ) ],
		[ 'preview', __( 'Impact preview', 'svmpforge-product-sync-for-woocommerce' ) ],
	];
	var NAMES = {
		global_unique_id: __( 'GTIN, UPC, EAN or ISBN', 'svmpforge-product-sync-for-woocommerce' ),
		sku: __( 'SKU', 'svmpforge-product-sync-for-woocommerce' ),
		date_on_sale_from_gmt: __( 'Sale start date', 'svmpforge-product-sync-for-woocommerce' ),
		date_on_sale_to_gmt: __( 'Sale end date', 'svmpforge-product-sync-for-woocommerce' ),
		upsell_ids: __( 'Upsells', 'svmpforge-product-sync-for-woocommerce' ),
		cross_sell_ids: __( 'Cross-sells', 'svmpforge-product-sync-for-woocommerce' ),
	};

	function fieldName( key ) {
		return NAMES[ key ] || S.label( key );
	}

	function statusLabel( status ) {
		return (
			{
				active: __( 'Active', 'svmpforge-product-sync-for-woocommerce' ),
				paused: __( 'Paused', 'svmpforge-product-sync-for-woocommerce' ),
				draft: __( 'Draft (not sending yet)', 'svmpforge-product-sync-for-woocommerce' ),
			}[ status ] || S.label( status )
		);
	}

	/** One line per effect of a relationship change (the server's impact preview). */
	function effectLines( effects ) {
		var lines = [];
		if ( ! effects ) {
			return lines;
		}
		if ( effects.mode_change ) {
			lines.push( sprintf( __( 'Mode: %1$s → %2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.label( effects.mode_change[ 0 ] ), S.label( effects.mode_change[ 1 ] ) ) );
		}
		if ( ( effects.two_way_fields_enabled || [] ).length ) {
			lines.push( sprintf( __( 'The store may now change %1$s for the whole network, on %2$s linked copies.', 'svmpforge-product-sync-for-woocommerce' ), effects.two_way_fields_enabled.map( fieldName ).join( ', ' ), S.n( ( effects.would_overwrite || {} ).products || 0 ) ) );
		}
		if ( effects.policy_change ) {
			lines.push( sprintf( __( 'Local edits: %1$s → %2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.label( effects.policy_change[ 0 ] ), S.label( effects.policy_change[ 1 ] ) ) );
		}
		if ( effects.local_values_released > 0 ) {
			lines.push( sprintf( __( '%s copies with locally kept values follow the source again from its next change.', 'svmpforge-product-sync-for-woocommerce' ), S.n( effects.local_values_released ) ) );
		}
		return lines;
	}

	function loadBase() {
		return Promise.all( [ S.get( '/admin/sites' ), S.get( '/admin/relationships' ), S.get( '/admin/rules/network' ), S.get( '/admin/fields' ), S.get( '/admin/settings' ), S.get( '/admin/rules/versions?scope=network&scope_id=' ) ] ).then( function ( r ) {
			var stores = ( r[ 0 ].sites || [] )
				.filter( function ( s ) {
					return 'revoked' !== s.status;
				} )
				.map( function ( s ) {
					return { site_id: s.site_id, name: s.is_self ? sprintf( __( '%s (this website)', 'svmpforge-product-sync-for-woocommerce' ), S.boot.siteName || s.name ) : s.name || s.host };
				} );
			var catalog = {};
			( r[ 3 ].fields || [] ).forEach( function ( f ) {
				catalog[ f.field ] = f;
			} );
			return { stores: stores, rels: r[ 1 ].relationships || [], network: r[ 2 ].definition || { schema: 1 }, fields: r[ 3 ].fields || [], catalog: catalog, settings: r[ 4 ], latest: r[ 5 ].latest || 0 };
		} );
	}

	function Relationships( props ) {
		var can = !! S.boot.caps.rules;
		var canOperate = !! S.boot.caps.operate;
		var base = useState( null );
		var error = useState( null );
		var sel = useState( props.route[ 1 ] && /^rel_/.test( props.route[ 1 ] ) ? props.route[ 1 ] : '' );
		var docs = useState( null );
		var draft = useState( null );
		var form = useState( null );
		var tab = useState( 'dir' );
		var note = useState( null );
		var busy = useState( false );
		var confirm = useState( null );
		var builder = useState( null );
		var termDialog = useState( null );
		var impact = useState( null );
		var eligible = useState( null );
		var activation = useState( null );
		var adding = useState( null );
		var timer = useRef( null );

		S.useHeader( { crumbs: [ { label: __( 'Relationships & rules', 'svmpforge-product-sync-for-woocommerce' ) } ], pill: base[ 0 ] ? sprintf( __( 'Rule set version %d', 'svmpforge-product-sync-for-woocommerce' ), base[ 0 ].latest ) : undefined } );

		function select( rel ) {
			if ( ! rel ) {
				sel[ 1 ]( '' );
				docs[ 1 ]( null );
				draft[ 1 ]( null );
				form[ 1 ]( null );
				return Promise.resolve();
			}
			sel[ 1 ]( rel.relationship_id );
			if ( window.history && window.history.replaceState ) {
				window.history.replaceState( null, '', '#/relationships/' + rel.relationship_id );
			}
			return Promise.all( [ S.get( '/admin/relationships/' + rel.relationship_id + '/rules' ), S.get( '/admin/sites/' + rel.destination_site + '/rules' ) ] ).then( function ( r ) {
				docs[ 1 ]( { relId: rel.relationship_id, rel: { definition: K.clone( r[ 0 ].definition || { schema: 1 } ), version: r[ 0 ].version }, site: K.clone( r[ 1 ].definition || { schema: 1 } ) } );
				draft[ 1 ]( K.clone( r[ 0 ].definition || { schema: 1 } ) );
				form[ 1 ]( { mode: rel.mode, incoming_fields: ( rel.incoming_fields || [] ).slice(), local_edit_policy: rel.local_edit_policy, conflict_policy: rel.conflict_policy } );
				impact[ 1 ]( null );
				builder[ 1 ]( null );
				eligible[ 1 ]( null );
			} );
		}

		function reload( id, message ) {
			return loadBase()
				.then( function ( b ) {
					base[ 1 ]( b );
					var want = id || sel[ 0 ];
					var rel =
						b.rels.filter( function ( r ) {
							return r.relationship_id === want;
						} )[ 0 ] || b.rels[ 0 ];
					return select( rel ).then( function () {
						note[ 1 ]( message || null );
					} );
				} )
				.catch( function ( e ) {
					error[ 1 ]( e );
				} );
		}
		useEffect( function () {
			reload();
		}, [] );

		var b = base[ 0 ];
		var rel =
			b &&
			b.rels.filter( function ( r ) {
				return r.relationship_id === sel[ 0 ];
			} )[ 0 ];
		var dr = draft[ 0 ];
		var f = form[ 0 ];
		var ready = !! ( rel && dr && f && docs[ 0 ] && docs[ 0 ].relId === rel.relationship_id );
		var sortedSame = function ( a, c ) {
			return K.same( ( a || [] ).slice().sort(), ( c || [] ).slice().sort() );
		};
		var relDirty = ready && ( f.mode !== rel.mode || f.local_edit_policy !== rel.local_edit_policy || f.conflict_policy !== rel.conflict_policy || ( 'two_way' === f.mode && ! sortedSame( f.incoming_fields, rel.incoming_fields ) ) );
		var docDirty = ready && ! K.same( dr, docs[ 0 ].rel.definition );
		var dirty = relDirty || docDirty;

		// How many of the source's products these (draft) rules let through.
		var draftKey = dr ? JSON.stringify( dr ) : '';
		useEffect(
			function () {
				if ( ! ready || 'products' !== tab[ 0 ] ) {
					return undefined;
				}
				window.clearTimeout( timer.current );
				timer.current = window.setTimeout( function () {
					S.post( '/admin/relationships/' + rel.relationship_id + '/eligible', { definition: dr } )
						.then( function ( r ) {
							eligible[ 1 ]( r );
						} )
						.catch( function () {
							eligible[ 1 ]( null );
						} );
				}, 400 );
				return function () {
					window.clearTimeout( timer.current );
				};
			},
			[ draftKey, tab[ 0 ], sel[ 0 ], ready ]
		);

		if ( ! b ) {
			return html`<div class="wrap">${ error[ 0 ] ? html`<div class="notice notice-error"><p>${ error[ 0 ].message }</p></div>` : html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>` }</div>`;
		}

		function storeName( id ) {
			return (
				( b.stores.filter( function ( s ) {
					return s.site_id === id;
				} )[ 0 ] || {} ).name || id
			);
		}
		function between( src, dst ) {
			return b.rels.filter( function ( r ) {
				return r.source_site === src && r.destination_site === dst;
			} )[ 0 ];
		}
		function pick( r ) {
			return function ( e ) {
				e.preventDefault();
				if ( r.relationship_id === sel[ 0 ] ) {
					return;
				}
				if ( dirty && ! window.confirm( __( 'Leave this relationship without saving your changes?', 'svmpforge-product-sync-for-woocommerce' ) ) ) {
					return;
				}
				note[ 1 ]( null );
				tab[ 1 ]( 'dir' );
				select( r );
			};
		}

		/* ---- matrix ---- */
		var senders = {};
		b.rels.forEach( function ( r ) {
			senders[ r.source_site ] = true;
		} );
		var facts = [];
		b.stores.forEach( function ( s ) {
			var from = b.rels
				.filter( function ( r ) {
					return r.destination_site === s.site_id && 'active' === r.status;
				} )
				.map( function ( r ) {
					return storeName( r.source_site );
				} );
			if ( from.length && ! senders[ s.site_id ] && facts.length < 2 ) {
				facts.push( sprintf( __( '%1$s only receives. Its local edits never reach %2$s.', 'svmpforge-product-sync-for-woocommerce' ), s.name, from.join( ', ' ) ) );
			}
		} );
		b.rels.forEach( function ( r ) {
			if ( 'two_way' === r.mode && facts.length < 3 ) {
				facts.push(
					( r.incoming_fields || [] ).length
						? sprintf( __( '%1$s can send back %2$s only, nothing else.', 'svmpforge-product-sync-for-woocommerce' ), storeName( r.destination_site ), r.incoming_fields.map( fieldName ).join( ', ' ) )
						: sprintf( __( '%s is two-way but may not send back any field yet.', 'svmpforge-product-sync-for-woocommerce' ), storeName( r.destination_site ) )
				);
			}
		} );

		var matrix = html`<section class="card">
			<div class="card-h"><div><h2>${ __( 'Who can send updates to whom', 'svmpforge-product-sync-for-woocommerce' ) }</h2><p>${ __( 'Rows send, columns receive. → one-way, ⇄ two-way (listed fields only), blank = no relationship', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>
			<div class="card-b"><div class="tbl-wrap"><table class="widefat">
				<thead><tr><th scope="col">${ __( 'From ↓ / To →', 'svmpforge-product-sync-for-woocommerce' ) }</th>${ b.stores.map( function ( s ) {
					return html`<th key=${ s.site_id } scope="col">${ s.name }</th>`;
				} ) }</tr></thead>
				<tbody>${ b.stores.map( function ( src ) {
					return html`<tr key=${ src.site_id }><th scope="row"><strong>${ src.name }</strong></th>${ b.stores.map( function ( dst ) {
						if ( src.site_id === dst.site_id ) {
							return html`<td key=${ dst.site_id } class="muted">-</td>`;
						}
						var r = between( src.site_id, dst.site_id );
						if ( r ) {
							var two = 'two_way' === r.mode;
							var label = ( two ? '⇄ ' + __( 'two-way', 'svmpforge-product-sync-for-woocommerce' ) : '→ ' + __( 'one-way', 'svmpforge-product-sync-for-woocommerce' ) ) + ( 'active' === r.status ? '' : ' (' + ( 'paused' === r.status ? __( 'paused', 'svmpforge-product-sync-for-woocommerce' ) : __( 'draft', 'svmpforge-product-sync-for-woocommerce' ) ) + ')' );
							var mine = r.relationship_id === sel[ 0 ];
							return html`<td key=${ dst.site_id }><a href="#" aria-current=${ mine ? 'true' : undefined } onClick=${ pick( r ) }>${ mine || two ? html`<strong>${ label }</strong>` : label }</a></td>`;
						}
						var back = between( dst.site_id, src.site_id );
						if ( back && 'two_way' === back.mode ) {
							return html`<td key=${ dst.site_id }><span class="muted">⇄ ${ ( back.incoming_fields || [] ).length ? back.incoming_fields.map( fieldName ).join( ', ' ).toLowerCase() : __( 'no fields yet', 'svmpforge-product-sync-for-woocommerce' ) }</span></td>`;
						}
						return html`<td key=${ dst.site_id } class="muted">${ can
							? html`<a href="#" class="muted" title=${ sprintf( __( 'Add a relationship from %1$s to %2$s', 'svmpforge-product-sync-for-woocommerce' ), src.name, dst.name ) } aria-label=${ sprintf( __( 'Add a relationship from %1$s to %2$s', 'svmpforge-product-sync-for-woocommerce' ), src.name, dst.name ) } style="text-decoration: none" onClick=${ function ( e ) {
									e.preventDefault();
									adding[ 1 ]( { source: src.site_id, dest: dst.site_id } );
							  } }>+</a>`
							: '' }</td>`;
					} ) }</tr>`;
				} ) }</tbody>
			</table></div><p class="help" style="margin: 8px 0 0">${ facts.length ? facts.join( ' ' ) : __( 'Choose a relationship in the table to see and change its rules.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
		</section>`;

		var head = html`<div class="head"><div><h2 class="wp-heading-inline">${ __( 'Relationships & per-store rules', 'svmpforge-product-sync-for-woocommerce' ) }</h2>${ can ? html`<a class="page-title-action" href="#/jobs/new">${ __( 'Add relationship', 'svmpforge-product-sync-for-woocommerce' ) }</a>` : null }<p class="desc">${ __( 'A relationship decides which store may send which changes to which store. Network defaults live in', 'svmpforge-product-sync-for-woocommerce' ) } <a href="#/settings">${ __( 'Settings → Rules', 'svmpforge-product-sync-for-woocommerce' ) }</a>. ${ __( 'Anything set here overrides them for one destination only.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div></div>`;

		var dialogs = html`<${ Fragment }>
			${ adding[ 0 ] ? html`<${ AddDialog } adding=${ adding[ 0 ] } storeName=${ storeName } onClose=${ function () {
				adding[ 1 ]( null );
			} } onCreated=${ function ( id ) {
				adding[ 1 ]( null );
				reload( id, { kind: 'success', text: __( 'Relationship created as a draft. Set its rules, then activate it.', 'svmpforge-product-sync-for-woocommerce' ) } );
			} } />` : null }
		</${ Fragment }>`;

		if ( ! rel || ! ready ) {
			return html`<div class="wrap">${ head }${ note[ 0 ] ? html`<div class=${ 'notice notice-' + note[ 0 ].kind }><p>${ note[ 0 ].text }</p></div>` : null }${ matrix }${ b.rels.length
				? html`<p class="muted">${ __( 'Loading…', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
				: html`<div class="notice notice-info"><p>${ __( 'No relationships yet. Use “Add relationship” to choose which products one store sends to another, or click + in the table to create a draft.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` }${ dialogs }</div>`;
		}

		/* ---- editor ---- */
		var src = storeName( rel.source_site );
		var dst = storeName( rel.destination_site );
		var two = 'two_way' === f.mode;
		var chain = [ dr, docs[ 0 ].site, b.network ];
		var incomingToDest = b.rels.filter( function ( r ) {
			return r.destination_site === rel.destination_site;
		} ).length;
		function sourceTag( level ) {
			if ( 0 === level ) {
				return [ incomingToDest > 1 ? __( 'Overridden for this relationship', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Overridden for this store', 'svmpforge-product-sync-for-woocommerce' ), 'src' ];
			}
			if ( 1 === level ) {
				return [ __( 'Store override (Settings)', 'svmpforge-product-sync-for-woocommerce' ), 'src' ];
			}
			return [ 2 === level ? __( 'Inherited: network default', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Default', 'svmpforge-product-sync-for-woocommerce' ), '' ];
		}
		function setDraft( next ) {
			draft[ 1 ]( next );
			impact[ 1 ]( null );
			note[ 1 ]( null );
		}
		function edit( fn ) {
			setDraft( fn( K.clone( dr ) ) );
		}
		function setForm( patch ) {
			form[ 1 ]( Object.assign( {}, f, patch ) );
			impact[ 1 ]( null );
			note[ 1 ]( null );
		}
		var syncedCount = K.FIELDS.filter( function ( row ) {
			return K.rowState( row, chain, b.catalog ).on;
		} ).length;
		var excludedRows = K.FIELDS.filter( function ( row ) {
			return ! K.rowState( row, chain, b.catalog ).on;
		} ).map( function ( row ) {
			return row.label;
		} );

		/* -- direction & mode -- */
		var incomingChoices = b.fields.filter( function ( x ) {
			return x.two_way_allowed;
		} );
		var master = storeName( b.settings.master_site );
		var dirTab = html`<div class="card-b grid g-2">
			<div style="display: flex; flex-direction: column; gap: 10px">
				<label style=${ 'display: flex; gap: 8px; align-items: flex-start; border: 2px solid ' + ( two ? '#dcdcde' : '#2271b1' ) + '; padding: 12px; cursor: pointer' }><input type="radio" name="svmp-mode" checked=${ ! two } disabled=${ ! can } onChange=${ function () {
					setForm( { mode: 'one_way' } );
				} } style="margin-top: 3px" /><span><strong>${ __( 'One-way', 'svmpforge-product-sync-for-woocommerce' ) }</strong><br />${ sprintf( __( '%1$s is the source of truth for every synced field. Changes made on %2$s are never sent back, and rejected attempts are logged as “Drift”.', 'svmpforge-product-sync-for-woocommerce' ), src, dst ) }</span></label>
				<label style=${ 'display: flex; gap: 8px; align-items: flex-start; border: 2px solid ' + ( two ? '#2271b1' : '#dcdcde' ) + '; padding: 12px; cursor: pointer' }><input type="radio" name="svmp-mode" checked=${ two } disabled=${ ! can } onChange=${ function () {
					setForm( { mode: 'two_way' } );
				} } style="margin-top: 3px" /><span><strong>${ __( 'Two-way', 'svmpforge-product-sync-for-woocommerce' ) }</strong><br />${ sprintf( __( '%1$s may send changes to the fields you choose. They go to %2$s first, then to every other copy. The same change is never sent around again.', 'svmpforge-product-sync-for-woocommerce' ), dst, src ) }</span></label>
			</div>
			<div style="display: flex; flex-direction: column; gap: 12px">
				<div class="tbl-wrap"><table class="widefat"><thead><tr><th scope="col">${ __( 'Direction', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Allowed updates', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead><tbody>
					<tr><td>${ src } → ${ dst }</td><td>${ excludedRows.length ? sprintf( __( 'All synced fields (%1$d of %2$d) except the exclusions on the Fields tab', 'svmpforge-product-sync-for-woocommerce' ), syncedCount, K.FIELDS.length ) : __( 'Every product field', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>
					<tr><td>${ dst } → ${ src }</td><td>${ two ? ( f.incoming_fields.length ? sprintf( __( '%s. Every other field: none.', 'svmpforge-product-sync-for-woocommerce' ), f.incoming_fields.map( fieldName ).join( ', ' ) ) : __( 'None yet: choose the fields below.', 'svmpforge-product-sync-for-woocommerce' ) ) : __( 'None. Edits stay local and are logged as Drift.', 'svmpforge-product-sync-for-woocommerce' ) }</td></tr>
					<tr><td>${ sprintf( __( 'New products created on %s', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</td><td>${ sprintf( __( 'Stay on %1$s. They are only sent where %1$s is the source of a relationship.', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</td></tr>
				</tbody></table></div>
				${ two
					? html`<${ Fragment }>
						<div class="field"><span class="lab">${ sprintf( __( 'Fields %s may send back', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</span><div class="row" style="gap: 6px 16px">${ incomingChoices.map( function ( x ) {
							var on = f.incoming_fields.indexOf( x.field ) >= 0;
							return html`<label key=${ x.field }><input type="checkbox" class="cb" disabled=${ ! can } checked=${ on } onChange=${ function () {
								setForm( {
									incoming_fields: on
										? f.incoming_fields.filter( function ( k ) {
												return k !== x.field;
										  } )
										: f.incoming_fields.concat( [ x.field ] ),
								} );
							} } /> ${ fieldName( x.field ) }</label>`;
						} ) }</div><span class="help">${ __( 'Stock is not a field here: with shared stock, sales and refunds on every store already change the network’s stock (Stock, prices & media).', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
						<div class="field"><label for="svmp-rel-cp">${ __( 'Conflict rule for these fields', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-rel-cp" disabled=${ ! can } value=${ f.conflict_policy } onChange=${ function ( e ) {
							setForm( { conflict_policy: e.target.value } );
						} }>${ CONFLICTS.map( function ( c ) {
							return html`<option key=${ c[ 0 ] } value=${ c[ 0 ] }>${ 'master_wins' === c[ 0 ] && b.settings.master_site ? c[ 1 ] + ' (' + master + ')' : c[ 1 ] }</option>`;
						} ) }</select><span class="help">${ __( '“Latest change” relies on clocks and edit timing, so it is never the default.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
					</${ Fragment }>`
					: html`<div class="field"><label for="svmp-rel-le">${ sprintf( __( 'Local edits on %s', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</label><select id="svmp-rel-le" disabled=${ ! can } value=${ f.local_edit_policy } onChange=${ function ( e ) {
							setForm( { local_edit_policy: e.target.value } );
					  } }>${ EDIT_POLICIES.map( function ( p ) {
							return html`<option key=${ p[ 0 ] } value=${ p[ 0 ] }>${ p[ 1 ] }</option>`;
					  } ) }</select></div>` }
			</div>
		</div>`;

		/* -- fields -- */
		function appliesTo( row ) {
			var types = {};
			row.keys.forEach( function ( k ) {
				( ( b.catalog[ k ] || {} ).applies_to || [] ).forEach( function ( t ) {
					types[ t ] = true;
				} );
			} );
			if ( types.simple && types.variable && types.grouped && types.external ) {
				return __( 'All', 'svmpforge-product-sync-for-woocommerce' );
			}
			return Object.keys( types )
				.map( function ( t ) {
					return 'variation' === t ? __( 'variations', 'svmpforge-product-sync-for-woocommerce' ) : S.label( t );
				} )
				.join( ', ' );
		}
		function openTermMap( row ) {
			var taxonomy = K.TERM_TAX[ row.group ];
			var m = K.first( chain, function ( x ) {
				return K.modeAt( x, row.group );
			} );
			var map = 'map' === m.value ? chain[ m.level ].fields[ row.group ].map || {} : {};
			var ids = Object.keys( map ).concat(
				Object.keys( map ).map( function ( k ) {
					return map[ k ];
				} )
			);
			( ids.length ? S.get( '/admin/terms?taxonomy=' + taxonomy + '&include=' + ids.join( ',' ) ) : Promise.resolve( { terms: [] } ) ).then( function ( r ) {
				var names = {};
				( r.terms || [] ).forEach( function ( t ) {
					names[ t.gtid ] = t;
				} );
				termDialog[ 1 ]( { row: row, taxonomy: taxonomy, map: map, names: names } );
			} );
		}
		function onField( row, value ) {
			if ( 'inherit' === value ) {
				setDraft( K.clearRow( dr, row ) );
				return;
			}
			if ( 'group' === row.kind ) {
				if ( 'map' === value ) {
					openTermMap( row );
					return;
				}
				edit( function ( x ) {
					x.fields = x.fields || {};
					var next = Object.assign( {}, x.fields[ row.group ] || {}, { mode: value } );
					if ( 'map' !== value ) {
						delete next.map;
					}
					x.fields[ row.group ] = next;
					return x;
				} );
				return;
			}
			if ( 'exclude' === value ) {
				setDraft( K.setRow( dr, row, false ) );
			} else if ( 'stock' === row.kind ) {
				setDraft( K.setRow( dr, row, true ) );
			} else if ( 'slug' === row.kind ) {
				setDraft( K.setRow( dr, row, 'sync' === value ) );
			} else {
				setDraft( K.setOwner( K.setRow( dr, row, true ), row, 'create_only' === value ? 'create_only' : 'source' ) );
			}
		}
		var inventory =
			K.first( chain, function ( x ) {
				return x ? x.inventory_model : undefined;
			} ).value || 'shared';
		var fieldsTab = html`<div class="card-b">
			<div class="notice notice-info" style="margin: 0 0 12px"><p><strong>${ sprintf( __( 'Excluded fields are never overwritten or cleared on %s.', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</strong> ${ __( 'They are simply not sent, so the store keeps its own value. Re-including a field does not change existing products until you run “Apply rules to existing copies”.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>
			<div class="tbl-wrap"><table class="widefat">
				<thead><tr><th scope="col">${ __( 'Field', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Applies to', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ sprintf( __( 'On %s', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</th><th scope="col">${ __( 'Controlled by', 'svmpforge-product-sync-for-woocommerce' ) }</th><th scope="col">${ __( 'Rule source', 'svmpforge-product-sync-for-woocommerce' ) }</th></tr></thead>
				<tbody>${ K.FIELDS.map( function ( row ) {
					var st = K.rowState( row, chain, b.catalog );
					var options;
					var value;
					var owner = src;
					if ( row.required ) {
						options = [ [ 'sync', __( 'Sync (needed to create a copy)', 'svmpforge-product-sync-for-woocommerce' ) ] ];
						value = 'sync';
					} else if ( 'stock' === row.kind ) {
						options = [ [ 'sync', __( 'Sync (see Stock, prices & media)', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'exclude', __( 'Excluded: independent stock', 'svmpforge-product-sync-for-woocommerce' ) ] ];
						value = st.on ? 'sync' : 'exclude';
						owner = 'shared' === inventory ? __( 'Shared stock', 'svmpforge-product-sync-for-woocommerce' ) : st.on ? src : __( 'This store', 'svmpforge-product-sync-for-woocommerce' );
					} else if ( 'group' === row.kind && 'images' === row.group ) {
						options = IMAGES.map( function ( o ) {
							return 'none' === o[ 0 ] ? [ 'none', __( 'Excluded: keep store images', 'svmpforge-product-sync-for-woocommerce' ) ] : o;
						} );
						value = st.mode || 'gallery';
						owner = st.on ? src : __( 'This store', 'svmpforge-product-sync-for-woocommerce' );
					} else if ( 'group' === row.kind ) {
						options = [ [ 'sync', __( 'Sync', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'map', __( 'Map…', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'none', __( 'Excluded: keep store value', 'svmpforge-product-sync-for-woocommerce' ) ] ];
						value = st.on ? ( 'map' === st.mode ? 'map' : 'sync' ) : 'none';
						owner = ! st.on ? __( 'This store', 'svmpforge-product-sync-for-woocommerce' ) : 'map' === st.mode ? __( 'Mapped', 'svmpforge-product-sync-for-woocommerce' ) : src;
					} else if ( 'slug' === row.kind ) {
						options = [ [ 'sync', __( 'Sync', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'create_only', __( 'Set on create only', 'svmpforge-product-sync-for-woocommerce' ) ] ];
						value = st.on ? 'sync' : 'create_only';
						owner = st.on ? src : __( 'Set on create, then this store', 'svmpforge-product-sync-for-woocommerce' );
					} else {
						options = [ [ 'sync', __( 'Sync', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'create_only', __( 'Set on create only', 'svmpforge-product-sync-for-woocommerce' ) ], [ 'exclude', __( 'Excluded: keep store value', 'svmpforge-product-sync-for-woocommerce' ) ] ];
						value = ! st.on ? 'exclude' : 'create_only' === st.owner ? 'create_only' : 'sync';
						owner = ! st.on ? __( 'This store', 'svmpforge-product-sync-for-woocommerce' ) : 'create_only' === st.owner ? __( 'Set on create, then this store', 'svmpforge-product-sync-for-woocommerce' ) : src;
						if ( st.on && two && row.keys.some( function ( k ) {
							return f.incoming_fields.indexOf( k ) >= 0;
						} ) ) {
							owner = __( 'Both (two-way)', 'svmpforge-product-sync-for-woocommerce' );
						}
					}
					if ( 0 === st.level && ! row.required ) {
						options = options.concat( [ [ 'inherit', __( 'Use the inherited setting', 'svmpforge-product-sync-for-woocommerce' ) ] ] );
					}
					var tag = row.required ? [ __( 'Always synced', 'svmpforge-product-sync-for-woocommerce' ), '' ] : sourceTag( st.level );
					return html`<tr key=${ row.id }><th scope="row">${ row.label }</th><td class="muted">${ appliesTo( row ) }</td><td><select class="wp-input" aria-label=${ sprintf( __( '%s on the destination', 'svmpforge-product-sync-for-woocommerce' ), row.label ) } disabled=${ ! can || row.required } value=${ value } onChange=${ function ( e ) {
						onField( row, e.target.value );
					} }>${ options.map( function ( o ) {
						return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
					} ) }</select></td><td>${ owner }</td><td><span class=${ 'tag ' + tag[ 1 ] }>${ tag[ 0 ] }</span></td></tr>`;
				} ) }</tbody>
			</table></div>
		</div>`;

		/* -- products -- */
		var typesAt = K.first( chain, function ( x ) {
			return x && x.product_types ? x.product_types.include : undefined;
		} );
		var types = typesAt.value || [ 'simple', 'variable', 'grouped', 'external' ];
		var exclusionChips = [];
		[ [ b.network, __( 'inherited', 'svmpforge-product-sync-for-woocommerce' ), false ], [ docs[ 0 ].site, __( 'store override', 'svmpforge-product-sync-for-woocommerce' ), false ], [ dr, __( 'this store only', 'svmpforge-product-sync-for-woocommerce' ), true ] ].forEach( function ( lvl ) {
			( ( lvl[ 0 ] && lvl[ 0 ].exclusions ) || [] ).forEach( function ( x ) {
				exclusionChips.push( { x: x, where: lvl[ 1 ], own: lvl[ 2 ] } );
			} );
		} );
		var filterAt = K.first( chain, function ( x ) {
			return x ? x.product_filter : undefined;
		} );
		var elig = eligible[ 0 ];
		var productsTab = html`<div style="display: flex; flex-direction: column">
			<div class="card-b" style="display: flex; flex-direction: column; gap: 10px">
				<div class="row" style="gap: 6px 16px"><strong>${ __( 'Product types:', 'svmpforge-product-sync-for-woocommerce' ) }</strong>${ TYPES.map( function ( t ) {
					var on = types.indexOf( t[ 0 ] ) >= 0;
					return html`<label key=${ t[ 0 ] }><input type="checkbox" class="cb" disabled=${ ! can } checked=${ on } onChange=${ function () {
						var next = on
							? types.filter( function ( x ) {
									return x !== t[ 0 ];
							  } )
							: types.concat( [ t[ 0 ] ] );
						if ( ! next.length ) {
							return;
						}
						edit( function ( x ) {
							x.product_types = { include: next };
							return x;
						} );
					} } /> ${ t[ 1 ] }</label>`;
				} ) }<span class=${ 'tag ' + sourceTag( typesAt.level )[ 1 ] }>${ sourceTag( typesAt.level )[ 0 ] }</span>${ 0 === typesAt.level && can
					? html`<a href="#" onClick=${ function ( e ) {
							e.preventDefault();
							edit( function ( x ) {
								delete x.product_types;
								return x;
							} );
					  } }>${ __( 'Use the inherited types', 'svmpforge-product-sync-for-woocommerce' ) }</a>`
					: null }</div>
				<div class="row"><strong>${ __( 'Exclude if', 'svmpforge-product-sync-for-woocommerce' ) }</strong>${ exclusionChips.length
					? exclusionChips.map( function ( c, i ) {
							var off = false === c.x.enabled;
							return html`<span key=${ i } class=${ 'tag' + ( c.own ? ' src' : '' ) } style=${ off ? 'text-decoration: line-through; opacity: .7' : '' } title=${ c.x.name }>${ K.condText( c.x.when ) }${ 'skip' !== c.x.action ? ' → ' + K.actionText( c.x ) : '' } (${ off ? __( 'off', 'svmpforge-product-sync-for-woocommerce' ) + ', ' : '' }${ c.where })${ c.own && can
								? html` <button type="button" class="components-button is-tertiary is-small" style="min-height: 0; padding: 0 2px" aria-label=${ sprintf( __( 'Remove %s', 'svmpforge-product-sync-for-woocommerce' ), c.x.name ) } onClick=${ function () {
										edit( function ( x ) {
											x.exclusions = ( x.exclusions || [] ).filter( function ( y ) {
												return y.id !== c.x.id;
											} );
											if ( ! x.exclusions.length ) {
												delete x.exclusions;
											}
											return x;
										} );
								  } }>×</button>`
								: null }</span>`;
					  } )
					: html`<span class="muted">${ __( 'Nothing is excluded.', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }${ can
					? html`<button type="button" class="button" onClick=${ function () {
							builder[ 1 ]( 'exclusion' === builder[ 0 ] ? null : 'exclusion' );
					  } }>${ __( '+ Add condition', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }</div>
				<div class="row"><strong>${ __( 'Only include if', 'svmpforge-product-sync-for-woocommerce' ) }</strong>${ filterAt.value
					? html`<span class=${ 'tag' + ( 0 === filterAt.level ? ' src' : '' ) }>${ K.condText( filterAt.value ) }${ 0 === filterAt.level ? '' : ' (' + sourceTag( filterAt.level )[ 0 ].toLowerCase() + ')' }${ 0 === filterAt.level && can
							? html` <button type="button" class="components-button is-tertiary is-small" style="min-height: 0; padding: 0 2px" aria-label=${ __( 'Remove the condition', 'svmpforge-product-sync-for-woocommerce' ) } onClick=${ function () {
									edit( function ( x ) {
										delete x.product_filter;
										return x;
									} );
							  } }>×</button>`
							: null }</span>`
					: html`<span class="muted">${ __( 'Every product of the chosen types', 'svmpforge-product-sync-for-woocommerce' ) }</span>` }${ can
					? html`<button type="button" class="button" onClick=${ function () {
							builder[ 1 ]( 'filter' === builder[ 0 ] ? null : 'filter' );
					  } }>${ filterAt.value && 0 === filterAt.level ? __( 'Change condition', 'svmpforge-product-sync-for-woocommerce' ) : __( '+ Set condition', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }</div>
				<p class="help" style="margin: 0">${ elig
					? sprintf( __( 'Matches %1$s of %2$s products from %3$s.', 'svmpforge-product-sync-for-woocommerce' ), S.n( elig.eligible ) + ( elig.complete ? '' : '+' ), S.n( elig.total ), src ) + ' '
					: __( 'Counting matching products…', 'svmpforge-product-sync-for-woocommerce' ) + ' ' }${ __( 'Products that stop matching keep their copy on the store, but it no longer receives updates.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
			</div>
			${ builder[ 0 ]
				? html`<${ K.ExclusionBuilder } key=${ builder[ 0 ] } mode=${ 'filter' === builder[ 0 ] ? 'filter' : 'exclusion' } sites=${ [ rel.destination_site ] } stores=${ b.stores } fields=${ b.fields } addLabel=${ 'filter' === builder[ 0 ] ? __( 'Set condition', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Add condition', 'svmpforge-product-sync-for-woocommerce' ) } onCancel=${ function () {
						builder[ 1 ]( null );
				  } } onAdd=${ function ( sites, x ) {
						edit( function ( d ) {
							if ( 'filter' === builder[ 0 ] ) {
								d.product_filter = x.when;
							} else {
								d.exclusions = ( d.exclusions || [] ).concat( [ Object.assign( { id: K.newId() }, x ) ] );
							}
							return d;
						} );
						builder[ 1 ]( null );
				  } } />`
				: null }
		</div>`;

		/* -- stock, prices & media -- */
		var invAt = K.first( chain, function ( x ) {
			return x ? x.inventory_model : undefined;
		} );
		var ruleAt = K.first( chain, function ( x ) {
			return x && x.fields && x.fields.regular_price && x.fields.regular_price.price_rule ? x.fields.regular_price.price_rule : undefined;
		} );
		var priceRow = K.FIELDS.filter( function ( r ) {
			return 'price' === r.id;
		} )[ 0 ];
		var saleRow = K.FIELDS.filter( function ( r ) {
			return 'sale' === r.id;
		} )[ 0 ];
		var regularOn = K.rowState( priceRow, chain, b.catalog ).on;
		var saleOn = K.rowState( saleRow, chain, b.catalog ).on;
		var prices = ruleAt.value ? 'rule' : ! regularOn ? ( saleOn ? 'custom' : 'none' ) : saleOn ? 'both' : 'regular';
		function setPrices( v ) {
			edit( function ( x ) {
				x.fields = x.fields || {};
				var reg = Object.assign( {}, x.fields.regular_price || {} );
				if ( 'rule' === v ) {
					reg.sync = true;
					reg.price_rule = ruleAt.value ? Object.assign( {}, ruleAt.value ) : { multiplier: '1.08', rounding: '0.99' };
				} else {
					delete reg.price_rule;
					reg.sync = 'none' !== v;
				}
				x.fields.regular_price = reg;
				if ( 'rule' !== v ) {
					SALE_KEYS.forEach( function ( k ) {
						x.fields[ k ] = Object.assign( {}, x.fields[ k ] || {}, { sync: 'both' === v } );
					} );
				}
				x.exclude = ( x.exclude || [] ).filter( function ( k ) {
					return 'regular_price' !== k && SALE_KEYS.indexOf( k ) < 0;
				} );
				if ( ! x.exclude.length ) {
					delete x.exclude;
				}
				return x;
			} );
		}
		function setRule( patch ) {
			edit( function ( x ) {
				x.fields = x.fields || {};
				var reg = Object.assign( { sync: true }, x.fields.regular_price || {} );
				reg.price_rule = Object.assign( {}, reg.price_rule || ruleAt.value || {}, patch );
				Object.keys( reg.price_rule ).forEach( function ( k ) {
					if ( '' === reg.price_rule[ k ] ) {
						delete reg.price_rule[ k ];
					}
				} );
				x.fields.regular_price = reg;
				return x;
			} );
		}
		var imagesMode =
			K.first( chain, function ( x ) {
				return K.modeAt( x, 'images' );
			} ).value || 'gallery';
		var catMode =
			K.first( chain, function ( x ) {
				return K.modeAt( x, 'categories' );
			} ).value || 'sync';
		var attrMode =
			K.first( chain, function ( x ) {
				return K.modeAt( x, 'attributes' );
			} ).value || 'sync_all';
		var termsValue = 'none' === catMode ? 'no_cats' : 'existing_terms_only' === attrMode ? 'no_attr_terms' : 'create';
		var rule = ruleAt.value || {};
		var stockTab = html`<div class="card-b grid g-2">
			<div class="field"><label for="svmp-rel-inv">${ sprintf( __( 'Inventory for %s', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</label><select id="svmp-rel-inv" disabled=${ ! can } value=${ 0 === invAt.level ? inventory : 'inherit' } onChange=${ function ( e ) {
				var v = e.target.value;
				edit( function ( x ) {
					if ( 'inherit' === v ) {
						delete x.inventory_model;
					} else {
						x.inventory_model = v;
					}
					return x;
				} );
			} }><option value="inherit">${ sprintf( __( 'Use the default (%s)', 'svmpforge-product-sync-for-woocommerce' ), ( INVENTORY.filter( function ( o ) {
				return o[ 0 ] === ( K.first( chain.slice( 1 ), function ( x ) {
					return x ? x.inventory_model : undefined;
				} ).value || 'shared' );
			} )[ 0 ] || INVENTORY[ 0 ] )[ 1 ] ) }</option>${ INVENTORY.map( function ( o ) {
				return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
			} ) }</select><span class="help">${ 0 === invAt.level ? sprintf( __( 'Overrides the default (%s).', 'svmpforge-product-sync-for-woocommerce' ), K.first( chain.slice( 1 ), function ( x ) {
				return x ? x.inventory_model : undefined;
			} ).value || __( 'shared stock', 'svmpforge-product-sync-for-woocommerce' ) ) : __( 'Applies only to products with “Manage stock” enabled.', 'svmpforge-product-sync-for-woocommerce' ) }</span></div>
			<div class="field"><label for="svmp-rel-price">${ sprintf( __( 'Prices for %s', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</label><select id="svmp-rel-price" disabled=${ ! can } value=${ prices } onChange=${ function ( e ) {
				setPrices( e.target.value );
			} }><option value="regular">${ __( 'Sync regular price, keep the store’s own sale prices', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="both">${ __( 'Sync regular and sale prices', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="none">${ __( 'Don’t sync prices', 'svmpforge-product-sync-for-woocommerce' ) }</option><option value="rule">${ ruleAt.value ? sprintf( __( 'Price rule: × %1$s%2$s', 'svmpforge-product-sync-for-woocommerce' ), rule.multiplier || '1', rule.rounding ? sprintf( __( ', round to %s', 'svmpforge-product-sync-for-woocommerce' ), String( rule.rounding ).replace( /^0/, '' ) ) : '' ) : __( 'Price rule (multiply and round)…', 'svmpforge-product-sync-for-woocommerce' ) }</option>${ 'custom' === prices ? html`<option value="custom" disabled>${ __( 'Custom (see the Fields tab)', 'svmpforge-product-sync-for-woocommerce' ) }</option>` : null }</select>${ 'rule' === prices
				? html`<div class="row" style="margin-top: 6px"><label>× <input type="number" class="wp-input" style="width: 90px" min="0.01" max="100" step="0.01" disabled=${ ! can } aria-label=${ __( 'Multiply prices by', 'svmpforge-product-sync-for-woocommerce' ) } value=${ rule.multiplier || '' } onInput=${ function ( e ) {
						setRule( { multiplier: e.target.value } );
				  } } /></label><label>+ <input type="number" class="wp-input" style="width: 90px" step="0.01" disabled=${ ! can } aria-label=${ __( 'Then add', 'svmpforge-product-sync-for-woocommerce' ) } value=${ rule.add || '' } onInput=${ function ( e ) {
						setRule( { add: e.target.value } );
				  } } /></label><select class="wp-input" disabled=${ ! can } aria-label=${ __( 'Rounding', 'svmpforge-product-sync-for-woocommerce' ) } value=${ String( rule.rounding || '' ) } onChange=${ function ( e ) {
						setRule( { rounding: e.target.value } );
				  } }>${ ROUNDING.map( function ( o ) {
						return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
				  } ) }</select></div><span class="help">${ __( 'Applies to regular and sale prices. A rule also lets prices reach a store with a different currency.', 'svmpforge-product-sync-for-woocommerce' ) }</span>`
				: null }</div>
			<div class="field"><label for="svmp-rel-img">${ __( 'Images', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-rel-img" disabled=${ ! can } value=${ imagesMode } onChange=${ function ( e ) {
				var v = e.target.value;
				edit( function ( x ) {
					x.fields = x.fields || {};
					x.fields.images = { mode: v };
					return x;
				} );
			} }>${ IMAGES.map( function ( o ) {
				return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
			} ) }</select></div>
			<div class="field"><label for="svmp-rel-terms">${ __( 'Categories, tags and attributes', 'svmpforge-product-sync-for-woocommerce' ) }</label><select id="svmp-rel-terms" disabled=${ ! can } value=${ termsValue } onChange=${ function ( e ) {
				var v = e.target.value;
				edit( function ( x ) {
					x.fields = x.fields || {};
					var cats = Object.assign( {}, x.fields.categories || {} );
					cats.mode = 'no_cats' === v ? 'none' : 'map' === catMode ? 'map' : 'sync';
					if ( 'map' !== cats.mode ) {
						delete cats.map;
					}
					x.fields.categories = cats;
					x.fields.attributes = Object.assign( {}, x.fields.attributes || {}, { mode: 'no_attr_terms' === v ? 'existing_terms_only' : 'sync_all' } );
					return x;
				} );
			} }>${ TERMS.map( function ( o ) {
				return html`<option key=${ o[ 0 ] } value=${ o[ 0 ] }>${ o[ 1 ] }</option>`;
			} ) }</select><span class="help">${ __( 'Term mappings and what happens to missing terms:', 'svmpforge-product-sync-for-woocommerce' ) } <a href=${ '#/settings/' + rel.destination_site }>${ __( 'Settings → Mapping', 'svmpforge-product-sync-for-woocommerce' ) }</a></span></div>
		</div>`;

		/* -- impact preview -- */
		function runImpact() {
			impact[ 1 ]( { loading: true } );
			var changes = { mode: f.mode, incoming_fields: two ? f.incoming_fields : [], local_edit_policy: f.local_edit_policy, conflict_policy: f.conflict_policy };
			Promise.all( [
				docDirty ? S.post( '/admin/rules/preview', { scope: 'relationship', scope_id: rel.relationship_id, definition: dr } ) : Promise.resolve( null ),
				relDirty ? S.post( '/admin/relationships/' + rel.relationship_id + '/preview', changes ) : Promise.resolve( null ),
			] )
				.then( function ( r ) {
					var w = r[ 0 ] && r[ 0 ].would_change ? r[ 0 ].would_change[ rel.destination_site ] : null;
					impact[ 1 ]( {
						on: w ? Object.keys( w.fields_newly_synced || {} ) : [],
						off: w ? Object.keys( w.fields_newly_excluded || {} ) : [],
						linked: w ? w.linked_copies : rel.stats.linked,
						lines: effectLines( r[ 1 ] && r[ 1 ].effects ),
					} );
				} )
				.catch( function ( e ) {
					impact[ 1 ]( { error: e.message } );
				} );
		}
		var im = impact[ 0 ];
		var previewTab = html`<div class="card-b">${ ! dirty
			? html`<div class="notice notice-info"><p>${ __( 'No unsaved changes. Change something on the other tabs to see what it would do.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
			: ! im || im.loading
			? html`<p class="muted" style="margin: 0">${ __( 'Working out the impact…', 'svmpforge-product-sync-for-woocommerce' ) }</p>`
			: im.error
			? html`<div class="notice notice-error"><p>${ im.error }</p></div>`
			: html`<${ Fragment }>
				${ im.on.length
					? html`<div class="notice notice-warning"><p><strong>${ sprintf( __( 'Saving these changes affects existing products on %s:', 'svmpforge-product-sync-for-woocommerce' ), dst ) }</strong> ${ sprintf( __( '%1$s linked products would get a new %2$s.', 'svmpforge-product-sync-for-woocommerce' ), S.n( im.linked ), im.on.map( fieldName ).join( ', ' ).toLowerCase() ) } ${ im.off.length ? sprintf( __( '%s stay as they are (excluded).', 'svmpforge-product-sync-for-woocommerce' ), im.off.map( fieldName ).join( ', ' ) ) + ' ' : '' }${ __( 'Nothing changes until you start “Apply rules to existing copies”, which runs as a background job.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>`
					: html`<div class="notice notice-info"><p>${ im.off.length ? sprintf( __( '%1$s will no longer be sent to %2$s; the store keeps its own values.', 'svmpforge-product-sync-for-woocommerce' ), im.off.map( fieldName ).join( ', ' ), dst ) + ' ' : '' }${ __( 'No synced field is turned on, so existing values on the store are not overwritten.', 'svmpforge-product-sync-for-woocommerce' ) }</p></div>` }
				${ im.lines.length ? html`<ul style="margin: 10px 0 0; padding-left: 18px">${ im.lines.map( function ( l, i ) {
					return html`<li key=${ i }>${ l }</li>`;
				} ) }</ul>` : null }
			</${ Fragment }>` }</div>`;

		/* -- actions -- */
		function statusAction( action ) {
			busy[ 1 ]( true );
			S.post( '/admin/relationships/' + rel.relationship_id + '/' + action, {} )
				.then( function () {
					busy[ 1 ]( false );
					var done = {
						pause: __( 'Relationship paused. Changes wait until you resume it.', 'svmpforge-product-sync-for-woocommerce' ),
						resume: __( 'Relationship is sending changes again.', 'svmpforge-product-sync-for-woocommerce' ),
						activate: __( 'Relationship active: new changes are sent from now on. Use Sync products to copy what already exists.', 'svmpforge-product-sync-for-woocommerce' ),
					};
					reload( rel.relationship_id, { kind: 'success', text: done[ action ] } );
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					if ( 'activate' === action && 428 === e.status ) {
						S.post( '/admin/relationships/' + rel.relationship_id + '/preview', {} ).then( function ( p ) {
							activation[ 1 ]( p );
						} );
						return;
					}
					note[ 1 ]( { kind: 'error', text: e.message } );
				} );
		}
		function save( applyJob ) {
			busy[ 1 ]( true );
			var steps = [];
			var job = null;
			if ( relDirty ) {
				steps.push( function () {
					var changes = { mode: f.mode, incoming_fields: two ? f.incoming_fields : [], local_edit_policy: f.local_edit_policy, conflict_policy: f.conflict_policy };
					return S.post( '/admin/relationships/' + rel.relationship_id + '/preview', changes ).then( function ( p ) {
						return S.api( '/admin/relationships/' + rel.relationship_id, { method: 'PATCH', data: Object.assign( { revision: rel.revision, confirm_token: p.confirm_token }, changes ) } );
					} );
				} );
			}
			if ( docDirty ) {
				steps.push( function () {
					return S.post( '/admin/rules/preview', { scope: 'relationship', scope_id: rel.relationship_id, definition: dr } ).then( function ( p ) {
						return S.api( '/admin/relationships/' + rel.relationship_id + '/rules', { method: 'PUT', data: { definition: dr, base_version: docs[ 0 ].rel.version, confirm_token: p.confirm_token, comment: __( 'Saved from Relationships & rules', 'svmpforge-product-sync-for-woocommerce' ) } } );
					} );
				} );
			}
			var jobProblem = null;
			if ( applyJob ) {
				steps.push( function () {
					return S.post( '/admin/jobs', { type: 'apply_rules', source_site: rel.source_site, destinations: [ rel.destination_site ] } )
						.then( function ( r ) {
							job = r;
						} )
						.catch( function ( e ) {
							// The rules are saved by now; a job that cannot start (one is already running
							// for this pair) must not read as a failed save.
							if ( 409 !== e.status ) {
								throw e;
							}
							jobProblem = e.message;
						} );
				} );
			}
			steps
				.reduce( function ( p, step ) {
					return p.then( step );
				}, Promise.resolve() )
				.then( function () {
					busy[ 1 ]( false );
					confirm[ 1 ]( null );
					reload(
						rel.relationship_id,
						job
							? { kind: 'success', text: __( 'Saved. “Apply rules to existing copies” is running in the background.', 'svmpforge-product-sync-for-woocommerce' ), link: { href: '#/jobs/' + job.job_id, label: __( 'Follow the job', 'svmpforge-product-sync-for-woocommerce' ) } }
							: jobProblem
							? { kind: 'warning', text: sprintf( __( 'Saved. The job to apply the rules to existing copies did not start: %s', 'svmpforge-product-sync-for-woocommerce' ), jobProblem ), link: { href: '#/jobs', label: __( 'Open jobs', 'svmpforge-product-sync-for-woocommerce' ) } }
							: { kind: 'success', text: __( 'Saved. New product changes follow the new rules immediately.', 'svmpforge-product-sync-for-woocommerce' ) }
					);
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					confirm[ 1 ]( null );
					note[ 1 ]( { kind: 'error', text: 409 === e.status ? __( 'Someone else changed this relationship meanwhile. Discard your changes to see theirs, then try again.', 'svmpforge-product-sync-for-woocommerce' ) : e.message } );
				} );
		}

		var bodyByTab = { dir: dirTab, fields: fieldsTab, products: productsTab, stock: stockTab, preview: previewTab };
		var editor = html`<section class="card">
			<div class="card-h">
				<div><h2>${ src } ${ two ? '⇄' : '→' } ${ dst }</h2><p>${ __( 'Relationship', 'svmpforge-product-sync-for-woocommerce' ) } <code>${ rel.relationship_id }</code> · ${ statusLabel( rel.status ) } · ${ S.plural( rel.stats.linked, __( '%s linked product', 'svmpforge-product-sync-for-woocommerce' ), __( '%s linked products', 'svmpforge-product-sync-for-woocommerce' ) ) }</p></div>
				<div class="row"><span class=${ 'st ' + ( two ? 'conf' : 'proc' ) }>${ two ? __( 'Two-way', 'svmpforge-product-sync-for-woocommerce' ) : __( 'One-way', 'svmpforge-product-sync-for-woocommerce' ) }</span>${ canOperate && 'active' === rel.status
					? html`<button type="button" class="components-button is-secondary is-small" disabled=${ busy[ 0 ] } onClick=${ function () {
							statusAction( 'pause' );
					  } }>${ __( 'Pause relationship', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }${ canOperate && 'paused' === rel.status
					? html`<button type="button" class="components-button is-primary is-small" disabled=${ busy[ 0 ] } onClick=${ function () {
							statusAction( 'resume' );
					  } }>${ __( 'Resume relationship', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }${ can && 'draft' === rel.status
					? html`<button type="button" class="components-button is-primary is-small" disabled=${ busy[ 0 ] || dirty } title=${ dirty ? __( 'Save your changes first', 'svmpforge-product-sync-for-woocommerce' ) : '' } onClick=${ function () {
							statusAction( 'activate' );
					  } }>${ __( 'Activate relationship', 'svmpforge-product-sync-for-woocommerce' ) }</button>`
					: null }</div>
			</div>
			<div class="svmp-nav" role="tablist" style="padding: 0 16px">${ TABS.map( function ( t ) {
				return html`<a key=${ t[ 0 ] } href="#" role="tab" class=${ tab[ 0 ] === t[ 0 ] ? 'active' : '' } aria-selected=${ tab[ 0 ] === t[ 0 ] ? 'true' : 'false' } onClick=${ function ( e ) {
					e.preventDefault();
					tab[ 1 ]( t[ 0 ] );
					if ( 'preview' === t[ 0 ] && dirty && ! impact[ 0 ] ) {
						runImpact();
					}
				} }>${ t[ 1 ] }${ 'preview' === t[ 0 ] && dirty ? html` <span class="count amb">!</span>` : null }</a>`;
			} ) }</div>
			${ bodyByTab[ tab[ 0 ] ] }
			<div class="card-f" style="justify-content: space-between"><span class="help">${ __( 'Status:', 'svmpforge-product-sync-for-woocommerce' ) } <strong>${ statusLabel( rel.status ) }</strong> · ${ rel.updated_by_name ? sprintf( __( 'last changed by %1$s, %2$s', 'svmpforge-product-sync-for-woocommerce' ), rel.updated_by_name, S.dateTime( rel.updated_at ) ) : sprintf( __( 'last changed %s', 'svmpforge-product-sync-for-woocommerce' ), S.dateTime( rel.updated_at ) ) }${ dirty ? html` · <strong>${ __( 'Unsaved changes', 'svmpforge-product-sync-for-woocommerce' ) }</strong>` : null }</span>${ can
				? html`<div class="row"><button type="button" class="components-button is-tertiary" disabled=${ ! dirty || busy[ 0 ] } onClick=${ function () {
						select( rel );
						note[ 1 ]( null );
				  } }>${ __( 'Discard', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-secondary" disabled=${ ! dirty || busy[ 0 ] } onClick=${ function () {
						tab[ 1 ]( 'preview' );
						runImpact();
				  } }>${ __( 'Preview impact', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ ! dirty || busy[ 0 ] } onClick=${ function () {
						confirm[ 1 ]( { apply: docDirty && rel.stats.linked > 0 && 'active' === rel.status } );
				  } }>${ __( 'Save relationship', 'svmpforge-product-sync-for-woocommerce' ) }</button></div>`
				: null }</div>
		</section>`;

		var canApply = rel.stats.linked > 0 && 'active' === rel.status;
		return html`<div class="wrap">
			${ head }
			${ note[ 0 ] ? html`<div class=${ 'notice notice-' + note[ 0 ].kind } role="status"><p>${ note[ 0 ].text }${ note[ 0 ].link ? html` <a href=${ note[ 0 ].link.href }>${ note[ 0 ].link.label }</a>` : null }</p></div>` : null }
			${ matrix }
			${ editor }
			${ confirm[ 0 ]
				? html`<${ S.Dialog } title=${ __( 'Save changes to this relationship?', 'svmpforge-product-sync-for-woocommerce' ) } busy=${ busy[ 0 ] } onClose=${ function () {
						confirm[ 1 ]( null );
				  } } footer=${ html`<${ Fragment }><button type="button" class="components-button is-tertiary" disabled=${ busy[ 0 ] } onClick=${ function () {
						confirm[ 1 ]( null );
				  } }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ function () {
						save( canApply && confirm[ 0 ].apply );
				  } }>${ busy[ 0 ] ? __( 'Saving…', 'svmpforge-product-sync-for-woocommerce' ) : __( 'Save', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>` }>
						<p style="margin: 0">${ __( 'New product changes follow the new rules immediately. Existing copies are only updated when you also start the background job below.', 'svmpforge-product-sync-for-woocommerce' ) }</p>
						<label style="display: flex; gap: 8px; align-items: center"><input type="checkbox" class="cb" disabled=${ ! canApply } checked=${ canApply && confirm[ 0 ].apply } onChange=${ function () {
							confirm[ 1 ]( { apply: ! confirm[ 0 ].apply } );
						} } />${ sprintf( __( 'Also start “Apply rules to existing copies” (%s products, bulk priority)', 'svmpforge-product-sync-for-woocommerce' ), S.n( rel.stats.linked ) ) }</label>
						${ ! canApply ? html`<p class="help" style="margin: 0">${ 'active' !== rel.status ? __( 'Available once the relationship is active.', 'svmpforge-product-sync-for-woocommerce' ) : __( 'There are no linked products on this store yet.', 'svmpforge-product-sync-for-woocommerce' ) }</p>` : null }
				  </${ S.Dialog }>`
				: null }
			${ activation[ 0 ]
				? html`<${ S.Dialog } title=${ __( 'Activate this relationship?', 'svmpforge-product-sync-for-woocommerce' ) } busy=${ busy[ 0 ] } onClose=${ function () {
						activation[ 1 ]( null );
				  } } footer=${ html`<${ Fragment }><button type="button" class="components-button is-tertiary" onClick=${ function () {
						activation[ 1 ]( null );
				  } }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ function () {
						busy[ 1 ]( true );
						S.post( '/admin/relationships/' + rel.relationship_id + '/activate', { confirm_token: activation[ 0 ].confirm_token } )
							.then( function () {
								busy[ 1 ]( false );
								activation[ 1 ]( null );
								reload( rel.relationship_id, { kind: 'success', text: __( 'Relationship active: new changes are sent from now on. Use Sync products to copy what already exists.', 'svmpforge-product-sync-for-woocommerce' ) } );
							} )
							.catch( function ( e ) {
								busy[ 1 ]( false );
								activation[ 1 ]( null );
								note[ 1 ]( { kind: 'error', text: e.message } );
							} );
				  } }>${ __( 'Activate', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>` }>
						<p style="margin: 0">${ sprintf( __( '%1$s already has %2$s products linked to %3$s. From now on their synced fields follow %3$s.', 'svmpforge-product-sync-for-woocommerce' ), dst, S.n( ( activation[ 0 ].effects || {} ).linked_copies || rel.stats.linked ), src ) }</p>
						${ effectLines( activation[ 0 ].effects ).length ? html`<ul style="margin: 0; padding-left: 18px">${ effectLines( activation[ 0 ].effects ).map( function ( l, i ) {
							return html`<li key=${ i }>${ l }</li>`;
						} ) }</ul>` : null }
				  </${ S.Dialog }>`
				: null }
			${ termDialog[ 0 ]
				? html`<${ K.TermMapDialog } title=${ sprintf( __( '%1$s mappings for %2$s', 'svmpforge-product-sync-for-woocommerce' ), termDialog[ 0 ].row.label, dst ) } taxonomy=${ termDialog[ 0 ].taxonomy } map=${ termDialog[ 0 ].map } names=${ termDialog[ 0 ].names } onClose=${ function () {
						termDialog[ 1 ]( null );
				  } } onSave=${ function ( map ) {
						var group = termDialog[ 0 ].row.group;
						edit( function ( x ) {
							x.fields = x.fields || {};
							var next = Object.assign( {}, x.fields[ group ] || {} );
							if ( Object.keys( map ).length ) {
								next.mode = 'map';
								next.map = map;
							} else {
								next.mode = 'sync';
								delete next.map;
							}
							x.fields[ group ] = next;
							return x;
						} );
						termDialog[ 1 ]( null );
				  } } />`
				: null }
			${ dialogs }
		</div>`;
	}

	/** Create a relationship as a draft, straight from the table. */
	function AddDialog( props ) {
		var busy = useState( false );
		var err = useState( null );
		var a = props.adding;
		var footer = html`<${ Fragment }><button type="button" class="components-button is-tertiary" onClick=${ props.onClose }>${ __( 'Cancel', 'svmpforge-product-sync-for-woocommerce' ) }</button><a class="components-button is-secondary" href="#/jobs/new">${ __( 'Sync products instead', 'svmpforge-product-sync-for-woocommerce' ) }</a><button type="button" class="components-button is-primary" disabled=${ busy[ 0 ] } onClick=${ function () {
			busy[ 1 ]( true );
			S.post( '/admin/relationships', { source_site: a.source, destination_site: a.dest } )
				.then( function ( r ) {
					props.onCreated( r.relationship_id );
				} )
				.catch( function ( e ) {
					busy[ 1 ]( false );
					err[ 1 ]( e.message );
				} );
		} }>${ __( 'Create draft', 'svmpforge-product-sync-for-woocommerce' ) }</button></${ Fragment }>`;
		return html`<${ S.Dialog } title=${ sprintf( __( 'Add a relationship: %1$s → %2$s', 'svmpforge-product-sync-for-woocommerce' ), props.storeName( a.source ), props.storeName( a.dest ) ) } busy=${ busy[ 0 ] } onClose=${ props.onClose } footer=${ footer }>
			<p style="margin: 0">${ sprintf( __( 'It starts as a draft: set its rules, then activate it. From then on, product changes on %1$s are sent to %2$s. Existing products are not copied until you run Sync products.', 'svmpforge-product-sync-for-woocommerce' ), props.storeName( a.source ), props.storeName( a.dest ) ) }</p>
			${ err[ 0 ] ? html`<div class="notice notice-error"><p>${ err[ 0 ] }</p></div>` : null }
		</${ S.Dialog }>`;
	}

	S.screens.relationships = Relationships;
} )( window.svmp );
