/**
 * Drop-ship Center — Dropship → Console (wp-admin).
 *
 * Manages drop-ship PRODUCTS, not distributors: one row per product, every
 * distributor's offer on it, the source it is sold from, the sources it may not
 * be sold from. Every read and write goes through the POS `center.*` endpoints
 * (the POS Drop-ship Center page uses the same ones) via CenterAjax, which only
 * checks the nonce and capability and passes the JSON through — the POS
 * validates every argument, so this file never re-implements a rule.
 *
 * Settings saves send only what the operator changed (gunstore-pos #595): an
 * echoed value the POS would compare against a newer default is exactly how a
 * stale screen pinned houses to an old one.
 *
 * The pure helpers at the top are unit-tested against this shipped file
 * (plugin/tests/js/center-console.test.mjs).
 */
( function () {
	'use strict';

	window.fflDs = window.fflDs || {};
	var esc = window.fflDs.esc;

	// =================================================== pure helpers (tested)

	var OVERRIDE = 'override_dropship_defaults';
	var PRICE_FIELDS = [ 'default_markup_pct', 'default_rounding' ];
	var STOCK_FIELDS = [ 'safety_buffer', 'display_cap', 'zero_stock_when_feed_stale' ];
	var LEAD_FIELDS = [ 'lead_days_min', 'lead_days_max' ];
	var RULE_TEXT = [ 'distributor', 'brand', 'dept_pattern', 'product_class', 'note' ];
	var RULE_NUMS = [ 'cost_min', 'cost_max', 'markup_pct', 'markup_flat', 'min_profit' ];
	var CLASSES = [ 'Firearm', 'Handgun', 'Long Gun', 'Other Firearm', 'Ammunition', 'Accessory' ];
	var LIST_LINES = [ 'include_brands', 'exclude_brands', 'include_departments', 'exclude_departments' ];
	var LIST_CODES = [ 'include_skus', 'exclude_skus', 'include_upcs', 'exclude_upcs' ];

	function blank( v ) {
		return v === null || v === undefined || String( v ).trim() === '';
	}

	/** A form value as the POS wants it: blank → null, a number → a number. */
	function num( v ) {
		if ( blank( v ) ) {
			return null;
		}
		var n = Number( v );
		return isNaN( n ) ? v : n;
	}

	/**
	 * Whether two values set the same thing: numbers by value ("5" is 5), a
	 * checkbox's true is 1, and blank is only ever blank.
	 */
	function same( a, b ) {
		a = typeof a === 'boolean' ? Number( a ) : a;
		b = typeof b === 'boolean' ? Number( b ) : b;
		if ( blank( a ) || blank( b ) ) {
			return blank( a ) && blank( b );
		}
		if ( ! isNaN( Number( a ) ) && ! isNaN( Number( b ) ) ) {
			return Number( a ) === Number( b );
		}
		return String( a ) === String( b );
	}

	/** The keys of `after` whose value differs from `before`'s. */
	function changed( before, after, keys ) {
		var out = {};
		before = before || {};
		keys.forEach( function ( k ) {
			if ( after && Object.prototype.hasOwnProperty.call( after, k ) && ! same( before[ k ], after[ k ] ) ) {
				out[ k ] = after[ k ];
			}
		} );
		return out;
	}

	function coerce( values ) {
		var out = {};
		Object.keys( values ).forEach( function ( k ) {
			out[ k ] = 'default_rounding' === k ? String( values[ k ] || 'none' ) : num( values[ k ] );
		} );
		return out;
	}

	/**
	 * One distributor's edits (#595). The override switch is sent only when it
	 * was flipped; the fields it covers (`shared`) only while the house overrides
	 * the global defaults; the house's own fields (lead days) whenever they moved.
	 */
	function houseChanges( before, after, shared, own ) {
		var out = changed( before, after, own || [] );
		var was = Number( before[ OVERRIDE ] ) ? 1 : 0;
		var now = Number( after[ OVERRIDE ] ) ? 1 : 0;
		if ( was !== now ) {
			out[ OVERRIDE ] = now;
		}
		if ( now ) {
			Object.assign( out, changed( before, after, shared ) );
		}
		return coerce( out );
	}

	/** A markup rule as it prices: 0 and blank are both "not set", so they compare alike. */
	function normRule( r ) {
		var out = {};
		RULE_TEXT.forEach( function ( k ) {
			out[ k ] = blank( r[ k ] ) ? null : String( r[ k ] ).trim();
		} );
		RULE_NUMS.forEach( function ( k ) {
			var n = num( r[ k ] );
			out[ k ] = n === null || n === 0 ? null : n;
		} );
		out.rounding = blank( r.rounding ) ? '.99' : String( r.rounding );
		return out;
	}

	function sameRows( a, b, norm ) {
		return JSON.stringify( ( a || [] ).map( norm ) ) === JSON.stringify( ( b || [] ).map( norm ) );
	}

	/**
	 * The pricing_settings_save payload for what changed between the saved setup
	 * (`saved`: a pricing_settings_get answer) and the form. Each part only when it
	 * moved; the two tables whole (the POS replaces them) with their row counts.
	 */
	function pricingPayload( saved, form ) {
		var out = {};
		var defaults = changed( saved.defaults, form.defaults, PRICE_FIELDS.concat( STOCK_FIELDS ) );
		if ( Object.keys( defaults ).length ) {
			out.defaults = coerce( defaults );
		}
		if ( form.hasOwnProperty( 'default_min_profit' ) && ! same( saved.default_min_profit, form.default_min_profit ) ) {
			out.default_min_profit = num( form.default_min_profit ) || 0;
		}
		var houses = [];
		( saved.houses || [] ).forEach( function ( h ) {
			var edit = ( form.houses || {} )[ h.name ];
			var c = edit ? houseChanges( h, edit, PRICE_FIELDS, [] ) : {};
			if ( Object.keys( c ).length ) {
				houses.push( Object.assign( { name: h.name }, c ) );
			}
		} );
		if ( houses.length ) {
			out.houses = houses;
		}
		if ( form.rules && ! sameRows( saved.rules, form.rules, normRule ) ) {
			out.rules = form.rules.map( normRule );
			out.expected_rule_count = out.rules.length;
		}
		return out;
	}

	/** stock_settings_save's payload for one distributor: only what moved. */
	function stockPayload( saved, form ) {
		return houseChanges( saved, form, STOCK_FIELDS, LEAD_FIELDS );
	}

	function lines( v ) {
		return ( Array.isArray( v ) ? v : String( v || '' ).split( '\n' ) )
			.map( function ( x ) { return String( x ).trim(); } )
			.filter( Boolean );
	}

	/** A listing-rule doc as the editor holds it: lists as text, 0 bounds as blank. */
	function ruleForm( doc ) {
		var d = doc || {};
		var f = {
			name: d.name || null,
			rule_name: d.rule_name || '',
			enabled: d.enabled === undefined || d.enabled === null ? 1 : ( Number( d.enabled ) ? 1 : 0 ),
			distributor: d.distributor || '',
			include_classes: lines( d.include_classes ),
			exclude_classes: lines( d.exclude_classes ),
			cost_min: blank( d.cost_min ) || Number( d.cost_min ) === 0 ? '' : String( d.cost_min ),
			cost_max: blank( d.cost_max ) || Number( d.cost_max ) === 0 ? '' : String( d.cost_max ),
			min_quantity_to_list: blank( d.min_quantity_to_list ) || Number( d.min_quantity_to_list ) === 0 ? '' : String( d.min_quantity_to_list ),
			mass_delist_threshold_pct: blank( d.mass_delist_threshold_pct ) ? '25' : String( d.mass_delist_threshold_pct ),
			mass_list_threshold: blank( d.mass_list_threshold ) ? '1000' : String( d.mass_list_threshold ),
			department_cost_ranges: d.department_cost_ranges || [],
		};
		LIST_LINES.concat( LIST_CODES ).forEach( function ( k ) {
			f[ k ] = lines( d[ k ] ).join( '\n' );
		} );
		return f;
	}

	/**
	 * The rules_save / draft payload for the editor's form. Per-department cost
	 * ranges are not sent: the POS keeps what a partial save does not name, and
	 * this page does not edit them.
	 */
	function rulePayload( f ) {
		var out = {
			rule_name: String( f.rule_name || '' ).trim() || 'Listing rule',
			enabled: f.enabled ? 1 : 0,
			distributor: f.distributor || null,
			include_classes: lines( f.include_classes ).join( '\n' ),
			exclude_classes: lines( f.exclude_classes ).join( '\n' ),
			cost_min: num( f.cost_min ),
			cost_max: num( f.cost_max ),
			min_quantity_to_list: num( f.min_quantity_to_list ),
			// Blank is the default, not 0: 0 switches the list brake off.
			mass_delist_threshold_pct: blank( f.mass_delist_threshold_pct ) ? 25 : num( f.mass_delist_threshold_pct ),
			mass_list_threshold: blank( f.mass_list_threshold ) ? 1000 : num( f.mass_list_threshold ),
		};
		LIST_LINES.forEach( function ( k ) {
			out[ k ] = lines( f[ k ] ).join( '\n' );
		} );
		// Codes arrive pasted from spreadsheets as often as typed one per line.
		LIST_CODES.forEach( function ( k ) {
			out[ k ] = lines( String( f[ k ] || '' ).replace( /,/g, '\n' ) ).join( '\n' );
		} );
		if ( f.name ) {
			out.name = f.name;
		}
		return out;
	}

	function count( v ) {
		return Number( v || 0 ).toLocaleString();
	}

	/** <option>s from [value, label] pairs, `current` selected. */
	function options( pairs, current ) {
		return pairs.map( function ( p ) {
			return '<option value="' + esc( p[ 0 ] ) + '"' + ( String( p[ 0 ] ) === String( current === undefined || current === null ? '' : current ) ? ' selected' : '' ) + '>' + esc( p[ 1 ] ) + '</option>';
		} ).join( '' );
	}

	/**
	 * A POS time as the POS wrote it: "2026-09-24 08:00". The POS sends naive
	 * times in its own clock and ISO times with its own offset; both are shown on
	 * that one clock, never converted into the browser's zone (an admin in
	 * another zone would read naive ones hours off, and one page would mix two
	 * clocks).
	 */
	function when( stamp ) {
		if ( blank( stamp ) ) {
			return '—';
		}
		var m = String( stamp ).match( /^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/ );
		return m ? m[ 1 ] + ' ' + m[ 2 ] : String( stamp );
	}

	/**
	 * <option>s for a distributor picker. `current` is always offered and
	 * selected, even when it is not a drop-ship house (a rule can name any
	 * Distributor): a select with no matching option falls back to its first
	 * one, and an untouched row would read back as a different rule.
	 * `extra`: more distributor names to offer (every one a rule names).
	 */
	function distributorOptions( houses, current, allLabel, extra ) {
		var seen = {};
		var out = allLabel ? [ [ '', allLabel ] ] : [];
		( houses || [] ).forEach( function ( h ) {
			seen[ h.name ] = true;
			out.push( [ h.name, h.distributor_name || h.name ] );
		} );
		( extra || [] ).concat( current ? [ current ] : [] ).forEach( function ( name ) {
			if ( name && ! seen[ name ] ) {
				seen[ name ] = true;
				out.push( [ name, name + ' (drop-ship off)' ] );
			}
		} );
		return options( out, current || '' );
	}

	/** Every distributor the rules name, so each picker can show it. */
	function namedDistributors( rules ) {
		var out = [];
		( rules || [] ).forEach( function ( r ) {
			if ( r.distributor && out.indexOf( r.distributor ) < 0 ) {
				out.push( r.distributor );
			}
		} );
		return out;
	}

	/**
	 * How queued runs ended, from each one's last status answer (or
	 * `{status: 'lost', error}` when polling failed). A run is only a success when
	 * it says Complete: Error (a worker died, a stuck run swept) often carries no
	 * failures at all, and unknown means the POS lost it.
	 */
	function runsOutcome( finals, successText ) {
		var failures = [];
		var by = {};
		finals.forEach( function ( st ) {
			by[ st.status ] = st;
			failures = failures.concat( st.failures || [] );
		} );
		var listed = failures.length ? ' ' + failures.length + ' did not go through: ' + failures.map( function ( f ) {
			return ( f.sku || f.item_code || '' ) + ' (' + ( f.error || 'no reason given' ) + ')';
		} ).join( '; ' ) + '.' : '';
		if ( by.Error ) {
			return { kind: 'error', text: 'The run stopped with an error before it finished.' + listed + ' See the Log tab for what was done, then run it again.' };
		}
		if ( by.unknown ) {
			return { kind: 'error', text: 'The POS has no record of the run, so it may not have run. Check the Log tab, then run it again.' };
		}
		if ( by.lost ) {
			return { kind: 'warning', text: 'Lost track of the run (' + ( by.lost.error || 'no answer' ) + '). Its result will be in the Log tab.' };
		}
		if ( by.Braked ) {
			return { kind: 'warning', text: 'A safety brake stopped the run, so nothing more was changed. Preview again to see why.' };
		}
		if ( failures.length ) {
			return { kind: 'warning', text: 'Finished, but' + listed };
		}
		return { kind: 'success', text: successText || 'Finished.' };
	}

	/**
	 * The pricing form, and the setup it was built from (`before`). A save is
	 * compared with `before`, never with a newer answer: another screen's change
	 * must not read as this operator's edit (#595).
	 */
	function buildPricingForm( view ) {
		var houses = {};
		( view.houses || [] ).forEach( function ( h ) {
			houses[ h.name ] = { override_dropship_defaults: Number( h[ OVERRIDE ] ) ? 1 : 0, default_markup_pct: h.default_markup_pct, default_rounding: h.default_rounding || 'none' };
		} );
		return {
			before: view,
			defaults: { default_markup_pct: ( view.defaults || {} ).default_markup_pct, default_rounding: ( view.defaults || {} ).default_rounding || 'none' },
			default_min_profit: view.default_min_profit,
			houses: houses,
			rules: ( view.rules || [] ).map( function ( r ) { return Object.assign( {}, r ); } ),
		};
	}

	/**
	 * The stock form from the overview's houses and the global defaults, with a
	 * copy of what it was built from (`before`) — see buildPricingForm.
	 */
	function buildStockForm( distributors, defaults ) {
		var snapshot = function () {
			var g = {};
			STOCK_FIELDS.forEach( function ( k ) {
				g[ k ] = 'zero_stock_when_feed_stale' === k ? ( Number( ( defaults || {} )[ k ] ) ? 1 : 0 ) : ( defaults || {} )[ k ];
			} );
			var houses = {};
			( distributors || [] ).forEach( function ( d ) {
				var st = d.stock || {};
				houses[ d.name ] = {};
				[ OVERRIDE ].concat( STOCK_FIELDS, LEAD_FIELDS ).forEach( function ( k ) {
					houses[ d.name ][ k ] = OVERRIDE === k || 'zero_stock_when_feed_stale' === k ? ( Number( st[ k ] ) ? 1 : 0 ) : st[ k ];
				} );
			} );
			return { defaults: g, houses: houses };
		};
		var form = snapshot();
		form.before = snapshot();
		return form;
	}

	/** What a stock save sends: {globals, houses: [[name, payload]]}, changes only. */
	function stockSaves( form ) {
		return {
			globals: coerce( changed( form.before.defaults, form.defaults, STOCK_FIELDS ) ),
			houses: Object.keys( form.houses ).map( function ( name ) {
				return [ name, stockPayload( form.before.houses[ name ] || {}, form.houses[ name ] ) ];
			} ).filter( function ( x ) {
				return Object.keys( x[ 1 ] ).length;
			} ),
		};
	}

	var SOURCE_ACTIONS = [ 'exclude_source', 'include_source' ];

	/** The bulk bar's value field for an action, showing the value kept in state. */
	function bulkValueHtml( action, value, houses ) {
		if ( 'set_markup' === action ) {
			return ' <input type="number" step="0.1" data-bulk-value value="' + esc( blank( value ) ? '' : value ) + '" placeholder="% (blank clears)" aria-label="Markup %">';
		}
		if ( SOURCE_ACTIONS.indexOf( action ) >= 0 ) {
			var pairs = [ [ '', 'Choose a source…' ] ].concat( ( houses || [] ).map( function ( h ) {
				return [ h.name, h.distributor_name || h.name ];
			} ), [ [ 'Store', 'The shop’s own stock' ] ] );
			return ' <select data-bulk-value aria-label="Source">' + options( pairs, value || '' ) + '</select>';
		}
		return '';
	}

	/**
	 * The overview's "needs a look" lines: [text, jump] where a jump opens the
	 * product list on the products the line counts ({filters, sortBy}), or the tab
	 * to go to ({tab}).
	 */
	function overviewIssues( o, nameOf ) {
		var p = o.products || {};
		var issues = [];
		if ( p.with_error ) {
			issues.push( [ count( p.with_error ) + ' product(s) failed their last update to the store.', { filters: { view: 'needs_attention' } } ] );
		}
		if ( p.Blocked ) {
			issues.push( [ count( p.Blocked ) + ' product(s) have no price, so they are not for sale.', { filters: { listing_status: 'Blocked' } } ] );
		}
		if ( p.stale_over_24h ) {
			// The ones on sale or held (a product taken off is not updated again),
			// oldest update first.
			issues.push( [ count( p.stale_over_24h ) + ' product(s) have not reached the store for over a day.', { filters: { view: 'listed' }, sortBy: 'synced', sortOrder: 'asc' } ] );
		}
		var seenRuns = {};
		( o.distributors || [] ).forEach( function ( d ) {
			var st = d.status || {};
			var name = ( nameOf || String )( d.name ) || d.distributor_name;
			if ( d.status_error ) {
				issues.push( [ name + ': the POS could not read its status (' + d.status_error + ').', null ] );
			} else if ( st.apply_blocked_by_feed ) {
				issues.push( [ name + ': its stock feed is ' + ( 'never_synced' === st.feed_stale_reason ? 'not reporting in yet' : 'stale' ) + ', so listing rules cannot run until it catches up.', null ] );
			}
			var run = st.last_rule_run || {};
			if ( run.brake_blocked ) {
				// A run over every distributor is every house's last run: say it once.
				var all = 'all' === run.scope;
				var key = all ? 'all|' + run.at : d.name;
				if ( ! seenRuns[ key ] ) {
					seenRuns[ key ] = true;
					issues.push( [ ( all ? 'The last rule run' : name + ': the last rule run' ) + ' was stopped by a safety brake. Preview the rules to see why.', { tab: 'rules' } ] );
				}
			}
		} );
		return issues;
	}

	/**
	 * A caller whose answers arrive only while they are the latest: an older,
	 * slower answer never overwrites a newer one. `cancel()` drops the one in
	 * flight (a debounce that will ask again later).
	 */
	function latest( fn ) {
		var seq = 0;
		var never = function () {
			return new Promise( function () {} );
		};
		function call() {
			var mine = ++seq;
			return fn.apply( null, arguments ).then( function ( v ) {
				return mine === seq ? v : never();
			}, function ( e ) {
				if ( mine !== seq ) {
					return never();
				}
				throw e;
			} );
		}
		call.cancel = function () {
			seq++;
		};
		return call;
	}

	/**
	 * One request for everyone who asks while it is in flight. `drop()` marks
	 * the answer in flight out of date: whoever it was for gets a fresh one.
	 */
	function shared( fn ) {
		var req = null;
		function call() {
			if ( req ) {
				return req;
			}
			var mine = req = fn().then( function ( v ) {
				if ( mine !== req ) {
					return call(); // dropped while in flight
				}
				req = null;
				return v;
			}, function ( e ) {
				if ( mine === req ) {
					req = null;
				}
				throw e;
			} );
			return mine;
		}
		call.drop = function () {
			req = null;
		};
		return call;
	}

	/** Whether the operator changed anything on a pricing / stock form. */
	function pricingTouched( form ) {
		return !! form && Object.keys( pricingPayload( form.before, form ) ).length > 0;
	}

	function stockTouched( form ) {
		if ( ! form ) {
			return false;
		}
		var todo = stockSaves( form );
		return Object.keys( todo.globals ).length > 0 || todo.houses.length > 0;
	}

	/**
	 * After a stock save that did not all go through: the form keeps every edit,
	 * and what was saved becomes its new `before`, so a retry sends only what is
	 * still unsaved. `globalsSaved`: the global defaults went through; `saved`:
	 * the distributors that did.
	 */
	function settleStockForm( form, globalsSaved, saved ) {
		var copy = function ( o ) {
			return JSON.parse( JSON.stringify( o ) );
		};
		if ( globalsSaved ) {
			form.before.defaults = copy( form.defaults );
		}
		( saved || [] ).forEach( function ( name ) {
			form.before.houses[ name ] = copy( form.houses[ name ] );
		} );
		return form;
	}

	/** Whether the rule on screen can be saved now (not while a save is in flight). */
	function canSaveRule( r, canWrite ) {
		return !! canWrite && !! r.form && ! r.saving && ( r.dirty || ! r.form.name );
	}

	/**
	 * Why Apply cannot run now, or ''. `r`: the rules tab state. A preview goes
	 * stale only when the SAVED rules change (save, delete); an unsaved edit
	 * blocks Apply as unsaved, and discarding it leaves the preview valid.
	 */
	function applyBlocked( r, canWrite, nameOf ) {
		var p = r.preview;
		if ( ! canWrite ) {
			return 'The POS API key may not change listings.';
		}
		if ( r.running ) {
			// The POS does not de-duplicate a second apply: it would queue it all again.
			return 'The rules are being applied now — wait for this run to finish.';
		}
		if ( r.dirty ) {
			return 'Save the rule first — Apply runs the saved rules.';
		}
		if ( r.stale ) {
			return 'The rules changed since this preview. Preview again.';
		}
		if ( p.draft ) {
			return 'This preview included an unsaved rule. Preview again.';
		}
		if ( p.inert ) {
			return 'No rule is switched on, so a run would change nothing.';
		}
		if ( p.apply_blocked_by_feed ) {
			return 'The stock feed of ' + ( p.stale_distributors || [] ).map( nameOf || String ).join( ', ' ) + ' is ' + ( 'never_synced' === p.feed_stale_reason ? 'not reporting in yet' : 'stale' ) + ' — wait for the next sync, then preview again.';
		}
		var auto = ( p.to_switch || [] ).filter( function ( sw ) { return ! sw.requires_confirm; } ).length;
		if ( ! ( p.to_list || [] ).length && ! ( p.to_delist || [] ).length && ! auto ) {
			return 'Nothing would change.';
		}
		return '';
	}

	window.fflDs.center = {
		same: same,
		changed: changed,
		houseChanges: houseChanges,
		pricingPayload: pricingPayload,
		stockPayload: stockPayload,
		ruleForm: ruleForm,
		rulePayload: rulePayload,
		when: when,
		distributorOptions: distributorOptions,
		runsOutcome: runsOutcome,
		buildPricingForm: buildPricingForm,
		buildStockForm: buildStockForm,
		stockSaves: stockSaves,
		bulkValueHtml: bulkValueHtml,
		overviewIssues: overviewIssues,
		latest: latest,
		applyBlocked: applyBlocked,
		shared: shared,
		pricingTouched: pricingTouched,
		stockTouched: stockTouched,
		settleStockForm: settleStockForm,
		canSaveRule: canSaveRule,
	};

	// ================================================================== page

	var boot = window.fflCenter || {};
	var root = document.querySelector( '[data-ffl-dc]' );
	if ( ! root || ! boot.ajax_url ) {
		return;
	}
	var pane = root.querySelector( '[data-dc-pane]' );
	var flashEl = root.querySelector( '[data-dc-flash]' );
	var POLL_MS = 2500;

	var S = {
		tab: root.getAttribute( 'data-dc-tab' ) || 'overview',
		canWrite: false,
		overview: null,
		houses: [],
		sources: null,
		products: { view: 'listed', filters: {}, sortBy: '', sortOrder: 'asc', start: 0, pageLength: 50, cursor: null, cursors: [], next: null, rows: null, total: null, error: '', catalogError: '', selected: {} },
		detail: null,
		rules: { list: null, form: null, dirty: false, counts: null, preview: null, stale: false, progress: null, vocab: {} },
		pricing: { saved: null, form: null },
		stock: { form: null },
		log: { data: null, distributor: '' },
	};

	// ------------------------------------------------------------- transport

	function post( verb, payload ) {
		return window.fflDs.post( boot.ajax_url, { action: boot.action, nonce: boot.nonce, verb: verb, payload: payload } );
	}

	function fail( err ) {
		return ( err && err.message ) || 'Something went wrong.';
	}

	// ---------------------------------------------------------------- format

	var money = window.fflDs.money;

	/** A price or cost of 0 is "none worked out", never "free". */
	function price( v ) {
		return blank( v ) || 0 === Number( v ) ? '—' : money( v );
	}

	function cost( v ) {
		return blank( v ) || 0 === Number( v ) ? 'no cost' : money( v );
	}

	function ago( seconds ) {
		if ( blank( seconds ) ) {
			return 'never';
		}
		var s = Number( seconds );
		if ( s < 90 ) {
			return 'just now';
		}
		if ( s < 5400 ) {
			return Math.round( s / 60 ) + ' min ago';
		}
		if ( s < 172800 ) {
			return Math.round( s / 3600 ) + ' h ago';
		}
		return Math.round( s / 86400 ) + ' days ago';
	}


	function note( kind, text ) {
		return '<div class="notice notice-' + esc( kind ) + ' inline"><p>' + esc( text ) + '</p></div>';
	}

	function houseName( name ) {
		var h = S.houses.filter( function ( x ) {
			return x.name === name;
		} )[ 0 ];
		return h ? h.distributor_name || h.name : name || '';
	}

	function statusLabel( status ) {
		return {
			Active: [ 'ok', 'On the store' ],
			Paused: [ 'warn', 'Paused' ],
			Blocked: [ 'bad', 'No price' ],
			Draft: [ 'warn', 'Not on the store yet' ],
			Delisted: [ 'off', 'Taken off' ],
		}[ status ] || [ 'off', 'Not listed' ];
	}

	function pill( status ) {
		var s = statusLabel( status );
		return '<span class="ffl-dc-pill is-' + s[ 0 ] + '">' + esc( s[ 1 ] ) + '</span>';
	}

	function feedLabel( health ) {
		return { ok: [ 'ok', 'Fresh' ], warn: [ 'warn', 'Late' ], bad: [ 'bad', 'Stale' ] }[ health ] || [ 'warn', 'Unknown' ];
	}

	function reasonText( code ) {
		return {
			no_rule_matched: 'No rule selects it any more',
			matched: 'Matches your rules',
			vendor_approval_required: 'The distributor requires brand approval',
			discontinued: 'The distributor dropped it',
			upc_duplicate: 'Another product already has this UPC',
		}[ code ] || ( code ? String( code ) : 'no reason given' );
	}

	function sourceLabel( src ) {
		return {
			locked: 'Held price', item_override: 'Product markup', brand_rule: 'Brand rule',
			dept_rule: 'Department rule', class_rule: 'Product-class rule', general_rule: 'Distributor / cost rule',
			map: 'MAP', msrp: 'MSRP', cost_markup: 'Default markup', min_profit: 'Minimum profit', map_floor: 'MAP is minimum price',
		}[ src ] || src || '';
	}

	function houseOptions( current, allLabel, extra ) {
		return distributorOptions( S.houses, current, allLabel, extra );
	}

	function dis() {
		return S.canWrite ? '' : ' disabled';
	}

	// ---------------------------------------------------------------- shell

	function flash( kind, text ) {
		flashEl.innerHTML = text ? note( kind, text ) : '';
	}

	function setPane( html ) {
		pane.innerHTML = html;
		pane.setAttribute( 'aria-busy', 'false' );
	}

	function loading( text ) {
		pane.setAttribute( 'aria-busy', 'true' );
		pane.innerHTML = '<p class="ffl-dc-muted">' + esc( text || 'Loading…' ) + '</p>';
	}

	function switchTab( tab ) {
		// Keep what was typed on the tab being left: its form lives in state.
		if ( pane.querySelector( 'form[data-form=pricing]' ) && S.pricing.form ) {
			readPricingForm();
		} else if ( pane.querySelector( 'form[data-form=stock]' ) && S.stock.form ) {
			readStockForm();
		}
		S.tab = tab;
		root.setAttribute( 'data-dc-tab', tab );
		[].forEach.call( root.querySelectorAll( '[data-dc-tab-link]' ), function ( a ) {
			var on = a.getAttribute( 'data-dc-tab-link' ) === tab;
			a.classList.toggle( 'nav-tab-active', on );
			if ( on ) {
				a.setAttribute( 'aria-current', 'page' );
			} else {
				a.removeAttribute( 'aria-current' );
			}
		} );
		try {
			var url = new URL( window.location.href );
			url.searchParams.set( 'tab', tab );
			window.history.replaceState( null, '', url.toString() );
		} catch ( e ) {} // eslint-disable-line no-empty
		flash( '', '' );
		render();
	}

	/** A callback that paints only while `tab` is still the one showing. */
	function onTab( tab, fn ) {
		return function ( arg ) {
			if ( S.tab === tab ) {
				fn( arg );
			}
		};
	}

	function paintError( tab ) {
		return onTab( tab, function ( err ) {
			// "Try again" only where it can help: not for a POS without the feature, a
			// refused key or a missing connection.
			setPane( note( 'error', fail( err ) ) + ( err && err.retryable ? '<p><button type="button" class="button" data-act="reload">Try again</button></p>' : '' ) );
		} );
	}

	function render() {
		( {
			overview: renderOverview,
			products: renderProducts,
			rules: renderRules,
			pricing: renderPricing,
			stock: renderStock,
			log: renderLog,
		}[ S.tab ] || renderOverview )();
	}

	/** The overview feeds every tab: the drop-ship houses and whether this key may write. */
	var fetchOverview = shared( function () {
		return Promise.all( [
			post( 'overview' ),
			post( 'sources_status' ).catch( function () {
				return null;
			} ),
		] );
	} );

	/** A change made the overview out of date: the next render reads it again (once). */
	function dropOverview() {
		S.overview = null;
		fetchOverview.drop();
	}

	function loadOverview() {
		return fetchOverview().then( function ( res ) {
			S.overview = res[ 0 ] || {};
			S.canWrite = !! S.overview.can_write;
			S.houses = ( S.overview.distributors || [] ).map( function ( d ) {
				return { name: d.name, distributor_name: d.distributor_name };
			} );
			S.sources = res[ 1 ] && res[ 1 ].sources ? res[ 1 ].sources : null;
		} );
	}

	// =============================================================== overview

	function renderOverview() {
		if ( ! S.overview ) {
			loading( 'Asking the POS for the drop-ship products…' );
			loadOverview().then( onTab( 'overview', renderOverview ) ).catch( paintError( 'overview' ) );
			return;
		}
		var o = S.overview;
		var p = o.products || {};
		if ( ! S.houses.length ) {
			setPane( '<div class="ffl-ds-empty"><b>No distributor drop-ships for this store.</b>Turn drop-ship on for a distributor in the POS Distributors hub, then reload this page.</div>' );
			return;
		}
		var issues = overviewIssues( o, houseName );
		var verdict = issues.length
			? '<div class="ffl-dc-verdict is-warn"><strong>' + ( 1 === issues.length ? '1 thing needs a look' : issues.length + ' things need a look' ) + '</strong><ul>' +
				issues.map( function ( i ) {
					var btn = i[ 1 ] ? ' <button type="button" class="button-link" data-act="jump" data-arg="' + esc( JSON.stringify( i[ 1 ] ) ) + '">' + ( i[ 1 ].tab ? 'Open Listing rules' : 'Show them' ) + '</button>' : '';
					return '<li>' + esc( i[ 0 ] ) + btn + '</li>';
				} ).join( '' ) + '</ul></div>'
			: '<div class="ffl-dc-verdict is-ok"><strong>All drop-ship products are healthy.</strong></div>';
		var tiles = [
			[ 'On the store', p.Active ], [ 'Paused', p.Paused ], [ 'No price', p.Blocked ], [ 'Not on the store yet', p.Draft ],
			[ 'Taken off', p.Delisted ], [ 'Pinned', p.pinned ], [ 'With an excluded source', p.with_excluded_sources ], [ 'Updated in 24 h', p.pushed_24h ],
		].map( function ( t ) {
			return '<div class="ffl-dc-tile"><b>' + count( t[ 1 ] ) + '</b><span>' + esc( t[ 0 ] ) + '</span></div>';
		} ).join( '' );
		var sources = {};
		( S.sources || [] ).forEach( function ( s ) {
			sources[ s.name ] = s;
		} );
		var strip = ( o.distributors || [] ).map( function ( d ) {
			var st = d.status || sources[ d.name ] || {};
			var src = sources[ d.name ] || {};
			var f = d.status_error ? [ 'bad', 'Unavailable' ] : feedLabel( st.feed_health );
			var bits = [ '<span class="ffl-dc-pill is-' + f[ 0 ] + '">Feed: ' + esc( f[ 1 ] ) + '</span>', '<span>updated ' + esc( ago( st.age_seconds ) ) + '</span>' ];
			bits.push( '<span>' + count( ( d.listings || {} ).Active ) + ' on the store</span>' );
			if ( src.lead_days ) {
				bits.push( '<span>ships in ' + esc( src.lead_days ) + ' business days</span>' );
			}
			if ( S.sources && false === src.in_catalog ) {
				bits.push( '<span class="ffl-dc-warn">not in the shared catalog</span>' );
			}
			return '<li><strong>' + esc( d.distributor_name ) + '</strong> ' + bits.join( ' · ' ) + '</li>';
		} ).join( '' );
		setPane( verdict + '<h2>Products</h2><div class="ffl-dc-tiles">' + tiles + '</div>' +
			'<h2>Distributors</h2><ul class="ffl-dc-strip">' + strip + '</ul>' +
			( S.canWrite ? '' : note( 'warning', 'Read only: the POS API key on Dropship → Settings may view but not change listings.' ) ) +
			'<p><button type="button" class="button" data-act="reload">Refresh</button></p>' );
	}

	// =============================================================== products

	function productsQuery() {
		var p = S.products;
		if ( 'catalog' === p.view ) {
			var q = { filters: p.filters, page_length: p.pageLength, sort_by: p.sortBy || null };
			if ( p.sortBy ) {
				q.start = p.start;
			} else {
				q.cursor = p.cursor;
			}
			if ( ! p.cursor && ! p.start ) {
				q.count = 1;
			}
			return [ 'products_catalog', q ];
		}
		return [ 'products_listed', { filters: p.filters, start: p.start, page_length: p.pageLength, sort_by: p.sortBy || null, sort_order: p.sortOrder } ];
	}

	function loadProducts() {
		var p = S.products;
		var q = productsQuery();
		var ticket = p.ticket = ( p.ticket || 0 ) + 1;
		var paint = function () {
			if ( 'products' === S.tab && ! S.detail ) {
				renderProducts();
			}
		};
		p.rows = null;
		p.loading = true;
		paint();
		post( q[ 0 ], q[ 1 ] ).then( function ( res ) {
			if ( ticket !== p.ticket ) {
				return; // a newer search replaced this one
			}
			p.loading = false;
			p.rows = res.rows || [];
			p.error = '';
			p.catalogError = res.catalog_error || '';
			if ( 'catalog' === p.view ) {
				p.next = res.cursor || null;
				if ( ! blank( res.total ) ) {
					p.total = res.total;
				}
			} else {
				p.total = res.total;
			}
			paint();
		} ).catch( function ( err ) {
			if ( ticket !== p.ticket ) {
				return;
			}
			p.loading = false;
			p.rows = [];
			p.error = fail( err );
			paint();
		} );
	}

	function resetProducts( view, filters, sortBy, sortOrder ) {
		var p = S.products;
		p.view = view || p.view;
		p.filters = filters || {};
		p.sortBy = sortBy || '';
		p.sortOrder = sortOrder || 'asc';
		p.start = 0;
		p.cursor = null;
		p.cursors = [];
		p.total = null;
		p.selected = {};
		p.rows = null;
		p.loading = false;
		p.ticket = ( p.ticket || 0 ) + 1;
	}

	function renderProducts() {
		if ( S.detail ) {
			renderDetail();
			return;
		}
		if ( ! S.overview ) {
			loading();
			loadOverview().then( onTab( 'products', renderProducts ) ).catch( paintError( 'products' ) );
			return;
		}
		var p = S.products;
		if ( null === p.rows && ! p.loading ) {
			loadProducts(); // paints the loading state itself
			return;
		}
		var listed = 'listed' === p.view;
		var views = '<div class="ffl-dc-seg" role="group" aria-label="Which products">' +
			[ [ 'listed', 'On the store' ], [ 'catalog', 'Catalog' ] ].map( function ( v ) {
				return '<button type="button" class="button' + ( v[ 0 ] === p.view ? ' button-primary' : '' ) + '" data-act="p-view" data-arg="' + v[ 0 ] + '" aria-pressed="' + ( v[ 0 ] === p.view ) + '">' + v[ 1 ] + '</button>';
			} ).join( '' ) + '</div>';
		var html = views + filtersHtml() + ( p.error ? note( 'error', p.error ) : '' ) +
			( p.catalogError ? note( 'warning', 'Distributor offers could not be read, so the sources column is empty: ' + p.catalogError ) : '' );
		if ( null === p.rows ) {
			setPane( html + '<p class="ffl-dc-muted">Loading products…</p>' );
			return;
		}
		html += bulkBarHtml() + ( p.rows.length ? ( listed ? listedTable() : catalogTable() ) + pagerHtml()
			: '<div class="ffl-ds-empty"><b>No products match.</b>' + ( listed ? 'Nothing listed matches these filters. Look in the Catalog to list something new.' : 'Change the filters and search again.' ) + '</div>' );
		setPane( html );
	}

	function filtersHtml() {
		var p = S.products;
		var f = p.filters;
		var input = function ( k, ph, type ) {
			return '<input type="' + ( type || 'search' ) + '" data-pf="' + k + '" value="' + esc( f[ k ] || '' ) + '" placeholder="' + esc( ph ) + '" aria-label="' + esc( ph ) + '">';
		};
		var parts = [ input( 'q', 'listed' === p.view ? 'Search title, item, SKU, brand' : 'Search title, SKU, UPC, brand' ), input( 'brand', 'Brand', 'text' ),
			'<select data-pf="distributor" aria-label="Distributor">' + houseOptions( f.distributor, 'listed' === p.view ? 'Sold from any distributor' : 'Any distributor' ) + '</select>' ];
		var sorts;
		if ( 'listed' === p.view ) {
			parts.push( '<select data-pf="view" aria-label="Show">' + options( [ [ '', 'All' ], [ 'listed', 'On the store or held' ], [ 'not_listed', 'Taken off' ], [ 'pinned', 'Pinned' ], [ 'ships_to_store', 'Ships to the store first' ], [ 'needs_attention', 'Needs attention' ], [ 'excluded', 'Has an excluded source' ] ], f.view ) + '</select>' );
			parts.push( '<select data-pf="listing_status" aria-label="Status">' + options( [ [ '', 'Any status' ], [ 'Active', 'On the store' ], [ 'Paused', 'Paused' ], [ 'Blocked', 'No price' ], [ 'Draft', 'Not on the store yet' ], [ 'Delisted', 'Taken off' ] ], f.listing_status ) + '</select>' );
			sorts = [ [ '', 'Item order' ], [ 'title', 'Title' ], [ 'brand', 'Brand' ], [ 'price', 'Price' ], [ 'qty', 'Stock shown' ], [ 'status', 'Status' ], [ 'distributor', 'Distributor' ], [ 'synced', 'Last update' ] ];
		} else {
			parts.push( '<select data-pf="product_class" aria-label="Product class">' + options( [ [ '', 'Any class' ] ].concat( CLASSES.map( function ( c ) {
				return [ c, 'Firearm' === c ? 'Any firearm' : c ];
			} ) ), f.product_class ) + '</select>' );
			parts.push( '<span class="ffl-dc-range">Cost ' + input( 'cost_min', 'min', 'number' ) + '–' + input( 'cost_max', 'max', 'number' ) + '</span>' );
			parts.push( '<label><input type="checkbox" data-pf="in_stock"' + ( f.in_stock ? ' checked' : '' ) + '> In stock</label>' );
			sorts = [ [ '', 'Catalog order' ], [ 'brand', 'Brand' ], [ 'cost', 'Lowest cost' ], [ 'qty', 'Most stock' ] ];
		}
		parts.push( '<select data-pf="__sort" aria-label="Sort">' + options( sorts.map( function ( s ) {
			return [ s[ 0 ], 'Sort: ' + s[ 1 ] ];
		} ), p.sortBy ) + '</select>' );
		if ( 'listed' === p.view ) {
			parts.push( '<select data-pf="__order" aria-label="Order">' + options( [ [ 'asc', 'Ascending' ], [ 'desc', 'Descending' ] ], p.sortOrder ) + '</select>' );
		}
		return '<form class="ffl-dc-filters" data-form="p-filters">' + parts.join( ' ' ) +
			' <button type="submit" class="button">Search</button>' +
			( Object.keys( f ).length || p.sortBy ? ' <button type="button" class="button-link" data-act="p-clear">Clear</button>' : '' ) + '</form>';
	}

	function readFilters() {
		var f = {};
		var sortBy = '';
		var sortOrder = 'asc';
		[].forEach.call( pane.querySelectorAll( '[data-pf]' ), function ( el ) {
			var k = el.getAttribute( 'data-pf' );
			var v = 'checkbox' === el.type ? ( el.checked ? 1 : '' ) : String( el.value ).trim();
			if ( '__sort' === k ) {
				sortBy = v;
			} else if ( '__order' === k ) {
				sortOrder = v || 'asc';
			} else if ( ! blank( v ) ) {
				f[ k ] = v;
			}
		} );
		return { filters: f, sortBy: sortBy, sortOrder: sortOrder };
	}

	function selectedIds() {
		return Object.keys( S.products.selected );
	}

	function rowId( r ) {
		return 'listed' === S.products.view ? r.item_code : r.key;
	}

	function checkbox( id ) {
		return '<input type="checkbox" data-pick="' + esc( id ) + '"' + ( S.products.selected[ id ] ? ' checked' : '' ) + ' aria-label="Select">';
	}

	function offerText( o ) {
		if ( ! o ) {
			return '—';
		}
		return esc( houseName( o.distributor ) ) + ' ' + cost( o.cost ) + ' · ' + count( o.qty ) + ' in stock';
	}

	function listedTable() {
		var p = S.products;
		var allOn = p.rows.every( function ( r ) {
			return p.selected[ rowId( r ) ];
		} );
		var rows = p.rows.map( function ( r ) {
			var tags = [];
			if ( r.rule_exempt ) {
				tags.push( 'Pinned' );
			}
			if ( r.price_locked ) {
				tags.push( 'Price held' );
			}
			if ( 'To Store' === r.fulfillment_mode ) {
				tags.push( 'Ships to the store first' );
			}
			if ( ( r.excluded_sources || [] ).length ) {
				tags.push( 'Excluded: ' + r.excluded_sources.map( houseName ).join( ', ' ) );
			}
			var cheaper = r.cheapest && r.offer && r.cheapest.distributor !== r.distributor && Number( r.cheapest.cost ) < Number( r.offer.cost )
				? '<div class="ffl-dc-hint">Cheaper at ' + offerText( r.cheapest ) + '</div>' : '';
			return '<tr>' +
				'<th scope="row" class="check-column">' + checkbox( r.item_code ) + '</th>' +
				'<td><button type="button" class="button-link ffl-dc-title" data-act="open" data-item="' + esc( r.item_code ) + '">' + esc( r.title ) + '</button>' +
					'<div class="ffl-dc-muted">' + esc( r.item_code ) + ( r.catalog_brand ? ' · ' + esc( r.catalog_brand ) : '' ) + '</div>' +
					( tags.length ? '<div class="ffl-dc-tags">' + tags.map( function ( t ) { return '<span>' + esc( t ) + '</span>'; } ).join( '' ) + '</div>' : '' ) + '</td>' +
				'<td>' + esc( houseName( r.distributor ) ) + ' <span class="ffl-ds-sku">' + esc( r.sku ) + '</span>' +
					'<div class="ffl-dc-muted">' + ( r.offer ? cost( r.offer.cost ) + ' · ' + count( r.offer.qty ) + ' in stock' : ( p.catalogError ? '' : 'not in the catalog now' ) ) + '</div>' + cheaper + '</td>' +
				'<td class="num">' + price( r.price ) + '</td>' +
				'<td class="num">' + ( blank( r.last_pushed_qty ) ? '—' : count( r.last_pushed_qty ) ) + '</td>' +
				'<td>' + pill( r.listing_status ) + ( r.last_error ? '<div class="ffl-dc-bad" title="' + esc( r.last_error ) + '">Last update failed</div>' : '' ) + '</td>' +
				'</tr>';
		} ).join( '' );
		return '<table class="widefat striped ffl-dc-table"><thead><tr>' +
			'<td class="check-column"><input type="checkbox" data-pick-page' + ( allOn ? ' checked' : '' ) + ' aria-label="Select this page"></td>' +
			'<th>Product</th><th>Sold from</th><th class="num">Website price</th><th class="num">Stock shown</th><th>Status</th></tr></thead><tbody>' + rows + '</tbody></table>';
	}

	function catalogTable() {
		var p = S.products;
		var allOn = p.rows.every( function ( r ) {
			return p.selected[ rowId( r ) ];
		} );
		var rows = p.rows.map( function ( r ) {
			var offers = ( r.offers || [] ).map( function ( o ) {
				var cheapest = r.cheapest && r.cheapest.distributor === o.distributor && r.cheapest.sku === o.sku;
				var why = o.excluded ? 'excluded' : ( o.hard_exclusion ? o.hard_exclusion : '' );
				return '<li class="' + ( why ? 'is-out' : '' ) + '">' + offerText( o ) + ( cheapest ? ' <span class="ffl-dc-pill is-ok">cheapest</span>' : '' ) +
					( why ? ' <span class="ffl-dc-muted">(' + esc( why ) + ')</span>' : '' ) + '</li>';
			} ).join( '' );
			var l = r.listing;
			return '<tr>' +
				'<th scope="row" class="check-column">' + checkbox( r.key ) + '</th>' +
				'<td><button type="button" class="button-link ffl-dc-title" data-act="open" data-key="' + esc( r.key ) + '">' + esc( r.title ) + '</button>' +
					'<div class="ffl-dc-muted">' + esc( r.manufacturer || '' ) + ( r.upc ? ' · UPC ' + esc( r.upc ) : '' ) + '</div></td>' +
				'<td><ul class="ffl-dc-offers">' + offers + '</ul></td>' +
				'<td class="num">' + price( r.price ) + ( l || blank( r.price ) ? '' : '<div class="ffl-dc-muted">if listed</div>' ) + '</td>' +
				'<td>' + pill( l ? l.listing_status : null ) + ( l && l.rule_exempt ? '<div class="ffl-dc-muted">Pinned</div>' : '' ) + '</td>' +
				'</tr>';
		} ).join( '' );
		return '<table class="widefat striped ffl-dc-table"><thead><tr>' +
			'<td class="check-column"><input type="checkbox" data-pick-page' + ( allOn ? ' checked' : '' ) + ' aria-label="Select this page"></td>' +
			'<th>Product</th><th>Distributor offers</th><th class="num">Website price</th><th>On the store</th></tr></thead><tbody>' + rows + '</tbody></table>';
	}

	function pagerHtml() {
		var p = S.products;
		var parts = [];
		if ( 'catalog' === p.view && ! p.sortBy ) {
			parts.push( '<button type="button" class="button" data-act="p-prev"' + ( p.cursors.length ? '' : ' disabled' ) + '>Previous</button>' );
			parts.push( '<button type="button" class="button" data-act="p-next"' + ( p.next ? '' : ' disabled' ) + '>Next</button>' );
			if ( ! blank( p.total ) ) {
				parts.push( '<span class="ffl-dc-muted">' + count( p.total ) + ' products</span>' );
			}
		} else {
			var to = p.start + p.rows.length;
			var more = blank( p.total ) ? p.rows.length === p.pageLength : to < p.total;
			parts.push( '<span class="ffl-dc-muted">' + count( p.start + 1 ) + '–' + count( to ) + ( blank( p.total ) ? '' : ' of ' + count( p.total ) ) + '</span>' );
			parts.push( '<button type="button" class="button" data-act="p-page" data-arg="' + Math.max( 0, p.start - p.pageLength ) + '"' + ( p.start > 0 ? '' : ' disabled' ) + '>Previous</button>' );
			parts.push( '<button type="button" class="button" data-act="p-page" data-arg="' + to + '"' + ( more ? '' : ' disabled' ) + '>Next</button>' );
		}
		return '<div class="ffl-dc-pager">' + parts.join( ' ' ) + '</div>';
	}

	var BULK = [
		[ 'list', 'List on the store' ],
		[ 'delist', 'Take off the store' ],
		[ 'pause', 'Pause' ],
		[ 'pin', 'Pin (rules leave them alone)' ],
		[ 'unpin', 'Unpin (rules decide)' ],
		[ 'ship_to_store', 'Ship to the store first' ],
		[ 'ship_direct', 'Ship direct to the buyer' ],
		[ 'set_markup', 'Set product markup %…' ],
		[ 'lock', 'Hold at the current price' ],
		[ 'unlock', 'Release the held price' ],
		[ 'push', 'Update on the store now' ],
		[ 'exclude_source', 'Never sell from…' ],
		[ 'include_source', 'Allow selling from again…' ],
	];

	/** A source action with no source chosen yet. */
	function needsSource( p ) {
		return SOURCE_ACTIONS.indexOf( p.bulkAction ) >= 0 && blank( p.bulkValue );
	}

	function bulkBarHtml() {
		var p = S.products;
		var n = selectedIds().length;
		var across = 'listed' === p.view && ! blank( p.total ) && p.total > p.rows.length
			? ' <button type="button" class="button-link" data-act="p-pick-all">Select all ' + count( p.total ) + ' matching</button>' : '';
		if ( ! S.canWrite ) {
			return '';
		}
		return '<div class="ffl-dc-bulk"><strong>' + count( n ) + ' selected</strong>' + across +
			( n ? ' <button type="button" class="button-link" data-act="p-pick-none">Clear selection</button>' : '' ) +
			' <select data-bulk-action aria-label="Bulk action"><option value="">Bulk action…</option>' + options( BULK, p.bulkAction ) + '</select>' +
			bulkValueHtml( p.bulkAction, p.bulkValue, S.houses ) +
			' <button type="button" class="button button-primary" data-act="p-bulk"' + ( n && p.bulkAction && ! needsSource( p ) ? '' : ' disabled' ) + '>Apply to ' + count( n ) + '</button></div>';
	}

	function bulkConfirm( action, n, value ) {
		var what = count( n ) + ' product(s)';
		var source = 'Store' === value ? 'the shop’s own stock' : houseName( value );
		var ask = {
			list: 'List ' + what + ' on the store?',
			delist: 'Take ' + what + ' off the store?',
			pause: 'Pause ' + what + '?',
			pin: 'Pin ' + what + ' so the rules leave them alone?',
			unpin: 'Unpin ' + what + ' so the rules decide them again?',
			ship_to_store: 'Ship ' + what + ' to the store first?',
			ship_direct: 'Ship ' + what + ' direct to the buyer?',
			set_markup: blank( value ) ? 'Clear the product markup on ' + what + '?' : 'Set a ' + value + '% markup on ' + what + '?',
			lock: 'Hold ' + what + ' at their current price?',
			unlock: 'Release the held price on ' + what + '?',
			push: 'Update ' + what + ' on the store now?',
			exclude_source: 'Never sell ' + what + ' from ' + source + '?',
			include_source: 'Allow ' + what + ' to be sold from ' + source + ' again?',
		}[ action ] || action + ' — ' + what + '?';
		var extra = {
			list: 'Each is listed from its cheapest distributor that may sell it. This runs in the background.',
			delist: 'They stay on the website at zero stock and are pinned, so the rules leave them alone. List them again to sell.',
			pause: 'They stay on the website at zero stock and are pinned, so the rules leave them alone.',
			set_markup: blank( value ) ? 'The box is empty, so they go back to the markup rules.' : 'Their website prices change with the next sync.',
			lock: 'A held price ignores cost and markup changes until it is released.',
			exclude_source: 'A product sold from there now must be taken off the store first.',
		}[ action ] || '';
		return ask + ( extra ? '\n\n' + extra : '' );
	}

	function runBulk() {
		var p = S.products;
		var ids = selectedIds();
		var action = p.bulkAction;
		var value = 'set_markup' === action || SOURCE_ACTIONS.indexOf( action ) >= 0 ? String( p.bulkValue || '' ).trim() : null;
		if ( ! ids.length || ! action || needsSource( p ) || ! window.confirm( bulkConfirm( action, ids.length, value ) ) ) {
			return;
		}
		var args = { action: action, value: value };
		args[ 'listed' === p.view ? 'item_codes' : 'keys' ] = ids;
		flash( 'info', 'Working on ' + count( ids.length ) + ' product(s)…' );
		post( 'product_bulk', args ).then( function ( res ) {
			var results = res.results || [];
			var failed = results.filter( function ( r ) { return ! r.ok; } );
			var done = results.length - failed.length;
			var head = ! done ? 'Nothing was changed.' : count( done ) + ' product(s) ' + ( 'list' === action || 'push' === action ? 'queued.' : 'updated.' );
			var tail = failed.length ? ' Not done: ' + failed.map( function ( f ) { return f.id + ' (' + ( f.error || 'no reason given' ) + ')'; } ).join( '; ' ) : '';
			flash( failed.length ? 'warning' : 'success', head + tail );
			p.selected = {};
			p.bulkAction = '';
			p.bulkValue = '';
			dropOverview();
			if ( ( res.runs || [] ).length ) {
				watchRuns( res.runs, 'Listing finished.', function ( o ) {
					flash( 'success' === o.kind && failed.length ? 'warning' : o.kind, head + tail + ' ' + o.text );
					if ( 'products' === S.tab && ! S.detail ) {
						loadProducts();
					}
				} );
			}
			loadProducts();
		} ).catch( function ( err ) {
			flash( 'error', fail( err ) );
		} );
	}

	/** Poll queued runs until each ends; `done(outcome)` once (see runsOutcome). */
	function watchRuns( runs, successText, done ) {
		var finals = [];
		var settle = function ( st ) {
			finals.push( st );
			if ( finals.length === runs.length ) {
				done( runsOutcome( finals, successText ) );
			}
		};
		runs.forEach( function poll( run ) {
			post( 'rules_apply_status', { run: run } ).then( function ( st ) {
				st = st || { status: 'unknown' };
				if ( ! st.done && 'unknown' !== st.status ) {
					setTimeout( function () { poll( run ); }, POLL_MS );
					return;
				}
				settle( st );
			} ).catch( function ( err ) {
				settle( { status: 'lost', error: fail( err ) } );
			} );
		} );
	}

	// ----------------------------------------------------------------- detail

	function openDetail( id ) {
		var dt = S.detail = { id: id, data: null, error: '' };
		var paint = function () {
			if ( S.detail === dt && 'products' === S.tab ) {
				renderDetail();
			}
		};
		if ( 'products' === S.tab ) {
			paint();
		} else {
			switchTab( 'products' );
		}
		post( 'product_detail', id ).then( function ( d ) {
			dt.data = d;
			// A catalog product the store lists answers with its listing: keep acting on that.
			if ( d.listing && d.listing.item_code && ! id.item_code ) {
				dt.id = { item_code: d.listing.item_code };
			}
			paint();
		} ).catch( function ( err ) {
			dt.error = fail( err );
			paint();
		} );
	}

	function renderDetail() {
		var dt = S.detail;
		var back = '<p><button type="button" class="button" data-act="back">← Back to the list</button></p>';
		if ( dt.error ) {
			setPane( back + note( 'error', dt.error ) );
			return;
		}
		if ( ! dt.data ) {
			setPane( back + '<p class="ffl-dc-muted">Loading the product…</p>' );
			return;
		}
		var d = dt.data;
		var l = d.listing;
		var pr = d.product || {};
		var status = l ? l.listing_status : null;
		var sold = l && 'Delisted' !== status;
		var head = '<div class="ffl-dc-head">' + ( pr.image_url ? '<img src="' + esc( pr.image_url ) + '" alt="" width="80">' : '' ) +
			'<div><h2>' + esc( pr.title || ( l && l.item_code ) || d.key ) + '</h2><p class="ffl-dc-muted">' +
			[ pr.manufacturer, pr.upc ? 'UPC ' + pr.upc : '', l ? 'Item ' + l.item_code : '' ].filter( Boolean ).map( esc ).join( ' · ' ) + '</p>' +
			'<p>' + pill( status ) + ( sold ? ' sold from <strong>' + esc( houseName( l.distributor ) ) + '</strong> <span class="ffl-ds-sku">' + esc( l.sku ) + '</span>' : '' ) +
			( l && l.rule_exempt ? ' · <strong>Pinned</strong> (rules leave it alone)' : '' ) + '</p>' +
			( l && l.last_error ? note( 'error', 'The last update to the store failed: ' + l.last_error ) : '' ) + '</div></div>';
		var err = d.catalog_error ? note( 'warning', 'Distributor offers could not be read right now: ' + d.catalog_error ) : '';
		setPane( back + head + err + detailActions( d ) + offersHtml( d ) + ladderHtml( d.explain ) + historyHtml( d.history ) );
	}

	function act( label, name, arg, primary ) {
		return '<button type="button" class="button' + ( primary ? ' button-primary' : '' ) + '" data-act="' + name + '"' +
			( undefined !== arg ? ' data-arg="' + esc( arg ) + '"' : '' ) + dis() + '>' + esc( label ) + '</button>';
	}

	function detailActions( d ) {
		var l = d.listing;
		var status = l ? l.listing_status : null;
		var buttons = [];
		if ( ! l || 'Delisted' === status ) {
			buttons.push( act( d.cheapest ? 'List on the store (from ' + houseName( d.cheapest.distributor ) + ')' : 'List on the store', 'd-status', 'Active', true ) );
		} else if ( 'Active' === status ) {
			buttons.push( act( 'Take off the store', 'd-status', 'Delisted' ), act( 'Pause', 'd-status', 'Paused' ) );
		} else if ( 'Paused' === status ) {
			buttons.push( act( 'Put back on sale', 'd-status', 'Active', true ), act( 'Take off the store', 'd-status', 'Delisted' ) );
		} else {
			buttons.push( act( 'List on the store', 'd-status', 'Active', true ), act( 'Take off the store', 'd-status', 'Delisted' ) );
		}
		buttons.push( l && l.rule_exempt ? act( 'Unpin (rules decide)', 'd-pin', '0' ) : act( l && 'Delisted' !== status ? 'Pin (rules leave it alone)' : 'Keep it off the store (pin)', 'd-pin', '1' ) );
		var edits = '';
		if ( l && 'Delisted' !== status ) {
			buttons.push( act( 'Update on the store now', 'd-bulk', 'push' ) );
			buttons.push( Number( l.price_locked ) ? act( 'Release the held price (' + price( l.locked_price ) + ')', 'd-bulk', 'unlock' ) : act( 'Hold at the current price (' + price( l.web_price ) + ')', 'd-bulk', 'lock' ) );
			edits = '<form class="ffl-dc-edit" data-form="d-edit"><label>Markup for this product (%) <input type="number" step="0.1" name="markup_override_pct" value="' +
				esc( blank( l.markup_override_pct ) || 0 === Number( l.markup_override_pct ) ? '' : l.markup_override_pct ) + '" placeholder="blank = the rules"' + dis() + '></label> ' +
				'<label>Ships <select name="fulfillment_mode"' + dis() + '>' + options( [ [ 'Direct', 'Direct to the buyer' ], [ 'To Store', 'To the store first' ] ], l.fulfillment_mode || 'Direct' ) + '</select></label> ' +
				'<button type="submit" class="button"' + dis() + '>Save changes</button></form>';
		}
		return '<div class="ffl-dc-actions">' + buttons.join( ' ' ) + '</div>' + edits;
	}

	function offersHtml( d ) {
		var l = d.listing;
		var sold = l && 'Delisted' !== l.listing_status;
		var excluded = ( l && l.excluded_sources ) || [];
		var seen = {};
		var rows = ( d.offers || [] ).map( function ( o ) {
			seen[ o.distributor ] = true;
			var flags = [];
			if ( o.current ) {
				flags.push( '<span class="ffl-dc-pill is-ok">sold from here</span>' );
			}
			if ( d.cheapest && d.cheapest.distributor === o.distributor && d.cheapest.sku === o.sku ) {
				flags.push( '<span class="ffl-dc-pill is-ok">cheapest</span>' );
			}
			if ( o.excluded ) {
				flags.push( '<span class="ffl-dc-pill is-bad">excluded</span>' );
			}
			if ( o.hard_exclusion ) {
				flags.push( '<span class="ffl-dc-muted">cannot be sold: ' + esc( o.hard_exclusion ) + '</span>' );
			}
			var feed = true === o.feed_stale ? '<span class="ffl-dc-bad">stale</span>' : ( false === o.feed_stale ? 'fresh' : 'unknown' );
			var buttons = [];
			if ( excluded.indexOf( o.distributor ) >= 0 ) {
				buttons.push( act( 'Allow again', 'd-include', o.distributor ) );
			} else if ( l && ! ( o.current && sold ) ) {
				buttons.push( act( 'Never sell from here', 'd-exclude', o.distributor ) );
			}
			if ( ! sold && ! o.excluded && ! o.hard_exclusion ) {
				buttons.push( act( 'List from here', 'd-list-from', o.distributor, ! d.cheapest || d.cheapest.distributor === o.distributor ) );
			}
			return '<tr><td>' + esc( houseName( o.distributor ) ) + ' <span class="ffl-ds-sku">' + esc( o.sku ) + '</span></td>' +
				'<td class="num">' + cost( o.cost ) + '</td><td class="num">' + count( o.qty ) + '</td><td class="num">' + price( o.map ) + '</td>' +
				'<td class="num">' + price( o.price ) + '</td><td>' + feed + '</td><td>' + flags.join( ' ' ) + '</td><td>' + buttons.join( ' ' ) + '</td></tr>';
		} ).join( '' );
		// A source excluded on the product that no longer offers it, and the shop's stock.
		var others = excluded.filter( function ( s ) { return ! seen[ s ] && 'Store' !== s; } ).map( function ( s ) {
			return '<tr><td>' + esc( houseName( s ) ) + '</td><td colspan="5" class="ffl-dc-muted">no offer now</td><td><span class="ffl-dc-pill is-bad">excluded</span></td><td>' + act( 'Allow again', 'd-include', s ) + '</td></tr>';
		} ).join( '' );
		var store = '';
		if ( l ) {
			var off = excluded.indexOf( 'Store' ) >= 0;
			store = '<tr><td>The shop’s own stock</td><td colspan="5" class="ffl-dc-muted">used when it is the cheapest source (automatic sourcing)</td><td>' +
				( off ? '<span class="ffl-dc-pill is-bad">excluded</span>' : '' ) + '</td><td>' + act( off ? 'Allow again' : 'Never sell from here', off ? 'd-include' : 'd-exclude', 'Store' ) + '</td></tr>';
		}
		var tip = ! l ? '<p class="ffl-dc-muted">Sources can be excluded once the product has been listed (or pinned off the store).</p>' : '';
		return '<h3>Sources</h3>' + ( rows || others || store ? '<table class="widefat striped ffl-dc-table"><thead><tr><th>Distributor</th><th class="num">Cost</th><th class="num">Stock</th><th class="num">MAP</th><th class="num">Would sell at</th><th>Feed</th><th></th><th></th></tr></thead><tbody>' +
			rows + others + store + '</tbody></table>' : '<p class="ffl-dc-muted">No distributor offers it right now.</p>' ) + tip;
	}

	function ladderHtml( view ) {
		if ( ! view ) {
			return '';
		}
		var won = false;
		var rows = ( view.steps || [] ).map( function ( s ) {
			var floor = 'min_profit' === s.level || 'map_floor' === s.level;
			var state = s.applied ? 'win' : ( won && ! floor ? 'never' : 'skip' );
			if ( s.applied && ! floor ) {
				won = true;
			}
			var body = s.applied ? '<strong>' + ( floor ? 'Applied' : 'This one' ) + '</strong> <code>' + esc( s.math || '' ) + '</code>' : ( 'skip' === state ? esc( s.reason || '' ) : 'Not reached' );
			return '<li class="is-' + state + '"><span>' + esc( sourceLabel( s.level ) ) + '</span> <span>' + body + '</span></li>';
		} ).join( '' );
		return '<h3>How the website price is worked out</h3><ol class="ffl-dc-ladder">' + rows + '</ol><p>Website price <strong>' + price( view.price ) + '</strong></p>';
	}

	function historyHtml( history ) {
		if ( ! ( history || [] ).length ) {
			return '';
		}
		return '<h3>History</h3><ul class="ffl-dc-history">' + history.map( function ( h ) {
			var text = String( h.content || '' ).replace( /<[^>]*>/g, ' ' ).replace( /\s+/g, ' ' ).trim();
			return '<li><span class="ffl-dc-muted">' + esc( when( h.creation ) ) + ' · ' + esc( h.owner || '' ) + '</span> ' + esc( text ) + '</li>';
		} ).join( '' ) + '</ul>';
	}

	function detailUpdate( changes, done, confirmText ) {
		var priced = 'Active' === changes.listing_status || changes.hasOwnProperty( 'markup_override_pct' );
		if ( confirmText && ! window.confirm( confirmText ) ) {
			return;
		}
		var dt = S.detail;
		var id = dt.id;
		flash( 'info', 'Saving…' );
		post( 'product_update', Object.assign( {}, id, { changes: changes } ) ).then( function ( res ) {
			flash( 'success', done + ( priced && res && ! blank( res.price ) && Number( res.price ) ? ' Website price ' + money( res.price ) + '.' : '' ) );
			afterChange( res && res.item_code ? { item_code: res.item_code } : id, dt );
		} ).catch( function ( err ) {
			flash( 'error', fail( err ) );
		} );
	}

	/**
	 * After a product change: the lists are out of date, and the product is read
	 * again — only if its detail (`dt`) is still what the operator is looking at.
	 * Someone who moved on to another tab or product is not pulled back.
	 */
	function afterChange( id, dt ) {
		S.products.rows = null;
		dropOverview();
		if ( S.detail === dt && 'products' === S.tab ) {
			openDetail( id );
		} else if ( ! S.detail && 'products' === S.tab ) {
			loadProducts(); // back on the list already: show the change there
		}
	}

	function detailBulk( action ) {
		var dt = S.detail;
		var l = dt.data.listing;
		post( 'product_bulk', { action: action, item_codes: [ l.item_code ] } ).then( function ( res ) {
			var r = ( res.results || [] )[ 0 ] || {};
			if ( ! r.ok ) {
				flash( 'error', r.error || 'The POS did not do it.' );
				return;
			}
			flash( 'success', {
				push: 'Queued: the store gets the latest price and stock in a moment.',
				lock: 'The price is held.',
				unlock: 'The held price is released; the rules price it again from the next sync.',
			}[ action ] || 'Done.' );
			afterChange( { item_code: l.item_code }, dt );
		} ).catch( function ( err ) {
			flash( 'error', fail( err ) );
		} );
	}

	// ================================================================== rules

	function loadRules( pick ) {
		var r = S.rules;
		return post( 'rules_get' ).then( function ( res ) {
			r.list = res.rules || [];
			var doc = r.list.filter( function ( d ) { return d.name === pick; } )[ 0 ] || null;
			editRule( doc || null, !! doc );
		} );
	}

	function editRule( doc, open ) {
		var r = S.rules;
		r.form = open ? ruleForm( doc ) : null;
		r.dirty = false;
		r.counts = null;
		countRule();
		if ( r.form ) {
			loadVocab( r.form.distributor );
		}
	}

	function loadVocab( house ) {
		var r = S.rules;
		if ( ! house || r.vocab[ house ] ) {
			return;
		}
		r.vocab[ house ] = { loading: true };
		post( 'catalog_vocab', { distributor: house } ).then( function ( v ) {
			r.vocab[ house ] = v || {};
			// Only the list: re-painting the form would take the cursor out of a field.
			// The rule form's pickers fill in (typed text and edits kept).
			if ( 'rules' === S.tab && r.form && pane.querySelector( 'form[data-form=rule]' ) ) {
				readRuleForm();
				renderRules();
			}
			// The pricing tab's brand and department pickers fill in (edits kept).
			if ( 'pricing' === S.tab && pane.querySelector( 'form[data-form=pricing]' ) ) {
				readPricingForm();
				renderPricing();
			}
		} ).catch( function () {
			delete r.vocab[ house ]; // not cached: the next edit of this rule asks again
		} );
	}

	// rules_count reads the catalog and can be slow: only the latest answer counts.
	var rulesCount = latest( function ( draft ) {
		return post( 'rules_count', { draft: draft } );
	} );

	function countRule() {
		var r = S.rules;
		rulesCount.cancel(); // the answer in flight describes a form that has moved on
		clearTimeout( r.timer );
		if ( ! r.form ) {
			return;
		}
		r.timer = setTimeout( function () {
			rulesCount( rulePayload( r.form ) ).then( function ( c ) {
				r.counts = c;
				renderRuleBar();
			} ).catch( function ( err ) {
				r.counts = { error: fail( err ) };
				renderRuleBar();
			} );
		}, 500 );
	}

	function renderRules() {
		var r = S.rules;
		if ( null === r.list || ! S.overview ) {
			loading( 'Loading the listing rules…' );
			Promise.all( [ S.overview ? null : loadOverview(), null === r.list ? loadRules() : null ] ).then( onTab( 'rules', renderRules ) ).catch( paintError( 'rules' ) );
			return;
		}
		var list = r.list.length ? '<table class="widefat striped ffl-dc-table"><thead><tr><th>Rule</th><th>For</th><th>Switched on</th><th></th></tr></thead><tbody>' +
			r.list.map( function ( d ) {
				var current = r.form && r.form.name === d.name;
				return '<tr' + ( current ? ' class="is-current"' : '' ) + '><td>' + esc( d.rule_name || d.name ) + '</td><td>' + esc( d.distributor ? houseName( d.distributor ) : 'Every distributor' ) + '</td>' +
					'<td>' + ( Number( d.enabled ) ? 'Yes' : 'No' ) + '</td><td><button type="button" class="button-link" data-act="r-edit" data-arg="' + esc( d.name ) + '">' + ( current ? 'Editing' : 'Edit' ) + '</button></td></tr>';
			} ).join( '' ) + '</tbody></table>'
			: '<div class="ffl-ds-empty"><b>No listing rules yet.</b>Nothing is listed or taken off automatically until a rule is switched on.</div>';
		setPane( '<p class="ffl-dc-muted">A product is listed when any switched-on rule selects it (from its cheapest distributor), and taken off when none does. Pinned products are never touched. A rule for one distributor reads only that distributor’s offers.</p>' +
			list + ( S.canWrite ? '<p><button type="button" class="button" data-act="r-new">New rule</button></p>' : '' ) +
			( r.form ? ruleFormHtml() + '<div data-rule-bar></div>' : '' ) +
			'<h2>Preview and apply</h2><div data-rule-preview></div>' );
		renderRuleBar();
		renderPreview();
	}

	function ruleFormHtml() {
		var f = S.rules.form;
		S.houses.forEach( function ( h ) {
			loadVocab( h.name ); // the brand list is every distributor's
		} );
		var area = function ( k, label, hint ) {
			return '<label class="ffl-dc-field"><span>' + esc( label ) + '</span><textarea rows="3" data-rf="' + k + '"' + dis() + '>' + esc( f[ k ] ) + '</textarea>' +
				( hint ? '<small>' + esc( hint ) + '</small>' : '' ) + '</label>';
		};
		var input = function ( k, label, hint ) {
			return '<label class="ffl-dc-field"><span>' + esc( label ) + '</span><input type="number" step="any" data-rf="' + k + '" value="' + esc( f[ k ] ) + '"' + dis() + '>' +
				( hint ? '<small>' + esc( hint ) + '</small>' : '' ) + '</label>';
		};
		// Brands and departments are picked, not typed: chips for what is chosen (the
		// value itself lives in a hidden textarea, one per line, as the rule stores it).
		var pick = function ( k, label, hint, depts ) {
			var chosen = lines( f[ k ] );
			var chips = chosen.map( function ( v, i ) {
				return '<span class="ffl-dc-chip">' + esc( depts ? deptLabel( f.distributor, v ) : v ) +
					( S.canWrite ? ' <button type="button" class="button-link" data-act="rf-chip-remove" data-arg="' + esc( k + '|' + i ) + '" aria-label="Remove ' + esc( v ) + '">×</button>' : '' ) + '</span>';
			} ).join( ' ' );
			var adder = depts
				? deptSelect( 'data-rf-add="' + k + '" aria-label="' + esc( label ) + '"', f.distributor, '', 'Pick a department' )
				: brandField( 'data-rf-add="' + k + '" aria-label="' + esc( label ) + '"', '' );
			return '<div class="ffl-dc-field"><span>' + esc( label ) + '</span>' +
				'<textarea hidden data-rf="' + k + '">' + esc( f[ k ] ) + '</textarea>' +
				'<div>' + ( chips || '<span class="ffl-dc-muted">None</span>' ) + '</div>' +
				( S.canWrite ? '<div>' + adder + ' <button type="button" class="button" data-act="rf-chip-add" data-arg="' + k + '">Add</button></div>' : '' ) +
				( hint ? '<small>' + esc( hint ) + '</small>' : '' ) + '</div>';
		};
		var classes = function ( k ) {
			return CLASSES.map( function ( c ) {
				return '<label><input type="checkbox" data-rf="' + k + '" value="' + esc( c ) + '"' + ( f[ k ].indexOf( c ) >= 0 ? ' checked' : '' ) + dis() + '> ' + esc( 'Firearm' === c ? 'Any firearm' : c ) + '</label>';
			} ).join( ' ' );
		};
		var ranges = ( f.department_cost_ranges || [] ).length ? note( 'info', 'This rule also has ' + f.department_cost_ranges.length + ' per-department cost range(s). They are kept as they are; edit them in the POS Drop-ship Center.' ) : '';
		return '<form class="ffl-dc-rule" data-form="rule">' + brandList() + '<h2>' + esc( f.name ? 'Edit rule' : 'New rule' ) + '</h2>' +
			'<div class="ffl-dc-grid">' +
			'<label class="ffl-dc-field"><span>Rule name</span><input type="text" data-rf="rule_name" value="' + esc( f.rule_name ) + '"' + dis() + '></label>' +
			'<label class="ffl-dc-field"><span>For</span><select data-rf="distributor"' + dis() + '>' + houseOptions( f.distributor, 'Every distributor', namedDistributors( S.rules.list ) ) + '</select><small>Every distributor: any distributor’s offer can match.</small></label>' +
			'<label class="ffl-dc-field"><span><input type="checkbox" data-rf="enabled"' + ( f.enabled ? ' checked' : '' ) + dis() + '> Switched on</span></label>' +
			'</div>' +
			'<fieldset><legend>Only these product classes (none ticked = every class)</legend>' + classes( 'include_classes' ) + '</fieldset>' +
			'<fieldset><legend>Never these product classes</legend>' + classes( 'exclude_classes' ) + '</fieldset>' +
			'<div class="ffl-dc-grid ffl-dc-pairs">' +
			pick( 'include_brands', 'Only these brands', 'None = every brand.' ) +
			pick( 'exclude_brands', 'Never these brands' ) +
			pick( 'include_departments', 'Only these departments', 'A rule for one distributor only.', true ) +
			pick( 'exclude_departments', 'Never these departments', 'A rule for one distributor only.', true ) +
			'</div>' +
			'<div class="ffl-dc-grid">' +
			input( 'cost_min', 'Dealer cost from ($)', 'Blank = no floor.' ) + input( 'cost_max', 'Dealer cost up to ($)', 'Blank = no ceiling.' ) +
			input( 'min_quantity_to_list', 'List only with at least this many in stock at the distributor' ) +
			'</div>' + ranges +
			'<div class="ffl-dc-grid ffl-dc-pairs">' +
			area( 'include_skus', 'Only these distributor SKUs', 'Filled in = nothing else is selected. A rule for one distributor only.' ) +
			area( 'exclude_skus', 'Never these distributor SKUs', 'A rule for one distributor only.' ) +
			area( 'include_upcs', 'Only these UPCs', 'Filled in = nothing else is selected.' ) +
			area( 'exclude_upcs', 'Never these UPCs' ) +
			'</div>' +
			'<div class="ffl-dc-grid">' +
			input( 'mass_delist_threshold_pct', 'Safety brake: stop a run that would take down more than this % of the listings' ) +
			input( 'mass_list_threshold', 'Safety brake: stop a run that would add more than this many new listings (0 = off)' ) +
			'</div></form>';
	}

	function renderRuleBar() {
		var el = pane.querySelector( '[data-rule-bar]' );
		var r = S.rules;
		if ( ! el || ! r.form ) {
			return;
		}
		var c = r.counts;
		var text = ! c ? 'Counting matches…' : ( c.error ? 'Could not count: ' + c.error : ( c.broad
			? 'This rule narrows nothing down, so it is not counted live — Preview counts it.'
			: count( c.matched ) + ' catalog product(s) match this rule' + ( r.dirty ? ' as edited' : '' ) + ' — ' + count( c.matched_and_listed ) + ' already listed.' ) );
		el.innerHTML = '<div class="ffl-dc-rulebar"><span>' + esc( text ) + '</span> ' +
			( S.canWrite ? '<button type="button" class="button button-primary" data-act="r-save"' + ( canSaveRule( r, S.canWrite ) ? '' : ' disabled' ) + '>' + ( r.saving ? 'Saving…' : 'Save rule' ) + '</button> ' : '' ) +
			'<button type="button" class="button" data-act="r-cancel">' + ( r.dirty ? 'Discard changes' : 'Close' ) + '</button> ' +
			( S.canWrite && r.form.name ? '<button type="button" class="button-link ffl-dc-danger" data-act="r-delete">Delete rule</button>' : '' ) + '</div>';
	}

	function readRuleForm() {
		var f = S.rules.form;
		[ 'include_classes', 'exclude_classes' ].forEach( function ( k ) {
			f[ k ] = [];
		} );
		[].forEach.call( pane.querySelectorAll( '[data-rf]' ), function ( el ) {
			var k = el.getAttribute( 'data-rf' );
			if ( 'enabled' === k ) {
				f.enabled = el.checked ? 1 : 0;
			} else if ( 'checkbox' === el.type ) {
				if ( el.checked ) {
					f[ k ].push( el.value );
				}
			} else {
				f[ k ] = el.value;
			}
		} );
	}

	function previewRules() {
		var r = S.rules;
		r.progress = null;
		r.preview = { loading: true };
		renderPreview();
		post( 'rules_preview', r.dirty && r.form ? { draft: rulePayload( r.form ) } : {} ).then( function ( plan ) {
			r.preview = plan;
			r.stale = false;
			renderPreview();
		} ).catch( function ( err ) {
			r.preview = { error: fail( err ) };
			renderPreview();
		} );
	}

	/** Why Apply cannot run now, or ''. The POS checks all of it again. */
	function applyBlockedNow() {
		return applyBlocked( S.rules, S.canWrite, houseName );
	}

	function renderPreview() {
		var el = pane.querySelector( '[data-rule-preview]' );
		var r = S.rules;
		if ( ! el ) {
			return;
		}
		var p = r.preview;
		var progress = r.progress ? note( r.progress.kind, r.progress.text ) : '';
		var button = '<p><button type="button" class="button" data-act="r-preview">' + ( r.dirty ? 'Preview with this unsaved rule' : 'Preview what the rules would do' ) + '</button></p>';
		if ( ! p ) {
			el.innerHTML = button + progress;
			return;
		}
		if ( p.loading ) {
			el.innerHTML = '<p class="ffl-dc-muted">Working out what the rules would do… (this reads the whole catalog)</p>';
			return;
		}
		if ( p.error ) {
			el.innerHTML = button + note( 'error', p.error ) + progress;
			return;
		}
		var auto = ( p.to_switch || [] ).filter( function ( s ) { return ! s.requires_confirm; } );
		var big = [ [ ( p.to_list || [] ).length, 'go on the store' ], [ ( p.to_delist || [] ).length, 'come off the store' ], [ auto.length, 'switch to ship-to-store' ], [ ( p.to_review || [] ).length, 'held for review' ] ]
			.map( function ( b ) { return '<div class="ffl-dc-tile"><b>' + count( b[ 0 ] ) + '</b><span>' + esc( b[ 1 ] ) + '</span></div>'; } ).join( '' );
		var sample = function ( rows, title, line ) {
			return ( rows || [] ).length ? '<details><summary>' + esc( title ) + ' (' + count( rows.length ) + ')</summary><ul>' + rows.slice( 0, 50 ).map( function ( x ) {
				return '<li>' + line( x ) + '</li>';
			} ).join( '' ) + ( rows.length > 50 ? '<li>…and ' + count( rows.length - 50 ) + ' more</li>' : '' ) + '</ul></details>' : '';
		};
		var brakes = [];
		if ( p.braked ) {
			brakes.push( 'This takes ' + count( p.to_delist.length ) + ' of ' + count( p.active_total ) + ' listings off the store — more than the ' + p.threshold + '% safety brake.' );
		}
		if ( p.list_braked ) {
			brakes.push( 'This adds ' + count( p.to_list.length ) + ' new listings — more than the safety brake of ' + count( p.list_threshold ) + '.' );
		}
		var blocked = applyBlockedNow();
		el.innerHTML = button + ( p.draft ? note( 'warning', 'This preview includes your UNSAVED rule. Save it to apply.' ) : '' ) +
			( r.stale ? note( 'warning', 'The rules changed since this preview.' ) : '' ) +
			'<div class="ffl-dc-tiles">' + big + '</div>' +
			'<p class="ffl-dc-muted">' + count( p.skipped_pinned ) + ' pinned left alone · ' + count( p.unchanged ) + ' unchanged · ' + count( p.total_after ) + ' on the store afterwards · worked out ' + esc( when( p.computed_at ) ) + '</p>' +
			sample( p.to_list, 'Going on the store', function ( x ) { return esc( houseName( x.distributor ) ) + ' <span class="ffl-ds-sku">' + esc( x.sku ) + '</span> ' + esc( x.model || x.title || '' ) + ' ' + cost( x.cost ); } ) +
			sample( p.to_delist, 'Coming off the store', function ( x ) { return esc( x.item_code || x.sku ) + ' — ' + esc( reasonText( x.reason ) ); } ) +
			sample( auto, 'Switching to ship-to-store', function ( x ) { return esc( x.item_code || x.sku ); } ) +
			sample( p.to_review, 'Held for review (a person decides)', function ( x ) { return esc( houseName( x.distributor ) ) + ' <span class="ffl-ds-sku">' + esc( x.sku ) + '</span> — ' + esc( reasonText( x.reason ) ) + ( x.conflict ? ' (' + esc( x.conflict ) + ')' : '' ); } ) +
			( brakes.length ? note( 'warning', brakes.join( ' ' ) + ' Apply asks you to confirm the numbers.' ) : '' ) +
			'<p><button type="button" class="button button-primary" data-act="r-apply"' + ( blocked ? ' disabled' : '' ) + '>Apply</button> <span class="ffl-dc-muted">' + esc( blocked ) + '</span></p>' + progress;
	}

	function applyRules() {
		var r = S.rules;
		var p = r.preview;
		if ( ! p || applyBlockedNow() ) {
			return;
		}
		var text = 'Apply the listing rules now?\n\n' + count( p.to_list.length ) + ' product(s) go on the store and ' + count( p.to_delist.length ) + ' come off.';
		if ( p.braked || p.list_braked ) {
			text += '\n\nThis is past a safety brake. Confirm only if these numbers are what you expect.';
		}
		if ( ! window.confirm( text ) ) {
			return;
		}
		var args = { rules_fingerprint: p.rules_fingerprint };
		if ( p.braked ) {
			args.override_delist_count = p.to_delist.length;
		}
		if ( p.list_braked ) {
			args.override_list_count = p.to_list.length;
		}
		r.progress = { kind: 'info', text: 'Starting…' };
		r.running = true;
		renderPreview();
		post( 'rules_apply', args ).then( function ( res ) {
			if ( ! res || ! res.run ) {
				r.running = false;
				r.progress = { kind: 'warning', text: 'Nothing was applied — a safety brake is still holding this run. Preview again.' };
				renderPreview();
				return;
			}
			r.progress = { kind: 'info', text: 'Working in the background — you can leave this page; the result will be in the Log tab.' };
			renderPreview();
			watchRuns( [ res.run ], 'The rules have been applied.', function ( o ) {
				r.running = false;
				r.progress = o;
				r.preview = null;
				dropOverview();
				S.products.rows = null;
				if ( 'rules' === S.tab ) {
					renderPreview();
				}
			} );
		} ).catch( function ( err ) {
			r.running = false;
			r.progress = { kind: 'error', text: fail( err ) };
			renderPreview();
		} );
	}

	// ================================================================ pricing

	function loadPricing() {
		return post( 'pricing_settings_get' ).then( function ( view ) {
			S.pricing.saved = view || {};
			S.pricing.form = null;
			S.stock.form = null;
		} );
	}

	function pricingForm() {
		if ( ! S.pricing.form ) {
			S.pricing.form = buildPricingForm( S.pricing.saved );
		}
		return S.pricing.form;
	}

	var ROUNDING = [ [ 'none', 'No rounding' ], [ '.99', 'End in .99' ], [ 'whole', 'Whole dollars' ] ];

	function field( attr, value, type, extra ) {
		return '<input type="' + ( type || 'number' ) + '" step="any" ' + attr + ' value="' + esc( blank( value ) ? '' : value ) + '"' + ( extra || '' ) + dis() + '>';
	}

	/** Every brand the loaded distributors carry, commonest first (one <datalist>). */
	function brandList() {
		var seen = {};
		Object.keys( S.rules.vocab ).forEach( function ( house ) {
			( S.rules.vocab[ house ].brands || [] ).forEach( function ( b ) {
				seen[ b.name ] = ( seen[ b.name ] || 0 ) + Number( b.count || 0 );
			} );
		} );
		var names = Object.keys( seen ).sort( function ( a, b ) {
			return seen[ b ] - seen[ a ] || a.localeCompare( b );
		} );
		return '<datalist id="ffl-dc-brands">' + names.map( function ( n ) {
			return '<option value="' + esc( n ) + '">' + esc( n + ' (' + count( seen[ n ] ) + ')' ) + '</option>';
		} ).join( '' ) + '</datalist>';
	}

	/** "20 Sights / Lasers" for a department code the distributor carries, else the code. */
	function deptLabel( house, code ) {
		var d = ( ( house && S.rules.vocab[ house ] || {} ).departments || [] ).filter( function ( x ) {
			return String( x.code ) === String( code );
		} )[ 0 ];
		return d && d.name ? d.code + ' ' + d.name : code;
	}

	/** A brand box that offers the catalog's brands as you type or open it. */
	function brandField( attr, value ) {
		return field( attr, value, 'text', ' list="ffl-dc-brands" placeholder="Pick a brand" autocomplete="off"' );
	}

	/**
	 * The departments the rule's distributor carries (codes differ per house, so a
	 * rule for every distributor has none to pick). A saved value the list lacks —
	 * a pattern, or a department gone from the catalog — stays selectable.
	 */
	function deptSelect( attr, house, value, anyLabel ) {
		var vocab = house ? S.rules.vocab[ house ] : null;
		var pairs = [ [ '', house ? ( anyLabel || 'Any department' ) : 'Pick a distributor to choose one' ] ].concat(
			( vocab && vocab.departments || [] ).map( function ( d ) {
				return [ d.code, d.code + ( d.name ? ' ' + d.name : '' ) + ' (' + count( d.count ) + ')' ];
			} ) );
		if ( ! blank( value ) && ! pairs.some( function ( p ) {
			return String( p[ 0 ] ) === String( value );
		} ) ) {
			pairs.push( [ value, value ] );
		}
		var locked = house || ! blank( value ) ? '' : ' disabled';
		return '<select ' + attr + locked + dis() + '>' + options( pairs, value || '' ) + '</select>';
	}

	function renderPricing() {
		if ( ! S.pricing.saved || ! S.overview ) {
			loading( 'Loading the pricing setup…' );
			Promise.all( [ S.overview ? null : loadOverview(), S.pricing.saved ? null : loadPricing() ] ).then( onTab( 'pricing', renderPricing ) ).catch( paintError( 'pricing' ) );
			return;
		}
		var f = pricingForm();
		var v = f.before;
		var houses = ( v.houses || [] ).map( function ( h ) {
			var e = f.houses[ h.name ];
			var own = !! e.override_dropship_defaults;
			var locked = own ? '' : ' disabled';
			return '<tr><td>' + esc( h.distributor_name || h.name ) + '</td>' +
				'<td><label><input type="checkbox" data-ph="' + esc( h.name ) + '" data-k="use_global"' + ( own ? '' : ' checked' ) + dis() + '> Use the global defaults</label></td>' +
				'<td>' + field( 'data-ph="' + esc( h.name ) + '" data-k="default_markup_pct" aria-label="Markup %"', own ? e.default_markup_pct : f.defaults.default_markup_pct, 'number', locked ) + '</td>' +
				'<td><select data-ph="' + esc( h.name ) + '" data-k="default_rounding" aria-label="Rounding"' + locked + dis() + '>' + options( ROUNDING, own ? e.default_rounding : f.defaults.default_rounding ) + '</select></td></tr>';
		} ).join( '' );
		// Every distributor a rule names is offered, drop-ship or not, so an untouched
		// row reads back as the rule it is.
		var named = namedDistributors( ( v.rules || [] ).concat( f.rules ) );
		// Brands and departments are picked from the catalog (catalog_vocab, one read
		// per distributor, shared with the listing rules): a typed brand that matches
		// nothing silently prices nothing.
		( v.houses || [] ).forEach( function ( h ) {
			loadVocab( h.name );
		} );
		var classOpts = [ [ '', 'Any' ] ].concat( ( v.product_classes || CLASSES ).map( function ( c ) { return [ c, c ]; } ) );
		var rules = f.rules.map( function ( r, i ) {
			var cell = function ( k, type, ph ) {
				return '<td>' + field( 'data-pr="' + i + '" data-k="' + k + '" aria-label="' + esc( ph || k.replace( /_/g, ' ' ) ) + '"', 'number' === type && Number( r[ k ] ) === 0 ? '' : r[ k ], type, ph ? ' placeholder="' + esc( ph ) + '"' : '' ) + '</td>';
			};
			// The live match count sits under the brand: a rule that matches nothing is
			// usually a misspelt brand, and the hint names the likely one.
			var matches = blank( r.match_count ) ? '' : '<div class="' + ( Number( r.match_count ) ? 'ffl-dc-muted' : 'ffl-dc-hint' ) + '">' + count( r.match_count ) + ' match' + ( 1 === Number( r.match_count ) ? '' : 'es' ) +
				( r.nearest_brand ? ' — did you mean ' + esc( r.nearest_brand ) + '?' : '' ) + '</div>';
			return '<tr><td><select data-pr="' + i + '" data-k="distributor" aria-label="Distributor"' + dis() + '>' + houseOptions( r.distributor || '', 'Every distributor', named ) + '</select></td>' +
				'<td>' + brandField( 'data-pr="' + i + '" data-k="brand" aria-label="Brand"', r.brand ) + matches + '</td>' +
				'<td>' + deptSelect( 'data-pr="' + i + '" data-k="dept_pattern" aria-label="Department"', r.distributor, r.dept_pattern ) + '</td>' +
				'<td><select data-pr="' + i + '" data-k="product_class" aria-label="Product class"' + dis() + '>' + options( classOpts, r.product_class || '' ) + '</select></td>' +
				cell( 'cost_min', 'number', '' ) + cell( 'cost_max', 'number', '' ) + cell( 'markup_pct', 'number', '' ) + cell( 'markup_flat', 'number', '' ) + cell( 'min_profit', 'number', '' ) +
				'<td><select data-pr="' + i + '" data-k="rounding" aria-label="Rounding"' + dis() + '>' + options( ROUNDING, r.rounding || '.99' ) + '</select></td>' +
				cell( 'note', 'text', 'Note' ) +
				'<td>' + ( S.canWrite ? '<button type="button" class="button-link ffl-dc-danger" data-act="pr-remove" data-arg="' + i + '" aria-label="Remove this rule">×</button>' : '' ) + '</td></tr>';
		} ).join( '' );
		setPane( '<form data-form="pricing">' + brandList() +
			'<h2>Global defaults</h2><p class="ffl-dc-muted">Used for a product no markup rule matches and that has no MAP or MSRP.</p>' +
			'<div class="ffl-dc-grid"><label class="ffl-dc-field"><span>Default markup %</span>' + field( 'data-pd="default_markup_pct"', f.defaults.default_markup_pct ) + '</label>' +
			'<label class="ffl-dc-field"><span>Rounding</span><select data-pd="default_rounding"' + dis() + '>' + options( ROUNDING, f.defaults.default_rounding ) + '</select></label>' +
			'<label class="ffl-dc-field"><span>Minimum profit $</span>' + field( 'data-pd="default_min_profit"', f.default_min_profit ) + '<small>No price goes below cost plus this. 0 = none.</small></label></div>' +
			'<h2>Per distributor</h2><p class="ffl-dc-muted">Untick “Use the global defaults” to give a distributor its own markup and rounding. The same switch covers its stock settings.</p>' +
			'<table class="widefat striped ffl-dc-table"><thead><tr><th>Distributor</th><th></th><th>Markup %</th><th>Rounding</th></tr></thead><tbody>' + houses + '</tbody></table>' +
			'<h2>Markup rules</h2><p class="ffl-dc-muted">The most specific rule wins: brand, then department, then product class, then a rule for the distributor, then cost tiers. Under each brand: how many catalog offers the rule matches.</p>' +
			'<div class="ffl-dc-scroll"><table class="widefat striped ffl-dc-table ffl-dc-compact"><thead><tr><th>For</th><th>Brand</th><th>Department</th><th>Class</th><th>Cost from</th><th>Cost below</th><th>Markup %</th><th>+ $</th><th>Min profit</th><th>Rounding</th><th>Note</th><th></th></tr></thead><tbody>' +
			( rules || '<tr><td colspan="12" class="ffl-dc-muted">No markup rules: prices come from MAP, then MSRP, then the default markup.</td></tr>' ) + '</tbody></table></div>' +
			( S.canWrite ? '<p><button type="button" class="button" data-act="pr-add">Add a markup rule</button></p>' : '' ) +
			'<h2>Brand MAP modes</h2><p class="ffl-dc-muted">Set per brand under <a href="admin.php?page=ffl-core-map&amp;tab=rules">OpenGunstore → MAP Pricing → Rules</a>.</p>' +
			( S.canWrite ? '<p class="ffl-dc-savebar"><button type="submit" class="button button-primary">Save pricing</button> <button type="button" class="button" data-act="pricing-reset">Discard changes</button></p>' : '' ) +
			'</form>' );
	}

	function readPricingForm() {
		var f = pricingForm();
		[].forEach.call( pane.querySelectorAll( '[data-pd]' ), function ( el ) {
			var k = el.getAttribute( 'data-pd' );
			if ( 'default_min_profit' === k ) {
				f.default_min_profit = el.value;
			} else {
				f.defaults[ k ] = el.value;
			}
		} );
		[].forEach.call( pane.querySelectorAll( '[data-ph]' ), function ( el ) {
			var h = f.houses[ el.getAttribute( 'data-ph' ) ];
			var k = el.getAttribute( 'data-k' );
			if ( 'use_global' === k ) {
				h[ OVERRIDE ] = el.checked ? 0 : 1;
			} else if ( ! el.disabled ) {
				h[ k ] = el.value;
			}
		} );
		[].forEach.call( pane.querySelectorAll( '[data-pr]' ), function ( el ) {
			f.rules[ Number( el.getAttribute( 'data-pr' ) ) ][ el.getAttribute( 'data-k' ) ] = el.value;
		} );
		return f;
	}

	/** Flip a house onto its own values: it starts from the values in force (the global ones). */
	function toggleHouse( form, name, useGlobal, globals ) {
		var h = form.houses[ name ];
		h[ OVERRIDE ] = useGlobal ? 0 : 1;
		if ( ! useGlobal ) {
			Object.keys( globals ).forEach( function ( k ) {
				h[ k ] = globals[ k ];
			} );
		}
	}

	function savePricing() {
		var f = readPricingForm();
		var payload = pricingPayload( f.before, f );
		if ( ! Object.keys( payload ).length ) {
			flash( 'info', 'Nothing changed, so nothing was saved.' );
			return;
		}
		if ( ! window.confirm( 'Save the pricing?\n\nEvery listed product is re-priced in the background; changed prices reach the store with the next sync.' ) ) {
			return;
		}
		flash( 'info', 'Saving…' );
		post( 'pricing_settings_save', { payload: payload } ).then( function ( view ) {
			S.pricing.saved = view || {};
			S.pricing.form = null;
			// The override switch is shared with stock: rebuild that form from the new
			// values — unless it holds edits of its own, which it keeps.
			if ( ! stockTouched( S.stock.form ) ) {
				S.stock.form = null;
			}
			dropOverview();
			flash( 'success', 'Pricing saved. Listed products are being re-priced in the background.' );
			onTab( 'pricing', renderPricing )();
		} ).catch( function ( err ) {
			flash( 'error', fail( err ) );
		} );
	}

	// ================================================================== stock

	/** Built once, when the tab first shows; a save compares with what it was built from. */
	function stockForm() {
		if ( ! S.stock.form ) {
			S.stock.form = buildStockForm( ( S.overview || {} ).distributors, ( S.pricing.saved || {} ).defaults );
		}
		return S.stock.form;
	}

	function renderStock() {
		if ( ! S.pricing.saved || ! S.overview ) {
			loading( 'Loading the stock settings…' );
			Promise.all( [ S.overview ? null : loadOverview(), S.pricing.saved ? null : loadPricing() ] ).then( onTab( 'stock', renderStock ) ).catch( paintError( 'stock' ) );
			return;
		}
		var f = stockForm();
		var g = f.defaults;
		var check = function ( attr, on, extra ) {
			return '<input type="checkbox" ' + attr + ( on ? ' checked' : '' ) + ( extra || '' ) + dis() + '>';
		};
		var rows = Object.keys( f.houses ).map( function ( name ) {
			var d = { name: name, distributor_name: houseName( name ) };
			var h = f.houses[ d.name ];
			var own = !! h[ OVERRIDE ];
			var locked = own ? '' : ' disabled';
			var at = function ( k ) {
				return own ? h[ k ] : g[ k ];
			};
			var attr = function ( k ) {
				return 'data-sh="' + esc( d.name ) + '" data-k="' + k + '" aria-label="' + esc( k.replace( /_/g, ' ' ) ) + '"';
			};
			return '<tr><td>' + esc( d.distributor_name ) + '</td>' +
				'<td><label>' + check( attr( 'use_global' ), ! own ) + ' Use the global defaults</label></td>' +
				'<td>' + field( attr( 'safety_buffer' ), at( 'safety_buffer' ), 'number', locked ) + '</td>' +
				'<td>' + field( attr( 'display_cap' ), at( 'display_cap' ), 'number', locked ) + '</td>' +
				'<td>' + check( attr( 'zero_stock_when_feed_stale' ), Number( at( 'zero_stock_when_feed_stale' ) ), locked ) + '</td>' +
				'<td>' + field( attr( 'lead_days_min' ), h.lead_days_min ) + ' – ' + field( attr( 'lead_days_max' ), h.lead_days_max ) + '</td></tr>';
		} ).join( '' );
		setPane( '<form data-form="stock">' +
			'<h2>Global defaults</h2><p class="ffl-dc-muted">How much of a distributor’s stock the website shows. The next sync (every 15 minutes) publishes a change.</p>' +
			'<div class="ffl-dc-grid"><label class="ffl-dc-field"><span>Safety buffer</span>' + field( 'data-sd="safety_buffer"', g.safety_buffer ) + '<small>Units held back from the store.</small></label>' +
			'<label class="ffl-dc-field"><span>Display cap</span>' + field( 'data-sd="display_cap"', g.display_cap ) + '<small>Most units the store shows. 0 = no cap.</small></label>' +
			'<label class="ffl-dc-field"><span>' + check( 'data-sd="zero_stock_when_feed_stale"', Number( g.zero_stock_when_feed_stale ) ) + ' Show zero stock when the feed is stale</span></label></div>' +
			'<h2>Per distributor</h2><p class="ffl-dc-muted">Untick “Use the global defaults” to give a distributor its own buffer, cap and stale-feed setting (the same switch covers its pricing). Lead time is always the distributor’s own: the business days the store promises for a drop-shipped order.</p>' +
			'<table class="widefat striped ffl-dc-table"><thead><tr><th>Distributor</th><th></th><th>Safety buffer</th><th>Display cap</th><th>Zero when stale</th><th>Lead time (days)</th></tr></thead><tbody>' + rows + '</tbody></table>' +
			( S.canWrite ? '<p class="ffl-dc-savebar"><button type="submit" class="button button-primary">Save stock settings</button> <button type="button" class="button" data-act="stock-reset">Discard changes</button></p>' : '' ) +
			'</form>' );
	}

	function readStockForm() {
		var f = stockForm();
		[].forEach.call( pane.querySelectorAll( '[data-sd]' ), function ( el ) {
			f.defaults[ el.getAttribute( 'data-sd' ) ] = 'checkbox' === el.type ? ( el.checked ? 1 : 0 ) : el.value;
		} );
		[].forEach.call( pane.querySelectorAll( '[data-sh]' ), function ( el ) {
			var h = f.houses[ el.getAttribute( 'data-sh' ) ];
			var k = el.getAttribute( 'data-k' );
			if ( 'use_global' === k ) {
				h[ OVERRIDE ] = el.checked ? 0 : 1;
			} else if ( ! el.disabled ) {
				h[ k ] = 'checkbox' === el.type ? ( el.checked ? 1 : 0 ) : el.value;
			}
		} );
		return f;
	}

	function saveStock() {
		if ( S.stock.saving ) {
			return;
		}
		var todo = stockSaves( readStockForm() );
		var globals = todo.globals;
		if ( ! Object.keys( globals ).length && ! todo.houses.length ) {
			flash( 'info', 'Nothing changed, so nothing was saved.' );
			return;
		}
		if ( ! window.confirm( 'Save the stock settings?\n\nThe next sync publishes the new stock numbers to the store.' ) ) {
			return;
		}
		S.stock.saving = true;
		flash( 'info', 'Saving…' );
		var form = S.stock.form;
		var failed = [];
		var saved = [];
		var globalsSaved = false;
		var ok = false;
		// The global defaults first, so a distributor switched onto its own values
		// in the same save starts from the new ones; the distributors together.
		( Object.keys( globals ).length ? post( 'pricing_settings_save', { payload: { defaults: globals } } ).then( function ( view ) {
			globalsSaved = true;
			S.pricing.saved = view || S.pricing.saved; // the pricing form keeps its own `before`
		} ) : Promise.resolve() ).then( function () {
			return Promise.all( todo.houses.map( function ( x ) {
				return post( 'stock_settings_save', { distributor: x[ 0 ], payload: x[ 1 ] } ).then( function () {
					saved.push( x[ 0 ] );
				}, function ( err ) {
					failed.push( houseName( x[ 0 ] ) + ': ' + fail( err ) );
				} );
			} ) );
		} ).then( function () {
			ok = ! failed.length;
			if ( ok ) {
				flash( 'success', 'Stock settings saved. The store shows the new numbers after the next sync.' );
			} else {
				flash( 'error', 'Not saved — ' + failed.join( ' ' ) + ' The rest was saved. Your edits are still here: fix them and save again.' );
			}
		}, function ( err ) {
			flash( 'error', 'The global defaults were not saved, so nothing was: ' + fail( err ) + ' Your edits are still here.' );
		} ).then( function () {
			S.stock.saving = false;
			dropOverview();
			if ( ok ) {
				S.stock.form = null; // rebuilt from what is saved now
			} else {
				settleStockForm( form, globalsSaved, saved ); // keep the edits; a retry sends what is still unsaved
			}
			var flipped = todo.houses.some( function ( x ) {
				return OVERRIDE in x[ 1 ] && saved.indexOf( x[ 0 ] ) >= 0;
			} );
			if ( flipped && ! pricingTouched( S.pricing.form ) ) {
				// The switch is shared with pricing: an untouched pricing form is rebuilt.
				S.pricing.saved = null;
				S.pricing.form = null;
			}
			onTab( 'stock', renderStock )();
		} );
	}

	// ==================================================================== log

	var fetchLog = latest( function ( house ) {
		return post( 'log', house ? { distributor: house } : {} );
	} );

	function renderLog() {
		var lg = S.log;
		if ( ! S.overview ) {
			loading();
			loadOverview().then( onTab( 'log', renderLog ) ).catch( paintError( 'log' ) );
			return;
		}
		if ( ! lg.data ) {
			loading( 'Loading the log…' );
			// A slower answer for the distributor picked before never overwrites this one.
			fetchLog( lg.distributor ).then( function ( data ) {
				lg.data = data || {};
				onTab( 'log', renderLog )();
			} ).catch( paintError( 'log' ) );
			return;
		}
		var d = lg.data;
		var runs = ( d.runs || [] ).map( function ( r ) {
			var fails = r.failures || [];
			return '<tr><td>' + esc( when( r.started_at ) ) + '</td><td>' + esc( 'Operator' === r.source ? 'Bulk list' : 'Listing rules' ) + ( 'all' === r.scope ? ' (every distributor)' : '' ) + '</td>' +
				'<td>' + esc( r.status ) + ( r.braked ? ' — stopped by a safety brake' : '' ) + '</td>' +
				'<td class="num">+' + count( r.listed ) + ' / −' + count( r.delisted ) + '</td>' +
				'<td>' + ( fails.length ? '<details><summary>' + count( fails.length ) + ' failed</summary><ul>' + fails.slice( 0, 50 ).map( function ( x ) {
					return '<li>' + esc( x.sku || x.item_code || '' ) + ' — ' + esc( x.error || '' ) + '</li>';
				} ).join( '' ) + '</ul></details>' : '—' ) + '</td></tr>';
		} ).join( '' );
		var errors = ( d.errors || [] ).map( function ( e ) {
			return '<tr><td><button type="button" class="button-link" data-act="open" data-item="' + esc( e.item_code ) + '">' + esc( e.item_code ) + '</button></td><td>' + esc( houseName( e.distributor ) ) + ' <span class="ffl-ds-sku">' + esc( e.sku ) + '</span></td>' +
				'<td>' + pill( e.listing_status ) + '</td><td>' + esc( e.last_error ) + '</td><td>' + esc( when( e.modified ) ) + '</td></tr>';
		} ).join( '' );
		var log = ( d.error_log || [] ).map( function ( e ) {
			return '<li><span class="ffl-dc-muted">' + esc( when( e.creation ) ) + '</span> ' + esc( e.title ) + '</li>';
		} ).join( '' );
		setPane( '<p><label>Distributor <select data-log-house>' + houseOptions( lg.distributor, 'Every distributor' ) + '</select></label> <button type="button" class="button" data-act="log-reload">Refresh</button> <span class="ffl-dc-muted">Times are the POS’s clock.</span></p>' +
			'<h2>Rule runs and bulk lists</h2>' + ( runs ? '<table class="widefat striped ffl-dc-table"><thead><tr><th>Started</th><th>What</th><th>Result</th><th class="num">On / off</th><th>Failures</th></tr></thead><tbody>' + runs + '</tbody></table>' : '<p class="ffl-dc-muted">No runs yet.</p>' ) +
			'<h2>Products whose last update to the store failed</h2>' + ( errors ? '<table class="widefat striped ffl-dc-table"><thead><tr><th>Item</th><th>Sold from</th><th>Status</th><th>Error</th><th>When</th></tr></thead><tbody>' + errors + '</tbody></table>' : '<p class="ffl-dc-muted">None.</p>' ) +
			'<h2>POS error log (last 7 days)</h2>' + ( log ? '<ul class="ffl-dc-history">' + log + '</ul><p class="ffl-dc-muted">The full entries are in the POS Error Log.</p>' : '<p class="ffl-dc-muted">Nothing logged.</p>' ) );
	}

	// ================================================================= events

	var ACTIONS = {
		reload: function () {
			dropOverview();
			render();
		},
		jump: function ( el ) {
			var j = JSON.parse( el.getAttribute( 'data-arg' ) || '{}' );
			if ( j.tab ) {
				switchTab( j.tab );
				return;
			}
			resetProducts( 'listed', j.filters || {}, j.sortBy, j.sortOrder );
			S.detail = null;
			switchTab( 'products' );
		},
		'p-view': function ( el ) {
			resetProducts( el.getAttribute( 'data-arg' ), {} );
			renderProducts();
		},
		'p-clear': function () {
			resetProducts( S.products.view, {} );
			renderProducts();
		},
		'p-page': function ( el ) {
			S.products.start = Number( el.getAttribute( 'data-arg' ) ) || 0;
			loadProducts();
		},
		'p-next': function () {
			var p = S.products;
			p.cursors.push( p.cursor );
			p.cursor = p.next;
			loadProducts();
		},
		'p-prev': function () {
			var p = S.products;
			p.cursor = p.cursors.pop() || null;
			loadProducts();
		},
		'p-pick-none': function () {
			S.products.selected = {};
			renderProducts();
		},
		'p-pick-all': function () {
			var p = S.products;
			post( 'products_listed', { filters: p.filters, sort_by: p.sortBy || null, sort_order: p.sortOrder, names_only: 1 } ).then( function ( res ) {
				( res.item_codes || [] ).forEach( function ( c ) {
					p.selected[ c ] = true;
				} );
				if ( res.total > ( res.item_codes || [] ).length ) {
					flash( 'warning', 'Selected the first ' + count( res.limit ) + ' of ' + count( res.total ) + ' — a bulk action takes at most ' + count( res.limit ) + ' at a time.' );
				}
				if ( 'products' === S.tab && ! S.detail ) {
					renderProducts();
				}
			} ).catch( function ( err ) {
				flash( 'error', fail( err ) );
			} );
		},
		'p-bulk': runBulk,
		open: function ( el ) {
			var item = el.getAttribute( 'data-item' );
			openDetail( item ? { item_code: item } : { key: el.getAttribute( 'data-key' ) } );
		},
		back: function () {
			S.detail = null;
			flash( '', '' );
			renderProducts();
		},
		'd-status': function ( el ) {
			var status = el.getAttribute( 'data-arg' );
			var l = S.detail.data.listing;
			var text = {
				Active: l && 'Paused' === l.listing_status ? [ 'Put back on sale.', null ] : [ 'Listed on the store.', null ],
				Delisted: [ 'Taken off the store. It stays on the website at zero stock, pinned so the rules leave it alone.', 'Take this product off the store?\n\nIt stays on the website at zero stock and is pinned, so the rules leave it alone.' ],
				Paused: [ 'Paused. It stays on the website at zero stock.', 'Pause this product?\n\nIt stays on the website at zero stock until you put it back on sale.' ],
			}[ status ];
			detailUpdate( { listing_status: status }, text[ 0 ], text[ 1 ] );
		},
		'd-list-from': function ( el ) {
			var house = el.getAttribute( 'data-arg' );
			detailUpdate( { listing_status: 'Active', distributor: house }, 'Listed from ' + houseName( house ) + '.' );
		},
		'd-pin': function ( el ) {
			var on = '1' === el.getAttribute( 'data-arg' );
			detailUpdate( { rule_exempt: on ? 1 : 0 }, on ? 'Pinned: the listing rules leave it alone.' : 'Unpinned: the listing rules decide it again from the next run.' );
		},
		'd-exclude': function ( el ) {
			var s = el.getAttribute( 'data-arg' );
			var name = 'Store' === s ? 'the shop’s own stock' : houseName( s );
			detailUpdate( { exclude_sources: [ s ] }, 'It will never be sold from ' + name + '.', 'Never sell this product from ' + name + '?\n\nYou can allow it again here at any time.' );
		},
		'd-include': function ( el ) {
			var s = el.getAttribute( 'data-arg' );
			detailUpdate( { include_sources: [ s ] }, ( 'Store' === s ? 'The shop’s own stock' : houseName( s ) ) + ' may sell it again.' );
		},
		'd-bulk': function ( el ) {
			detailBulk( el.getAttribute( 'data-arg' ) );
		},
		'r-new': function () {
			if ( S.rules.dirty && ! window.confirm( 'Discard the unsaved changes to this rule?' ) ) {
				return;
			}
			S.rules.form = ruleForm( { rule_name: 'New listing rule', min_quantity_to_list: 1 } );
			S.rules.dirty = true;
			S.rules.counts = null;
			renderRules();
			countRule();
		},
		'r-edit': function ( el ) {
			var name = el.getAttribute( 'data-arg' );
			if ( S.rules.dirty && ! window.confirm( 'Discard the unsaved changes to this rule?' ) ) {
				return;
			}
			editRule( S.rules.list.filter( function ( d ) { return d.name === name; } )[ 0 ], true );
			renderRules();
		},
		'r-cancel': function () {
			if ( S.rules.dirty && ! window.confirm( 'Discard the unsaved changes to this rule?' ) ) {
				return;
			}
			editRule( null, false );
			if ( S.rules.preview && S.rules.preview.draft ) {
				S.rules.preview = null;
			}
			renderRules();
		},
		'r-save': function () {
			var r = S.rules;
			readRuleForm();
			if ( ! canSaveRule( r, S.canWrite ) ) {
				return; // a second click while the first save is on its way
			}
			// One save at a time: a new rule has no name yet, so two would create two rules.
			r.saving = true;
			renderRuleBar();
			post( 'rules_save', { payload: rulePayload( r.form ) } ).then( function ( res ) {
				flash( 'success', 'Rule saved. Preview to see what it would do, then Apply.' );
				r.stale = !! r.preview;
				// Saved: even if the reload below fails, a second Save updates this rule.
				r.form.name = res.name;
				r.dirty = false;
				return loadRules( res.name );
			} ).then( function () {
				r.saving = false;
				onTab( 'rules', renderRules )();
			}, function ( err ) {
				r.saving = false;
				flash( 'error', fail( err ) );
				renderRuleBar();
			} );
		},
		'r-delete': function () {
			var r = S.rules;
			if ( ! window.confirm( 'Delete the rule “' + ( r.form.rule_name || r.form.name ) + '”?\n\nProducts it listed stay on the store until the next Apply decides them.' ) ) {
				return;
			}
			post( 'rules_delete', { name: r.form.name } ).then( function () {
				flash( 'success', 'Rule deleted. Preview and Apply to take off what only it listed.' );
				r.stale = !! r.preview;
				return loadRules();
			} ).then( onTab( 'rules', renderRules ) ).catch( function ( err ) {
				flash( 'error', fail( err ) );
			} );
		},
		'r-preview': function () {
			if ( S.rules.form ) {
				readRuleForm();
			}
			previewRules();
		},
		'r-apply': applyRules,
		'rf-chip-add': function ( el ) {
			var k = el.getAttribute( 'data-arg' );
			var box = pane.querySelector( '[data-rf-add="' + k + '"]' );
			var v = box ? box.value.trim() : '';
			readRuleForm();
			var have = lines( S.rules.form[ k ] );
			if ( v && have.indexOf( v ) < 0 ) {
				S.rules.form[ k ] = have.concat( [ v ] ).join( '\n' );
				pane.querySelector( '[data-rf="' + k + '"]' ).value = S.rules.form[ k ];
				ruleEdited( true );
			}
		},
		'rf-chip-remove': function ( el ) {
			var arg = el.getAttribute( 'data-arg' ).split( '|' );
			readRuleForm();
			var have = lines( S.rules.form[ arg[ 0 ] ] );
			have.splice( Number( arg[ 1 ] ), 1 );
			pane.querySelector( '[data-rf="' + arg[ 0 ] + '"]' ).value = have.join( '\n' );
			ruleEdited( true );
		},
		'pr-add': function () {
			readPricingForm().rules.push( { distributor: '', rounding: '.99' } );
			renderPricing();
		},
		'pr-remove': function ( el ) {
			readPricingForm().rules.splice( Number( el.getAttribute( 'data-arg' ) ), 1 );
			renderPricing();
		},
		'pricing-reset': function () {
			S.pricing.form = null;
			flash( '', '' );
			renderPricing();
		},
		'stock-reset': function () {
			S.stock.form = null;
			flash( '', '' );
			renderStock();
		},
		'log-reload': function () {
			S.log.data = null;
			renderLog();
		},
	};

	root.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( '[data-dc-tab-link]' );
		if ( link && root.contains( link ) ) {
			e.preventDefault();
			if ( 'products' === link.getAttribute( 'data-dc-tab-link' ) ) {
				S.detail = null;
			}
			switchTab( link.getAttribute( 'data-dc-tab-link' ) );
			return;
		}
		var el = e.target.closest( '[data-act]' );
		if ( ! el || ! root.contains( el ) || el.disabled ) {
			return;
		}
		e.preventDefault();
		var fn = ACTIONS[ el.getAttribute( 'data-act' ) ];
		if ( fn ) {
			fn( el );
		}
	} );

	root.addEventListener( 'submit', function ( e ) {
		var form = e.target.getAttribute( 'data-form' );
		if ( ! form ) {
			return;
		}
		e.preventDefault();
		if ( 'p-filters' === form ) {
			var got = readFilters();
			resetProducts( S.products.view, got.filters, got.sortBy, got.sortOrder );
			renderProducts();
		} else if ( 'd-edit' === form ) {
			var l = S.detail.data.listing;
			var edits = changed(
				{ markup_override_pct: Number( l.markup_override_pct ) ? l.markup_override_pct : '', fulfillment_mode: l.fulfillment_mode || 'Direct' },
				{ markup_override_pct: e.target.elements.markup_override_pct.value, fulfillment_mode: e.target.elements.fulfillment_mode.value },
				[ 'markup_override_pct', 'fulfillment_mode' ]
			);
			if ( ! Object.keys( edits ).length ) {
				flash( 'info', 'Nothing changed.' );
				return;
			}
			if ( edits.hasOwnProperty( 'markup_override_pct' ) ) {
				edits.markup_override_pct = num( edits.markup_override_pct );
			}
			detailUpdate( edits, 'Saved.' );
		} else if ( 'pricing' === form ) {
			savePricing();
		} else if ( 'stock' === form ) {
			saveStock();
		}
	} );

	root.addEventListener( 'change', function ( e ) {
		var el = e.target;
		var p = S.products;
		if ( el.hasAttribute( 'data-pick' ) ) {
			if ( el.checked ) {
				p.selected[ el.getAttribute( 'data-pick' ) ] = true;
			} else {
				delete p.selected[ el.getAttribute( 'data-pick' ) ];
			}
			renderProducts();
		} else if ( el.hasAttribute( 'data-pick-page' ) ) {
			p.rows.forEach( function ( r ) {
				if ( el.checked ) {
					p.selected[ rowId( r ) ] = true;
				} else {
					delete p.selected[ rowId( r ) ];
				}
			} );
			renderProducts();
		} else if ( el.hasAttribute( 'data-bulk-action' ) ) {
			p.bulkAction = el.value;
			p.bulkValue = '';
			renderProducts();
		} else if ( el.hasAttribute( 'data-bulk-value' ) ) {
			p.bulkValue = el.value;
			if ( 'SELECT' === el.tagName ) {
				renderProducts(); // Apply waits for a source
			}
		} else if ( el.hasAttribute( 'data-log-house' ) ) {
			S.log.distributor = el.value;
			S.log.data = null;
			renderLog();
		} else if ( 'use_global' === el.getAttribute( 'data-k' ) && el.hasAttribute( 'data-ph' ) ) {
			var pf = readPricingForm();
			toggleHouse( pf, el.getAttribute( 'data-ph' ), el.checked, { default_markup_pct: pf.defaults.default_markup_pct, default_rounding: pf.defaults.default_rounding } );
			renderPricing();
		} else if ( 'use_global' === el.getAttribute( 'data-k' ) && el.hasAttribute( 'data-sh' ) ) {
			var sf = readStockForm();
			toggleHouse( sf, el.getAttribute( 'data-sh' ), el.checked, sf.defaults );
			renderStock();
		} else if ( el.hasAttribute( 'data-rf' ) ) {
			ruleEdited( 'distributor' === el.getAttribute( 'data-rf' ) );
		} else if ( el.hasAttribute( 'data-pr' ) && 'distributor' === el.getAttribute( 'data-k' ) ) {
			// Its departments are that distributor's: a department picked for another no longer applies.
			var rf = readPricingForm();
			rf.rules[ Number( el.getAttribute( 'data-pr' ) ) ].dept_pattern = '';
			renderPricing();
		}
	} );

	root.addEventListener( 'keydown', function ( e ) {
		var k = 'Enter' === e.key && e.target.getAttribute( 'data-rf-add' );
		if ( k ) {
			e.preventDefault();
			var add = pane.querySelector( '[data-act="rf-chip-add"][data-arg="' + k + '"]' );
			if ( add ) {
				add.click();
			}
		}
	} );

	root.addEventListener( 'input', function ( e ) {
		if ( e.target.hasAttribute( 'data-bulk-value' ) ) {
			S.products.bulkValue = e.target.value; // no repaint: the cursor stays in the box
			return;
		}
		if ( e.target.hasAttribute( 'data-rf' ) && 'checkbox' !== e.target.type && 'SELECT' !== e.target.tagName ) {
			ruleEdited( false );
		}
	} );

	function ruleEdited( rerender ) {
		var r = S.rules;
		readRuleForm();
		r.dirty = true; // blocks Apply as unsaved; the preview still describes the saved rules
		if ( rerender ) {
			loadVocab( r.form.distributor );
			renderRules();
		} else {
			renderRuleBar();
			renderPreview();
		}
		countRule();
	}

	render();
}() );
