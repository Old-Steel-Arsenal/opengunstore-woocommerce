/**
 * The helpers both admin scripts share (dropship-shared.js): money() and the
 * admin-ajax post(). One copy, so the metabox and the Drop-ship Center cannot
 * drift apart again (PR #44 r2#14).
 *
 * Run with:  node --test plugin/tests/js/shared-transport.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname( fileURLToPath( import.meta.url ) );
const window = {};
new Function( 'window', readFileSync( join( here, '../../opengunstore/admin/assets/dropship-shared.js' ), 'utf8' ) )( window );
const { money, post } = window.fflDs;

function answer( status, text ) {
	globalThis.fetch = async ( url, init ) => {
		answer.last = { url, init };
		return { status, json: async () => JSON.parse( text ) };
	};
}

test( 'money: blank is a dash, anything else two decimals', () => {
	assert.equal( money( null ), '—' );
	assert.equal( money( '' ), '—' );
	assert.equal( money( 12.5 ), '$12.50' );
	assert.equal( money( '0' ), '$0.00' );
} );

test( 'post: fields go as form fields, the payload as JSON, and data comes back', async () => {
	answer( 200, '{"success":true,"data":{"ok":1}}' );
	assert.deepEqual( await post( '/ajax', { action: 'a', nonce: 'n', verb: 'v', order_id: 7, payload: { x: {} } } ), { ok: 1 } );
	const body = new URLSearchParams( answer.last.init.body );
	assert.equal( body.get( 'order_id' ), '7' );
	assert.equal( body.get( 'payload' ), '{"x":{}}' );
} );

test( 'post: a refusal rejects with the proxy fields (the metabox reads legs)', async () => {
	answer( 502, '{"success":false,"data":{"message":"POS down","code":"unreachable","retryable":true,"legs":[1]}}' );
	await assert.rejects( post( '/ajax', { verb: 'options' } ), ( err ) => {
		assert.ok( err instanceof Error );
		assert.equal( err.message, 'POS down' );
		assert.equal( err.retryable, true );
		assert.deepEqual( err.legs, [ 1 ] );
		return true;
	} );
} );

test( 'post: a body that is not JSON (WordPress "-1" for a stale nonce) is a plain failure', async () => {
	globalThis.fetch = async () => ( { status: 400, json: async () => { throw new SyntaxError( 'Unexpected token' ); } } );
	await assert.rejects( post( '/ajax', { verb: 'x' } ), ( err ) => {
		assert.match( err.message, /did not go through \(HTTP 400\)/ );
		assert.equal( err.retryable, false );
		return true;
	} );
} );
