/**
 * OpenGunstore — SEO admin interactions (dependency-free).
 *   1. Tabs   — .ffl-tab[data-tab] toggles the matching .ffl-tabpanel[data-tab].
 *   2. Filter — .ffl-pill[data-sev] filters the issues table by severity,
 *               mirroring the design: hide non-matching issue lines, then hide
 *               any row left with no visible issues.
 */
( function () {
	'use strict';

	function initTabs( root ) {
		var tabs = root.querySelectorAll( '.ffl-tab[data-tab]' );
		if ( ! tabs.length ) {
			return;
		}
		tabs.forEach( function ( tab ) {
			tab.addEventListener( 'click', function () {
				var id = tab.getAttribute( 'data-tab' );
				root.querySelectorAll( '.ffl-tab[data-tab]' ).forEach( function ( t ) {
					var on = t === tab;
					t.classList.toggle( 'ffl-tab--active', on );
					t.setAttribute( 'aria-selected', on ? 'true' : 'false' );
				} );
				root.querySelectorAll( '.ffl-tabpanel[data-tab]' ).forEach( function ( panel ) {
					panel.classList.toggle( 'is-active', panel.getAttribute( 'data-tab' ) === id );
				} );
			} );
		} );
	}

	function initFilter( root ) {
		var pills = root.querySelectorAll( '.ffl-pill[data-sev]' );
		if ( ! pills.length ) {
			return;
		}
		pills.forEach( function ( pill ) {
			pill.addEventListener( 'click', function () {
				var sev = pill.getAttribute( 'data-sev' );
				pills.forEach( function ( p ) {
					p.classList.toggle( 'is-active', p === pill );
				} );
				root.querySelectorAll( 'tr[data-issue-row]' ).forEach( function ( row ) {
					var visible = 0;
					row.querySelectorAll( '.ffl-issue[data-sev]' ).forEach( function ( line ) {
						var show = sev === 'all' || line.getAttribute( 'data-sev' ) === sev;
						line.style.display = show ? '' : 'none';
						if ( show ) {
							visible++;
						}
					} );
					row.style.display = visible > 0 ? '' : 'none';
				} );
			} );
		} );
	}

	/**
	 * "Generate" next to the IndexNow key: 32 hex characters from the browser's
	 * CSPRNG. Nothing is saved until the form is submitted, so a mis-click is
	 * undone by Discard.
	 */
	function initKeygen( root ) {
		root.querySelectorAll( '[data-ffl-keygen]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function () {
				var field = document.getElementById( button.getAttribute( 'data-ffl-keygen' ) );
				if ( ! field || ! window.crypto || ! window.crypto.getRandomValues ) {
					return;
				}
				var bytes = new Uint8Array( 16 );
				window.crypto.getRandomValues( bytes );
				field.value = Array.prototype.map
					.call( bytes, function ( b ) {
						return ( '0' + b.toString( 16 ) ).slice( -2 );
					} )
					.join( '' );
			} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.ffl-seo' ).forEach( function ( root ) {
			initTabs( root );
			initFilter( root );
			initKeygen( root );
		} );
	} );
}() );
