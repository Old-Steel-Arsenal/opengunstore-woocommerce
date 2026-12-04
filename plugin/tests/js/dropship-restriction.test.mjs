/**
 * Unit tests for the RSR ship-restriction renderer (spec §33).
 *
 * This renderer is deliberately stupid: every word it shows is authored by
 * ConsoleData on the PHP side and relayed. What CAN go wrong here is what these
 * tests cover — dropping rows it should show, colouring rows from the wrong
 * field, merging the county third state into the confirmed hits, and escaping.
 *
 * The contract's sharpest edge and the reason this file exists:
 *
 *   `blocked_dropship = false` does NOT mean there is nothing to render.
 *
 * RSR's eight codes split into two families. Y/F/A/L stop the drop-ship; H/O/S/R
 * do not — the item ships normally but the receiver needs a permit. A renderer
 * that asks "is it blocked?" before deciding whether to draw the notices hides
 * them on exactly the lines that ship.
 *
 * The SHIPPED files are evaluated here, not a re-implementation: a copy in the
 * test would pass while the real asset stayed broken.
 *
 * Run with:  node --test plugin/tests/js/dropship-restriction.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname( fileURLToPath( import.meta.url ) );
const assets = join( here, '../../opengunstore/admin/assets' );

const window = {};
for ( const file of [ 'dropship-shared.js', 'dropship-restriction.js' ] ) {
	new Function( 'window', readFileSync( join( assets, file ), 'utf8' ) )( window );
}
const restrictionHtml = window.fflDs.restrictionHtml;

// ---------------------------------------------------------------- fixtures

/** How many times a needle appears — "is it present" is too weak for the
 *  county rows, where the failure mode is appearing in BOTH lists. */
function occurrences( haystack, needle ) {
	return haystack.split( needle ).length - 1;
}

function row( over = {} ) {
	return Object.assign(
		{
			level: 'state',
			level_label: 'State',
			code: 'S',
			text: 'Shipping this item to CA requires an assault-weapon permit.',
			place: 'CA',
			blocks: false,
			documented: true,
			uncertain: false,
			tone: 'permit',
			tone_label: 'Permit required',
		},
		over
	);
}

function panel( over = {} ) {
	return Object.assign(
		{
			checked_blocked: 'no',
			unverified: false,
			unverified_text: '',
			headline: '',
			destination: 'Los Angeles, CA',
			notices: [ row() ],
			unconfirmed: [],
			county_uncertain: false,
			unknown_codes: [],
			has_notices: true,
		},
		over
	);
}

function line( over = {} ) {
	return Object.assign(
		{
			ship_restriction: panel(),
			auto_dropship: 'yes',
			auto_dropship_notice: { bar_text: '' },
		},
		over
	);
}

// ------------------------------------------------------ the permit/block split

test( 'a permit-only line renders its notice although nothing is blocked', () => {
	const html = restrictionHtml( line(), 0 );
	assert.equal( line().ship_restriction.checked_blocked, 'no' );
	assert.ok(
		html.includes( 'requires an assault-weapon permit' ),
		'the permit sentence must survive a false blocked_dropship'
	);
} );

test( 'a permit row is toned permit, not blocked', () => {
	const html = restrictionHtml( line(), 0 );
	assert.ok( html.includes( 'is-permit' ) );
	assert.ok( ! html.includes( 'is-blocked' ) );
} );

test( 'each row takes its tone from its OWN row, not the line verdict', () => {
	// A line stopped by an F can carry an H beside it. Colouring both red would
	// tell the operator the hi-capacity permit is why RSR refuses.
	const html = restrictionHtml(
		line( {
			ship_restriction: panel( {
				checked_blocked: 'yes',
				notices: [
					row( { code: 'F', tone: 'blocked', tone_label: "Won't drop-ship", blocks: true, text: 'RSR will not drop-ship this item to CA.' } ),
					row( { code: 'H', tone: 'permit', tone_label: 'Permit required', blocks: false, text: 'Shipping this item to CA requires a high-capacity permit.' } ),
				],
			} ),
		} ),
		0
	);
	assert.ok( html.includes( 'is-blocked' ), 'the F row' );
	assert.ok( html.includes( 'is-permit' ), 'the H row must keep its own tone' );
} );

test( 'the POS sentence is relayed, never re-worded', () => {
	const sentence = 'Shipping this item to NY requires a short-barrel permit.';
	const html = restrictionHtml(
		line( { ship_restriction: panel( { notices: [ row( { code: 'R', text: sentence } ) ] } ) } ),
		0
	);
	assert.ok( html.includes( sentence ) );
} );

test( 'a row the POS sent without a sentence gets no invented one', () => {
	const html = restrictionHtml(
		line( { ship_restriction: panel( { notices: [ row( { text: '' } ) ] } ) } ),
		0
	);
	assert.ok( html.includes( 'Permit required' ), 'the badge still shows' );
	assert.ok( html.includes( 'CA' ), 'and the place' );
	assert.ok( ! /restricted\.|not allowed|cannot ship/i.test( html ), 'but no substitute sentence' );
} );

// ------------------------------------------------------- the county third state

test( 'unconfirmed county rows render apart from the confirmed ones', () => {
	const html = restrictionHtml(
		line( {
			ship_restriction: panel( {
				notices: [],
				county_uncertain: true,
				unconfirmed: [
					row( {
						level: 'county',
						level_label: 'County',
						tone: 'uncertain',
						tone_label: 'Not confirmed',
						place: 'COOK, IL',
						text: 'IL has county-level restrictions on this item; the destination county was not confirmed.',
					} ),
				],
			} ),
		} ),
		0
	);
	assert.ok( html.includes( 'is-uncertain' ), 'its own tone' );
	assert.ok( html.includes( 'ffl-ds-restrict__list--unconfirmed' ), 'its own block' );
	assert.ok( html.includes( 'the destination county was not confirmed' ) );

	// ...and NOWHERE else. Rendering it in the confirmed list too — which an
	// `notices.concat(unconfirmed)` would do — asserts a match we cannot prove,
	// while still satisfying every check above. Count, don't just look.
	assert.equal(
		occurrences( html, 'the destination county was not confirmed' ),
		1,
		'the county row must appear once, in the unconfirmed block only'
	);
	assert.equal( occurrences( html, '<ul' ), 1, 'no confirmed list exists to put it in' );
} );

test( 'a confirmed hit and an unconfirmed county row stay in separate lists', () => {
	const html = restrictionHtml(
		line( {
			ship_restriction: panel( {
				checked_blocked: 'yes',
				county_uncertain: true,
				notices: [ row( { code: 'F', tone: 'blocked', tone_label: "Won't drop-ship", blocks: true, text: 'RSR will not drop-ship this item to IL.' } ) ],
				unconfirmed: [ row( { level: 'county', level_label: 'County', tone: 'uncertain', tone_label: 'Not confirmed', text: 'County not confirmed for IL.' } ) ],
			} ),
		} ),
		0
	);
	assert.equal( occurrences( html, '<ul' ), 2, 'two lists' );
	assert.equal( occurrences( html, 'County not confirmed for IL.' ), 1 );
	assert.equal( occurrences( html, 'RSR will not drop-ship this item to IL.' ), 1 );

	// The confirmed list comes first and must not contain the uncertain row.
	const confirmed = html.slice( html.indexOf( '<ul' ), html.indexOf( 'ffl-ds-restrict__list--unconfirmed' ) );
	assert.ok( ! confirmed.includes( 'County not confirmed' ) );
	assert.ok( ! confirmed.includes( 'is-uncertain' ) );
} );

// ------------------------------------------------------------- the null state

test( 'a check that did not run says so and is not drawn as clear', () => {
	const html = restrictionHtml(
		line( {
			ship_restriction: panel( {
				checked_blocked: 'unknown',
				unverified: true,
				unverified_text: "RSR's shipping restrictions could not be checked for this destination.",
				notices: [],
				has_notices: false,
			} ),
		} ),
		0
	);
	assert.ok( html.includes( 'could not be checked' ) );
	assert.ok( html.includes( 'is-unverified' ) );
} );

test( 'a clean, completed check renders nothing at all', () => {
	const html = restrictionHtml(
		line( { ship_restriction: panel( { notices: [], has_notices: false } ) } ),
		0
	);
	assert.equal( html, '' );
} );

// ------------------------------------------------- a refused line, no rows

test( 'a refused line with no restriction rows renders nothing', () => {
	// Its reason shows beside the disabled Create button once picked — a panel
	// saying only "would refuse it" is noise on the order screen.
	const html = restrictionHtml(
		line( {
			auto_dropship: 'no',
			auto_dropship_notice: { bar_text: 'RSR will not drop-ship one of the selected lines to this destination.' },
			ship_restriction: panel( { notices: [], has_notices: false } ),
		} )
	);
	assert.equal( html, '' );
} );

test( 'a refused line with rows shows the rows and no button', () => {
	const html = restrictionHtml(
		line( { auto_dropship: 'no', ship_restriction: panel( { checked_blocked: 'yes' } ) } )
	);
	assert.ok( html.includes( 'ffl-ds-restrict__row' ) );
	assert.ok( ! html.includes( '<button' ) );
} );

// ------------------------------------------------------------------ escaping

test( 'a sentence carrying markup characters is escaped', () => {
	const html = restrictionHtml(
		line( {
			ship_restriction: panel( {
				notices: [ row( { text: '<img src=x onerror=alert(1)>' } ) ],
			} ),
		} ),
		0
	);
	assert.ok( ! html.includes( '<img' ), 'must not reach the DOM as a tag' );
	assert.ok( html.includes( '&lt;img' ) );
} );

test( 'a value landing in an attribute cannot close it', () => {
	// Firearm data carries `22"` routinely, with no attacker involved.
	const html = restrictionHtml(
		line( { ship_restriction: panel( { notices: [ row( { tone: 'permit" onmouseover="x' } ) ] } ) } ),
		0
	);
	assert.ok( ! html.includes( 'onmouseover="x"' ), 'the attribute must not break out' );
	assert.ok( html.includes( '&quot;' ) );
} );

// ------------------------------------------------- the Create-button gate

const blocker = () => window.fflDs.autoDropshipBlocker;

test( 'a selected line the POS refuses to auto drop-ship blocks Create', () => {
	const lines = [ line( {
		auto_dropship: 'no',
		auto_dropship_notice: { bar_text: 'RSR will not drop-ship this item to Chicago Heights, IL.' },
	} ) ];
	const found = blocker()( { '0:0': { lineIdx: 0 } }, lines );
	assert.ok( found );
	assert.equal( found.text, 'RSR will not drop-ship this item to Chicago Heights, IL.' );
} );

/**
 * THE edge. A permit-only line has a non-empty `matches` AND ships perfectly
 * well — `auto_dropship` is 'yes'. Gating on "has restrictions" instead of on
 * `auto_dropship` would freeze the direct lane for every hi-cap magazine going
 * to Colorado. The gate follows one field and only one field.
 */
test( 'a permit-only line does NOT block Create although it has restrictions', () => {
	const lines = [ line( { auto_dropship: 'yes' } ) ];   // panel() has a live notice
	assert.ok( lines[ 0 ].ship_restriction.notices.length > 0, 'fixture really has restrictions' );
	assert.equal( blocker()( { '0:0': { lineIdx: 0 } }, lines ), null );
} );

test( 'an unknown auto_dropship does not block Create', () => {
	// A POS predating the field must not freeze the direct lane.
	const lines = [ line( { auto_dropship: 'unknown' } ) ];
	assert.equal( blocker()( { '0:0': { lineIdx: 0 } }, lines ), null );
} );

test( 'an UNSELECTED refused line does not block Create', () => {
	const lines = [
		line( { auto_dropship: 'yes' } ),
		line( { auto_dropship: 'no', auto_dropship_notice: { bar_text: 'nope' } } ),
	];
	assert.equal( blocker()( { '0:0': { lineIdx: 0 } }, lines ), null, 'only selected lines gate the button' );
	assert.ok( blocker()( { '1:0': { lineIdx: 1 } }, lines ), 'selecting it does gate' );
} );

test( 'an empty selection blocks nothing', () => {
	assert.equal( blocker()( {}, [ line( { auto_dropship: 'no' } ) ] ), null );
} );

test( 'a selection pointing at a missing line does not crash', () => {
	assert.equal( blocker()( { '9:0': { lineIdx: 9 } }, [] ), null );
} );

// --------------------------------------------------------------- robustness

test( 'a line with no restriction structure renders nothing, not a crash', () => {
	assert.equal( restrictionHtml( {}, 0 ), '' );
	assert.equal( restrictionHtml( { ship_restriction: null }, 0 ), '' );
} );

test( 'undocumented codes are surfaced, not swallowed', () => {
	const html = restrictionHtml(
		line( {
			ship_restriction: panel( {
				checked_blocked: 'yes',
				unknown_codes: [ 'Z' ],
				notices: [
					row( {
						code: 'Z',
						documented: false,
						tone: 'unknown',
						tone_label: 'Undocumented RSR code',
						text: 'RSR reports an undocumented restriction code (Z) for CA.',
					} ),
				],
			} ),
		} ),
		0
	);
	assert.ok( html.includes( 'Undocumented RSR code' ) );
	assert.ok( html.includes( 'is-unknown' ) );
} );

// ------------------------------------------------------ heading + re-check

test( 'the heading names the house the server resolved, or "Distributor"', () => {
	const base = { has_notices: true, notices: [ row() ], unconfirmed: [], unverified: false, unverified_text: '', headline: '', destination: 'CA' };
	assert.ok( restrictionHtml( { ship_restriction: Object.assign( { distributor: 'Sports South' }, base ) }, 0 )
		.includes( 'Sports South shipping restrictions' ) );
	const generic = restrictionHtml( { ship_restriction: Object.assign( { distributor: '' }, base ) }, 0 );
	assert.ok( generic.includes( 'Distributor shipping restrictions' ) );
	assert.ok( ! generic.includes( 'RSR' ) );
} );

test( 'recheckShortfall: only a row that says available clears a sku', () => {
	const short = window.fflDs.recheckShortfall;
	const sel = [ { sku: 'A', qty: 1 }, { sku: 'B', qty: 2 }, { sku: 'C', qty: 1 } ];
	assert.deepEqual( short( sel, [
		{ sku: 'A', qty: 5, available: true },
		{ sku: 'B', qty: 1, available: false },   // out of stock is a refusal, not a 200
		// C missing: silence is not stock
	] ), [ 'B', 'C' ] );
	assert.deepEqual( short( sel, [ { sku: 'A', available: true }, { sku: 'B', available: true }, { sku: 'C', available: true } ] ), [] );
	assert.deepEqual( short( sel, null ), [ 'A', 'B', 'C' ] );
	assert.deepEqual( short( [ { sku: '' } ], [] ), [], 'a selection with no sku is not a shortfall' );
} );

test( 'groupByDistributor: one list per house, first-seen order, blanks together', () => {
	const g = window.fflDs.groupByDistributor( [
		{ sku: 'A', distributor: 'RSR' }, { sku: 'B', distributor: 'SS' }, { sku: 'C', distributor: 'RSR' }, { sku: 'D' },
	] );
	assert.deepEqual( g.map( ( x ) => x.map( ( s ) => s.sku ) ), [ [ 'A', 'C' ], [ 'B' ], [ 'D' ] ] );
	assert.deepEqual( window.fflDs.groupByDistributor( [] ), [] );
	assert.deepEqual( window.fflDs.groupByDistributor( null ), [] );
} );
