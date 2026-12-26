import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { dispatch, select, useSelect } from '@wordpress/data';
import { extensionCartUpdate } from '@woocommerce/blocks-checkout';
import { getSetting } from '@woocommerce/settings';
import { searchFfls } from './api';
import DocumentUpload from './DocumentUpload';
import {
	crLicenseStatus,
	isCrLicense,
	normalizeCrInput,
} from './cr-license.mjs';
import {
	allRatesCollectable,
	cartIsCollectable,
	syncDecision,
	syncTarget,
} from './pickup-sync.mjs';
import { answerFate } from './search-gen.mjs';
import {
	classifySearchInput,
	currentMode,
	mixedMessage,
	nameFilterZip,
	pickupOffered,
	restoredChoice,
	rovingIndex,
	selectionInResults,
	shipHomeOffered,
	showModeSwitch,
	visibleModes,
} from './selector.mjs';

const RADIUS_OPTIONS = [ 10, 25, 50, 100 ];
const NAMESPACE = 'ffl-core';
const CHECKOUT_STORE_KEY = 'wc/store/checkout';
const CART_STORE_KEY = 'wc/store/cart';

// Page-level constants, read once at module scope like core does (wc-settings
// is a script dependency, so it is hydrated before this bundle evaluates).
const LOCAL_PICKUP_ENABLED = Boolean(
	getSetting( 'localPickupEnabled', false )
);
const SHIPPING_ENABLED = Boolean( getSetting( 'shippingEnabled', true ) );
const SHIPPING_METHODS_EXIST = Boolean(
	getSetting( 'shippingMethodsExist', false )
);
const COLLECTABLE_METHOD_IDS = getSetting( 'collectableMethodIds', [] );

// Page-level singleton for the pickup mode ↔ Delivery-toggle contract. It MUST
// outlive any single widget instance: frontend.js self-heals the mount
// (MutationObserver + interval) and never unmounts a detached root, so a
// re-mounted instance and a leaked old one both act on the same page-global
// wc/store/checkout — their intent, in-flight count, and gate state have to
// be shared, or a dead instance's settle would re-assert a stale intent.
const deliverySync = {
	desired: false, // shopper's last intended mode (true = pickup)
	pending: 0, // our FFL cart pushes still in flight
	offer: false, // live mirror of the offerPickup gate
};
// A hung request must not silence the store→widget sync for the rest of
// the session: each push force-settles after this bound. A response arriving
// later can still echo through prefersCollection, but only within one
// bounded window instead of forever.
const PUSH_SETTLE_TIMEOUT_MS = 10000;

// Page-level for the same reason as deliverySync: a leaked old instance's
// lookup must lose to a choice made in the re-mounted one. Bumped by every
// search, mount, pick, mode switch and search-box edit; an answer that lands
// after any of them is stale — it must not repaint the list, and above all
// must not auto-select a dealer over the shopper's newer choice (see
// search-gen.mjs).
const searchGen = { current: 0 };

// Page-level too: the last FFL choice pushed from this page, undefined before
// the first. A re-mounted widget trusts it over a cart answer still in flight.
const lastChoice = { current: undefined };

/** The empty dealer fields a C&R payload must carry (contract C3). */
const BLANK_DEALER_FIELDS = {
	license_name: '',
	trade_name: '',
	phone: '',
	premise_street: '',
	premise_city: '',
	premise_state: '',
	premise_zip: '',
	expiration_date: '',
};

function dealerName( r ) {
	return r.trade_name || r.license_name || __( '(no name)', 'opengunstore' );
}

function cityLine( r ) {
	return [
		r.premise_city,
		[ r.premise_state, r.premise_zip ].filter( Boolean ).join( ' ' ),
	]
		.filter( Boolean )
		.join( ', ' );
}

function distanceLabel( d ) {
	if ( d === null || d === undefined || d === '' ) {
		return '';
	}
	return sprintf(
		/* translators: %s: distance in miles, e.g. 4.2 */
		__( '%s mi', 'opengunstore' ),
		typeof d === 'number' ? d.toFixed( 1 ) : d
	);
}

/**
 * Move focus only when it would otherwise be lost: the element that had it
 * just unmounted (focus fell to <body>) or it is still inside the widget.
 *
 * @param {HTMLElement|null} el   Target.
 * @param {HTMLElement|null} root Widget root.
 */
function focusIfOurs( el, root ) {
	if ( ! el ) {
		return;
	}
	const active = el.ownerDocument.activeElement;
	if (
		! active ||
		active === el.ownerDocument.body ||
		( root && root.contains( active ) )
	) {
		el.focus();
	}
}

export default function FflWidget() {
	const [ query, setQuery ] = useState( '' );
	const [ radius, setRadius ] = useState( 25 );
	const [ name, setName ] = useState( '' );
	// The ZIP whose results the name filter narrows; '' hides the filter.
	const [ filterZip, setFilterZip ] = useState( '' );
	const [ results, setResults ] = useState( [] );
	// A by-number lookup has no origin, so its results carry no distance.
	const [ resultsByLicense, setResultsByLicense ] = useState( false );
	const [ selected, setSelected ] = useState( null );
	// The shopper pressed "Change": show the search again, keep the cart's dealer.
	const [ changing, setChanging ] = useState( false );
	const [ activeRow, setActiveRow ] = useState( 0 );
	// Segment holding the roving tab stop while focus is in the control;
	// -1 hands it back to the checked one.
	const [ segFocus, setSegFocus ] = useState( -1 );
	const [ status, setStatus ] = useState( '' );
	const [ statusType, setStatusType ] = useState( 'info' );
	const [ loading, setLoading ] = useState( false );
	const [ inStore, setInStore ] = useState( false );
	const [ isCr, setIsCr ] = useState( false );
	const [ crLicense, setCrLicense ] = useState( '' );
	// Live from the Store API cart (MixedShipping via the ffl-core extension
	// data), so a re-mounted widget and a changed cart/address stay in step.
	const liveMixed = useSelect(
		( s ) =>
			s( CART_STORE_KEY )?.getCartData?.()?.extensions?.[ NAMESPACE ] ||
			{},
		[]
	);
	const shipHome = Boolean(
		liveMixed.ship_home && liveMixed.ship_home_eligible
	);
	// Woo first shows the cart it kept in the browser; only the server's answer
	// says which choice is held.
	const cartLoaded = useSelect(
		( s ) =>
			Boolean(
				s( CART_STORE_KEY )?.hasFinishedResolution?.( 'getCartData' )
			),
		[]
	);

	const cfg = window.fflCoreBlockConfig || {};
	const pickupLicense = cfg.pickupFfl || '';
	const crEnabled = Boolean( cfg.crEnabled );

	// Offer in-store pickup only when the core Ship/Pickup toggle itself is on
	// the page (pickupOffered mirrors the toggle's five render conditions), so
	// the Pick up segment never shows without the toggle it syncs with.
	const prefersCollection = useSelect(
		( s ) => Boolean( s( CHECKOUT_STORE_KEY )?.prefersCollection?.() ),
		[]
	);
	const { cartCollectable, needsShipping } = useSelect( ( s ) => {
		const cart = s( CART_STORE_KEY );
		return {
			cartCollectable: cartIsCollectable(
				cart?.getShippingRates?.(),
				COLLECTABLE_METHOD_IDS
			),
			needsShipping: Boolean( cart?.getNeedsShipping?.() ),
		};
	}, [] );
	const offerPickup = pickupOffered( {
		pickupLicense,
		shippingEnabled: SHIPPING_ENABLED,
		shippingMethodsExist: SHIPPING_METHODS_EXIST,
		localPickupEnabled: LOCAL_PICKUP_ENABLED,
		needsShipping,
		cartCollectable,
	} );

	useEffect( () => {
		deliverySync.offer = offerPickup;
	}, [ offerPickup ] );

	const rootRef = useRef( null );
	const queryRef = useRef( null );
	const changeRef = useRef( null );
	const rowRefs = useRef( [] );
	const segRefs = useRef( [] );
	// Where focus goes after the next render ('change' | 'query' | null): the
	// control that had it may have just unmounted (a picked row, "Change").
	const focusNext = useRef( null );
	useEffect( () => {
		const target = focusNext.current;
		if ( ! target ) {
			return;
		}
		focusNext.current = null;
		focusIfOurs(
			target === 'change' ? changeRef.current : queryRef.current,
			rootRef.current
		);
	} );

	// What we last pushed to the Store API, so a keystroke that does not change
	// the effective selection does not fire a request. Without this, typing a
	// 20-character license number would issue one cart update per character.
	const lastPushedCr = useRef( null );

	function setStatusMsg( msg, type = 'info' ) {
		setStatus( msg );
		setStatusType( type );
	}

	// This instance's lookup in flight (its generation), 0 when none.
	const mySearch = useRef( 0 );

	function endSearch() {
		mySearch.current = 0;
		setLoading( false );
	}

	function invalidateSearch() {
		searchGen.current++;
		if ( mySearch.current ) {
			endSearch();
			setStatusMsg( '', 'info' ); // a cancelled "Searching…" must not linger
		}
	}

	function dealerLabel( r ) {
		return (
			( r.trade_name || r.license_name ) + ' (' + r.license_number + ')'
		);
	}

	// Every search replaces the list and the status line, but not the dealer
	// already in the cart — so when that dealer drops out of sight, say so.
	function withSelection( msg, shown = [] ) {
		if ( selectionInResults( selected, shown ) ) {
			return msg;
		}
		return (
			msg +
			' ' +
			sprintf(
				/* translators: %s is the selected dealer's name and FFL number. */
				__( 'Still selected: %s.', 'opengunstore' ),
				dealerLabel( selected )
			)
		);
	}

	// A re-mounted instance supersedes whatever the old one still has in flight.
	useEffect( invalidateSearch, [] );

	/**
	 * The search box: a ZIP searches by distance, an FFL number is an exact
	 * lookup (ZIP, radius and name are not sent — the server normalizes and
	 * validates the number), anything else is refused here.
	 */
	function onSearch() {
		if ( loading ) {
			return; // Enter in a field bypasses the disabled button.
		}
		const input = classifySearchInput( query );
		if ( input.kind === 'invalid' ) {
			setStatusMsg(
				__(
					"Enter a 5-digit ZIP, or your dealer's FFL number.",
					'opengunstore'
				),
				'error'
			);
			return;
		}
		if ( input.kind === 'license' ) {
			runSearch( { licenseNumber: input.license } );
			return;
		}
		setName( '' );
		runSearch( { zip: input.zip, radiusMiles: radius, name: '' } );
	}

	/** "Filter by name": the last ZIP search again, narrowed to a name. */
	function onFilter() {
		if ( loading || ! filterZip ) {
			return;
		}
		runSearch(
			{ zip: filterZip, radiusMiles: radius, name: name.trim() },
			true
		);
	}

	async function runSearch( params, filtering = false ) {
		const licenseNumber = params.licenseNumber || '';
		const gen = ++searchGen.current;
		mySearch.current = gen;
		setLoading( true );
		setStatusMsg( __( 'Searching…', 'opengunstore' ), 'info' );
		let data = null;
		let error = null;
		try {
			data = await searchFfls( params );
		} catch ( err ) {
			error = err;
		}
		const fate = answerFate( gen, searchGen.current, mySearch.current );
		if ( fate === 'reset' ) {
			endSearch();
			setStatusMsg( '', 'info' );
		}
		if ( fate !== 'apply' ) {
			return;
		}
		endSearch();
		const rs = error ? [] : data.results || [];
		setFilterZip( ( prev ) =>
			nameFilterZip( prev, {
				kind: licenseNumber ? 'license' : 'zip',
				zip: params.zip || '',
				found: rs.length,
				filtering,
			} )
		);
		setActiveRow( 0 );
		if ( error ) {
			setStatusMsg(
				withSelection( String( error.message || error ) ),
				'error'
			);
			setResults( [] );
			return;
		}
		setResults( rs );
		setResultsByLicense( Boolean( licenseNumber ) );
		if ( licenseNumber && rs.length === 1 ) {
			// The number names one dealer — select it (the status line shows
			// which) and empty the box, so a later search is not silently
			// turned back into this lookup.
			pickResult( rs[ 0 ] );
			setQuery( '' );
			return;
		}
		const noneFound = licenseNumber
			? __(
					'No FFL dealer found with that number. Check it, or search by ZIP.',
					'opengunstore'
			  )
			: __( 'No FFLs found in that radius.', 'opengunstore' );
		setStatusMsg(
			withSelection(
				rs.length
					? sprintf(
							/* translators: %d: number of dealers found. */
							_n(
								'%d dealer found.',
								'%d dealers found.',
								rs.length,
								'opengunstore'
							),
							rs.length
					  )
					: noneFound,
				rs
			),
			rs.length ? 'success' : 'error'
		);
	}

	/**
	 * Every FFL payload push goes through here. Woo ≥11's
	 * applyExtensionCartUpdate re-derives prefersCollection from the
	 * selected-rates snapshot in its OWN response; when a push races a
	 * delivery-mode transition (our clear fires while the rate switch is
	 * still in flight) that override flips the shopper's Ship/Pickup choice
	 * right back. So: count in-flight pushes (the sync effect ignores
	 * prefersCollection changes while any are pending — they are echoes,
	 * not the shopper) and once the last one settles, re-assert the
	 * shopper's recorded intent. No request loop is possible: the
	 * re-assertion only causes another Store API call on the Ship direction
	 * (selectShippingRate fallback), and rate-selection responses never run
	 * the prefersCollection re-derivation — that lives only in
	 * applyExtensionCartUpdate.
	 * @param ffl
	 */
	function pushCartFfl( ffl ) {
		lastChoice.current = ffl;
		return pushCart( { ffl } );
	}

	function pushCart( data ) {
		const result = extensionCartUpdate( {
			namespace: NAMESPACE,
			data,
		} );
		if ( result && typeof result.then === 'function' ) {
			deliverySync.pending++;
			let settled = false;
			const settle = () => {
				if ( settled ) {
					return;
				}
				settled = true;
				deliverySync.pending--;
				if ( deliverySync.pending <= 0 && deliverySync.offer ) {
					setDeliveryPickup( deliverySync.desired );
				}
			};
			result.then( settle, settle );
			setTimeout( settle, PUSH_SETTLE_TIMEOUT_MS );
		}
		return result;
	}

	function clearSelection() {
		lastPushedCr.current = null;
		pushCartFfl( null );
	}

	function pickResult( r ) {
		invalidateSearch();
		setSelected( r );
		setChanging( false );
		focusNext.current = 'change';
		const payload = {
			license_number: r.license_number,
			license_name: r.license_name || '',
			trade_name: r.trade_name || '',
			phone: r.voice_phone || '',
			premise_street: r.premise_street || '',
			premise_city: r.premise_city || '',
			premise_state: r.premise_state || '',
			premise_zip: r.premise_zip || '',
			expiration_date: r.expiration_date || '',
		};
		// Persist to Store API extension data so the server-side checkout hook
		// (see class-order-meta.php save_from_store_api) can read it on order create.
		pushCartFfl( payload );
		setStatusMsg(
			sprintf(
				/* translators: %s is the selected dealer's name and FFL number. */
				__( 'Selected: %s', 'opengunstore' ),
				dealerLabel( r )
			),
			'success'
		);
	}

	/**
	 * Push the C&R selection, but only once it is actually a valid Type 03
	 * number. A half-typed number is pushed as `null` instead of as itself: the
	 * server would not recognize it as a C&R selection and would send it to the
	 * dealer backend, which reports "FFL not found" — a confusing error for
	 * someone who is simply mid-typing.
	 *
	 * The value pushed is always the NORMALIZED one, so `_shipping_fflno` is
	 * exactly 20 characters and the POS's de-hyphenated form is exactly 15.
	 * @param value
	 */
	function pushCr( value ) {
		const candidate = normalizeCrInput( value );
		const next = isCrLicense( candidate ) ? candidate : null;
		if ( lastPushedCr.current === next ) {
			return;
		}
		lastPushedCr.current = next;
		pushCartFfl(
			next
				? { license_number: next, is_cr: true, ...BLANK_DEALER_FIELDS }
				: null
		);
	}

	/**
	 * Drive the core Delivery (Ship/Pickup) toggle. Faithful mirror of the
	 * toggle's own onChange: setPrefersCollection on wc/store/checkout (rate
	 * re-selection is the store's side effect, not ours), and on the Ship
	 * direction clear the rate selection when every rate is collectable —
	 * there is no shipping rate to fall back to in that case.
	 * @param wantsPickup
	 */
	function setDeliveryPickup( wantsPickup ) {
		const checkout = dispatch( CHECKOUT_STORE_KEY );
		if ( ! checkout?.setPrefersCollection ) {
			return; // No pickup toggle on this Woo — nothing to sync with.
		}
		const current = Boolean(
			select( CHECKOUT_STORE_KEY )?.prefersCollection?.()
		);
		if ( syncTarget( wantsPickup, current ) === null ) {
			return;
		}
		checkout.setPrefersCollection( wantsPickup );
		if ( ! wantsPickup ) {
			const cart = select( CART_STORE_KEY );
			if (
				allRatesCollectable(
					cart?.getShippingRates?.(),
					COLLECTABLE_METHOD_IDS
				)
			) {
				dispatch( CART_STORE_KEY )?.selectShippingRate?.( '', null );
			}
		}
	}

	// State + cart-payload half of switching pickup on or off. Shared by the
	// mode switch and the store→widget sync effect below, which must NOT
	// dispatch back to the store (the store already changed).
	function applyInStore( checked ) {
		invalidateSearch();
		setInStore( checked );
		if ( checked ) {
			// One mode at a time: "pickup and C&R" is not a representable
			// state, so the shopper can never send a pickup license flagged
			// as their own C&R.
			setIsCr( false );
			setCrLicense( '' );
			lastPushedCr.current = null;
		}
		if ( checked && pickupLicense ) {
			const fake = {
				license_number: pickupLicense,
				license_name: __( 'In-Store Pickup', 'opengunstore' ),
				trade_name: '',
				voice_phone: '',
				premise_street: '',
				premise_city: '',
				premise_state: '',
				premise_zip: '',
				expiration_date: '',
			};
			pickResult( fake );
		} else if ( ! checked ) {
			setSelected( null );
			setChanging( false );
			clearSelection();
			setStatusMsg( '', 'info' );
		}
	}

	function onToggleInStore( checked ) {
		deliverySync.desired = checked;
		applyInStore( checked );
		setDeliveryPickup( checked );
	}

	// Store → widget half of the two-way sync. Reading inStore via a ref
	// keeps widget-driven re-renders from re-running the effect; only a
	// prefersCollection (or gate) change triggers it. It also runs on mount,
	// so a pickup preference restored after a refresh re-selects Pick up.
	// The ref-updating effect is declared FIRST so the sync effect always
	// sees the current value within the same commit.
	const inStoreRef = useRef( inStore );
	useEffect( () => {
		inStoreRef.current = inStore;
	}, [ inStore ] );
	useEffect( () => {
		const decision = syncDecision( {
			offerPickup,
			inStore: inStoreRef.current,
			prefersCollection,
			pendingPushes: deliverySync.pending,
		} );
		if ( decision === 'rollback' ) {
			// The gate closed while pickup was chosen (a cart edit removed
			// the pickup rate, shipping settings changed). Roll the selection
			// back so the shopper is not stuck with a hidden pickup state
			// they can neither see nor undo.
			deliverySync.desired = false;
			applyInStore( false );
			setDeliveryPickup( false );
		} else if ( typeof decision === 'boolean' ) {
			// A genuine toggle click (or a pickup preference restored after a
			// refresh) — this IS the shopper's intent. 'ignore' and null fall
			// through: echoes are handled by pushCartFfl's settle handler.
			deliverySync.desired = decision;
			applyInStore( decision );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ prefersCollection, offerPickup ] );

	// Once per mount: show the choice the server holds, unless the shopper has
	// already made one here.
	const restored = useRef( false );
	useEffect( () => {
		if ( restored.current || ! cartLoaded ) {
			return;
		}
		restored.current = true;
		if ( selected || inStore || isCr ) {
			return;
		}
		const held =
			lastChoice.current === undefined
				? liveMixed.ffl
				: lastChoice.current;
		const choice = restoredChoice( held, {
			pickupLicense,
			crEnabled,
			pickingUp: offerPickup && prefersCollection,
		} );
		if ( choice === 'dealer' ) {
			setSelected( held );
		} else if ( choice === 'cr' ) {
			setIsCr( true );
			setCrLicense( held.license_number );
			lastPushedCr.current = held.license_number;
		} else if ( choice === 'clear' ) {
			clearSelection();
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ cartLoaded ] );

	function onToggleCr( checked ) {
		invalidateSearch();
		setIsCr( checked );
		if ( checked ) {
			deliverySync.desired = false;
			// Tear down any dealer/pickup selection through the shared
			// helper: its clearSelection() also resets the C&R dedupe ref,
			// so the cart's FFL payload cannot survive the mode switch.
			if ( inStore || selected ) {
				applyInStore( false );
			}
			setResults( [] );
			setFilterZip( '' );
			// C&R ships to the shopper's own premises, so Delivery must fall
			// back to Ship. Without this the sync effect would see a stale
			// prefersCollection=true and re-select Pick up (tug-of-war).
			setDeliveryPickup( false );
			pushCr( crLicense );
		} else {
			setCrLicense( '' );
			clearSelection();
		}
	}

	/**
	 * The segmented control. Each mode change goes through the same handlers
	 * the 1.0.0 checkboxes used, so the store sync and the cart payload are
	 * unchanged: Pick up = tick pickup, C&R = tick C&R, Dealer = untick both.
	 * @param next
	 */
	function chooseMode( next ) {
		if ( next === mode ) {
			return;
		}
		if ( next === 'pickup' ) {
			onToggleInStore( true );
		} else if ( next === 'cr' ) {
			onToggleCr( true );
		} else {
			if ( isCr ) {
				onToggleCr( false );
			}
			if ( inStore ) {
				onToggleInStore( false );
			}
		}
	}

	// Mixed cart: the shipping rates are recomputed server-side from this
	// choice (MixedShipping), so it goes through the same counted push.
	function onToggleShipHome( checked ) {
		pushCart( { ship_home: checked } );
	}

	function onChangeCrLicense( raw ) {
		const value = normalizeCrInput( raw );
		setCrLicense( value );
		pushCr( value );
	}

	function onEnter( fn ) {
		return ( e ) => {
			if ( e.key === 'Enter' ) {
				e.preventDefault();
				fn();
			}
		};
	}

	const mode = currentMode( { inStore, isCr } );
	const modes = visibleModes( { offerPickup, crEnabled } );
	const MODE_LABELS = {
		dealer: __( 'Dealer', 'opengunstore' ),
		pickup: __( 'Pick up', 'opengunstore' ),
		cr: __( 'C&R', 'opengunstore' ),
	};

	// Arrows move focus only; Space/Enter/click commit. Committing a mode
	// clears the dealer and pushes the cart, so it must not happen on the way
	// past a segment.
	function onModeKey( e, i ) {
		const next = rovingIndex( i, e.key, modes.length );
		if ( next < 0 ) {
			return;
		}
		e.preventDefault();
		setSegFocus( next );
		segRefs.current[ next ]?.focus();
	}

	function onRowKey( e, i ) {
		const next = rovingIndex( i, e.key, results.length );
		if ( next < 0 ) {
			return;
		}
		e.preventDefault();
		setActiveRow( next );
		rowRefs.current[ next ]?.focus();
	}

	const crStatus = crLicenseStatus( crLicense );
	const CR_MESSAGES = {
		bad_format: [
			__(
				'Enter your full C&R license number in the format X-XX-XXX-03-XX-XXXXX.',
				'opengunstore'
			),
			'error',
		],
		not_cr: [
			__(
				'That is not a Type 03 (Curio & Relic) license — the fourth group must be 03. Use the dealer search above instead.',
				'opengunstore'
			),
			'error',
		],
		ok: [
			// One format string, not three concatenated fragments: a translator
			// needs to be able to move the number within the sentence.
			sprintf(
				/* translators: %s is the shopper's C&R license number. */
				__(
					'C&R license recorded: %s. Firearms will ship to your address above.',
					'opengunstore'
				),
				crLicense
			),
			'success',
		],
	};
	const [ crMessage, crMessageType ] = CR_MESSAGES[ crStatus ] || [
		'',
		'info',
	];

	const MIXED_MESSAGES = {
		cr: __(
			'Everything on this order ships to your address.',
			'opengunstore'
		),
		pickup: __(
			'Everything on this order is picked up at the store.',
			'opengunstore'
		),
		split_default: __(
			'Firearms ship to your selected FFL dealer. Other items ship to your shipping address.',
			'opengunstore'
		),
		split_home: __(
			'Firearms ship to your selected FFL dealer. Other items ship separately to your shipping address.',
			'opengunstore'
		),
		all_ffl: __(
			'Everything on this order ships to your selected FFL dealer.',
			'opengunstore'
		),
	};

	const showSummary = mode === 'dealer' && selected && ! changing;
	const segStop =
		segFocus >= 0 && segFocus < modes.length
			? segFocus
			: Math.max( modes.indexOf( mode ), 0 );
	// The status line is the screen-reader announcement for every search and
	// pick; when a card already shows the pick, it stays announced but unseen.
	const statusHidden = showSummary || mode === 'pickup';
	const rowStop = results.some(
		( r ) => selected && r.license_number === selected.license_number
	)
		? results.findIndex(
				( r ) => r.license_number === selected.license_number
		  )
		: Math.min( activeRow, Math.max( results.length - 1, 0 ) );

	return (
		<div className="ffl-core-block-widget ogs-checkout" ref={ rootRef }>
			<h2 className="wc-block-components-title ogs-title">
				{ __( 'Where should the firearm go?', 'opengunstore' ) }
			</h2>

			{ showModeSwitch( modes ) && (
				<div
					className="ogs-segments"
					onBlur={ ( e ) => {
						if ( ! e.currentTarget.contains( e.relatedTarget ) ) {
							setSegFocus( -1 );
						}
					} }
					role="radiogroup"
					aria-label={ __(
						'Where should the firearm go?',
						'opengunstore'
					) }
				>
					{ modes.map( ( m, i ) => (
						<button
							key={ m }
							type="button"
							role="radio"
							aria-checked={ mode === m }
							tabIndex={ i === segStop ? 0 : -1 }
							className={
								'ogs-segment' +
								( mode === m ? ' is-checked' : '' )
							}
							ref={ ( el ) => ( segRefs.current[ i ] = el ) }
							onClick={ () => chooseMode( m ) }
							onFocus={ () => setSegFocus( i ) }
							onKeyDown={ ( e ) => onModeKey( e, i ) }
						>
							{ MODE_LABELS[ m ] }
						</button>
					) ) }
				</div>
			) }

			{ mode === 'dealer' &&
				cfg.cartMeta?.fulfillment?.direct_firearm && (
					<p className="ogs-line">
						{ __(
							'A firearm on this order ships from our distributor directly to the dealer you choose.',
							'opengunstore'
						) }
					</p>
				) }

			{ mode === 'dealer' && showSummary && (
				<>
					<div className="ogs-card is-chosen">
						<div className="ogs-card__body">
							<strong>{ dealerName( selected ) }</strong>
							{ selected.premise_street && (
								<span>{ selected.premise_street }</span>
							) }
							{ cityLine( selected ) && (
								<span>{ cityLine( selected ) }</span>
							) }
							<span className="ogs-muted">
								{ selected.license_number }
							</span>
						</div>
						<button
							type="button"
							className="ogs-link"
							ref={ changeRef }
							onClick={ () => {
								focusNext.current = 'query';
								setChanging( true );
							} }
						>
							{ __( 'Change', 'opengunstore' ) }
						</button>
					</div>
					<p className="ogs-line">
						{ __(
							'Call the dealer to confirm they accept transfers.',
							'opengunstore'
						) }
					</p>
				</>
			) }

			{ mode === 'dealer' && ! showSummary && (
				<div className="ogs-search">
					<label className="ogs-field ogs-field--query">
						<span>
							{ __( 'ZIP or FFL number', 'opengunstore' ) }
						</span>
						<input
							type="text"
							className="ffl-core-ffl-number"
							ref={ queryRef }
							maxLength={ 40 }
							value={ query }
							autoComplete="off"
							enterKeyHint="search"
							onChange={ ( e ) => {
								invalidateSearch();
								setQuery( e.target.value );
							} }
							onKeyDown={ onEnter( onSearch ) }
						/>
					</label>
					<label className="ogs-field ogs-field--radius">
						<span>{ __( 'Within', 'opengunstore' ) }</span>
						<select
							value={ radius }
							onChange={ ( e ) =>
								setRadius( Number( e.target.value ) )
							}
						>
							{ RADIUS_OPTIONS.map( ( r ) => (
								<option key={ r } value={ r }>
									{ distanceLabel( String( r ) ) }
								</option>
							) ) }
						</select>
					</label>
					<button
						type="button"
						className="wc-block-components-button wp-element-button ogs-button"
						onClick={ onSearch }
						disabled={ loading }
					>
						{ __( 'Search', 'opengunstore' ) }
					</button>
					{ selected && changing && (
						<button
							type="button"
							className="ogs-link ogs-cancel"
							onClick={ () => {
								// Back to the card, nothing changed: drop any
								// lookup in flight so it cannot pick over it.
								invalidateSearch();
								focusNext.current = 'change';
								setChanging( false );
							} }
						>
							{ __( 'Cancel', 'opengunstore' ) }
						</button>
					) }
				</div>
			) }

			{ mode !== 'cr' && (
				<div
					className={
						`ogs-status ogs-status--${ statusType }` +
						( statusHidden ? ' ogs-sr-only' : '' )
					}
					role="status"
					aria-live="polite"
				>
					{ status }
				</div>
			) }

			{ mode === 'dealer' && ! showSummary && filterZip && (
				<div className="ogs-filter">
					<label className="ogs-field ogs-field--name">
						<span>{ __( 'Filter by name', 'opengunstore' ) }</span>
						<input
							type="text"
							value={ name }
							autoComplete="off"
							enterKeyHint="search"
							onChange={ ( e ) => setName( e.target.value ) }
							onKeyDown={ onEnter( onFilter ) }
						/>
					</label>
					<button
						type="button"
						className="ogs-link"
						onClick={ onFilter }
						disabled={ loading }
					>
						{ __( 'Filter', 'opengunstore' ) }
					</button>
				</div>
			) }

			{ mode === 'dealer' && ! showSummary && results.length > 0 && (
				<div
					className="ogs-results"
					role="radiogroup"
					aria-label={ __( 'Dealers', 'opengunstore' ) }
				>
					{ results.map( ( r, i ) => {
						const checked = Boolean(
							selected &&
								selected.license_number === r.license_number
						);
						const distance = resultsByLicense
							? ''
							: distanceLabel( r.distance_miles );
						return (
							<button
								key={ r.license_number }
								type="button"
								role="radio"
								aria-checked={ checked }
								tabIndex={ i === rowStop ? 0 : -1 }
								className={
									'ogs-row' + ( checked ? ' is-checked' : '' )
								}
								ref={ ( el ) => ( rowRefs.current[ i ] = el ) }
								onClick={ () => pickResult( r ) }
								onFocus={ () => setActiveRow( i ) }
								onKeyDown={ ( e ) => onRowKey( e, i ) }
							>
								<span
									className="ogs-radio"
									aria-hidden="true"
								/>
								<span className="ogs-row__body">
									<strong>{ dealerName( r ) }</strong>
									<span>
										{ [ r.premise_street, cityLine( r ) ]
											.filter( Boolean )
											.join( ', ' ) }
									</span>
								</span>
								{ distance && (
									<span className="ogs-row__distance">
										{ distance }
									</span>
								) }
							</button>
						);
					} ) }
				</div>
			) }

			{ mode === 'pickup' && (
				<div className="ogs-card is-chosen">
					<div className="ogs-card__body">
						<strong>
							{ cfg.storeName ||
								__( 'In-Store Pickup', 'opengunstore' ) }
						</strong>
					</div>
				</div>
			) }

			{ mode === 'cr' && (
				<div className="ogs-cr">
					<label className="ogs-field">
						<span>
							{ __( 'Your C&R license number', 'opengunstore' ) }
						</span>
						<input
							type="text"
							className="ffl-core-cr-license"
							maxLength={ 20 }
							value={ crLicense }
							placeholder="X-XX-XXX-03-XX-XXXXX"
							autoComplete="off"
							onChange={ ( e ) =>
								onChangeCrLicense( e.target.value )
							}
						/>
					</label>
					<div
						className={ `ogs-status ogs-status--${ crMessageType }` }
						role="status"
						aria-live="polite"
					>
						{ crMessage }
					</div>
					<p className="ogs-fine">
						{ __(
							"By placing this order I certify that: (1) I hold a current, valid ATF Type 03 Collector of Curios and Relics license; (2) every firearm in this order is a curio or relic eligible for transfer to my collector's license; (3) the shipping address on this order is the premises address printed on my license; and (4) I will provide a signed copy of my license on request.",
							'opengunstore'
						) }
					</p>
					<p className="ogs-fine">
						{ cfg.storeName
							? sprintf(
									/* translators: %s: the store's name */
									__(
										'%s verifies every C&R license before shipping. If the license cannot be verified, or an item is not C&R eligible, we will contact you and may cancel the order and refund it in full.',
										'opengunstore'
									),
									cfg.storeName
							  )
							: __(
									'We verify every C&R license before shipping. If the license cannot be verified, or an item is not C&R eligible, we will contact you and may cancel the order and refund it in full.',
									'opengunstore'
							  ) }
					</p>
					<p className="ogs-fine ogs-strong">
						{ __(
							'Firearms on this order ship directly to you at the shipping address above. It must match the premises address on your C&R license.',
							'opengunstore'
						) }
					</p>
				</div>
			) }

			{ cfg.cartMeta?.isMixed && (
				<div className="ogs-mixed">
					<p className="ogs-line">
						{
							MIXED_MESSAGES[
								mixedMessage( {
									isCr,
									inStore,
									toFfl: Boolean( liveMixed.to_ffl ),
									shipHome,
								} )
							]
						}
					</p>
					{ shipHomeOffered( {
						isCr,
						inStore,
						eligible: liveMixed.ship_home_eligible,
					} ) && (
						<label className="ogs-switch">
							<input
								type="checkbox"
								role="switch"
								className="ffl-core-ship-home"
								checked={ shipHome }
								onChange={ ( e ) =>
									onToggleShipHome( e.target.checked )
								}
							/>
							<span
								className="ogs-switch__track"
								aria-hidden="true"
							/>
							<span>
								{ __(
									'Ship non-firearm items to my shipping address instead (separate package; shipping may be higher)',
									'opengunstore'
								) }
							</span>
						</label>
					) }
				</div>
			) }

			{ /* The key forces a remount when the doc type changes: without it
			     React reuses the same instance, and files uploaded under one doc
			     type would still be listed as "✓ uploaded" under the other. */ }
			{ isCr ? (
				<DocumentUpload
					key="cr"
					docType="cr_license"
					label={ __(
						'Upload a signed copy of your C&R license (optional — speeds up verification)',
						'opengunstore'
					) }
				/>
			) : (
				<DocumentUpload key="other" />
			) }
		</div>
	);
}
