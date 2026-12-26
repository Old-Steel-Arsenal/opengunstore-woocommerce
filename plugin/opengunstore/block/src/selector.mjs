/**
 * Pure decisions behind the checkout FFL selector (FflWidget.jsx): what the
 * one search box holds, which delivery modes are offered, which mixed-cart
 * sentence applies, and whether the chosen dealer is still in sight.
 * Dependency-free so node --test covers them (plugin/tests/js/selector.test.mjs);
 * the copy for each answer lives in FflWidget.jsx, where __() is available.
 */

/**
 * Upper-case ASCII letters only, like PHP's strtoupper(). String#toUpperCase
 * would turn "ß" into "SS" and invent license characters the server never sees.
 *
 * @param {string} s Input.
 * @return {string} Input with a–z upper-cased.
 */
function asciiUpper( s ) {
	return s.replace( /[a-z]/g, ( c ) => c.toUpperCase() );
}

/** Mirrors OrderMeta::LICENSE_REGEX. */
const LICENSE_RE = /^\d-\d{2}-\d{3}-\d{2}-[0-9A-Za-z]{2}-\d{5}$/;

/** Mirrors the pattern AjaxHandler::normalize_license() builds. */
const LICENSE_IN_TEXT_RE = new RegExp(
	'(?<![0-9A-Z])' +
		[
			'(\\d)',
			'(\\d{2})',
			'(\\d{3})',
			'(\\d{2})',
			'([0-9A-Z]{2})',
			'(\\d{5})',
		].join( '[^0-9A-Z]*' ) +
		'(?![0-9A-Z])'
);

/**
 * The FFL number in what a shopper typed, dashed, or '' when there is none.
 * Port of AjaxHandler::normalize_license(), the server's rule: lenient about
 * separators, case and labels around the 15 characters, strict about the
 * characters. The server still normalizes and validates what is sent; this
 * copy only decides which search to run.
 *
 * @param {unknown} typed Raw field value.
 * @return {string} Canonical dashed license, or ''.
 */
export function normalizeLicense( typed ) {
	if ( typeof typed !== 'string' ) {
		return '';
	}
	const m = asciiUpper( typed.slice( 0, 200 ) ).match( LICENSE_IN_TEXT_RE );
	if ( ! m ) {
		return '';
	}
	const license = m.slice( 1, 7 ).join( '-' );
	return LICENSE_RE.test( license ) ? license : '';
}

/**
 * What the "ZIP or FFL number" box holds.
 *
 * A ZIP is five digits (a ZIP+4 searches its first five). Anything the server
 * would read as an FFL number is a license lookup, sent as typed — the server
 * re-normalizes it. Everything else is rejected before a request is made.
 *
 * @param {unknown} raw Field value.
 * @return {{kind:'zip',zip:string}|{kind:'license',license:string}|{kind:'invalid'}}
 *         The search to run.
 */
export function classifySearchInput( raw ) {
	const typed = typeof raw === 'string' ? raw.trim() : '';
	const zip = typed.match( /^(\d{5})(?:-\d{4})?$/ );
	if ( zip ) {
		return { kind: 'zip', zip: zip[ 1 ] };
	}
	if ( normalizeLicense( typed ) ) {
		return { kind: 'license', license: typed };
	}
	return { kind: 'invalid' };
}

/**
 * Whether to offer in-store pickup: a pickup FFL number is configured AND the
 * core Ship/Pickup toggle itself is on the page. The last five are the
 * toggle's own render conditions (checkout-shipping-method-block), so the
 * Pick up segment never shows without the toggle it stays in sync with.
 *
 * @param {Object}  g
 * @param {string}  g.pickupLicense        ffl_core_in_store_pickup_license.
 * @param {boolean} g.shippingEnabled      wcSettings shippingEnabled.
 * @param {boolean} g.shippingMethodsExist wcSettings shippingMethodsExist.
 * @param {boolean} g.localPickupEnabled   wcSettings localPickupEnabled.
 * @param {boolean} g.needsShipping        Cart needs shipping.
 * @param {boolean} g.cartCollectable      cartIsCollectable() of the rates.
 * @return {boolean} True when the Pick up mode is offered.
 */
export function pickupOffered( {
	pickupLicense,
	shippingEnabled,
	shippingMethodsExist,
	localPickupEnabled,
	needsShipping,
	cartCollectable,
} ) {
	return (
		Boolean( pickupLicense ) &&
		Boolean( shippingEnabled ) &&
		Boolean( shippingMethodsExist ) &&
		Boolean( localPickupEnabled ) &&
		Boolean( needsShipping ) &&
		Boolean( cartCollectable )
	);
}

/**
 * The delivery modes offered, in segment order. Dealer is always there.
 *
 * @param {Object}  g
 * @param {boolean} g.offerPickup pickupOffered().
 * @param {boolean} g.crEnabled   Site's C&R switch.
 * @return {Array<'dealer'|'pickup'|'cr'>} Modes.
 */
export function visibleModes( { offerPickup, crEnabled } ) {
	const modes = [ 'dealer' ];
	if ( offerPickup ) {
		modes.push( 'pickup' );
	}
	if ( crEnabled ) {
		modes.push( 'cr' );
	}
	return modes;
}

/**
 * The segmented control only appears when there is a choice to make.
 *
 * @param {string[]} modes visibleModes().
 * @return {boolean} True for two or more modes.
 */
export function showModeSwitch( modes ) {
	return Array.isArray( modes ) && modes.length > 1;
}

/**
 * The current mode from the widget's two flags (C&R and pickup are mutually
 * exclusive by construction; C&R wins if both were ever set).
 *
 * @param {Object}  s
 * @param {boolean} s.inStore Pickup chosen.
 * @param {boolean} s.isCr    C&R chosen.
 * @return {'dealer'|'pickup'|'cr'} Mode.
 */
export function currentMode( { inStore, isCr } ) {
	if ( isCr ) {
		return 'cr';
	}
	return inStore ? 'pickup' : 'dealer';
}

/**
 * How a widget that has just mounted (a reload, a re-render) shows the choice
 * the server still holds. One this page cannot show is cleared: an order must
 * never use a choice the shopper does not see.
 *
 * @param {Object|null} ffl             Cart extension `ffl`: the stored choice.
 * @param {Object}      page
 * @param {string}      page.pickupLicense ffl_core_in_store_pickup_license.
 * @param {boolean}     page.crEnabled     Site's C&R switch.
 * @param {boolean}     page.pickingUp     Pickup is offered and chosen: the
 *                                         Ship/Pickup sync selects it itself.
 * @return {'none'|'dealer'|'cr'|'clear'} What to do.
 */
export function restoredChoice( ffl, { pickupLicense, crEnabled, pickingUp } ) {
	if ( pickingUp || ! ffl || ! ffl.license_number ) {
		return 'none';
	}
	if ( ffl.is_cr ) {
		return crEnabled ? 'cr' : 'clear';
	}
	// Pickup is stored as the store's own license without an address.
	return ffl.license_number === pickupLicense && ! ffl.premise_street
		? 'clear'
		: 'dealer';
}

/**
 * Which sentence explains how a mixed cart ships.
 *
 * @param {Object}  s
 * @param {boolean} s.isCr     C&R chosen.
 * @param {boolean} s.inStore  Pickup chosen.
 * @param {boolean} s.toFfl    Cart extension `to_ffl`: some lines go to the FFL.
 * @param {boolean} s.shipHome ship_home chosen and eligible.
 * @return {'cr'|'pickup'|'split_default'|'split_home'|'all_ffl'} Message key.
 */
export function mixedMessage( { isCr, inStore, toFfl, shipHome } ) {
	if ( isCr ) {
		return 'cr';
	}
	if ( inStore ) {
		return 'pickup';
	}
	if ( ! toFfl ) {
		return 'split_default';
	}
	return shipHome ? 'split_home' : 'all_ffl';
}

/**
 * Whether the ship_home toggle is offered: dealer mode only, and only when the
 * server says this cart may split.
 *
 * @param {Object}  s
 * @param {boolean} s.isCr     C&R chosen.
 * @param {boolean} s.inStore  Pickup chosen.
 * @param {boolean} s.eligible Cart extension `ship_home_eligible`.
 * @return {boolean} True to show the toggle.
 */
export function shipHomeOffered( { isCr, inStore, eligible } ) {
	return ! isCr && ! inStore && Boolean( eligible );
}

/**
 * Whether the dealer in the cart is among the results on screen — when it is
 * not, the status line says it is still selected.
 *
 * @param {{license_number?:string}|null}   selected Dealer in the cart.
 * @param {Array<{license_number?:string}>} shown    Results on screen.
 * @return {boolean} True when nothing is selected or it is in the list.
 */
export function selectionInResults( selected, shown ) {
	if ( ! selected ) {
		return true;
	}
	return (
		Array.isArray( shown ) &&
		shown.some( ( r ) => r && r.license_number === selected.license_number )
	);
}

/**
 * The ZIP the "Filter by name" box narrows, or '' to hide the box. It
 * appears once a ZIP search found dealers (the server only matches names
 * within a ZIP radius) and stays while the shopper filters, even when a
 * filter matches nothing, so it can be changed or cleared.
 *
 * @param {string}          prev             Current filter ZIP ('' when hidden).
 * @param {Object}          answer
 * @param {'zip'|'license'} answer.kind      Search that just answered.
 * @param {string}          answer.zip       ZIP it searched ('' for a license).
 * @param {number}          answer.found     Results it returned (0 on error).
 * @param {boolean}         answer.filtering It was a name-filter search.
 * @return {string} Next filter ZIP.
 */
export function nameFilterZip( prev, { kind, zip, found, filtering } ) {
	if ( filtering ) {
		return prev;
	}
	return kind === 'zip' && found > 0 ? zip : '';
}

/**
 * Roving focus for a radiogroup: the index an arrow / Home / End key moves
 * to, wrapping at the ends, or -1 for any other key.
 *
 * @param {number} index  Focused index.
 * @param {string} key    KeyboardEvent.key.
 * @param {number} length Number of items.
 * @return {number} Next index, or -1.
 */
export function rovingIndex( index, key, length ) {
	if ( length <= 0 ) {
		return -1;
	}
	const at = index >= 0 && index < length ? index : 0;
	switch ( key ) {
		case 'ArrowDown':
		case 'ArrowRight':
			return ( at + 1 ) % length;
		case 'ArrowUp':
		case 'ArrowLeft':
			return ( at - 1 + length ) % length;
		case 'Home':
			return 0;
		case 'End':
			return length - 1;
		default:
			return -1;
	}
}
