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
	 * own reship, which that number does not describe.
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
	 * Whether a firearm in the cart ships straight from the distributor to the
	 * dealer: both checkouts say so above the dealer search.
	 *
	 * @param iterable<mixed> $cart_items WC()->cart->get_cart() rows.
	 */
	public static function has_direct_firearm( iterable $cart_items ): bool {
		foreach ( $cart_items as $item ) {
			$product = is_array( $item ) ? ( $item['data'] ?? null ) : $item;
			if ( $product instanceof \WC_Product && ProductMeta::is_firearm( $product ) && self::MODE_DIRECT === self::for_product( $product )['mode'] ) {
				return true;
			}
		}
		return false;
	}

	// ------------------------------------------------------------ internals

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
