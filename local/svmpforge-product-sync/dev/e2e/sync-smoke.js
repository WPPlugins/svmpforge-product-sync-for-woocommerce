/**
 * Browser test of "Sync Products": the Hub's own product reaches another store through the sync
 * wizard (stores, direction, products, fields, dry run and start) and the job's live progress page —
 * driven by the open page alone, no worker.
 *
 * Usage: node dev/e2e/sync-smoke.js <hub-url> <destination-name> <screenshot-dir>
 * Needs: playwright-core on NODE_PATH and a Chromium at /opt/pw-browsers/chromium (or set CHROME).
 *
 * @package Svmpforge\ProductSync
 */
'use strict';

const { chromium } = require( 'playwright-core' );

const HUB = process.argv[ 2 ] || 'http://127.0.0.1:8081';
const DEST = process.argv[ 3 ] || 'E2E store_b';
const SHOTS = process.argv[ 4 ] || '.';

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
	page.on( 'response', ( response ) => {
		if ( response.status() >= 400 && response.url().startsWith( HUB ) && ! response.url().includes( 'favicon' ) ) {
			errors.push( 'HTTP ' + response.status() + ' ' + response.url() );
		}
	} );

	await page.goto( HUB + '/wp-login.php', { waitUntil: 'domcontentloaded' } );
	await page.fill( '#user_login', 'admin' );
	await page.fill( '#user_pass', 'admin' );
	await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );

	// The Sync Products menu entry opens the wizard.
	await page.goto( HUB + '/wp-admin/admin.php?page=svmp-sync', { waitUntil: 'domcontentloaded' } );
	await page.waitForSelector( 'ol.steps', { timeout: 20000 } );
	await page.waitForSelector( 'input[name="svmp-src"]', { timeout: 20000 } );
	check( true, 'Sync Products opens the sync wizard' );

	// 1. Stores: this website → the destination.
	const source = page.locator( 'label', { hasText: '(this website)' } ).filter( { has: page.locator( 'input[name="svmp-src"]' ) } );
	await source.locator( 'input' ).check();
	check( await source.locator( 'input' ).isChecked(), 'From: this website' );
	const dest = page.locator( 'label', { hasText: DEST } ).filter( { has: page.locator( 'input[type="checkbox"]' ) } );
	await dest.locator( 'input' ).check();
	check( await dest.locator( 'input' ).isChecked(), 'To: ' + DEST );
	await page.screenshot( { path: SHOTS + '/sync-stores.png', fullPage: true } );

	// 2–4. Direction, products and fields keep their defaults.
	for ( let step = 2; step <= 5; step++ ) {
		await page.click( 'button:has-text("Continue")' );
		await page.waitForSelector( 'ol.steps li:nth-child(' + step + ').cur, ol.steps li:nth-child(' + step + ') .cur, ol.steps li.cur:nth-child(' + step + ')', { timeout: 20000 } ).catch( () => {} );
	}

	// 5. The dry run is computed on the hub while the page is open; then start the job.
	await page.waitForFunction( () => {
		const button = Array.from( document.querySelectorAll( 'button' ) ).find( ( b ) => b.textContent.includes( 'Start background job' ) );
		const ack = Array.from( document.querySelectorAll( 'label' ) ).find( ( l ) => l.textContent.includes( 'I understand that' ) );
		return button && ( ! button.disabled || ack );
	}, null, { timeout: 120000 } );
	const ack = page.locator( 'label', { hasText: 'I understand that' } );
	if ( await ack.count() ) {
		await ack.locator( 'input' ).check();
	}
	check( ( await page.textContent( 'body' ) ).includes( 'Will create' ), 'the dry run shows what will happen' );
	await page.screenshot( { path: SHOTS + '/sync-review.png', fullPage: true } );
	await page.click( 'button:has-text("Start background job")' );
	await page.waitForSelector( '.notice-success:has-text("Job created")', { timeout: 30000 } );
	check( true, 'the job was created' );

	await page.click( '.notice-success a:has-text("View progress")' );
	await page.waitForFunction( () => window.location.hash.includes( '#/jobs/job_' ), null, { timeout: 30000 } );
	await page.waitForSelector( 'h2:has-text("Overall progress")', { timeout: 20000 } );
	check( true, 'the live progress view opened' );
	await page.screenshot( { path: SHOTS + '/sync-progress.png', fullPage: true } );

	await page.waitForSelector( '.notice-success:has-text("Completed.")', { timeout: 180000 } );
	check( true, 'the sync finished while the page was open (no worker)' );
	check( ( await page.textContent( '.card-h:has-text("Overall progress")' ) ).includes( '100.0%' ), 'progress reached 100 %' );
	await page.screenshot( { path: SHOTS + '/sync-done.png', fullPage: true } );

	// The Overview no longer asks for a first sync.
	await page.goto( HUB + '/wp-admin/admin.php?page=svmp-product-sync#/', { waitUntil: 'domcontentloaded' } );
	await page.waitForSelector( '.wrap', { timeout: 20000 } );
	await page.waitForTimeout( 2500 );
	check( ! ( await page.textContent( 'body' ) ).includes( 'Next step: sync your products.' ), 'the Overview no longer asks for a first sync' );
	await page.screenshot( { path: SHOTS + '/sync-overview.png', fullPage: true } );

	check( 0 === errors.length, 'no JavaScript errors (' + errors.slice( 0, 3 ).join( ' | ' ) + ')' );
	await browser.close();
	process.exit( failures ? 1 : 0 );
} )().catch( ( error ) => {
	console.log( '  FAIL ' + error.message );
	process.exit( 1 );
} );
