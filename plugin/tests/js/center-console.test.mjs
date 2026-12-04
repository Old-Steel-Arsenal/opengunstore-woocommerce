/**
 * Drop-ship Center (center-console.js) — the payload builders.
 *
 * The page's one real decision is WHAT it sends on a save. gunstore-pos #595: a
 * screen that posts back every value it showed makes the POS read a stale echo
 * as an edit — open the page, someone changes the global default, save anything,
 * and every distributor that echoed the old default is pinned to it. So a save
 * carries only what the operator changed, and the override switch only when it
 * was flipped.
 *
 * The SHIPPED file is evaluated (with no page on it, so it only defines its
 * helpers): a re-implementation here would pass while the asset stayed wrong.
 *
 * Run with:  node --test plugin/tests/js/center-console.test.mjs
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
for ( const file of [ 'dropship-shared.js', 'center-console.js' ] ) {
	new Function( 'window', 'document', readFileSync( join( assets, file ), 'utf8' ) )( window, document );
}
const C = window.fflDs.center;

// -------------------------------------------------------------- fixtures

function savedPricing() {
	return {
		defaults: { default_markup_pct: 20, default_rounding: '.99', safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1 },
		default_min_profit: 10,
		houses: [
			{ name: 'RSR', distributor_name: 'RSR Group', override_dropship_defaults: 0, default_markup_pct: 20, default_rounding: '.99' },
			{ name: 'SS', distributor_name: 'Sports South', override_dropship_defaults: 1, default_markup_pct: 25, default_rounding: 'whole' },
		],
		rules: [ { distributor: null, brand: 'Glock', dept_pattern: null, product_class: null, cost_min: 0, cost_max: 0, markup_pct: 12, markup_flat: 0, min_profit: 0, rounding: '.99', note: null, match_count: 40 } ],
		brand_map_modes: [ { brand: 'Glock', map_mode: 'MAP is minimum price' } ],
	};
}

/** The form exactly as the page first shows it: strings from inputs, 0 shown blank. */
function untouchedForm() {
	return {
		defaults: { default_markup_pct: '20', default_rounding: '.99' },
		default_min_profit: '10',
		houses: {
			RSR: { override_dropship_defaults: 0, default_markup_pct: '20', default_rounding: '.99' },
			SS: { override_dropship_defaults: 1, default_markup_pct: '25', default_rounding: 'whole' },
		},
		rules: [ { distributor: '', brand: 'Glock', dept_pattern: '', product_class: '', cost_min: '', cost_max: '', markup_pct: '12', markup_flat: '', min_profit: '', rounding: '.99', note: '', match_count: 40 } ],
		brand_map_modes: [ { brand: 'Glock', map_mode: 'MAP is minimum price' } ],
	};
}

// ------------------------------------------------------------------ pricing

test( 'an untouched pricing screen saves nothing', () => {
	assert.deepEqual( C.pricingPayload( savedPricing(), untouchedForm() ), {} );
} );

test( 'a changed global default is the only thing sent — no house echoes it (#595)', () => {
	const form = untouchedForm();
	form.defaults.default_markup_pct = '22';
	assert.deepEqual( C.pricingPayload( savedPricing(), form ), { defaults: { default_markup_pct: 22 } } );
} );

test( 'a house edit carries only the edited field, not the override switch it already had', () => {
	const form = untouchedForm();
	form.houses.SS.default_markup_pct = '30';
	assert.deepEqual( C.pricingPayload( savedPricing(), form ), { houses: [ { name: 'SS', default_markup_pct: 30 } ] } );
} );

test( 'turning a house back onto the defaults sends only the switch', () => {
	const form = untouchedForm();
	form.houses.SS.override_dropship_defaults = 0;
	form.houses.SS.default_markup_pct = '999'; // left in the hidden inputs: never sent
	assert.deepEqual( C.pricingPayload( savedPricing(), form ), { houses: [ { name: 'SS', override_dropship_defaults: 0 } ] } );
} );

test( 'giving a house its own values sends the switch and what differs from the defaults', () => {
	const form = untouchedForm();
	form.houses.RSR = { override_dropship_defaults: 1, default_markup_pct: '18', default_rounding: '.99' };
	assert.deepEqual( C.pricingPayload( savedPricing(), form ), {
		houses: [ { name: 'RSR', override_dropship_defaults: 1, default_markup_pct: 18 } ],
	} );
} );

test( 'a house on the defaults cannot slip in a value without the switch', () => {
	const form = untouchedForm();
	form.houses.RSR.default_markup_pct = '99';
	assert.deepEqual( C.pricingPayload( savedPricing(), form ), {} );
} );

test( 'a rule table edit replaces the table with its row count; 0 and blank are the same bound', () => {
	const form = untouchedForm();
	form.rules[ 0 ].markup_pct = '15';
	const out = C.pricingPayload( savedPricing(), form );
	assert.equal( out.expected_rule_count, 1 );
	assert.deepEqual( out.rules, [ { distributor: null, brand: 'Glock', dept_pattern: null, product_class: null, note: null,
		cost_min: null, cost_max: null, markup_pct: 15, markup_flat: null, min_profit: null, rounding: '.99' } ] );
	assert.equal( out.brand_map_modes, undefined, 'the MAP table did not change' );
} );

test( 'removing the last rule is a real save of an empty table', () => {
	const form = untouchedForm();
	form.rules = [];
	assert.deepEqual( C.pricingPayload( savedPricing(), form ), { rules: [], expected_rule_count: 0 } );
} );

test( 'the pricing save never sends the MAP mode table (MAP Pricing → Rules owns it)', () => {
	const form = untouchedForm();
	form.brand_map_modes = [ { brand: 'Ruger', map_mode: 'Call for price' } ];
	form.rules[ 0 ].markup_pct = '15';
	assert.equal( C.pricingPayload( savedPricing(), form ).brand_map_modes, undefined );
} );

// -------------------------------------------------------------------- stock

test( 'stock: an untouched house sends nothing, an edited lead time only itself', () => {
	const saved = { override_dropship_defaults: 0, safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1, lead_days_min: 2, lead_days_max: null };
	assert.deepEqual( C.stockPayload( saved, { ...saved, safety_buffer: '3', lead_days_max: '' } ), {} );
	assert.deepEqual( C.stockPayload( saved, { ...saved, lead_days_max: '5' } ), { lead_days_max: 5 } );
	assert.deepEqual( C.stockPayload( saved, { ...saved, lead_days_min: '' } ), { lead_days_min: null }, 'a cleared lead day clears it' );
} );

test( 'stock: flipping to its own values sends the switch and the edits, flipping back only the switch', () => {
	const onDefaults = { override_dropship_defaults: 0, safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1 };
	assert.deepEqual( C.stockPayload( onDefaults, { ...onDefaults, override_dropship_defaults: 1, display_cap: '0' } ),
		{ override_dropship_defaults: 1, display_cap: 0 } );
	const own = { ...onDefaults, override_dropship_defaults: 1, safety_buffer: 1 };
	assert.deepEqual( C.stockPayload( own, { ...own, override_dropship_defaults: 0, safety_buffer: '7' } ), { override_dropship_defaults: 0 } );
	assert.deepEqual( C.stockPayload( own, { ...own, zero_stock_when_feed_stale: 0 } ), { zero_stock_when_feed_stale: 0 } );
} );

test( 'same(): numbers by value, checkboxes by truth, blank only equals blank', () => {
	assert.ok( C.same( '5', 5 ) );
	assert.ok( C.same( '5.0', 5 ) );
	assert.ok( C.same( true, 1 ) );
	assert.ok( C.same( '', null ) );
	assert.ok( ! C.same( '', 0 ), 'a cleared cap is not a cap of 0' );
	assert.ok( ! C.same( '.99', 'whole' ) );
	assert.ok( C.same( 'none', 'none' ) );
} );

// -------------------------------------------------------------------- rules

test( 'a saved rule round-trips through the editor unchanged', () => {
	const doc = { name: 'R-1', rule_name: 'Handguns', enabled: 1, distributor: 'RSR', include_brands: 'Glock\nRuger',
		include_classes: 'Handgun', exclude_classes: '', include_departments: '01', exclude_departments: '', include_skus: '',
		exclude_skus: 'A1\nB2', include_upcs: '', exclude_upcs: '', cost_min: 0, cost_max: 2000, min_quantity_to_list: 1,
		mass_delist_threshold_pct: 25, mass_list_threshold: 1000, department_cost_ranges: [ { department: '01', cost_min: 1, cost_max: 2 } ] };
	const out = C.rulePayload( C.ruleForm( doc ) );
	assert.deepEqual( out, { name: 'R-1', rule_name: 'Handguns', enabled: 1, distributor: 'RSR', include_brands: 'Glock\nRuger',
		exclude_brands: '', include_departments: '01', exclude_departments: '', include_classes: 'Handgun', exclude_classes: '',
		include_skus: '', exclude_skus: 'A1\nB2', include_upcs: '', exclude_upcs: '', cost_min: null, cost_max: 2000,
		min_quantity_to_list: 1, mass_delist_threshold_pct: 25, mass_list_threshold: 1000 } );
	assert.ok( ! ( 'department_cost_ranges' in out ), 'ranges are kept by the POS, never overwritten from here' );
} );

test( 'a rule for every distributor sends a blank distributor; pasted codes split on commas', () => {
	const f = C.ruleForm( {} );
	f.include_upcs = '0001, 0002,0003\n0004';
	f.mass_list_threshold = '';
	const out = C.rulePayload( f );
	assert.equal( out.distributor, null );
	assert.equal( out.include_upcs, '0001\n0002\n0003\n0004' );
	assert.equal( out.mass_list_threshold, 1000, 'blank is the default, not 0 (which switches the brake off)' );
	assert.equal( out.enabled, 1 );
	assert.ok( ! ( 'name' in out ), 'a new rule has no name to update' );
} );

// ------------------------------------------------ r1 review (PR #44) fixes

test( 'r1#1/#2: a rule on a distributor that does not drop-ship keeps its distributor', () => {
	const houses = [ { name: 'RSR', distributor_name: 'RSR Group' }, { name: 'SS', distributor_name: 'Sports South' } ];
	const html = C.distributorOptions( houses, 'Lipseys', 'Every distributor' );
	// Offered and selected, so an untouched row reads back as the same rule —
	// before, the browser fell back to "Every distributor" and the save made it global.
	assert.match( html, /<option value="Lipseys" selected>Lipseys \(drop-ship off\)<\/option>/ );
	assert.doesNotMatch( html, /value="" selected/ );
	assert.match( C.distributorOptions( houses, '', 'Every distributor' ), /<option value="" selected>Every distributor/ );
	const extra = C.distributorOptions( houses, 'RSR', 'Every distributor', [ 'Lipseys', 'RSR' ] );
	assert.match( extra, /value="Lipseys">Lipseys \(drop-ship off\)/ );
	assert.equal( extra.match( /value="RSR"/g ).length, 1, 'a drop-ship house is listed once' );
	assert.match( extra, /value="RSR" selected/ );
	// With no drop-ship house at all (CGA today) every named distributor is still there.
	assert.match( C.distributorOptions( [], 'SS', 'Every distributor' ), /value="SS" selected/ );
} );

test( 'r1#3: a run that ends in Error or is unknown is a failure, not "finished"', () => {
	const err = C.runsOutcome( [ { status: 'Error', failures: [] } ], 'Listing finished.' );
	assert.equal( err.kind, 'error' );
	assert.match( err.text, /stopped with an error/ );
	assert.match( err.text, /Log tab/ );
	assert.equal( C.runsOutcome( [ { status: 'unknown' } ] ).kind, 'error' );
	assert.equal( C.runsOutcome( [ { status: 'Complete' }, { status: 'Error', failures: [ { sku: 'A', error: 'x' } ] } ] ).kind, 'error', 'one failed run of several fails the lot' );
	assert.equal( C.runsOutcome( [ { status: 'lost', error: 'timeout' } ] ).kind, 'warning' );
	assert.match( C.runsOutcome( [ { status: 'Braked' } ] ).text, /safety brake/ );
	const partial = C.runsOutcome( [ { status: 'Complete', failures: [ { sku: 'A1', error: 'Woo 500' } ] } ] );
	assert.equal( partial.kind, 'warning' );
	assert.match( partial.text, /A1 \(Woo 500\)/ );
	assert.deepEqual( C.runsOutcome( [ { status: 'Complete', failures: [] } ], 'The rules have been applied.' ),
		{ kind: 'success', text: 'The rules have been applied.' } );
} );

test( 'r1#4/#5: the stock form saves against what it was built from, not a newer overview', () => {
	const overview = [ { name: 'RSR', stock: { override_dropship_defaults: 0, safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: true, lead_days_min: 3, lead_days_max: 7 } } ];
	const form = C.buildStockForm( overview, { safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1 } );
	// Another operator changes things and the page's overview refreshes: irrelevant.
	overview[ 0 ].stock.lead_days_max = 99;
	assert.deepEqual( C.stockSaves( form ), { globals: {}, houses: [] } );
	form.houses.RSR.lead_days_min = '4';
	form.defaults.display_cap = '8';
	assert.deepEqual( C.stockSaves( form ), { globals: { display_cap: 8 }, houses: [ [ 'RSR', { lead_days_min: 4 } ] ] } );
} );

test( 'r1#5: the pricing form saves against what it was built from', () => {
	const form = C.buildPricingForm( savedPricing() );
	const newer = savedPricing();
	newer.defaults.default_markup_pct = 30; // changed on another screen since
	assert.deepEqual( C.pricingPayload( form.before, form ), {} );
	assert.deepEqual( C.pricingPayload( newer, form ), { defaults: { default_markup_pct: 20 } }, 'what comparing with the newer answer would echo' );
} );

test( 'r1#6: the bulk value survives a repaint', () => {
	const houses = [ { name: 'RSR', distributor_name: 'RSR Group' }, { name: 'SS', distributor_name: 'Sports South' } ];
	assert.match( C.bulkValueHtml( 'set_markup', '25', houses ), /value="25"/ );
	const src = C.bulkValueHtml( 'exclude_source', 'SS', houses );
	assert.match( src, /value="SS" selected/ );
	assert.doesNotMatch( src, /value="RSR" selected/ );
	assert.match( C.bulkValueHtml( 'include_source', '', houses ), /value="" selected>Choose a source/ );
	assert.match( C.bulkValueHtml( 'exclude_source', 'Store', houses ), /value="Store" selected/ );
	assert.equal( C.bulkValueHtml( 'delist', '', houses ), '' );
} );

test( 'r1#7: "not updated for a day" opens the products on sale, oldest update first', () => {
	const issues = C.overviewIssues( { products: { stale_over_24h: 3, with_error: 1 },
		distributors: [ { name: 'SS', status: { last_rule_run: { brake_blocked: true } } } ] }, ( n ) => ( { SS: 'Sports South' }[ n ] ) );
	const stale = issues.find( ( i ) => /over a day/.test( i[ 0 ] ) );
	assert.deepEqual( stale[ 1 ], { filters: { view: 'listed' }, sortBy: 'synced', sortOrder: 'asc' } );
	assert.deepEqual( issues.find( ( i ) => /failed/.test( i[ 0 ] ) )[ 1 ], { filters: { view: 'needs_attention' } } );
	const brake = issues.find( ( i ) => /brake/.test( i[ 0 ] ) );
	assert.match( brake[ 0 ], /^Sports South:/ );
	assert.deepEqual( brake[ 1 ], { tab: 'rules' } );
} );

test( 'r1#10: an older, slower count never overwrites a newer one', async () => {
	const pending = [];
	const call = C.latest( ( n ) => new Promise( ( resolve ) => pending.push( () => resolve( n ) ) ) );
	const got = [];
	call( 1 ).then( ( v ) => got.push( v ) );
	call( 2 ).then( ( v ) => got.push( v ) );
	pending[ 1 ](); // the newer answer first
	pending[ 0 ](); // then the older one
	await new Promise( ( r ) => setTimeout( r, 0 ) );
	assert.deepEqual( got, [ 2 ] );
	call( 3 ).then( ( v ) => got.push( v ) );
	call.cancel(); // the form moved on before the debounce asks again
	pending[ 2 ]();
	await new Promise( ( r ) => setTimeout( r, 0 ) );
	assert.deepEqual( got, [ 2 ] );
} );

test( 'r1#12: Apply after saving a previewed draft asks for a new preview, not a save', () => {
	const plan = { to_list: [ { sku: 'A' } ], to_delist: [], to_switch: [] };
	assert.equal( C.applyBlocked( { dirty: false, stale: true, preview: { ...plan, draft: true } }, true ),
		'The rules changed since this preview. Preview again.' );
	// Discarding an edit leaves the preview of the saved rules valid.
	assert.equal( C.applyBlocked( { dirty: false, stale: false, preview: plan }, true ), '' );
	assert.match( C.applyBlocked( { dirty: true, stale: false, preview: plan }, true ), /^Save the rule first/ );
	assert.match( C.applyBlocked( { dirty: false, stale: false, preview: { ...plan, draft: true } }, true ), /unsaved rule\. Preview again/ );
} );

test( 'r1#15: POS times are shown as the POS wrote them, on its clock', () => {
	assert.equal( C.when( '2026-09-24 08:00:00.123456' ), '2026-09-24 08:00' );
	assert.equal( C.when( '2026-09-24T10:00:00-04:00' ), '2026-09-24 10:00' );
	assert.equal( C.when( '' ), '—' );
	assert.equal( C.when( 'yesterday' ), 'yesterday' );
} );

// ------------------------------------------------ r2 review (PR #44) fixes

test( 'r2#1: Apply is blocked while a run is in progress', () => {
	const plan = { to_list: [ { sku: 'A' } ], to_delist: [], to_switch: [] };
	assert.match( C.applyBlocked( { running: true, dirty: false, stale: false, preview: plan }, true ), /being applied now/ );
	assert.equal( C.applyBlocked( { running: false, dirty: false, stale: false, preview: plan }, true ), '' );
} );

test( 'r2#2: a rule cannot be saved again while its save is on the way', () => {
	const form = C.ruleForm( {} ); // a new rule: no name yet
	assert.equal( C.canSaveRule( { form, dirty: true, saving: false }, true ), true );
	assert.equal( C.canSaveRule( { form, dirty: true, saving: true }, true ), false );
	assert.equal( C.canSaveRule( { form: { ...form, name: 'R-1' }, dirty: false, saving: false }, true ), false, 'nothing to save' );
	assert.equal( C.canSaveRule( { form, dirty: true, saving: false }, false ), false, 'read-only key' );
} );

test( 'r2#3: a stock save that did not all go through keeps the edits, and a retry sends only what is unsaved', () => {
	const form = C.buildStockForm( [
		{ name: 'RSR', stock: { override_dropship_defaults: 1, safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1 } },
		{ name: 'SS', stock: { override_dropship_defaults: 1, safety_buffer: 1, display_cap: 0, zero_stock_when_feed_stale: 0 } },
	], { safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1 } );
	form.defaults.safety_buffer = '4';
	form.houses.RSR.display_cap = '6';
	form.houses.SS.display_cap = ''; // refused by the POS
	C.settleStockForm( form, true, [ 'RSR' ] );
	assert.equal( form.houses.SS.display_cap, '', 'the refused edit is still on the form' );
	assert.deepEqual( C.stockSaves( form ), { globals: {}, houses: [ [ 'SS', { display_cap: null } ] ] } );
} );

test( 'r2#8: a form is "touched" only when it would save something', () => {
	const pricing = C.buildPricingForm( savedPricing() );
	assert.equal( C.pricingTouched( pricing ), false );
	pricing.houses.SS.default_markup_pct = '31';
	assert.equal( C.pricingTouched( pricing ), true );
	assert.equal( C.pricingTouched( null ), false );
	const stock = C.buildStockForm( [ { name: 'RSR', stock: { override_dropship_defaults: 0, safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1 } } ], { safety_buffer: 3, display_cap: 5, zero_stock_when_feed_stale: 1 } );
	assert.equal( C.stockTouched( stock ), false );
	stock.houses.RSR.lead_days_min = '2';
	assert.equal( C.stockTouched( stock ), true );
} );

test( 'r2#10: one braked run across every distributor is reported once', () => {
	const run = { brake_blocked: true, scope: 'all', at: '2026-09-24T08:00:00-04:00' };
	const issues = C.overviewIssues( { products: {}, distributors: [
		{ name: 'RSR', status: { last_rule_run: run } }, { name: 'SS', status: { last_rule_run: run } },
	] } );
	assert.equal( issues.length, 1 );
	assert.match( issues[ 0 ][ 0 ], /^The last rule run was stopped/ );
	// A run of one house's own is still that house's.
	const own = C.overviewIssues( { products: {}, distributors: [
		{ name: 'RSR', status: { last_rule_run: { brake_blocked: true, scope: 'house', at: 'x' } } },
		{ name: 'SS', status: { last_rule_run: { brake_blocked: true, scope: 'house', at: 'x' } } },
	] } );
	assert.equal( own.length, 2 );
} );

test( 'r2#13: callers share one overview request, and a change while it is in flight reads again', async () => {
	const pending = [];
	let calls = 0;
	const load = C.shared( () => new Promise( ( resolve ) => {
		const n = ++calls;
		pending.push( () => resolve( n ) );
	} ) );
	const a = load();
	const b = load();
	assert.equal( calls, 1 );
	load.drop(); // something changed while the first read was on its way
	pending[ 0 ]();
	await new Promise( ( r ) => setTimeout( r, 0 ) );
	assert.equal( calls, 2, 'the dropped answer is not handed out: it reads again' );
	pending[ 1 ]();
	assert.equal( await a, 2 );
	assert.equal( await b, 2 );
	const c = load();
	pending[ 2 ]();
	assert.equal( await c, 3, 'a settled request is not reused' );
} );
