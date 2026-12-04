/**
 * Order metabox — what "Send to the distributor" reports (gunstore-pos #593).
 *
 * The POS answers `{created, skipped_existing, held}`. `held` counts groups it
 * could not build: it put the order on hold and emailed the admins. The metabox
 * used to read only the first two, so a partial success read as a full one.
 *
 * The SHIPPED metabox script is evaluated with no metabox on the page, so it only
 * defines the summary.
 *
 * Run with:  node --test plugin/tests/js/dropship-order-summary.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname( fileURLToPath( import.meta.url ) );
const assets = join( here, '../../opengunstore/admin/assets' );
const window = {};
const document = { querySelector: () => null };
for ( const file of [ 'dropship-shared.js', 'dropship-console.js' ] ) {
	new Function( 'window', 'document', readFileSync( join( assets, file ), 'utf8' ) )( window, document );
}
const summary = window.fflDs.orderBuildSummary;

test( 'a held group is an error, even when other orders were created', () => {
	const s = summary( { created: [ 'DO-1' ], skipped_existing: 0, held: 1 } );
	assert.equal( s.kind, 'error' );
	assert.match( s.text, /Created 1 draft/ );
	// r1#8: the drafts that were built still need confirming below.
	assert.match( s.text, /confirm each below to send it/ );
	assert.match( s.text, /1 distributor order\(s\) could not be built/ );
	assert.match( s.text, /NOT ordered/ );
} );

test( 'everything held: nothing reads as done', () => {
	const s = summary( { created: [], skipped_existing: 0, held: 2 } );
	assert.equal( s.kind, 'error' );
	assert.doesNotMatch( s.text, /Created/ );
} );

test( 'held with an existing order still says both', () => {
	const s = summary( { created: [], skipped_existing: 1, held: 1 } );
	assert.equal( s.kind, 'error' );
	assert.match( s.text, /1 already existed/ );
} );

test( 'the unchanged cases read as before', () => {
	assert.deepEqual( summary( { created: [ 'DO-1', 'DO-2' ], skipped_existing: 0, held: 0 } ),
		{ kind: 'success', text: 'Created 2 draft distributor order(s) — confirm each below to send it.' } );
	assert.deepEqual( summary( { created: [ 'DO-1' ], skipped_existing: 1 } ),
		{ kind: 'success', text: 'Created 1 draft distributor order(s) — confirm each below to send it. 1 already existed.' } );
	assert.deepEqual( summary( { created: [], skipped_existing: 2 } ),
		{ kind: 'warning', text: 'Already on order — nothing new was created.' } );
	assert.deepEqual( summary( {} ), { kind: 'warning', text: 'Nothing was created.' } );
} );
