/**
 * Email-for-price form verdict (MAP module, bug 3).
 *
 * The old plugin's catch-all turned every failure — network error, 5xx, a PHP
 * warning in front of the JSON — into the success message, so a shopper whose
 * request never went out was told to check their inbox. The shipped verdict()
 * must call it a success ONLY when the server said so.
 *
 * Run with:  node --test plugin/tests/js/map-inquiry.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

// Browser asset: evaluate the SHIPPED file against a stand-in window (no
// document, so it only publishes verdict()).
const here = dirname( fileURLToPath( import.meta.url ) );
const source = readFileSync( join( here, '../../opengunstore/public/assets/js/map-inquiry.js' ), 'utf8' );
const window = {};
new Function( 'window', source )( window );
const { verdict } = window.osaMapInquiry;

test( 'success only on 2xx AND success:true', () => {
	assert.deepEqual( verdict( 200, { success: true, message: 'Check your inbox.' } ), { ok: true, message: 'Check your inbox.' } );
} );

test( 'server-reported failure shows the server message', () => {
	const v = verdict( 500, { code: 'osa_map_mail_failed', message: 'We could not send the email right now.' } );
	assert.equal( v.ok, false );
	assert.equal( v.message, 'We could not send the email right now.' );
	assert.equal( verdict( 429, { message: 'Too many requests.' } ).ok, false );
} );

test( 'network error / non-JSON body is a failure, never a success', () => {
	assert.equal( verdict( 0, null ).ok, false );
	assert.equal( verdict( 200, null ).ok, false, 'a 200 whose body did not parse (PHP notice in front of the JSON)' );
	assert.equal( verdict( 502, null ).ok, false );
	assert.match( verdict( 0, null ).message, /could not send/ );
} );

test( 'a 2xx without success:true is not a success', () => {
	assert.equal( verdict( 200, { success: false, message: 'x' } ).ok, false );
	assert.equal( verdict( 200, { success: 'true' } ).ok, false );
	assert.equal( verdict( 200, {} ).ok, false );
} );

test( 'success:true on an error status is still a failure', () => {
	assert.equal( verdict( 500, { success: true } ).ok, false );
} );
