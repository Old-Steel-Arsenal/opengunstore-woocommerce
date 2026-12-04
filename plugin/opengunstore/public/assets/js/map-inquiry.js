/**
 * Email-for-price form (MAP module, includes/catalog/class-map-price.php).
 *
 * - Posts JSON to the public REST route in the form's data-endpoint. No nonce
 *   is embedded anywhere, so the product page can be full-page cached.
 * - Success is shown ONLY when the server says so: HTTP 2xx AND success:true.
 *   A network error, a 4xx/5xx, or a body that is not the expected JSON is a
 *   failure, shown as one (the old plugin reported all of those as success).
 */
( function ( window ) {
	'use strict';

	var FALLBACK = 'Sorry, we could not send your request. Please try again, or call us.';

	/**
	 * @param {number} status HTTP status (0 when the request never completed).
	 * @param {*}      body   Parsed JSON body, or null.
	 * @return {{ok: boolean, message: string}}
	 */
	function verdict( status, body ) {
		var message = body && typeof body.message === 'string' ? body.message : '';
		if ( status >= 200 && status < 300 && body && body.success === true ) {
			return { ok: true, message: message };
		}
		return { ok: false, message: message || FALLBACK };
	}

	window.osaMapInquiry = { verdict: verdict };

	var doc = window.document;
	if ( ! doc || ! doc.addEventListener ) {
		return;
	}

	doc.addEventListener( 'submit', function ( event ) {
		var form = event.target;
		if ( ! form || ! form.classList || ! form.classList.contains( 'osa-map-inquiry' ) ) {
			return;
		}
		event.preventDefault();

		var button = form.querySelector( 'button[type="submit"]' );
		var msg = form.querySelector( '.osa-map-inquiry__msg' );
		var payload = {};
		new window.FormData( form ).forEach( function ( value, key ) {
			payload[ key ] = value;
		} );

		button.disabled = true;
		msg.textContent = '';
		msg.classList.remove( 'is-error', 'is-success' );

		var status = 0;
		window
			.fetch( form.getAttribute( 'data-endpoint' ), {
				method: 'POST',
				credentials: 'omit',
				headers: { 'Content-Type': 'application/json' },
				body: JSON.stringify( payload ),
			} )
			.then( function ( res ) {
				status = res.status;
				return res.json().catch( function () {
					return null;
				} );
			} )
			.catch( function () {
				return null;
			} )
			.then( function ( body ) {
				var result = verdict( status, body );
				msg.textContent = result.message; // textContent: server text is never markup.
				msg.classList.add( result.ok ? 'is-success' : 'is-error' );
				if ( result.ok ) {
					form.reset(); // Button stays disabled: one request per page view.
				} else {
					button.disabled = false;
				}
			} );
	} );
} )( window );
