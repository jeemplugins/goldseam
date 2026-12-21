/**
 * Tests for assets/admin.js, run with: node --test tests/js/admin.test.js
 */
'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const vm = require( 'node:vm' );

const source = fs.readFileSync( path.join( __dirname, '../../assets/admin.js' ), 'utf8' );
const window = { wp: { apiFetch: () => {}, i18n: {} } };
const document = { getElementById: () => null };
vm.runInNewContext( source.replace( 'if ( ! root ) {', 'window.csvCell = csvCell; if ( ! root ) {' ), { window, document } );

test( 'CSV cells protect leading line feeds and other formula prefixes', () => {
	for ( const prefix of [ '=', '+', '-', '@', '\t', '\r', '\n' ] ) {
		assert.equal( window.csvCell( prefix + '1+1' ), '"\'' + prefix + '1+1"' );
	}
	assert.equal( window.csvCell( 'ordinary "text"' ), '"ordinary ""text"""' );
	assert.equal( window.csvCell( null ), '""' );
} );
