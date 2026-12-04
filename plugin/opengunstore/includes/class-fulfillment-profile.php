<?php
/**
 * Fulfillment profile — the storefront's read-only view of how a product is
 * fulfilled, built from the meta the POS listing push stamps on it.
 *
 * The POS decides everything (which distributor, drop-ship or to-store,
 * restricted states); this layer only reads what it wrote and turns it into
 * the promises the shopper sees: "ships direct from our distributor", the
 * lead time, "cannot ship to CA". It never writes product meta and never
 * talks to the POS.
 *
 * Meta read (all POS-owned, see ffl_woo_sync mapping.py):
 *   _osa_fulfillment_mode  "Direct" | "To Store" | absent (store stock)
 *   _osa_lead_days         "3-7" | "5" | absent  (business days, min-max)
 *   _osa_restricted_states CSV of state codes, "" = none (RestrictedStates)
 *   _osa_preorder          "1" = pre-order (an ordinary in-stock product whose
 *                          stock is the remaining pre-order slots); absent/"" = no
 *   _osa_preorder_eta      YYYY-MM-DD or "" (arrival not known)
 *
 * Fail-closed rule: anything unreadable is treated as ordinary store stock.
 * A product is never silently promised as a drop-ship because a field was
 * malformed — the worse mistake is promising a lead time we cannot keep.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class FulfillmentProfile {

	public const META_MODE      = '_osa_fulfillment_mode';
	public const META_LEAD_DAYS = '_osa_lead_days';
	public const META_PREORDER     = '_osa_preorder';
	public const META_PREORDER_ETA = '_osa_preorder_eta';

	public const MODE_STOCK    = 'stock';
	public const MODE_DIRECT   = 'direct';
	public const MODE_TO_STORE = 'to_store';

	/**
	 * @param mixed $product WC_Product|null.
	 * @return array{mode:string,restricted_states:array<int,string>,lead_days:array{0:int,1:int}|null,in_stock:bool,preorder:bool,preorder_eta:string|null}
	 */
	public static function for_product( $product ): array {
		if ( ! $product instanceof \WC_Product ) {
			return self::empty();
		}
		$parent = self::parent_of( $product );
		return array(
			'mode'              => self::parse_mode( self::meta( $product, $parent, self::META_MODE ) ),
			'restricted_states' => RestrictedStates::parse_list( self::meta( $product, $parent, RestrictedStates::META_KEY ) ),
			'lead_days'         => self::parse_lead_days( self::meta( $product, $parent, self::META_LEAD_DAYS ) ),
			'in_stock'          => (bool) $product->is_in_stock(),
			'preorder'          => self::parse_preorder( self::meta( $product, $parent, self::META_PREORDER ) ),
			'preorder_eta'      => self::parse_eta( self::meta( $product, $parent, self::META_PREORDER_ETA ) ),
		);
	}

	/**
	 * summarize_cart() for the live cart, computed once per request per cart
	 * state: the block config, the FFL widget, the parcels notice and the PO Box
	 * guard all ask during one page render, and the answer cannot change
	 * between them unless the cart did (keyed on WooCommerce's own cart hash).
	 *
	 * @return array<string,mixed>
	 */
	public static function live_cart_summary(): array {
		static $memo = array();
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || empty( WC()->cart ) || ! method_exists( WC()->cart, 'get_cart' ) ) {
			return self::summarize_cart( array() );
		}
		$cart  = WC()->cart;
		$state = self::customer_ship_state();
		$hash  = method_exists( $cart, 'get_cart_hash' ) ? (string) $cart->get_cart_hash() : '';
		if ( '' === $hash ) {
			return self::summarize_cart( $cart->get_cart(), $state );
		}
		// The destination state decides which lines go to the FFL, so it is
		// part of the answer's identity alongside the cart contents.
		$key = $hash . '|' . $state;
		if ( ! isset( $memo[ $key ] ) ) {
			$memo = array( $key => self::summarize_cart( $cart->get_cart(), $state ) );
		}
		return $memo[ $key ];
	}

	/** The customer's shipping state as entered so far (billing as the fallback), or ''. */
	private static function customer_ship_state(): string {
		$customer = isset( WC()->customer ) && is_object( WC()->customer ) ? WC()->customer : null;
		if ( null === $customer || ! method_exists( $customer, 'get_shipping_state' ) ) {
			return '';
		}
		return (string) ( $customer->get_shipping_state() ?: ( method_exists( $customer, 'get_billing_state' ) ? $customer->get_billing_state() : '' ) );
	}

	/** @return array{mode:string,restricted_states:array<int,string>,lead_days:null,in_stock:bool,preorder:bool,preorder_eta:null} */
	public static function empty(): array {
		return array(
			'mode'              => self::MODE_STOCK,
			'restricted_states' => array(),
			'lead_days'         => null,
			'in_stock'          => false,
			'preorder'          => false,
			'preorder_eta'      => null,
		);
	}

	/**
	 * The POS flags a pre-order with the string "1"; it deletes or blanks the
	 * meta otherwise, so anything but "1" is an ordinary product.
	 *
	 * @param mixed $raw
	 */
	public static function parse_preorder( $raw ): bool {
		return ( is_string( $raw ) || is_int( $raw ) ) && '1' === trim( (string) $raw );
	}

	/**
	 * A real calendar date as YYYY-MM-DD, else null ("arrival not known").
	 *
	 * @param mixed $raw
	 */
	public static function parse_eta( $raw ): ?string {
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$raw = trim( $raw );
		$d   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $raw, new \DateTimeZone( 'UTC' ) );
		return false !== $d && $d->format( 'Y-m-d' ) === $raw ? $raw : null;
	}

	/**
	 * "Direct" / "To Store" as the POS spells them; anything else is store stock.
	 *
	 * @param mixed $raw
	 */
	public static function parse_mode( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return self::MODE_STOCK;
		}
		$v = strtolower( trim( $raw ) );
		if ( 'direct' === $v ) {
			return self::MODE_DIRECT;
		}
		if ( 'to store' === $v || 'to_store' === $v ) {
			return self::MODE_TO_STORE;
		}
		return self::MODE_STOCK;
	}

	/**
	 * "3-7" → [3, 7]; "5" → [5, 5]; anything else → null. Zero and negative
	 * values are not a lead time, and a reversed range is a typo, not a promise.
	 *
	 * @param mixed $raw
	 * @return array{0:int,1:int}|null
	 */
	public static function parse_lead_days( $raw ): ?array {
		if ( ! is_string( $raw ) && ! is_int( $raw ) ) {
			return null;
		}
		$raw = trim( (string) $raw );
		if ( ! preg_match( '/^(\d{1,3})(?:\s*[-–]\s*(\d{1,3}))?$/u', $raw, $m ) ) {
			return null;
		}
		$min = (int) $m[1];
		$max = isset( $m[2] ) && '' !== $m[2] ? (int) $m[2] : $min;
		if ( $min <= 0 || $max < $min ) {
			return null;
		}
		return array( $min, $max );
	}

	// ----------------------------------------------------------- sentences

	/**
	 * The one-line fulfillment promise for a product page, or '' for ordinary
	 * store stock (which needs no explanation) and for anything not in stock
	 * (WooCommerce already says "out of stock"; a lead time next to it lies).
	 *
	 * The lead time is the distributor's DROP-SHIP window, so only a direct
	 * line carries it — a to-store unit adds inbound freight, receiving and our
	 * own reship, which that number does not describe (summarize_cart applies
	 * it to the direct lane alone for the same reason).
	 *
	 * A pre-order replaces the lane sentence: that is the promise that matters
	 * for a unit we have not received yet.
	 *
	 * @param array<string,mixed> $profile for_product() output.
	 */
	public static function promise_text( array $profile ): string {
		if ( empty( $profile['in_stock'] ) ) {
			return '';
		}
		if ( ! empty( $profile['preorder'] ) ) {
			return self::preorder_text( $profile['preorder_eta'] ?? null );
		}
		switch ( $profile['mode'] ?? self::MODE_STOCK ) {
			case self::MODE_DIRECT:
				$text = __( 'Ships direct from our distributor', 'opengunstore' );
				$lead = self::lead_text( $profile['lead_days'] ?? null );
				return '' === $lead ? $text : $text . ' · ' . $lead;
			case self::MODE_TO_STORE:
				return __( 'Ships after arriving at our store', 'opengunstore' );
			default:
				return '';
		}
	}

	/**
	 * "Pre-order · ships Dec", or bare "Pre-order" when the arrival is not
	 * known — or already past: a date that has gone by is a broken promise, not
	 * a lead time, and the POS only refreshes it when someone edits the listing.
	 *
	 * @param mixed $eta raw ETA meta (or parse_eta() output).
	 */
	public static function preorder_text( $eta ): string {
		$label = __( 'Pre-order', 'opengunstore' );
		$eta   = self::parse_eta( $eta );
		$today = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d' ) : gmdate( 'Y-m-d' );
		if ( null === $eta || $eta < $today ) {
			return $label;
		}
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $eta, new \DateTimeZone( 'UTC' ) );
		/* translators: 1: "Pre-order", 2: arrival month, e.g. "Dec" */
		return sprintf( __( '%1$s · ships %2$s', 'opengunstore' ), $label, $date->format( 'M' ) );
	}

	/**
	 * "Cannot ship to: California, New York" — spelled out where WooCommerce
	 * knows the name, the bare code otherwise. '' when unrestricted.
	 *
	 * @param array<string,mixed> $profile for_product() output.
	 */
	public static function restriction_text( array $profile ): string {
		$codes = (array) ( $profile['restricted_states'] ?? array() );
		if ( array() === $codes ) {
			return '';
		}
		$table = RestrictedStates::states_table( 'US' );
		$names = array();
		foreach ( $codes as $code ) {
			$names[] = isset( $table[ $code ] ) ? (string) $table[ $code ] : (string) $code;
		}
		/* translators: %s: comma-separated list of states */
		return sprintf( __( 'Cannot ship to: %s', 'opengunstore' ), implode( ', ', $names ) );
	}

	/**
	 * @param array{0:int,1:int}|null $lead
	 */
	public static function lead_text( ?array $lead ): string {
		if ( null === $lead ) {
			return '';
		}
		list( $min, $max ) = $lead;
		if ( $min === $max ) {
			/* translators: %d: number of business days */
			return sprintf( _n( '%d business day', '%d business days', $min, 'opengunstore' ), $min );
		}
		/* translators: 1: minimum days, 2: maximum days */
		return sprintf( __( '%1$d–%2$d business days', 'opengunstore' ), $min, $max );
	}

	// ---------------------------------------------------------------- cart

	/**
	 * How many parcels a cart will ship in, and what to tell the shopper.
	 *
	 * Counts LINES per lane (a shopper reads "2 items", not units). A lane
	 * ships one parcel per destination it serves: store stock ships from us,
	 * direct lines ship from the distributor, to-store lines ship from us once
	 * they arrive — and within any lane a line goes to the FFL dealer or to the
	 * shopper by the checkout's own routing, CartClassifier::item_requires_ffl
	 * for the destination state (firearms always; ammunition or every
	 * non-firearm too in the states that require it). The direct lane's lead
	 * time is the widest range across its lines, because one slow item holds
	 * the parcel.
	 *
	 * The count is a floor: direct lines may come from more than one
	 * distributor or warehouse, which the product meta cannot tell us — so a
	 * direct lane of two or more lines is worded "at least".
	 *
	 * The sentence is only for a cart that spans lanes: a single-lane cart that
	 * splits by destination alone is already explained by that widget notice.
	 *
	 * @param iterable<mixed> $cart_items WC()->cart->get_cart() rows (or any
	 *                                    iterable of ['data' => WC_Product]).
	 * @param string          $ship_state Destination state ('' = not known yet).
	 * @return array{store:int,direct:int,to_store:int,parcels:int,lanes:int,split:array<int,string>,lead_days:array{0:int,1:int}|null,direct_firearm:bool,text:string}
	 */
	public static function summarize_cart( iterable $cart_items, string $ship_state = '' ): array {
		$classifier = new CartClassifier();
		$out = array(
			'store'          => 0,
			'direct'         => 0,
			'to_store'       => 0,
			'parcels'        => 0,
			'lanes'          => 0,
			'split'          => array(),
			'lead_days'      => null,
			'direct_firearm' => false,
			'text'           => '',
		);
		$dests = array();   // lane => [ 'ffl' | 'customer' => true ]
		foreach ( $cart_items as $item ) {
			$product = is_array( $item ) ? ( $item['data'] ?? null ) : $item;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$profile = self::for_product( $product );
			$mode    = $profile['mode'];
			// The summary's lane keys are store/direct/to_store; the mode word
			// for ordinary stock is 'stock'. Map it rather than trusting the
			// two vocabularies to stay identical.
			$lane = self::MODE_STOCK === $mode ? 'store' : $mode;
			++$out[ $lane ];
			$dests[ $lane ][ $classifier->item_requires_ffl( $product, $ship_state ) ? 'ffl' : 'customer' ] = true;
			if ( self::MODE_DIRECT === $mode ) {
				$out['lead_days'] = self::widen( $out['lead_days'], $profile['lead_days'] );
				if ( ProductMeta::is_firearm( $product ) ) {
					$out['direct_firearm'] = true;
				}
			}
		}
		foreach ( $dests as $lane => $to ) {
			$out['parcels'] += count( $to );
			if ( 2 === count( $to ) ) {
				$out['split'][] = $lane;
			}
		}
		$out['lanes'] = count( $dests );
		$out['text']  = self::parcels_text( $out );
		return $out;
	}

	/**
	 * The parcels sentence, or '' when everything ships together.
	 *
	 * @param array<string,mixed> $summary summarize_cart() output.
	 */
	public static function parcels_text( array $summary ): string {
		if ( (int) ( $summary['lanes'] ?? 0 ) < 2 ) {
			return '';
		}
		$split = (array) ( $summary['split'] ?? array() );
		$both  = static fn( string $lane, string $part ): string => in_array( $lane, $split, true )
			/* translators: %s: a lane of the order, e.g. "2 items from our store" */
			? sprintf( __( '%s — to your FFL dealer and to you', 'opengunstore' ), $part )
			: $part;
		$parts = array();
		if ( (int) $summary['store'] > 0 ) {
			/* translators: %d: number of items */
			$parts[] = $both( 'store', sprintf( _n( '%d item from our store', '%d items from our store', (int) $summary['store'], 'opengunstore' ), (int) $summary['store'] ) );
		}
		if ( (int) $summary['direct'] > 0 ) {
			/* translators: %d: number of items */
			$direct = sprintf( _n( '%d item direct from our distributor', '%d items direct from our distributor', (int) $summary['direct'], 'opengunstore' ), (int) $summary['direct'] );
			$lead   = self::lead_text( $summary['lead_days'] ?? null );
			$parts[] = $both( 'direct', '' === $lead ? $direct : $direct . ' (' . $lead . ')' );
		}
		if ( (int) $summary['to_store'] > 0 ) {
			/* translators: %d: number of items */
			$parts[] = $both( 'to_store', sprintf( _n( '%d item shipped after it arrives at our store', '%d items shipped after they arrive at our store', (int) $summary['to_store'], 'opengunstore' ), (int) $summary['to_store'] ) );
		}
		$sentence = (int) $summary['direct'] >= 2
			/* translators: 1: minimum number of parcels, 2: the lanes, semicolon-separated */
			? __( 'Your order ships in at least %1$d parcels: %2$s.', 'opengunstore' )
			/* translators: 1: number of parcels, 2: the lanes, semicolon-separated */
			: __( 'Your order ships in %1$d parcels: %2$s.', 'opengunstore' );
		return sprintf( $sentence, (int) $summary['parcels'], implode( '; ', $parts ) );
	}

	// ------------------------------------------------------------ internals

	/**
	 * @param array{0:int,1:int}|null $a
	 * @param array{0:int,1:int}|null $b
	 * @return array{0:int,1:int}|null
	 */
	private static function widen( ?array $a, ?array $b ): ?array {
		if ( null === $a ) {
			return $b;
		}
		if ( null === $b ) {
			return $a;
		}
		return array( min( $a[0], $b[0] ), max( $a[1], $b[1] ) );
	}

	/**
	 * The parent of a variation, loaded ONCE per profile read — the listing
	 * push writes the parent, and WC_Product_Variation does not inherit custom
	 * meta (the same trap ProductMeta::has_flag documents). Null for a plain
	 * product or when the parent cannot be loaded.
	 */
	private static function parent_of( \WC_Product $product ): ?\WC_Product {
		if ( ! method_exists( $product, 'get_parent_id' ) || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id <= 0 ) {
			return null;
		}
		$parent = wc_get_product( $parent_id );
		return $parent instanceof \WC_Product ? $parent : null;
	}

	/**
	 * Read a POS-owned meta off the product, else off its (pre-loaded) parent.
	 *
	 * @return mixed
	 */
	private static function meta( \WC_Product $product, ?\WC_Product $parent, string $key ) {
		// Guarded: a partial product double (tests, other plugins' stand-ins)
		// without get_meta() reads as store stock rather than fataling a page.
		if ( ! method_exists( $product, 'get_meta' ) ) {
			return '';
		}
		$value = $product->get_meta( $key );
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			return $value;
		}
		return null !== $parent && method_exists( $parent, 'get_meta' ) ? $parent->get_meta( $key ) : '';
	}
}
