/**
 * "Ask about this gun" form verdict (public/assets/js/ask-gun.js).
 *
 * The server answers with wp_send_json: {success, data}. The form must call it a
 * success ONLY when the server said so, and must show the server's own words for
 * a refusal (a field error, or a message) rather than a blanket "failed".
 *
 * Run with:  node --test plugin/tests/js/ask-gun.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

// Browser asset: evaluate the SHIPPED file against a stand-in window (no
// document, so it only publishes verdict()).
const here = dirname( fileURLToPath( import.meta.url ) );
const source = readFileSync( join( here, '../../opengunstore/public/assets/js/ask-gun.js' ), 'utf8' );
const window = {};
new Function( 'window', source )( window );
const { verdict } = window.osaAskGun;

const THANKS = 'Thanks. We will get back to you by email.';

test( 'success only on 2xx AND success:true; the server message wins, the default is the thanks line', () => {
	assert.deepEqual( verdict( 200, { success: true, data: { message: 'Thanks!' } } ), { ok: true, message: 'Thanks!' } );
	assert.deepEqual( verdict( 200, { success: true, data: {} } ), { ok: true, message: THANKS } );
	assert.deepEqual( verdict( 200, { success: true } ), { ok: true, message: THANKS } );
} );

test( 'a refusal shows the server message', () => {
	const v = verdict( 429, { success: false, data: { message: 'Too many questions from your connection.' } } );
	assert.equal( v.ok, false );
	assert.equal( v.message, 'Too many questions from your connection.' );
} );

test( 'a field error shows the first field message', () => {
	const v = verdict( 422, { success: false, data: { errors: { email: 'Please enter a valid email address.', message: 'Please enter your question.' } } } );
	assert.equal( v.ok, false );
	assert.equal( v.message, 'Please enter a valid email address.' );
} );

test( 'network error / non-JSON body is a failure, never a success', () => {
	assert.equal( verdict( 0, null ).ok, false );
	assert.equal( verdict( 200, null ).ok, false, 'a 200 whose body did not parse' );
	assert.equal( verdict( 502, null ).ok, false );
	assert.match( verdict( 0, null ).message, /could not send/ );
	assert.match( verdict( 422, { success: false, data: { errors: {} } } ).message, /could not send/, 'empty errors fall back' );
	assert.match( verdict( 400, { success: false, data: { errors: { x: 7 } } } ).message, /could not send/, 'non-string error text falls back' );
} );

test( 'a 2xx without success:true, or success:true on an error status, is a failure', () => {
	assert.equal( verdict( 200, { success: false, data: { message: 'x' } } ).ok, false );
	assert.equal( verdict( 200, { success: 'true' } ).ok, false );
	assert.equal( verdict( 200, {} ).ok, false );
	assert.equal( verdict( 500, { success: true } ).ok, false );
} );
