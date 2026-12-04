/**
 * Unit tests for the shared dropship admin escaper (review B-1).
 *
 * The previous implementation round-tripped through `div.textContent →
 * div.innerHTML`, escaping `&`, `<` and `>` but NOT `"` or `'`. Both admin
 * scripts build markup by string concatenation with ~29 attribute positions of
 * the form `attr="' + esc(x) + '"`, so an unescaped quote closed the attribute
 * early. Two real cases, not hypotheticals:
 *
 *   - a markup rule's `note` is operator-typed and server-persisted and lands in
 *     `value="…"` — a stored XSS executing with manage_woocommerce rights;
 *   - firearm titles carry barrel length as `22"`, which broke row markup with
 *     no attacker involved.
 *
 * Run with:  node --test plugin/tests/js/dropship-esc.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

// The shared file is a browser asset (assigns onto window), so evaluate it
// against a stand-in global and pull the function back out. Testing the SHIPPED
// file matters here — a re-implementation in the test would pass while the real
// one stayed broken.
const here = dirname( fileURLToPath( import.meta.url ) );
const source = readFileSync(
	join( here, '../../opengunstore/admin/assets/dropship-shared.js' ), 'utf8'
);
const window = {};
new Function( 'window', source )( window );
const esc = window.fflDs.esc;

test( 'escapes the two characters that break a quoted attribute', () => {
	assert.equal( esc( '"' ), '&quot;' );
	assert.equal( esc( "'" ), '&#39;' );
} );

test( 'still escapes the markup characters', () => {
	assert.equal( esc( '<b>' ), '&lt;b&gt;' );
	assert.equal( esc( 'a & b' ), 'a &amp; b' );
} );

test( 'ampersands are escaped once, not doubly', () => {
	// Order matters: replacing & after < would turn "&lt;" into "&amp;lt;".
	assert.equal( esc( '&<' ), '&amp;&lt;' );
} );

test( 'a barrel length cannot close an attribute', () => {
	// The everyday case: RSR writes barrel length as 22".
	const title = 'Ruger 10/22 Carbine 18.5"';
	const attr = `aria-label="${ esc( title ) }"`;
	assert.equal( attr.match( /"/g ).length, 2, 'only the two delimiters remain' );
} );

test( 'an event-handler injection through a rule note is defused', () => {
	const note = '" onfocus="alert(1)';
	const attr = `value="${ esc( note ) }"`;

	// The property that matters is that the value cannot ESCAPE its attribute:
	// the only raw quotes left are the two delimiters. The words "onfocus=" may
	// well survive inside the value — as inert text, which is what they now are.
	// (Asserting their absence would be testing the wrong thing, and would fail
	// on a correctly escaped string.)
	assert.equal( attr.match( /"/g ).length, 2, 'only the two delimiters are raw' );
	assert.ok( attr.includes( '&quot;' ), 'the injected quotes survive as entities' );
	assert.equal( attr, 'value="&quot; onfocus=&quot;alert(1)"' );
} );

test( 'null and undefined render as empty, not as words', () => {
	assert.equal( esc( null ), '' );
	assert.equal( esc( undefined ), '' );
} );

test( 'zero survives — it is a value, not an absence', () => {
	assert.equal( esc( 0 ), '0' );
} );
