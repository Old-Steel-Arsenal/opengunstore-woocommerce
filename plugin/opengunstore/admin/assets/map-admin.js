/**
 * MAP Pricing → Rules: manufacturer search, the "Applies to" chips, and one
 * brand per rule (a brand ticked in one panel is greyed out in the others).
 * The server checks the one-rule limit again on save.
 */
( function () {
	'use strict';

	var panels = [].slice.call( document.querySelectorAll( '.ffl-map-panel[data-panel]' ) );
	if ( ! panels.length ) {
		return;
	}

	function boxes( panel ) {
		return [].slice.call( panel.querySelectorAll( '.ffl-map-brands input[type="checkbox"]' ) );
	}

	// Which panel holds each brand key, and the boxes the POS lock left disabled.
	var locked = panels.some( function ( p ) {
		return boxes( p ).some( function ( b ) { return b.disabled; } );
	} );

	function owners() {
		var out = {};
		panels.forEach( function ( p ) {
			boxes( p ).forEach( function ( b ) {
				if ( b.checked ) {
					out[ b.getAttribute( 'data-key' ) ] = p;
				}
			} );
		} );
		return out;
	}

	function paint() {
		var own = owners();
		panels.forEach( function ( p ) {
			var list = p.querySelector( '.ffl-map-applies__list' );
			var picked = [];
			boxes( p ).forEach( function ( b ) {
				var holder = own[ b.getAttribute( 'data-key' ) ];
				var taken = holder && holder !== p;
				if ( ! locked ) {
					b.disabled = !! taken;
				}
				b.parentNode.classList.toggle( 'is-taken', !! taken );
				b.parentNode.title = taken ? 'Already in ' + holder.getAttribute( 'data-label' ) : '';
				if ( b.checked ) {
					picked.push( b );
				}
			} );
			if ( ! list ) {
				return;
			}
			list.textContent = '';
			if ( ! picked.length ) {
				list.textContent = list.getAttribute( 'data-empty' );
				return;
			}
			picked.forEach( function ( b ) {
				var chip = document.createElement( 'span' );
				chip.className = 'ffl-map-chip';
				chip.textContent = b.value;
				if ( ! locked ) {
					var x = document.createElement( 'button' );
					x.type = 'button';
					x.textContent = '×';
					x.setAttribute( 'aria-label', 'Remove ' + b.value );
					x.addEventListener( 'click', function () {
						b.checked = false;
						paint();
					} );
					chip.appendChild( x );
				}
				list.appendChild( chip );
			} );
		} );
	}

	panels.forEach( function ( p ) {
		var search = p.querySelector( '.ffl-map-search' );
		var none = p.querySelector( '.ffl-map-none' );
		p.addEventListener( 'change', function ( e ) {
			if ( e.target.matches( '.ffl-map-brands input[type="checkbox"]' ) ) {
				paint();
			}
		} );
		if ( search ) {
			search.addEventListener( 'input', function () {
				var q = search.value.trim().toLowerCase();
				var shown = 0;
				boxes( p ).forEach( function ( b ) {
					var hit = ! q || b.value.toLowerCase().indexOf( q ) !== -1;
					b.parentNode.hidden = ! hit;
					shown += hit ? 1 : 0;
				} );
				if ( none ) {
					none.hidden = shown > 0;
				}
			} );
		}
	} );

	paint();
}() );
