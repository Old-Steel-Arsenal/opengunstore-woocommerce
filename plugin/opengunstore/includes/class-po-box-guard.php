<?php
/**
 * PO Box / military-mail guard for drop-ship lines.
 *
 * Distributors ship by carrier and refuse post-office boxes and military mail
 * (Sports South Order Fulfillment Overview §V.B: "will not ship to APO, FPO,
 * or PO Boxes"; RSR likewise). A drop-ship line addressed to either is an
 * order the distributor will bounce after the shopper has paid, so it is
 * stopped at checkout instead.
 *
 * Scope is deliberately narrow: only lines that (a) the POS marked
 * `_osa_fulfillment_mode = Direct` and (b) ship to the CUSTOMER's address —
 * a direct firearm goes to the FFL premise, a to-store line ships from us
 * (USPS delivers to PO Boxes), store stock is our own carrier choice. In-store
 * pickup has no shipping address and is skipped.
 *
 * Three hooks, one predicate:
 *   - classic checkout: `woocommerce_after_checkout_validation` (posted address);
 *   - Blocks cart:      `woocommerce_store_api_cart_errors` — advisory, so the
 *     shopper hears it while still in the cart rather than at Place Order. Off
 *     on the checkout routes for the same reason RestrictedStatesGuard's is:
 *     WooCommerce validates the cart before applying the posted address there;
 *   - Blocks checkout:  `woocommerce_store_api_checkout_update_order_from_request`
 *     (the order's address, already applied from the request), aborting with
 *     the Store API's RouteException exactly as OrderMeta does — the authority.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class PoBoxGuard {

	public const ERROR_CODE = 'ffl_core_po_box';

	public function register(): void {
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate_classic' ), 25, 2 );
		add_action( 'woocommerce_store_api_cart_errors', array( $this, 'precheck_store_api_cart' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'validate_store_api' ), 5, 2 );
	}

	/**
	 * Blocks cart pre-check (advisory). Reads the customer's current shipping
	 * address from the session; the checkout-time gate below stays the authority.
	 * Route awareness is RestrictedStatesGuard's (one capture, one exclusion
	 * list) — this guard never runs where that one would not.
	 *
	 * @param mixed $errors WP_Error accumulator supplied by WooCommerce.
	 * @param mixed $cart   WC_Cart (unused; the live cart is read).
	 */
	public function precheck_store_api_cart( $errors, $cart = null ): void {
		if ( ! is_object( $errors ) || ! method_exists( $errors, 'add' ) ) {
			return;
		}
		if ( ! RestrictedStatesGuard::should_precheck_cart( RestrictedStatesGuard::current_rest_route() ) ) {
			return;
		}
		if ( self::session_is_pickup() ) {
			return;
		}
		$customer = ( function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->customer ) ) ? WC()->customer : null;
		if ( ! is_object( $customer ) || ! method_exists( $customer, 'get_shipping_address_1' ) ) {
			return;
		}
		$line1 = (string) $customer->get_shipping_address_1();
		$line2 = (string) $customer->get_shipping_address_2();
		$city  = (string) $customer->get_shipping_city();
		if ( '' === trim( $line1 . $line2 ) ) {
			// Nothing entered yet — the billing address is the fallback Woo will use.
			$line1 = (string) $customer->get_billing_address_1();
			$line2 = (string) $customer->get_billing_address_2();
			$city  = (string) $customer->get_billing_city();
		}
		$state = (string) ( $customer->get_shipping_state() ?: $customer->get_billing_state() );
		if ( ! self::is_refused_address( $line1, $line2, $city, $state ) ) {
			return;
		}
		$names = self::direct_to_customer_lines( self::cart_items(), $state );
		if ( array() !== $names ) {
			$errors->add( self::ERROR_CODE, self::message( $names ) );
		}
	}

	// ------------------------------------------------------------- predicates

	/** A PO Box or military mail — either one a carrier-only distributor refuses. */
	public static function is_refused_address( string $line1, string $line2, string $city, string $state ): bool {
		return self::is_po_box( $line1, $line2 ) || self::is_military( $line1, $line2, $city, $state );
	}

	/**
	 * Military mail: the AA/AE/AP "states", an APO/FPO/DPO city, or the
	 * "PSC 1234 Box 5678" / "Unit 2050 Box 4190" / "CMR 450 Box 1" line forms.
	 */
	public static function is_military( string $line1, string $line2, string $city, string $state ): bool {
		if ( in_array( strtoupper( trim( $state ) ), array( 'AA', 'AE', 'AP' ), true ) ) {
			return true;
		}
		if ( preg_match( '/^\s*[adf]\.?\s*p\.?\s*o\.?(?![a-z])/i', $city ) ) {
			return true;
		}
		foreach ( array( $line1, $line2 ) as $line ) {
			if ( preg_match( '/\b(?:psc|cmr|unit)\s*#?\s*\d+\s*,?\s*box\s*#?\s*\d+/i', $line ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Does an address read as a post-office box?
	 *
	 * Catches "PO Box 12", "P.O. Box 12", "P O Box", "Post Office Box", "POB 12",
	 * "Box 12" at the start of a line. Not "Boxwood Lane" or "12 Box Elder Ct".
	 */
	public static function is_po_box( string ...$lines ): bool {
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( preg_match( '/\bp\.?\s*o\.?\s*box\b/i', $line )
				|| preg_match( '/\bpost\s*office\s*box\b/i', $line )
				|| preg_match( '/\bp\.?\s*o\.?\s*b\.?\s*#?\s*\d/i', $line )
				|| preg_match( '/^#?\s*box\s*#?\s*\d+\b/i', $line ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Does the cart hold a line that ships direct from a distributor to the
	 * customer's address?
	 *
	 * @param iterable<mixed> $cart_items WC()->cart->get_cart() rows.
	 * @param string          $ship_state Destination state (decides FFL routing).
	 * @return array<int,string> Names of the offending products, empty when none.
	 */
	public static function direct_to_customer_lines( iterable $cart_items, string $ship_state ): array {
		$classifier = new CartClassifier();
		$names      = array();
		foreach ( $cart_items as $item ) {
			$product = is_array( $item ) ? ( $item['data'] ?? null ) : $item;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			if ( FulfillmentProfile::MODE_DIRECT !== FulfillmentProfile::for_product( $product )['mode'] ) {
				continue;
			}
			if ( $classifier->item_requires_ffl( $product, $ship_state ) ) {
				continue;   // goes to the FFL premise, not the box
			}
			$names[] = method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '';
		}
		return array_values( array_filter( $names, static fn( $n ) => '' !== $n ) );
	}

	/**
	 * @param array<int,string> $names
	 */
	public static function message( array $names ): string {
		$list = implode( ', ', array_slice( $names, 0, 3 ) );
		return sprintf(
			/* translators: %s: product names */
			__( '%s ships directly from our distributor by carrier and cannot be delivered to a PO Box or a military (APO/FPO/DPO) address. Please use a street address, or choose in-store pickup.', 'opengunstore' ),
			$list
		);
	}

	// ------------------------------------------------------------------ hooks

	/**
	 * Classic checkout. Reads the posted address the way Validator does.
	 *
	 * @param array<string,mixed> $data   Posted checkout fields.
	 * @param mixed               $errors WP_Error accumulator.
	 */
	public function validate_classic( $data, $errors ): void {
		if ( ! is_array( $data ) || ! is_object( $errors ) || ! method_exists( $errors, 'add' ) ) {
			return;
		}
		if ( self::classic_is_pickup( $data ) ) {
			return;
		}
		$to_shipping = ! empty( $data['ship_to_different_address'] );
		$line1       = (string) ( $to_shipping ? ( $data['shipping_address_1'] ?? '' ) : ( $data['billing_address_1'] ?? '' ) );
		$line2       = (string) ( $to_shipping ? ( $data['shipping_address_2'] ?? '' ) : ( $data['billing_address_2'] ?? '' ) );
		$city        = (string) ( $to_shipping ? ( $data['shipping_city'] ?? '' ) : ( $data['billing_city'] ?? '' ) );
		$state       = (string) ( $to_shipping ? ( $data['shipping_state'] ?? '' ) : ( $data['billing_state'] ?? '' ) );
		if ( ! self::is_refused_address( $line1, $line2, $city, $state ) ) {
			return;
		}
		$names = self::direct_to_customer_lines( self::cart_items(), $state );
		if ( array() !== $names ) {
			$errors->add( self::ERROR_CODE, self::message( $names ) );
		}
	}

	/**
	 * Blocks checkout. The order carries the request's address by the time this
	 * action fires; a hit aborts the request and no order is placed.
	 *
	 * @param mixed $order   WC_Order.
	 * @param mixed $request WP_REST_Request (unused).
	 */
	public function validate_store_api( $order, $request = null ): void {
		if ( ! $order instanceof \WC_Order || self::order_is_pickup( $order ) ) {
			return;
		}
		if ( ! self::is_refused_address(
			(string) $order->get_shipping_address_1(),
			(string) $order->get_shipping_address_2(),
			(string) $order->get_shipping_city(),
			(string) $order->get_shipping_state()
		) ) {
			return;
		}
		$names = self::direct_to_customer_lines( self::cart_items(), (string) $order->get_shipping_state() );
		if ( array() === $names ) {
			return;
		}
		$message = self::message( $names );
		if ( class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( self::ERROR_CODE, $message, 400 );
		}
		throw new \RuntimeException( $message );
	}

	// -------------------------------------------------------------- internals

	/** @return iterable<mixed> */
	private static function cart_items(): iterable {
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || empty( WC()->cart ) || ! method_exists( WC()->cart, 'get_cart' ) ) {
			return array();
		}
		return (array) WC()->cart->get_cart();
	}

	/** Blocks: the chosen shipping methods live in the session until the order exists. */
	private static function session_is_pickup(): bool {
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! isset( WC()->session ) || ! is_object( WC()->session ) ) {
			return false;
		}
		foreach ( (array) WC()->session->get( 'chosen_shipping_methods' ) as $method ) {
			if ( self::is_pickup_method( (string) $method ) ) {
				return true;
			}
		}
		return false;
	}

	/** @param array<string,mixed> $data */
	private static function classic_is_pickup( array $data ): bool {
		foreach ( (array) ( $data['shipping_method'] ?? array() ) as $method ) {
			if ( self::is_pickup_method( (string) $method ) ) {
				return true;
			}
		}
		return false;
	}

	private static function order_is_pickup( \WC_Order $order ): bool {
		if ( ! method_exists( $order, 'get_shipping_methods' ) ) {
			return false;
		}
		foreach ( (array) $order->get_shipping_methods() as $line ) {
			$id = is_object( $line ) && method_exists( $line, 'get_method_id' ) ? (string) $line->get_method_id() : (string) $line;
			if ( self::is_pickup_method( $id ) ) {
				return true;
			}
		}
		return false;
	}

	/** Woo's own pickup ids: `local_pickup:3` (classic) and `pickup_location:1` (Blocks). */
	public static function is_pickup_method( string $id ): bool {
		return 0 === strpos( $id, 'local_pickup' ) || 0 === strpos( $id, 'pickup_location' );
	}
}
