/**
 * "Ask about this gun" (includes/crm/class-ask-about-gun.php).
 *
 * - The button reveals an inline form and moves focus into it.
 * - The product page is full-page cached, so the form carries no nonce: the
 *   token (nonce + signed timestamp) is fetched from admin-ajax when the form is
 *   first opened, so its timestamp reflects real time on the form.
 * - Success is shown ONLY when the server says so (HTTP 2xx AND success:true).
 */
( function ( window ) {
	'use strict';

	var THANKS = 'Thanks. We will get back to you by email.';
	var FALLBACK = 'Sorry, we could not send your question. Please try again, or call us.';

	/**
	 * @param {number} status HTTP status (0 when the request never completed).
	 * @param {*}      body   Parsed wp_send_json body, or null.
	 * @return {{ok: boolean, message: string}}
	 */
	function verdict( status, body ) {
		var data = body && body.data && typeof body.data === 'object' ? body.data : {};
		var message = typeof data.message === 'string' ? data.message : '';
		if ( status >= 200 && status < 300 && body && body.success === true ) {
			return { ok: true, message: message || THANKS };
		}
		if ( ! message && data.errors && typeof data.errors === 'object' ) {
			var first = data.errors[ Object.keys( data.errors )[ 0 ] ];
			message = typeof first === 'string' ? first : '';
		}
		return { ok: false, message: message || FALLBACK };
	}

	window.osaAskGun = { verdict: verdict };

	var doc = window.document;
	if ( ! doc || ! doc.querySelectorAll ) {
		return;
	}

	function init( root ) {
		var toggle = root.querySelector( '.osa-ask__toggle' );
		var form = root.querySelector( '.osa-ask__form' );
		var fields = root.querySelector( '.osa-ask__fields' );
		var msg = root.querySelector( '.osa-ask__msg' );
		var button = form.querySelector( 'button[type="submit"]' );
		var ajax = root.getAttribute( 'data-ajax' );
		var token = null;

		function fetchToken() {
			token = null;
			window
				.fetch( ajax + '?action=' + encodeURIComponent( root.getAttribute( 'data-token-action' ) ), { credentials: 'omit' } )
				.then( function ( res ) {
					return res.json();
				} )
				.then( function ( body ) {
					token = body && body.success === true && body.data ? body.data : null;
				} )
				.catch( function () {} );
		}

		function say( text, kind ) {
			msg.textContent = text; // textContent: server text is never markup.
			msg.classList.remove( 'is-error', 'is-success' );
			if ( kind ) {
				msg.classList.add( kind );
			}
		}

		toggle.addEventListener( 'click', function () {
			var open = form.hidden;
			form.hidden = ! open;
			toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
			if ( open ) {
				if ( ! token ) {
					fetchToken();
				}
				form.querySelector( 'input[name="name"]' ).focus();
			}
		} );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();
			if ( ! token ) {
				say( 'One moment, then please try again.', 'is-error' );
				fetchToken();
				return;
			}
			var data = new window.FormData( form );
			data.append( '_nonce', token.nonce );
			data.append( 'ts', token.ts );
			data.append( 'sig', token.sig );

			button.disabled = true;
			say( '' );
			var status = 0;
			window
				.fetch( ajax + '?action=' + encodeURIComponent( root.getAttribute( 'data-submit-action' ) ), {
					method: 'POST',
					credentials: 'omit',
					body: data,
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
					say( result.message, result.ok ? 'is-success' : 'is-error' );
					if ( result.ok ) {
						form.reset();
						fields.hidden = true; // One question per page view.
					} else {
						button.disabled = false;
						fetchToken(); // A used or expired token is not worth retrying with.
					}
				} );
		} );
	}

	Array.prototype.forEach.call( doc.querySelectorAll( '.osa-ask' ), init );
} )( window );
