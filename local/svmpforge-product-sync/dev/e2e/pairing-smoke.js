/**
 * Browser smoke test of the connection wizard: two fresh sites are linked entirely through
 * "Connect website" — enter the store's address on the Hub, approve there with the store's own
 * admin login, and watch the live steps finish. No WP-CLI, no code copying.
 * Run by dev/e2e/two-sites.sh when SVMP_E2E_UI_PAIR=1.
 *
 * Usage: node dev/e2e/pairing-smoke.js <hub-url> <store-url> <screenshot-dir>
 * Needs: playwright-core on NODE_PATH and a Chromium at /opt/pw-browsers/chromium (or set CHROME).
 *
 * @package Svmpforge\ProductSync
 */
'use strict';

const { chromium } = require( 'playwright-core' );

const HUB = process.argv[ 2 ] || 'http://127.0.0.1:8081';
const STORE = process.argv[ 3 ] || 'http://127.0.0.1:8082';
const SHOTS = process.argv[ 4 ] || '.';

let failures = 0;
function check( ok, name ) {
	console.log( ( ok ? '  ok   ' : '  FAIL ' ) + name );
	if ( ! ok ) {
		failures++;
	}
}

const consoleErrors = [];

function watch( page, label, bases ) {
	page.route( '**/*', ( route ) => {
		const url = route.request().url();
		bases.some( ( base ) => url.startsWith( base ) ) ? route.continue() : route.abort();
	} );
	page.on( 'dialog', ( dialog ) => {
		if ( 'alert' === dialog.type() ) {
			consoleErrors.push( label + ' alert: ' + dialog.message() );
		}
		dialog.accept();
	} );
	page.on( 'pageerror', ( error ) => consoleErrors.push( label + ': ' + String( error ) ) );
	page.on( 'console', ( message ) => {
		if ( 'error' === message.type() && ! message.text().includes( 'Failed to load resource' ) ) {
			consoleErrors.push( label + ': ' + message.text() );
		}
	} );
	page.on( 'response', ( response ) => {
		if ( response.status() >= 400 && ! response.url().includes( 'favicon' ) && bases.some( ( base ) => response.url().startsWith( base ) ) ) {
			consoleErrors.push( label + ': HTTP ' + response.status() + ' ' + response.url() );
		}
	} );
}

async function login( page, base ) {
	await page.goto( base + '/wp-login.php?redirect_to=' + encodeURIComponent( base + '/wp-admin/' ), { waitUntil: 'domcontentloaded' } );
	if ( page.url().includes( '/wp-admin' ) ) {
		return;
	}
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
}

( async () => {
	const browser = await chromium.launch( { executablePath: process.env.CHROME || '/opt/pw-browsers/chromium' } );
	const context = await browser.newContext( { viewport: { width: 1360, height: 900 } } );
	const page = await context.newPage();
	watch( page, 'wizard', [ HUB, STORE ] );

	// A fresh site has a single Product Sync menu item that leads straight to connecting.
	await login( page, HUB );
	check( page.url().includes( '/wp-admin' ), 'hub: logged in' );
	await page.goto( HUB + '/wp-admin/admin.php?page=svmp-product-sync', { waitUntil: 'domcontentloaded' } );
	await page.waitForSelector( '.svmp-conn-empty', { timeout: 20000 } );
	check( true, 'hub: the setup screen leads with connecting' );
	await page.screenshot( { path: SHOTS + '/wizard-empty.png', fullPage: true } );

	await page.click( '.svmp-conn-empty button:has-text("Connect website")' );
	await page.waitForSelector( '#svmp-cw-url', { timeout: 20000 } );
	await page.fill( '#svmp-cw-url', STORE );
	await page.click( 'button:has-text("Check website")' );

	// Two fresh sites: the wizard asks which one is the main website.
	await page.waitForSelector( 'input[name="svmp-cw-plan"]', { timeout: 20000 } );
	check( true, 'wizard: found the store and asks which site is the main one' );
	await page.locator( 'label:has-text("This website") input[name="svmp-cw-plan"]' ).check();
	await page.screenshot( { path: SHOTS + '/wizard-choose.png', fullPage: true } );
	await page.click( 'button:has-text("Continue")' );

	// Preparation (role + key) runs by itself; then the approve step.
	await page.waitForSelector( 'button:has-text("Approve on")', { timeout: 30000 } );
	check( true, 'wizard: this site prepared itself as the Hub' );
	await page.screenshot( { path: SHOTS + '/wizard-approve.png', fullPage: true } );

	// Over to the store: log in there and approve the connection.
	await Promise.all( [ page.waitForNavigation(), page.click( 'button:has-text("Approve on")' ) ] );
	await page.waitForSelector( '#user_login', { timeout: 20000 } );
	// Keep the approval page's address: a first-ever admin login can be hijacked by another
	// plugin's welcome redirect (WooCommerce onboarding on a site set up from the CLI).
	const authorizeUrl = new URL( page.url() ).searchParams.get( 'redirect_to' ) || '';
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
	if ( ! page.url().includes( 'authorize-application' ) && authorizeUrl ) {
		await page.goto( authorizeUrl, { waitUntil: 'domcontentloaded' } );
	}
	await page.waitForSelector( '#approve', { timeout: 20000 } );
	check( true, 'store: approval page shows the connection request' );
	await page.screenshot( { path: SHOTS + '/wizard-authorize.png', fullPage: true } );
	await Promise.all( [ page.waitForNavigation(), page.click( '#approve' ) ] );

	// Back on the Hub, the live steps run to Connected.
	await page.waitForFunction( () => document.body.textContent.includes( 'is connected' ), null, { timeout: 60000 } );
	check( true, 'wizard: live steps finished — connected' );
	await page.screenshot( { path: SHOTS + '/wizard-done.png', fullPage: true } );

	// The Websites screen lists the store as Online.
	await page.click( '.modal button:has-text("Done")' );
	await page.waitForFunction( () => Array.from( document.querySelectorAll( 'article.card' ) ).some( ( card ) => card.textContent.includes( 'Online' ) && card.querySelector( 'h2' ) ), null, { timeout: 30000 } );
	check( true, 'hub: the store is listed as Online' );
	await page.screenshot( { path: SHOTS + '/wizard-list.png', fullPage: true } );

	// The store configured itself: its console now shows the connection.
	// A fresh context, so the sign-in from the approval hop does not short-circuit the login form.
	const storeContext = await browser.newContext( { viewport: { width: 1360, height: 900 } } );
	const store = await storeContext.newPage();
	watch( store, 'store', [ STORE ] );
	await login( store, STORE );
	await store.goto( STORE + '/wp-admin/admin.php?page=svmp-product-sync#/', { waitUntil: 'domcontentloaded' } );
	await store.waitForFunction( () => Array.from( document.querySelectorAll( '.card-h' ) ).some( ( h ) => h.textContent.includes( 'Your Hub' ) && h.textContent.includes( 'Connected' ) ), null, { timeout: 30000 } );
	check( true, 'store: opens straight on its Hub connection, Connected' );
	await store.screenshot( { path: SHOTS + '/wizard-store.png', fullPage: true } );

	check( 0 === consoleErrors.length, 'no JavaScript errors (' + consoleErrors.slice( 0, 3 ).join( ' | ' ) + ')' );
	await browser.close();
	process.exit( failures ? 1 : 0 );
} )().catch( ( error ) => {
	console.log( '  FAIL ' + error.message );
	process.exit( 1 );
} );
