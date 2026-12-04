/**
 * Dropship admin — helpers shared by BOTH admin scripts.
 *
 * Prepended to the metabox script (dropship-console.js) and the Drop-ship Center
 * (center-console.js) by their respective enqueuers, so there is exactly one
 * implementation on disk. Two copies is how one of them gets fixed and the other
 * does not — which is precisely what happened to `esc()`.
 *
 * @package FflCore
 */
window.fflDs = window.fflDs || {};

/**
 * Escape a value for interpolation into HTML — text OR a quoted attribute.
 *
 * The previous implementation round-tripped through `div.textContent →
 * div.innerHTML`, which escapes `&`, `<` and `>` but NOT `"` or `'`. Both of
 * these scripts build markup by string concatenation, including ~29 attribute
 * positions of the form `attr="' + esc(x) + '"`, so an unescaped quote closes
 * the attribute early. That was not theoretical on either count:
 *
 *   - a markup rule's `note` is operator-typed and server-persisted, and lands
 *     in `value="…"` — one `"` and the rest is an event handler, executing with
 *     `manage_woocommerce`/`manage_options` rights;
 *   - firearm catalogue titles routinely carry a barrel length as `22"`, which
 *     breaks the row's markup today, with no attacker involved at all.
 *
 * Escaping all five characters makes one function correct in both contexts,
 * which is safer than two functions and a rule about which to use where.
 *
 * @param {*} value
 * @return {string}
 */
window.fflDs.esc = function ( value ) {
	if ( value === null || value === undefined ) {
		return '';
	}
	return String( value )
		.replace( /&/g, '&amp;' )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /"/g, '&quot;' )
		.replace( /'/g, '&#39;' );
};

/**
 * A dollar amount, or "—" when there is none.
 *
 * @param {*} amount
 * @return {string}
 */
window.fflDs.money = function ( amount ) {
	if ( amount === null || amount === undefined || String( amount ).trim() === '' ) {
		return '—';
	}
	return '$' + Number( amount ).toFixed( 2 );
};

/**
 * POST one verb to an admin-ajax proxy (the order metabox's and the Drop-ship
 * Center's): `fields` go as form fields, `fields.payload` as JSON. Resolves with
 * the response's `data`; rejects with an Error carrying the proxy's fields
 * (code, retryable, and whatever else it sent — the metabox's recorded legs).
 * A body that is not JSON (WordPress answers "0" or "-1" for an unknown action
 * or a stale nonce) is a plain failure, not a SyntaxError.
 *
 * @param {string} url    admin-ajax.php
 * @param {Object} fields action, nonce, verb, payload, …
 * @return {Promise<*>}
 */
window.fflDs.post = function ( url, fields ) {
	var body = new URLSearchParams();
	Object.keys( fields ).forEach( function ( k ) {
		body.set( k, 'payload' === k ? JSON.stringify( fields[ k ] || {} ) : String( fields[ k ] ) );
	} );
	return fetch( url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
		body: body.toString(),
	} ).then( function ( response ) {
		return response.json().catch( function () {
			return null;
		} ).then( function ( json ) {
			if ( ! json || true !== json.success ) {
				var data = ( json && json.data ) || {};
				var err = Object.assign( new Error(), data );
				err.message = data.message || 'The request did not go through (HTTP ' + response.status + '). Reload the page and try again.';
				err.retryable = !! data.retryable;
				throw err;
			}
			return json.data;
		} );
	} );
};
