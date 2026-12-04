/**
 * Distributor ship restrictions — the metabox's per-line panel (spec §33).
 *
 * A relay, not a decision layer. Every word shown here is authored by
 * ConsoleData::ship_restriction() on the server and arrives in the view model;
 * this file chooses markup and nothing else. That split is load-bearing rather
 * than stylistic, because of what the two families of codes have to say:
 *
 *   blocking — the distributor will not drop-ship into the area. The copy says so.
 *   permit   — it drop-ships normally; the RECEIVER needs a permit (hi-capacity
 *              magazine, SOTS, assault weapon, short barrel). The copy names the
 *              permit and never mentions a refusal, because there isn't one.
 *
 * Which family a code belongs to is decided by the POS per row (`blocks`); no
 * distributor's code table lives here.
 *
 * Those sentences are deliberately not interchangeable, so a renderer that could
 * compose its own would be one refactor away from folding both into a single
 * "⚠ restricted" template and telling the operator the wrong thing.
 *
 * The one rule to keep in mind while editing:
 *
 *   **Never ask `blocked_dropship` whether to render the rows.**
 *
 * `blocked_dropship = false` with a non-empty `matches` is the normal case for a
 * permit-only item: it ships today, and "needs an SOTS licence" is precisely
 * what the operator has to go and verify. Gating the list on that flag hides it
 * on exactly the lines that ship. The server already answers the render question
 * directly — `has_notices` — and that is the only field to ask.
 *
 * Lives in its own file (rather than inside dropship-console.js) so it can be
 * unit-tested against the shipped asset; the console script is a DOM-bound IIFE
 * that exports nothing.
 *
 * @package FflCore
 */
window.fflDs = window.fflDs || {};

/**
 * The first selected line the POS will not auto drop-ship, or null.
 *
 * Drives the Create gate (§33.2 clause 2), mirroring how a selected To Store
 * row already stops the direct lane while leaving "Order to store" live.
 *
 * **It follows `auto_dropship` and nothing else.** Gating on "this line has
 * restrictions" would be the two-families mistake one level up: a permit-only
 * line has a non-empty `matches` and drop-ships perfectly well, so that version
 * would freeze the direct lane for every hi-capacity magazine heading to
 * Colorado. `unknown` does not gate either — a POS predating the field has not
 * refused anything, it has simply never been asked.
 *
 * @param {Object} selection rowKey → pick (carries lineIdx).
 * @param {Array}  lines     The view model's lines.
 * @return {{text: string}|null}
 */
window.fflDs.autoDropshipBlocker = function ( selection, lines ) {
	var hit = null;
	Object.keys( selection || {} ).forEach( function ( key ) {
		if ( hit ) {
			return;
		}
		var pick = selection[ key ] || {};
		var line = ( lines || [] )[ pick.lineIdx ];
		if ( line && 'no' === line.auto_dropship ) {
			hit = { text: ( line.auto_dropship_notice || {} ).bar_text || '' };
		}
	} );
	return hit;
};

/**
 * Split a create/check payload into one list per distributor, in first-seen
 * order. Selections without a distributor form their own group.
 *
 * @param {Array} selections `{distributor, sku, ...}` each.
 * @return {Array<Array>}
 */
window.fflDs.groupByDistributor = function ( selections ) {
	var order = [], byKey = {};
	( selections || [] ).forEach( function ( sel ) {
		var key = sel && sel.distributor ? String( sel.distributor ) : '';
		if ( ! byKey.hasOwnProperty( key ) ) {
			byKey[ key ] = [];
			order.push( key );
		}
		byKey[ key ].push( sel );
	} );
	return order.map( function ( k ) { return byKey[ k ]; } );
};

/**
 * Which selected skus a live `check_availability` answer did NOT clear.
 *
 * `rows` is the provider's list: `{sku, qty, cost, available}` per line, where
 * `available` already folds in "orderable and qty >= wished". A selected sku
 * missing from the answer counts as short — silence is not stock.
 *
 * @param {Array} selections The create/check payload: `{sku, qty, ...}` each.
 * @param {Array} rows       The POS answer.
 * @return {Array<string>} skus that are short, in selection order.
 */
window.fflDs.recheckShortfall = function ( selections, rows ) {
	var bySku = {};
	( Array.isArray( rows ) ? rows : [] ).forEach( function ( r ) {
		if ( r && r.sku ) {
			bySku[ String( r.sku ) ] = r;
		}
	} );
	var short = [];
	( selections || [] ).forEach( function ( sel ) {
		var sku = sel && sel.sku ? String( sel.sku ) : '';
		if ( ! sku ) {
			return;
		}
		var row = bySku[ sku ];
		if ( ! row || true !== row.available ) {
			short.push( sku );
		}
	} );
	return short;
};

/**
 * The restriction panel for one line, or '' when there is nothing to say.
 *
 * @param {Object} line One entry from the view model's `lines`.
 * @return {string} HTML.
 */
window.fflDs.restrictionHtml = function ( line ) {
	var esc = window.fflDs.esc;
	var panel = ( line && line.ship_restriction ) || null;
	if ( ! panel ) {
		return '';
	}

	// `has_notices` is the server's answer to "is there anything to show", and
	// it counts rows — NOT the blocked flag. See the file header. A refused
	// line with no rows says nothing here: its reason shows beside the disabled
	// Create button once the line is picked.
	if ( ! panel.has_notices && ! panel.unverified ) {
		return '';
	}

	function rowHtml( row ) {
		var meta = [ row.level_label, row.place ].filter( Boolean ).map( esc ).join( ' · ' );
		var code = row.code
			? '<span class="ffl-ds-restrict__code" title="Distributor restriction code">' + esc( row.code ) + '</span>'
			: '';

		return '<li class="ffl-ds-restrict__row is-' + esc( row.tone ) + '">' +
			'<span class="ffl-ds-restrict__tag">' + esc( row.tone_label ) + '</span>' +
			'<span class="ffl-ds-restrict__where">' + meta + code + '</span>' +
			// Relayed verbatim. An absent sentence stays absent — the badge, the
			// place and the code already carry the actionable part, and a
			// substitute sentence would be this file inventing policy.
			( row.text ? '<span class="ffl-ds-restrict__text">' + esc( row.text ) + '</span>' : '' ) +
			'</li>';
	}

	function listHtml( rows, extraClass ) {
		if ( ! rows || ! rows.length ) {
			return '';
		}
		return '<ul class="ffl-ds-restrict__list' + ( extraClass ? ' ' + extraClass : '' ) + '">' +
			rows.map( rowHtml ).join( '' ) + '</ul>';
	}

	// The heading names the house whose feed answered (server-resolved); when
	// the view could not tell, it says "Distributor" rather than guessing one.
	var head = '<p class="ffl-ds-restrict__head">' + esc( panel.distributor || 'Distributor' ) + ' shipping restrictions' +
		( panel.destination ? ' · ' + esc( panel.destination ) : '' ) +
		'</p>';

	// An empty headline means "no banner" (POS contract §2.4) — not "compose one".
	var headline = panel.headline
		? '<p class="ffl-ds-restrict__headline">' + esc( panel.headline ) + '</p>'
		: '';

	// The county third state gets its own block and its own heading. Woo orders
	// carry no county and the distributor resolves it from the zip, so these rows are neither
	// a hit nor a miss; showing them among the confirmed ones would assert a
	// match we cannot prove, and dropping them would hide a real risk.
	var unconfirmed = '';
	if ( panel.unconfirmed && panel.unconfirmed.length ) {
		unconfirmed =
			'<p class="ffl-ds-restrict__subhead">Could not be confirmed for this address</p>' +
			listHtml( panel.unconfirmed, 'ffl-ds-restrict__list--unconfirmed' );
	}

	// The null third state: the check did not run. Grey, and worded as a failure
	// to confirm — never as a clean bill of health.
	var unverified = panel.unverified && panel.unverified_text
		? '<p class="ffl-ds-restrict__note is-unverified">' + esc( panel.unverified_text ) + '</p>'
		: '';

	var tone = 'yes' === panel.checked_blocked ? ' is-blocking' : '';

	return '<div class="ffl-ds-restrict' + tone + '">' +
		head + headline +
		listHtml( panel.notices ) +
		unconfirmed + unverified +
		'</div>';
};
