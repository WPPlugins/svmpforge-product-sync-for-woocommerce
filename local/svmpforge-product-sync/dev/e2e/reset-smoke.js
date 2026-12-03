/**
 * Browser test of "Reset everything" on the Hub: Settings → Reset Product Sync → the dialog lists
 * the connected stores → type RESET → every store reports reset → Start again opens the first-run
 * screen with the reset note. Fails on any console error.
 *
 * Usage: node dev/e2e/reset-smoke.js <hub-url> <screenshot-dir>
 * Needs: playwright-core on NODE_PATH and a Chromium at /opt/pw-browsers/chromium (or set CHROME).
 *
 * @package Svmpforge\ProductSync
 */
'use strict';

const { chromium } = require( 'playwright-core' );

const HUB = process.argv[ 2 ] || 'http://127.0.0.1:8081';
const SHOTS = process.argv[ 3 ] || '.';

let failures = 0;
function check( ok, name ) {
	console.log( ( ok ? '  ok   ' : '  FAIL ' ) + name );
	if ( ! ok ) {
		failures++;
	}
}

( async () => {
	const browser = await chromium.launch( { executablePath: process.env.CHROME || '/opt/pw-browsers/chromium' } );
	const page = await browser.newPage( { viewport: { width: 1360, height: 900 } } );
	const errors = [];
	await page.route( '**/*', ( route ) => {
		route.request().url().startsWith( HUB ) ? route.continue() : route.abort();
	} );
	page.on( 'dialog', ( dialog ) => {
		errors.push( 'native dialog: ' + dialog.message() );
		dialog.dismiss();
	} );
	page.on( 'pageerror', ( error ) => errors.push( String( error ) ) );
	page.on( 'console', ( message ) => {
		if ( 'error' === message.type() && ! message.text().includes( 'Failed to load resource' ) ) {
			errors.push( message.text() );
		}
	} );

	await page.goto( HUB + '/wp-login.php', { waitUntil: 'domcontentloaded' } );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );

	await page.goto( HUB + '/wp-admin/admin.php?page=svmp-product-sync#/settings', { waitUntil: 'domcontentloaded' } );
	const card = page.locator( 'section.card', { has: page.locator( 'h2', { hasText: 'Reset Product Sync' } ) } );
	await card.waitFor( { timeout: 30000 } );
	check( ( await card.textContent() ).includes( 'connected websites' ), 'Settings shows the reset card, naming the connected websites' );

	await card.locator( 'button', { hasText: 'Reset everything…' } ).click();
	const dialog = page.locator( '.modal' );
	await dialog.waitFor( { timeout: 10000 } );
	check( /Disconnects and resets \d+ websites: .*E2E/.test( await dialog.textContent() ), 'the dialog lists the stores it resets' );
	check( ( await dialog.textContent() ).includes( 'Keeps every product' ), 'the dialog says products stay' );
	const confirm = dialog.locator( 'button', { hasText: /^Reset everything$/ } );
	check( await confirm.isDisabled(), 'Reset stays disabled until RESET is typed' );
	await dialog.locator( '#svmp-reset-word' ).fill( 'RESET' );
	await page.screenshot( { path: SHOTS + '/reset-dialog.png', fullPage: true } );
	await confirm.click();

	await page.waitForSelector( '.modal h2:has-text("Product Sync was reset")', { timeout: 60000 } );
	const done = await page.textContent( '.modal' );
	check( /was disconnected and reset/.test( done ) && ! /did not answer/.test( done ), 'every store answered and was reset' );
	await page.screenshot( { path: SHOTS + '/reset-done.png', fullPage: true } );

	await page.click( '.modal button:has-text("Start again")' );
	await page.waitForLoadState( 'domcontentloaded' );
	await page.waitForFunction( () => !! document.body && document.body.textContent.includes( 'Set up Product Sync' ), null, { timeout: 30000 } );
	check( ( await page.textContent( 'body' ) ).includes( 'Product Sync was reset' ), 'the first-run screen says Product Sync was reset and products are still here' );
	await page.screenshot( { path: SHOTS + '/reset-setup.png', fullPage: true } );

	check( 0 === errors.length, 'no JavaScript errors (' + errors.slice( 0, 3 ).join( ' | ' ) + ')' );
	await browser.close();
	process.exit( failures ? 1 : 0 );
} )().catch( ( error ) => {
	console.log( '  FAIL ' + error.message );
	process.exit( 1 );
} );
