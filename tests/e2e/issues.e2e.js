/**
 * End-to-end test of the Issues screen against the local test site.
 * Run: node tests/e2e/issues.e2e.js (needs puppeteer-core installed)
 * Settings: GOLDSEAM_E2E_SITE (default http://127.0.0.1:8099), CHROME_PATH (default /usr/bin/google-chrome),
 * GOLDSEAM_E2E_SHOTS (screenshot folder, default tests/e2e/screenshots).
 * The site needs a test-only login helper that signs in as an administrator at /?autologin=1.
 * Needs: the test site on 127.0.0.1:8099 with the autologin mu-plugin, and seed-issues.php run.
 */
const assert = require( 'node:assert/strict' );
const puppeteer = require( 'puppeteer-core' );
const SITE = process.env.GOLDSEAM_E2E_SITE || 'http://127.0.0.1:8099';
const BASE = SITE + '/wp-admin/admin.php?page=goldseam';
const SHOTS = process.env.GOLDSEAM_E2E_SHOTS || require( 'node:path' ).join( __dirname, 'screenshots' );
require( 'node:fs' ).mkdirSync( SHOTS, { recursive: true } );

( async () => {
	const browser = await puppeteer.launch( { executablePath: process.env.CHROME_PATH || '/usr/bin/google-chrome', args: [ '--no-sandbox' ], headless: 'new' } );
	const page = await browser.newPage();
	const errors = [];
	page.on( 'pageerror', ( e ) => errors.push( e.message ) );
	await page.setViewport( { width: 1280, height: 900 } );
	await page.goto( SITE + '/?autologin=1', { waitUntil: 'networkidle0' } );
	await page.goto( BASE, { waitUntil: 'networkidle0' } );
	const step = async ( name, fn ) => {
		await fn();
		console.log( 'ok -', name );
	};

	await step( 'menu shows Goldseam with Issues and Code Health', async () => {
		const items = await page.$$eval( '#toplevel_page_goldseam .wp-submenu a', ( a ) => a.map( ( x ) => x.textContent.trim() ) );
		assert.deepEqual( items, [ 'Issues', 'Code Health' ] );
	} );

	await step( 'lists the 5 open issues, most recent first', async () => {
		await page.waitForSelector( '.gs-issue' );
		const titles = await page.$$eval( '.gs-issue .gs-row-title', ( t ) => t.map( ( x ) => x.textContent ) );
		assert.equal( titles.length, 5 );
		assert.match( titles[ 0 ], /wc_get_cart_total/ );
	} );

	await step( 'summary groups open issues by what caused them', async () => {
		const text = await page.$eval( '.gs-causes', ( e ) => e.textContent );
		assert.match( text, /shop/ );
		assert.match( text, /harborline/ );
	} );

	await step( 'filters by level', async () => {
		await page.click( '#gs-f-level-fatal' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 1 );
		await page.click( '#gs-f-level-all' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 5 );
	} );

	await step( 'filters by browser errors', async () => {
		await page.click( '#gs-f-source-js' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 1 );
		await page.click( '#gs-f-source-all' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 5 );
	} );

	await step( 'searches titles', async () => {
		await page.type( '#gs-search', 'dynamic property' );
		await page.keyboard.press( 'Enter' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 1 );
		await page.$eval( '#gs-search', ( e ) => ( e.value = '' ) );
		await page.keyboard.press( 'Enter' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 5 );
	} );

	await step( 'opens the detail with stack trace and source lines', async () => {
		await page.click( '.gs-issue .gs-row' );
		await page.waitForSelector( '.gs-sheet .gs-frames' );
		const text = await page.$eval( '.gs-sheet', ( e ) => e.textContent );
		assert.match( text, /Shop_Cart::render/ );
		assert.match( text, /class-cart\.php/ );
		assert.match( text, /shop@2\.3\.0/ );
		assert.ok( await page.$( '.gs-sheet .gs-code-line.is-hit' ) );
		await page.screenshot( { path: SHOTS + '/issues-detail.png' } );
		await page.keyboard.press( 'Escape' );
		await page.waitForFunction( () => ! document.querySelector( '.gs-sheet' ) );
		const focused = await page.evaluate( () => document.activeElement.classList.contains( 'gs-row' ) );
		assert.ok( focused, 'focus returns to the row' );
	} );

	await step( 'browser issue shows browser, system and device', async () => {
		await page.click( '#gs-f-source-js' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 1 );
		await page.click( '.gs-issue .gs-row' );
		await page.waitForSelector( '.gs-sheet .gs-frames' );
		const text = await page.$eval( '.gs-sheet', ( e ) => e.textContent );
		assert.match( text, /Safari 18/ );
		assert.match( text, /iOS 18/ );
		await page.keyboard.press( 'Escape' );
		await page.click( '#gs-f-source-all' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 5 );
	} );

	await step( 'bulk resolve two issues', async () => {
		await page.screenshot( { path: SHOTS + '/issues-list.png', fullPage: true } );
		await page.click( '.gs-issue:nth-child(1) input[type=checkbox]' );
		await page.click( '.gs-issue:nth-child(2) input[type=checkbox]' );
		const keptFocus = await page.evaluate( () => document.activeElement === document.querySelector( '.gs-issue:nth-child(2) input[type=checkbox]' ) );
		assert.ok( keptFocus, 'focus stays on the checkbox after re-render' );
		await page.click( '#gs-bulk-resolved' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 3 );
		await page.waitForFunction( () => /2 issues marked as resolved/.test( document.querySelector( '.gs-live' ).textContent ) );
		const said = await page.$eval( '.gs-live', ( e ) => e.textContent );
		assert.match( said, /2 issues marked as resolved/ );
		await page.click( '#gs-show-resolved' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 2 );
	} );

	await step( 'reopen from the detail', async () => {
		await page.click( '.gs-issue .gs-row' );
		await page.waitForSelector( '#gs-act-unresolved' );
		await page.click( '#gs-act-unresolved' );
		await page.waitForFunction( () => ! document.querySelector( '.gs-sheet' ) && document.querySelectorAll( '.gs-issue' ).length === 1 );
		await page.click( '#gs-show-unresolved' );
		await page.waitForFunction( () => document.querySelectorAll( '.gs-issue' ).length === 4 );
	} );

	await step( 'settings save and reload', async () => {
		await page.click( '#gs-tab-settings' );
		await page.waitForSelector( '#gs-set-retention' );
		await page.$eval( '#gs-set-retention', ( e ) => ( e.value = '' ) );
		await page.type( '#gs-set-retention', '14' );
		await page.click( '#gs-set-deprecated' );
		await page.click( '#gs-save-settings' );
		await page.waitForFunction( () => /Settings saved/.test( document.querySelector( '.gs-app' ).textContent ) );
		await page.screenshot( { path: SHOTS + '/issues-settings.png', fullPage: true } );
		await page.reload( { waitUntil: 'networkidle0' } );
		await page.click( '#gs-tab-settings' );
		await page.waitForSelector( '#gs-set-retention' );
		assert.equal( await page.$eval( '#gs-set-retention', ( e ) => e.value ), '14' );
	} );

	await step( 'mobile layout has no horizontal scroll', async () => {
		await page.setViewport( { width: 390, height: 844 } );
		await page.goto( BASE, { waitUntil: 'networkidle0' } );
		await page.waitForSelector( '.gs-issue' );
		const wide = await page.evaluate( () => document.documentElement.scrollWidth > window.innerWidth + 1 );
		assert.equal( wide, false );
		await page.screenshot( { path: SHOTS + '/issues-mobile.png', fullPage: true } );
	} );

	assert.deepEqual( errors, [] );
	await browser.close();
	console.log( 'all passed' );
} )().catch( ( e ) => {
	console.error( 'FAIL:', e.message );
	process.exit( 1 );
} );
