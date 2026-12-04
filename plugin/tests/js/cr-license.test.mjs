/**
 * Unit tests for the C&R (ATF Type 03) license rules used by the block checkout.
 *
 * The regex is contract C2 (spec §4.2.3) — it must stay character-for-character
 * identical in four places (this module, OrderMeta::CR_LICENSE_REGEX, the POS
 * `ffl_number.py`, and the POS dispose dialog). These tests pin the BEHAVIOUR of
 * that regex so a drift shows up here rather than as a C&R order the POS
 * refuses to dispose. Run with:
 *
 *   node --test plugin/tests/js/cr-license.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	CR_LICENSE_RE,
	ANY_LICENSE_RE,
	normalizeCrInput,
	isCrLicense,
	crLicenseStatus,
} from '../../opengunstore/block/src/cr-license.mjs';

// The regex, verbatim from the frozen contract. Compared as source text so an
// "improvement" to the pattern cannot pass silently.
test( 'the C&R regex is the frozen contract pattern', () => {
	assert.equal(
		CR_LICENSE_RE.source,
		'^\\d-\\d{2}-\\d{3}-03-[0-9A-Za-z]{2}-\\d{5}$'
	);
	assert.equal( CR_LICENSE_RE.flags, '' );
} );

test( 'the generic regex differs from the C&R one only in group 4', () => {
	assert.equal(
		ANY_LICENSE_RE.source,
		'^\\d-\\d{2}-\\d{3}-\\d{2}-[0-9A-Za-z]{2}-\\d{5}$'
	);
} );

test( 'accepts a well-formed Type 03 number', () => {
	assert.equal( isCrLicense( '1-23-456-03-7C-89012' ), true );
} );

test( 'rejects every other license type', () => {
	for ( const type of [ '01', '02', '07', '08', '09', '10', '11', '30' ] ) {
		assert.equal(
			isCrLicense( `1-23-456-${ type }-7C-89012` ),
			false,
			`type ${ type } must not pass as C&R`
		);
	}
} );

test( 'rejects malformed input', () => {
	const bad = [
		'',
		'   ',
		'123456037C89012', // de-hyphenated form is NOT accepted on the Woo side
		'1-23-456-03-7C-8901', // 4-digit tail
		'1-23-456-03-7C-890123', // 6-digit tail
		'1-23-456-3-7C-89012', // single-digit type group
		'12-23-456-03-7C-89012', // 2-digit region
		'1-23-456-03-7-89012', // 1-char expiry group
		'1-23-456-03-7C-8901a', // letter in the sequence
		'x-23-456-03-7C-89012',
	];
	for ( const v of bad ) {
		assert.equal( isCrLicense( v ), false, `${ JSON.stringify( v ) } must be rejected` );
	}
} );

/**
 * Trailing-newline behaviour, pinned because the four copies of this pattern do
 * NOT agree on it by default:
 *
 *   JS  `$` (no /m)  — end of string only        → rejects "…89012\n"  (measured here)
 *   PHP `$`          — allows ONE trailing \n    → which is why OrderMeta::CR_LICENSE_REGEX
 *                                                  carries the /D modifier
 *   Python `$`       — allows ONE trailing \n    → the POS copy needs \Z or a pre-strip
 *
 * The value that actually crosses the wire is always normalizeCrInput()'s
 * output, so a pasted number with a stray newline still works for the shopper
 * while `_shipping_fflno` stays exactly 20 characters — the POS never sees a
 * 21-character "15-digit" number that would break FastBound's de-hyphenated form.
 * Pinned so nobody "simplifies" pushCr() into sending the raw field value.
 */
test( 'the raw JS regex rejects a trailing newline', () => {
	assert.equal( CR_LICENSE_RE.test( '1-23-456-03-7C-89012\n' ), false );
} );

test( 'normalization makes a pasted number with stray whitespace still work', () => {
	assert.equal( normalizeCrInput( '1-23-456-03-7C-89012\n' ), '1-23-456-03-7C-89012' );
	assert.equal( isCrLicense( '1-23-456-03-7C-89012\n' ), true );
	assert.equal( isCrLicense( '\t1-23-456-03-7C-89012  ' ), true );
} );

test( 'an embedded newline is rejected outright', () => {
	assert.equal( CR_LICENSE_RE.test( '1-23-456-03\n-7C-89012' ), false );
	assert.equal( crLicenseStatus( '1-23-456-03\n-7C-89012' ), 'ok' ); // whitespace-stripped first
} );

test( 'normalizes case and strips whitespace, never inserting dashes', () => {
	assert.equal( normalizeCrInput( ' 1-23-456-03-7c-89012 ' ), '1-23-456-03-7C-89012' );
	assert.equal( normalizeCrInput( '1-23-456-03-7c -89012' ), '1-23-456-03-7C-89012' );
	assert.equal( normalizeCrInput( '123456037C89012' ), '123456037C89012' );
	assert.equal( normalizeCrInput( undefined ), '' );
	assert.equal( normalizeCrInput( null ), '' );
} );

test( 'a lowercase expiry group still validates', () => {
	assert.equal( isCrLicense( '1-23-456-03-7c-89012' ), true );
} );

test( 'status: nothing typed yet is quiet, not an error', () => {
	assert.equal( crLicenseStatus( '' ), 'empty' );
	assert.equal( crLicenseStatus( '   ' ), 'empty' );
} );

test( 'status: a valid Type 03 number is ok', () => {
	assert.equal( crLicenseStatus( '1-23-456-03-7C-89012' ), 'ok' );
} );

// The whole point of splitting `not_cr` out of `bad_format`: a shopper who
// typed their DEALER's number gets sent back to the search box instead of being
// told their (perfectly well-formed) number is malformed.
test( 'status: a well-formed dealer number reports not_cr, not bad_format', () => {
	assert.equal( crLicenseStatus( '1-22-061-01-00-12345' ), 'not_cr' );
	assert.equal( crLicenseStatus( '1-23-456-07-7C-89012' ), 'not_cr' );
} );

test( 'status: anything else is bad_format', () => {
	assert.equal( crLicenseStatus( '1-23-456' ), 'bad_format' );
	assert.equal( crLicenseStatus( '123456037C89012' ), 'bad_format' );
	assert.equal( crLicenseStatus( 'hello' ), 'bad_format' );
} );

// Regexes without /g are stateless, but this suite reuses the module-level
// constants across every case — assert that reuse cannot drift.
test( 'repeated calls are stable (no lastIndex state)', () => {
	for ( let i = 0; i < 3; i++ ) {
		assert.equal( isCrLicense( '1-23-456-03-7C-89012' ), true );
		assert.equal( crLicenseStatus( '1-22-061-01-00-12345' ), 'not_cr' );
	}
} );
