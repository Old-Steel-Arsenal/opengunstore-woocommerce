import { createRoot } from '@wordpress/element';
import FflWidget from './FflWidget';
import { cartRequiresFfl } from './should-mount.mjs';

// eslint-disable-next-line no-console
console.log( '[ffl-core] frontend.js loaded — self-healing mount strategy' );

const MOUNT_CLASS = 'ffl-core-mount';

function mount() {
	// Only mount when the cart contains a product flagged "Requires FFL
	// Shipment". Without this gate the selector appears on every block
	// checkout, including carts that contain no firearm.
	if ( ! cartRequiresFfl( window.fflCoreBlockConfig ) ) {
		return;
	}
	// Already mounted and still attached → nothing to do.
	if ( document.querySelector( '.' + MOUNT_CLASS ) ) {
		return;
	}
	// Anchor inside the customer-details column.
	// Fallback: the checkout block itself if the fields-block isn't there yet.
	const parent =
		document.querySelector( '.wp-block-woocommerce-checkout-fields-block' ) ||
		document.querySelector( '.wp-block-woocommerce-checkout' );
	if ( ! parent ) {
		return;
	}
	const container = document.createElement( 'div' );
	container.className = MOUNT_CLASS;
	// Place the selector directly AFTER the contact (email) block so the
	// customer's email is the first field they complete. Choosing an FFL dealer
	// is the heaviest step; capturing email before it lets abandoned-cart
	// recovery still reach carts that stall at FFL selection. Fall back to the
	// top of the fields column if the contact block hasn't rendered yet.
	const contact = parent.querySelector(
		'.wp-block-woocommerce-checkout-contact-information-block'
	);
	if ( contact && contact.parentNode ) {
		contact.parentNode.insertBefore( container, contact.nextSibling );
	} else {
		parent.insertBefore( container, parent.firstChild );
	}
	createRoot( container ).render( <FflWidget /> );
	// eslint-disable-next-line no-console
	console.log( '[ffl-core] FflWidget mounted after contact block' );
}

function schedule() {
	// Carts with no FFL-required product never show the selector — skip the
	// mount, the MutationObserver, and the interval entirely.
	if ( ! cartRequiresFfl( window.fflCoreBlockConfig ) ) {
		return;
	}
	mount();
	// The block checkout is a React app that re-renders many times (shipping
	// rates loading, address/state changes, hydration — more often on slower
	// devices). Each re-render can reconcile away our injected node. Keep
	// watching for the lifetime of the page and re-mount whenever it goes
	// missing — never disconnect. mount() is a cheap no-op when already present.
	const observer = new MutationObserver( () => mount() );
	observer.observe( document.body, { childList: true, subtree: true } );
	// Safety net for mutations the observer coalesces or misses.
	setInterval( mount, 1000 );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', schedule );
} else {
	schedule();
}
