/**
 * Browser smoke test of the admin console against the E2E sites (dev/e2e/two-sites.sh leaves its
 * sites' files and databases in place; restart a site's server and run this against it): every
 * console screen of the Hub opens with live data, or a store's console and its Product Sync parts
 * of the WooCommerce Products list and product edit screen. Fails on any console error.
 *
 * Usage: node dev/e2e/admin-smoke.js <site-url> <screenshot-dir> [node]
 * Needs: playwright-core on NODE_PATH and a Chromium at /opt/pw-browsers/chromium (or set CHROME).
 *
 * @package Svmpforge\ProductSync
 */
'use strict';

const { chromium } = require( 'playwright-core' );

const BASE = process.argv[ 2 ] || 'http://127.0.0.1:8081';
const SHOTS = process.argv[ 3 ] || '.';
const IS_NODE_SITE = 'node' === process.argv[ 4 ];

/** Hub console screens: route, heading, and text that only live data brings. */
const SCREENS = [
	[ '#/', 'Overview', 'Website health' ],
	[ '#/jobs', 'Background jobs', 'Initial sync' ],
	[ '#/queue', 'Sync queue', '' ],
	[ '#/failures', 'Failures', '' ],
	[ '#/reconciliation', 'Reconciliation', '' ],
	[ '#/products', 'Products', 'E2E shirt' ],
	[ '#/websites', 'Websites', 'Online' ],
	[ '#/health', 'Destination health', '' ],
	[ '#/relationships', 'Relationships & per-store rules', 'E2E store_b' ],
	[ '#/performance', 'Performance controls', '' ],
	[ '#/settings', 'Settings: network default rules & exclusions', 'Fields & ownership' ],
	[ '#/jobs/new', 'Set up a sync', 'Source store' ],
];

let failures = 0;
function check( ok, name ) {
	console.log( ( ok ? '  ok   ' : '  FAIL ' ) + name );
	if ( ! ok ) {
		failures++;
	}
}

( async () => {
	const browser = await chromium.launch( { executablePath: process.env.CHROME || '/opt/pw-browsers/chromium' } );
	const page = await browser.newPage( { viewport: { width: 1440, height: 1000 } } );
	// Only the site under test: external requests (gravatar, api.wordpress.org…) are irrelevant here.
	await page.route( '**/*', ( route ) => {
		route.request().url().startsWith( BASE ) ? route.continue() : route.abort();
	} );
	const consoleErrors = [];
	// Accept confirmations; a native alert is an error surfaced to the user — record it.
	page.on( 'dialog', ( dialog ) => {
		if ( 'alert' === dialog.type() ) {
			consoleErrors.push( 'alert: ' + dialog.message() );
		}
		dialog.accept();
	} );
	page.on( 'pageerror', ( error ) => consoleErrors.push( String( error ) ) );
	page.on( 'console', ( message ) => {
		if ( 'error' === message.type() && ! message.text().includes( 'Failed to load resource' ) ) {
			consoleErrors.push( message.text() );
		}
	} );
	page.on( 'response', ( response ) => {
		if ( response.status() >= 400 && response.url().startsWith( BASE ) && ! response.url().includes( 'favicon' ) ) {
			consoleErrors.push( 'HTTP ' + response.status() + ' ' + response.url() );
		}
	} );

	// Log in.
	await page.goto( BASE + '/wp-login.php', { waitUntil: 'domcontentloaded' } );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
	check( page.url().includes( '/wp-admin' ), 'logged in to wp-admin' );

	await page.goto( BASE + '/wp-admin/admin.php?page=svmp-product-sync#/', { waitUntil: 'domcontentloaded' } );
	await page.waitForSelector( '.svmp-app .wrap', { timeout: 20000 } );
	check( true, 'app shell mounted' );

	if ( IS_NODE_SITE ) {
		// The store's console: its Hub connection.
		await page.waitForFunction( () => Array.from( document.querySelectorAll( '.card-h' ) ).some( ( h ) => h.textContent.includes( 'Your Hub' ) && h.textContent.includes( 'Connected' ) ), null, { timeout: 20000 } );
		check( true, 'store opens on its Hub connection, Connected' );
		await page.screenshot( { path: SHOTS + '/admin-store.png', fullPage: true } );

		// WooCommerce Products list: the Product Sync column, filled by the Hub.
		await page.goto( BASE + '/wp-admin/edit.php?post_type=product', { waitUntil: 'load' } );
		check( ( await page.textContent( '#wp-admin-bar-svmp-status' ) ).includes( 'Product Sync: connected' ), 'toolbar says connected' );
		await page.waitForFunction( () => Array.from( document.querySelectorAll( '[data-svmp-detail]' ) ).some( ( d ) => /cop(y|ies)|stores?|From /.test( d.textContent ) ), null, { timeout: 20000 } );
		check( true, 'Product Sync column shows the network status' );
		await page.screenshot( { path: SHOTS + '/admin-store-products.png', fullPage: true } );

		// A product's edit screen: the Product Sync tab and sidebar box.
		const id = await page.getAttribute( '[data-svmp-sync]', 'data-svmp-sync' );
		await page.goto( BASE + '/wp-admin/post.php?post=' + id + '&action=edit', { waitUntil: 'load' } );
		await page.click( 'li.svmp_sync_options a' );
		check( ( await page.textContent( '#svmp_sync_data' ) ).includes( 'Global product ID' ), 'product data tab shows the sync role and global ID' );
		await page.waitForFunction( () => /sent to \d+ stores?|Last update|not on other stores/.test( ( document.querySelector( '.svmp-box' ) || {} ).textContent || '' ), null, { timeout: 20000 } );
		check( true, 'sidebar box shows the network status' );
		await page.screenshot( { path: SHOTS + '/admin-store-edit.png', fullPage: true } );
	} else {
		for ( const [ hash, heading, live ] of SCREENS ) {
			await page.evaluate( ( h ) => {
				window.location.hash = h;
			}, hash );
			await page.waitForFunction( ( text ) => Array.from( document.querySelectorAll( '.wp-heading-inline' ) ).some( ( h ) => h.textContent.includes( text ) ), heading, { timeout: 20000 } );
			if ( live ) {
				await page.waitForFunction( ( text ) => document.body.textContent.includes( text ), live, { timeout: 20000 } );
			}
			check( true, heading + ( live ? ' (' + live + ')' : '' ) );
			await page.screenshot( { path: SHOTS + '/admin-' + ( hash.replace( /[#/]+/g, '-' ).replace( /^-|-$/g, '' ) || 'overview' ) + '.png', fullPage: true } );
		}

		// A job's page and a product's page.
		await page.evaluate( () => {
			window.location.hash = '#/jobs';
		} );
		await page.waitForSelector( 'a[href^="#/jobs/job_"]', { timeout: 20000 } );
		await page.click( 'a[href^="#/jobs/job_"]' );
		await page.waitForFunction( () => document.body.textContent.includes( 'Overall progress' ), null, { timeout: 20000 } );
		check( true, 'job page shows its progress' );
		await page.evaluate( () => {
			window.location.hash = '#/products';
		} );
		await page.waitForSelector( 'a[href^="#/products/gp_"]', { timeout: 20000 } );
		await page.click( 'a[href^="#/products/gp_"]' );
		await page.waitForFunction( () => document.body.textContent.includes( 'Where this product is' ), null, { timeout: 20000 } );
		check( true, 'product page shows where the product is' );
		await page.screenshot( { path: SHOTS + '/admin-product.png', fullPage: true } );
	}

	check( 0 === consoleErrors.length, 'no JavaScript errors (' + consoleErrors.slice( 0, 3 ).join( ' | ' ) + ')' );
	await browser.close();
	process.exit( failures ? 1 : 0 );
} )().catch( ( error ) => {
	console.log( '  FAIL ' + error.message );
	process.exit( 1 );
} );
