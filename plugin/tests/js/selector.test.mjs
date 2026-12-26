/**
 * The checkout FFL selector's pure decisions. Run with:
 *
 *   node --test plugin/tests/js/selector.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import {
	classifySearchInput,
	currentMode,
	mixedMessage,
	nameFilterZip,
	normalizeLicense,
	pickupOffered,
	restoredChoice,
	rovingIndex,
	selectionInResults,
	shipHomeOffered,
	showModeSwitch,
	visibleModes,
} from '../../opengunstore/block/src/selector.mjs';

// Same cases as AjaxSearchErrorTest::test_normalize_license — the port must
// agree with the server on every one.
test( 'normalizeLicense: the server-side accept cases', () => {
	for ( const typed of [
		'1-22-061-01-2A-12345',
		'1-22-061-01-2a-12345',
		'122061012A12345',
		' 1 22 061 01 2A 12345 ',
		'1–22–061–01–2A–12345', // en dash
		'1‑22‑061‑01‑2A‑12345', // non-breaking hyphen
		'FFL# 1-22-061-01-2A-12345',
		'FFL 01: 1-22-061-01-2A-12345',
		'1-22-061-01-2A-12345 (exp 2027)',
		'<1-22-061-01-2A-12345>',
	] ) {
		assert.equal( normalizeLicense( typed ), '1-22-061-01-2A-12345', typed );
	}
} );

test( 'normalizeLicense: the server-side reject cases', () => {
	for ( const bad of [
		'1-22-061-01-2A-1234',
		'1-22-061-01-2A-123456',
		'91-22-061-01-2A-12345',
		'1-22-061-0A-2A-12345',
		'FFL#',
		'',
	] ) {
		assert.equal( normalizeLicense( bad ), '', bad );
	}
	assert.equal( normalizeLicense( undefined ), '' );
	assert.equal( normalizeLicense( null ), '' );
} );

test( 'normalizeLicense: upper-cases ASCII only, like strtoupper', () => {
	// "ß".toUpperCase() is "SS" — it must not become license characters.
	assert.equal( normalizeLicense( '1-22-061-01-ß-12345' ), '' );
} );

test( 'classifySearchInput: five digits is a ZIP', () => {
	assert.deepEqual( classifySearchInput( '64131' ), { kind: 'zip', zip: '64131' } );
	assert.deepEqual( classifySearchInput( ' 64131 ' ), { kind: 'zip', zip: '64131' } );
	assert.deepEqual( classifySearchInput( '64131-1234' ), { kind: 'zip', zip: '64131' } );
} );

test( 'classifySearchInput: an FFL number is a license lookup, sent as typed', () => {
	assert.deepEqual( classifySearchInput( ' FFL# 1-22-061-01-2A-12345 ' ), {
		kind: 'license',
		license: 'FFL# 1-22-061-01-2A-12345',
	} );
	assert.deepEqual( classifySearchInput( '122061012a12345' ), {
		kind: 'license',
		license: '122061012a12345',
	} );
	// A collector's own Type 03 number still goes to the server, which names it.
	assert.equal( classifySearchInput( '1-22-061-03-2A-12345' ).kind, 'license' );
} );

test( 'classifySearchInput: anything else is rejected before a request', () => {
	for ( const bad of [ '', '   ', '6413', '641311', '6413a', 'Smith Guns', '1-22-061-01', '64131-12' ] ) {
		assert.deepEqual( classifySearchInput( bad ), { kind: 'invalid' }, bad );
	}
	assert.deepEqual( classifySearchInput( undefined ), { kind: 'invalid' } );
} );

const OPEN = {
	pickupLicense: '1-22-061-01-2A-12345',
	shippingEnabled: true,
	shippingMethodsExist: true,
	localPickupEnabled: true,
	needsShipping: true,
	cartCollectable: true,
};

test( 'pickupOffered: all six conditions open', () => {
	assert.equal( pickupOffered( OPEN ), true );
} );

test( 'pickupOffered: any one closed hides pickup', () => {
	for ( const key of Object.keys( OPEN ) ) {
		const closed = { ...OPEN, [ key ]: key === 'pickupLicense' ? '' : false };
		assert.equal( pickupOffered( closed ), false, key );
	}
} );

test( 'visibleModes: dealer always, pickup and C&R by their gates', () => {
	assert.deepEqual( visibleModes( { offerPickup: false, crEnabled: false } ), [ 'dealer' ] );
	assert.deepEqual( visibleModes( { offerPickup: true, crEnabled: false } ), [ 'dealer', 'pickup' ] );
	assert.deepEqual( visibleModes( { offerPickup: false, crEnabled: true } ), [ 'dealer', 'cr' ] );
	assert.deepEqual( visibleModes( { offerPickup: true, crEnabled: true } ), [ 'dealer', 'pickup', 'cr' ] );
} );

test( 'showModeSwitch: hidden when only one mode is left', () => {
	assert.equal( showModeSwitch( [ 'dealer' ] ), false );
	assert.equal( showModeSwitch( [ 'dealer', 'cr' ] ), true );
	assert.equal( showModeSwitch( undefined ), false );
} );

test( 'currentMode: from the two flags, C&R first', () => {
	assert.equal( currentMode( { inStore: false, isCr: false } ), 'dealer' );
	assert.equal( currentMode( { inStore: true, isCr: false } ), 'pickup' );
	assert.equal( currentMode( { inStore: false, isCr: true } ), 'cr' );
	assert.equal( currentMode( { inStore: true, isCr: true } ), 'cr' );
} );

test( 'mixedMessage: the same branch order as 1.0.0', () => {
	const m = ( s ) => mixedMessage( { isCr: false, inStore: false, toFfl: false, shipHome: false, ...s } );
	assert.equal( m( { isCr: true, inStore: true, toFfl: true, shipHome: true } ), 'cr' );
	assert.equal( m( { inStore: true, toFfl: true, shipHome: true } ), 'pickup' );
	assert.equal( m( { shipHome: true } ), 'split_default' );
	assert.equal( m( { toFfl: true, shipHome: true } ), 'split_home' );
	assert.equal( m( { toFfl: true } ), 'all_ffl' );
} );

test( 'shipHomeOffered: dealer mode and eligible only', () => {
	assert.equal( shipHomeOffered( { isCr: false, inStore: false, eligible: true } ), true );
	assert.equal( shipHomeOffered( { isCr: false, inStore: false, eligible: false } ), false );
	assert.equal( shipHomeOffered( { isCr: true, inStore: false, eligible: true } ), false );
	assert.equal( shipHomeOffered( { isCr: false, inStore: true, eligible: true } ), false );
} );

test( 'selectionInResults', () => {
	const a = { license_number: '1-22-061-01-2A-12345' };
	const b = { license_number: '9-87-654-01-2B-54321' };
	assert.equal( selectionInResults( null, [] ), true );
	assert.equal( selectionInResults( a, [ b, a ] ), true );
	assert.equal( selectionInResults( a, [ b ] ), false );
	assert.equal( selectionInResults( a, [] ), false );
	assert.equal( selectionInResults( a, undefined ), false );
} );

test( 'nameFilterZip: appears after a ZIP search found dealers', () => {
	assert.equal( nameFilterZip( '', { kind: 'zip', zip: '64131', found: 3, filtering: false } ), '64131' );
	assert.equal( nameFilterZip( '', { kind: 'zip', zip: '64131', found: 0, filtering: false } ), '' );
	assert.equal( nameFilterZip( '64131', { kind: 'license', zip: '', found: 1, filtering: false } ), '' );
	// A new ZIP search that finds nothing hides it again.
	assert.equal( nameFilterZip( '64131', { kind: 'zip', zip: '10001', found: 0, filtering: false } ), '' );
} );

test( 'nameFilterZip: stays while filtering, even on no match or error', () => {
	assert.equal( nameFilterZip( '64131', { kind: 'zip', zip: '64131', found: 0, filtering: true } ), '64131' );
	assert.equal( nameFilterZip( '64131', { kind: 'zip', zip: '64131', found: 2, filtering: true } ), '64131' );
} );

test( 'rovingIndex: arrows wrap, Home/End jump, other keys ignored', () => {
	assert.equal( rovingIndex( 0, 'ArrowDown', 3 ), 1 );
	assert.equal( rovingIndex( 2, 'ArrowDown', 3 ), 0 );
	assert.equal( rovingIndex( 0, 'ArrowUp', 3 ), 2 );
	assert.equal( rovingIndex( 1, 'ArrowRight', 3 ), 2 );
	assert.equal( rovingIndex( 1, 'ArrowLeft', 3 ), 0 );
	assert.equal( rovingIndex( 1, 'Home', 3 ), 0 );
	assert.equal( rovingIndex( 0, 'End', 3 ), 2 );
	assert.equal( rovingIndex( 0, 'Enter', 3 ), -1 );
	assert.equal( rovingIndex( 0, 'ArrowDown', 0 ), -1 );
	assert.equal( rovingIndex( -1, 'ArrowDown', 3 ), 1 );
} );

test( 'restoredChoice: a reloaded page shows the choice the server holds', () => {
	const PICKUP = '1-11-111-01-1A-11111';
	const page = { pickupLicense: PICKUP, crEnabled: true, pickingUp: false };
	const dealer = {
		license_number: '1-22-061-01-2A-12345',
		license_name: 'ACME GUNS LLC',
		premise_street: '123 Main St',
	};
	const cr = { license_number: '1-23-456-03-7C-89012', is_cr: true };

	assert.equal( restoredChoice( dealer, page ), 'dealer' );
	assert.equal( restoredChoice( cr, page ), 'cr' );

	// Nothing held, or the Ship/Pickup sync selects pickup itself.
	assert.equal( restoredChoice( null, page ), 'none' );
	assert.equal( restoredChoice( {}, page ), 'none' );
	assert.equal( restoredChoice( dealer, { ...page, pickingUp: true } ), 'none' );
} );

test( 'restoredChoice: a choice the page cannot show is dropped, not kept hidden', () => {
	const PICKUP = '1-11-111-01-1A-11111';
	const page = { pickupLicense: PICKUP, crEnabled: true, pickingUp: false };
	const cr = { license_number: '1-23-456-03-7C-89012', is_cr: true };

	// The store switched the C&R lane off.
	assert.equal( restoredChoice( cr, { ...page, crEnabled: false } ), 'clear' );
	// In-store pickup is held but the checkout is set to ship.
	const pickup = { license_number: PICKUP, premise_street: '' };
	assert.equal( restoredChoice( pickup, page ), 'clear' );
	// The store itself, found and picked in the dealer search, is a dealer.
	assert.equal(
		restoredChoice( { ...pickup, premise_street: '1 Shop Rd' }, page ),
		'dealer'
	);
} );
