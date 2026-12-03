/**
 * Tests for assets/browser.js, run with: node --test tests/js
 *
 * The script is loaded into a fake window with Node's vm module, so the tests exercise the
 * exact file that ships.
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const SOURCE = fs.readFileSync( path.join( __dirname, '../../assets/browser.js' ), 'utf8' );

function load( config = {}, extra = {} ) {
	const listeners = {};
	const beacons = [];
	const timers = [];
	const window = {
		addEventListener: ( type, fn ) => {
			( listeners[ type ] = listeners[ type ] || [] ).push( fn );
		},
		location: { href: 'https://shop.example/cart/?coupon=SAVE10' },
		navigator: {
			sendBeacon: ( url, blob ) => {
				beacons.push( { url, blob } );
				return true;
			},
		},
		Blob: class {
			constructor( parts, options ) {
				this.text = parts.join( '' );
				this.type = options.type;
			}
		},
		setTimeout: ( fn ) => timers.push( fn ),
		Math: { random: () => 0.5, min: Math.min },
		JSON,
		String,
		goldseamBrowser: Object.assign( { url: 'https://shop.example/wp-json/goldseam/v1/browser', sample: 1, max: 10, delay: 1000, consent: false }, config ),
		...extra,
	};
	window.window = window;
	window.document = { visibilityState: 'visible', addEventListener: window.addEventListener };
	const context = vm.createContext( window );
	vm.runInContext( SOURCE, context );
	return {
		// The global object as the script sees it (vm wraps the object passed in).
		window: vm.runInContext( 'window', context ),
		beacons,
		fire: ( type, event ) => ( listeners[ type ] || [] ).forEach( ( fn ) => fn( event ) ),
		runTimers: () => timers.splice( 0 ).forEach( ( fn ) => fn() ),
		sent: () => beacons.flatMap( ( b ) => JSON.parse( b.blob.text ).reports ),
	};
}

function errorEvent( message, stack = 'TypeError: x\n    at f (https://shop.example/a.js:1:2)' ) {
	const error = new TypeError( message );
	error.stack = stack;
	return { error, message, target: null };
}

test( 'uncaught error is sent as a text/plain beacon', () => {
	const page = load();
	page.fire( 'error', { ...errorEvent( 'boom' ), target: page.window } );
	page.runTimers();
	assert.equal( page.beacons.length, 1 );
	assert.equal( page.beacons[ 0 ].blob.type, 'text/plain' );
	assert.deepEqual( page.sent()[ 0 ].message, 'boom' );
	assert.equal( page.sent()[ 0 ].type, 'TypeError' );
	assert.equal( page.sent()[ 0 ].page, 'https://shop.example/cart/?coupon=SAVE10' );
} );

test( 'the same error repeated on one page is sent once', () => {
	const page = load();
	for ( let i = 0; i < 50; i++ ) {
		page.fire( 'error', errorEvent( 'boom' ) );
	}
	page.runTimers();
	assert.equal( page.sent().length, 1 );
} );

test( 'a page sends at most the configured number of reports', () => {
	const page = load( { max: 3 } );
	for ( let i = 0; i < 8; i++ ) {
		page.fire( 'error', errorEvent( 'boom ' + i ) );
	}
	page.runTimers();
	assert.equal( page.sent().length, 3 );
} );

test( 'unhandled promise rejections are reported', () => {
	const page = load();
	const reason = new RangeError( 'Quantity out of range' );
	page.fire( 'unhandledrejection', { reason } );
	page.runTimers();
	assert.equal( page.sent()[ 0 ].type, 'RangeError' );
} );

test( 'rejections with a plain value are reported as text', () => {
	const page = load();
	page.fire( 'unhandledrejection', { reason: 'timeout' } );
	page.runTimers();
	assert.equal( page.sent()[ 0 ].message, 'timeout' );
	assert.equal( page.sent()[ 0 ].type, 'UnhandledRejection' );
} );

test( 'failed image and script loads are not reported as errors', () => {
	const page = load();
	page.fire( 'error', { target: { tagName: 'IMG' }, message: undefined } );
	page.runTimers();
	assert.equal( page.beacons.length, 0 );
} );

test( 'nothing is sent when consent is required and not given', () => {
	const page = load( { consent: true }, { wp_has_consent: () => false } );
	page.fire( 'error', errorEvent( 'boom' ) );
	page.runTimers();
	assert.equal( page.beacons.length, 0 );
} );

test( 'reports are sent when consent is required and given', () => {
	const page = load( { consent: true }, { wp_has_consent: ( c ) => 'statistics' === c } );
	page.fire( 'error', errorEvent( 'boom' ) );
	page.runTimers();
	assert.equal( page.beacons.length, 1 );
} );

test( 'without a consent plugin, required consent counts as not given', () => {
	const page = load( { consent: true } );
	page.fire( 'error', errorEvent( 'boom' ) );
	page.runTimers();
	assert.equal( page.beacons.length, 0 );
} );

test( 'pages outside the sample send nothing', () => {
	const page = load( { sample: 0.25 } );
	page.fire( 'error', errorEvent( 'boom' ) );
	page.runTimers();
	assert.equal( page.beacons.length, 0 );
} );

test( 'queued reports are sent when the page is hidden', () => {
	const page = load();
	page.fire( 'error', errorEvent( 'boom' ) );
	page.window.document.visibilityState = 'hidden';
	page.fire( 'visibilitychange', {} );
	assert.equal( page.beacons.length, 1 );
} );

test( 'an error without a stack gets one built from file, line and column', () => {
	const page = load();
	page.fire( 'error', { error: null, message: 'Uncaught SyntaxError', filename: 'https://shop.example/a.js', lineno: 3, colno: 9, target: null } );
	page.runTimers();
	assert.match( page.sent()[ 0 ].stack, /a\.js:3:9/ );
} );

test( 'falls back to fetch with keepalive when sendBeacon is unavailable', () => {
	const calls = [];
	const page = load( {}, { navigator: {}, fetch: ( url, options ) => calls.push( options ) } );
	page.fire( 'error', errorEvent( 'boom' ) );
	page.runTimers();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].keepalive, true );
	assert.equal( calls[ 0 ].credentials, 'omit' );
} );
