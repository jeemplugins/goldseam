/**
 * Goldseam browser error capture.
 *
 * Printed inline at the top of <head> so it is listening before other scripts run. Sends only
 * the error type, message, stack and page URL; the server parses everything else and drops
 * query-string values. No cookies are set and nothing is stored in the browser.
 */
( function ( w ) {
	'use strict';

	var cfg = w.goldseamBrowser;
	if ( ! cfg || ! w.addEventListener || w.Math.random() >= cfg.sample ) {
		return;
	}

	var queue = [];
	var seen = {};
	var count = 0;
	var timer = null;

	function allowed() {
		if ( ! cfg.consent ) {
			return true;
		}
		// With no consent plugin there is no way to know, so required consent counts as not given.
		return typeof w.wp_has_consent === 'function' && w.wp_has_consent( 'statistics' );
	}

	function send() {
		timer = null;
		if ( ! queue.length ) {
			return;
		}
		var body = w.JSON.stringify( { reports: queue.splice( 0, 10 ) } );
		var sent = false;
		try {
			sent = !! ( w.navigator.sendBeacon && w.navigator.sendBeacon( cfg.url, new w.Blob( [ body ], { type: 'text/plain' } ) ) );
		} catch ( e ) {}
		if ( ! sent && typeof w.fetch === 'function' ) {
			try {
				w.fetch( cfg.url, { method: 'POST', body: body, keepalive: true, credentials: 'omit', headers: { 'Content-Type': 'text/plain' } } );
			} catch ( e ) {}
		}
	}

	function report( type, message, stack ) {
		message = w.String( message || '' ).slice( 0, 1000 );
		stack = w.String( stack || '' ).slice( 0, 8000 );
		var key = type + '|' + message + '|' + stack.slice( 0, 300 );
		if ( ! message || seen[ key ] || count >= cfg.max || ! allowed() ) {
			return;
		}
		seen[ key ] = 1;
		count++;
		queue.push( { type: type, message: message, stack: stack, page: w.location.href } );
		if ( ! timer ) {
			timer = w.setTimeout( send, cfg.delay );
		}
	}

	w.addEventListener( 'error', function ( e ) {
		// Failed image, script or stylesheet loads also fire "error", on the element.
		if ( e.target && e.target !== w ) {
			return;
		}
		var err = e.error;
		var stack = err && err.stack ? err.stack : ( e.filename ? '    at ' + e.filename + ':' + e.lineno + ':' + e.colno : '' );
		report( err && err.name ? err.name : 'Error', err && err.message ? err.message : e.message, stack );
	}, true );

	w.addEventListener( 'unhandledrejection', function ( e ) {
		var r = e.reason;
		var isError = r && typeof r === 'object' && r.message !== undefined;
		report( isError && r.name ? r.name : 'UnhandledRejection', isError ? r.message : w.String( r ), isError ? r.stack : '' );
	} );

	w.document.addEventListener( 'visibilitychange', function () {
		if ( w.document.visibilityState === 'hidden' ) {
			send();
		}
	} );
}( window ) );
