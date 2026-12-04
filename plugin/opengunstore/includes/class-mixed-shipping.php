<?php
/**
 * Mixed cart (firearm + other items): the shopper chooses where the other
 * items go (owner ruling 2026-09-25).
 *
 *   - Default: everything ships to the FFL. The order's shipping address is
 *     the dealer's (ShippingOverride, mode "always"), and the drop-ship
 *     accessory class costs less — one destination, no second doorstep.
 *   - "Ship non-firearm items to my address": firearms still go to the FFL;
 *     every other item goes to the address the shopper typed. The order
 *     carries that address in META (the POS ships direct lines there), and the
 *     ShipStation export splits the store's parcel in two.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class MixedShipping {

	/** WC session: the shopper ticked "ship non-firearm items to my address". */
	public const SESSION_KEY = 'ffl_core_ship_home';

	/**
	 * Order meta: the shopper's own address, present only when they chose home.
	 * No leading underscore, so the order webhook always carries it to the POS
	 * (the same reason as OrderMeta::KEY_FFL_REV).
	 */
	public const META = 'ffl_core_ship_home';

	/** Shipping class the POS puts on drop-ship listings (listing.py). */
	public const DROPSHIP_CLASS = 'dropship-accessory';

	/**
	 * Checkout-only class for an antique going home apart from a dealer-bound gun;
	 * scripts/shipping-config-2026-10-10.php prices it at the class-less gun rate.
	 */
	public const ANTIQUE_CLASS = 'antique-firearm';

	/** @var array<string,int> Shipping class slug => term id (0 when absent). */
	private static array $class_ids = array();

	/** Flat-rate formula for that class when everything goes to the FFL. */
	public const OPTION_FFL_COST  = 'ffl_core_dropship_ffl_class_cost';
	public const DEFAULT_FFL_COST = '10 + ( [cost] * 0.01 )';

	public function register(): void {
		add_filter( 'woocommerce_shipping_flat_rate_instance_option', array( self::class, 'flat_rate_option' ), 10, 2 );
		add_filter( 'woocommerce_cart_shipping_packages', array( self::class, 'tag_packages' ) );
		add_filter( 'woocommerce_shipstation_orders_controller_get_order_data', array( self::class, 'export_order_data' ), 10, 2 );
		// Every checkout starts from the default (all to the FFL).
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'reset_choice' ) );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'reset_choice' ) );
	}

	public static function reset_choice(): void {
		self::set_wants_home( false );
	}

	/** The shopper's choice for the live session. */
	public static function wants_home(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->session || ! WC()->session->get( self::SESSION_KEY ) ) {
			return false;
		}
		// The widget hides the choice for in-store pickup and C&R; a tick left
		// in the session from before must not count.
		$selection = WC()->session->get( 'ffl_core_selection' );
		return ! self::pickup_or_cr( is_array( $selection ) ? $selection : array() );
	}

	/** @param array<string,mixed> $selection The dealer selection (or order FFL fields). */
	public static function pickup_or_cr( array $selection ): bool {
		$pickup = (string) get_option( 'ffl_core_in_store_pickup_license', '' );
		return ! empty( $selection['is_cr'] )
			|| ( '' !== $pickup && $pickup === (string) ( $selection['license_number'] ?? '' ) );
	}

	public static function set_wants_home( bool $home ): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( self::SESSION_KEY, $home );
		}
	}

	/**
	 * The live cart, classified the way the order will be (CartClassifier,
	 * against the shopper's shipping state) — only while mixed orders are
	 * redirected to the dealer (override mode "always"); otherwise none of this
	 * applies and the cart ships as before.
	 *
	 * @return array{mixed:bool, eligible:bool}
	 */
	public static function cart_state(): array {
		$none = array( 'ffl' => false, 'mixed' => false, 'eligible' => false );
		if ( ! function_exists( 'WC' ) || ! WC()->cart || ShippingOverride::MODE_ALWAYS !== ShippingOverride::mode() ) {
			return $none;
		}
		$state = WC()->customer ? (string) ( WC()->customer->get_shipping_state() ?: WC()->customer->get_billing_state() ) : '';
		// Asked several times per request (rates per package, both Store API
		// schemas); the cart hash + state is what the answer depends on.
		static $memo = array();
		$key = WC()->cart->get_cart_hash() . '|' . $state;
		if ( ! isset( $memo[ $key ] ) ) {
			$products = array();
			foreach ( WC()->cart->get_cart() as $row ) {
				$product = $row['data'] ?? null;
				if ( $product instanceof \WC_Product ) {
					$products[] = $product;
				}
			}
			$memo[ $key ] = self::classify( $products, $state );
		}
		return $memo[ $key ];
	}

	/**
	 * Pure over the products: mixed = something must go to the FFL and
	 * something need not; eligible for "ship home" = mixed and every FFL-bound
	 * item is a firearm. A non-firearm the shopper's state routes to an FFL
	 * (ammunition in a compliance state) makes the order all-FFL: a drop-ship
	 * leg carries one address, so it could not be kept away from their door.
	 *
	 * `ffl`: something goes to the dealer, so under mode "always" the whole
	 * order is redirected there unless it may go home. Items that ship
	 * nowhere (services) are left out.
	 *
	 * @param array<int,\WC_Product> $products
	 * @return array{ffl:bool, mixed:bool, eligible:bool}
	 */
	public static function classify( array $products, string $state ): array {
		$classifier = new CartClassifier();
		$ffl        = false;
		$free       = false;
		$ffl_other  = false;
		foreach ( $products as $product ) {
			if ( method_exists( $product, 'needs_shipping' ) && ! $product->needs_shipping() ) {
				continue;
			}
			if ( $classifier->item_requires_ffl( $product, $state ) ) {
				$ffl       = true;
				$ffl_other = $ffl_other || ! ProductMeta::is_firearm( $product );
			} else {
				$free = true;
			}
		}
		$mixed = $ffl && $free;
		return array( 'ffl' => $ffl, 'mixed' => $mixed, 'eligible' => $mixed && ! $ffl_other );
	}

	/** Non-firearm items actually go home: eligible and chosen. */
	public static function goes_home( array $cart, bool $wants ): bool {
		return $cart['eligible'] && $wants;
	}

	/** The cheaper drop-ship class cost applies: mixed cart, all to the FFL. */
	public static function ffl_rate_applies( array $cart, bool $wants ): bool {
		return $cart['mixed'] && ! self::goes_home( $cart, $wants );
	}

	/**
	 * `woocommerce_shipping_flat_rate_instance_option`: swap the drop-ship
	 * accessory class cost while everything is going to the FFL.
	 *
	 * @param mixed  $value
	 * @param string $key
	 * @return mixed
	 */
	/** Term id of the drop-ship accessory shipping class (0 when absent). */
	public static function dropship_class_id(): int {
		return self::class_id( self::DROPSHIP_CLASS );
	}

	private static function class_id( string $slug ): int {
		if ( ! isset( self::$class_ids[ $slug ] ) ) {
			$term                     = function_exists( 'get_term_by' ) ? get_term_by( 'slug', $slug, 'product_shipping_class' ) : null;
			self::$class_ids[ $slug ] = $term ? (int) $term->term_id : 0;
		}
		return self::$class_ids[ $slug ];
	}

	public static function flat_rate_option( $value, $key = '' ) {
		$class_key = self::dropship_class_id() ? 'class_cost_' . self::dropship_class_id() : '';
		// A blank or zero class cost is the admin's own decision for that zone.
		$admin = trim( (string) $value );
		if ( '' === $class_key || $key !== $class_key || '' === $admin || ( is_numeric( $admin ) && 0.0 === (float) $admin )
			|| ! self::ffl_rate_applies( self::cart_state(), self::wants_home() ) ) {
			return $value;
		}
		return (string) get_option( self::OPTION_FFL_COST, self::DEFAULT_FFL_COST );
	}

	/**
	 * `woocommerce_cart_shipping_packages`: the choice is part of the package,
	 * so WooCommerce's cached rates are recomputed when it flips. When the
	 * non-firearm items go home, the store's own class-less items travel in
	 * that home parcel too, so they are rated in the drop-ship accessory class
	 * (owner ruling 2026-09-25: same $X + 1% as drop-ship, base charged once).
	 * Only the package's copy of the product is re-classed.
	 *
	 * @param mixed $packages
	 * @return mixed
	 */
	public static function tag_packages( $packages ) {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}
		$home  = self::goes_home( self::cart_state(), self::wants_home() );
		$class = self::dropship_class_id();
		// Owner ruling 2026-09-29: with nothing bound for a dealer, the store's own
		// accessories are rated as accessories too, not at the class-less (firearm)
		// rate. Ammunition and antique guns keep that rate — and while either is in
		// the cart the accessories stay with it, charged once (re-classing them
		// would add an accessory charge on top).
		$accessory_cart = ! self::packages_need_ffl( $packages ) && ! self::has_classless_gun_or_ammo( $packages );
		foreach ( $packages as $i => $package ) {
			if ( ! is_array( $package ) ) {
				continue;
			}
			$packages[ $i ][ self::SESSION_KEY ] = $home;
			if ( ( ! $home && ! $accessory_cart ) || ! $class ) {
				continue;
			}
			foreach ( (array) ( $package['contents'] ?? array() ) as $key => $row ) {
				$product = $row['data'] ?? null;
				$to      = self::reclass_to( $product, $home, $class );
				if ( $to ) {
					$copy = clone $product;
					$copy->set_shipping_class_id( $to );
					$packages[ $i ]['contents'][ $key ]['data'] = $copy;
				}
			}
		}
		return $packages;
	}

	/**
	 * The state a package is judged by: its destination, else the shopper's
	 * billing state — the same fallback `cart_state` uses, so both agree.
	 */
	public static function package_state( array $package ): string {
		$state = (string) ( $package['destination']['state'] ?? '' );
		if ( '' === $state && function_exists( 'WC' ) && WC() && WC()->customer ) {
			$state = (string) WC()->customer->get_billing_state();
		}
		return $state;
	}

	/** Class-less, shipped ammunition or gun (an antique: no dealer) anywhere in the packages. */
	public static function has_classless_gun_or_ammo( array $packages ): bool {
		foreach ( $packages as $package ) {
			foreach ( (array) ( $package['contents'] ?? array() ) as $row ) {
				$product = $row['data'] ?? null;
				if ( $product instanceof \WC_Product && '' === (string) $product->get_shipping_class()
					&& ( ! method_exists( $product, 'needs_shipping' ) || $product->needs_shipping() )
					&& ( ProductMeta::is_ammunition( $product ) || ProductMeta::is_gun( $product ) ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Whether any item in the packages goes to a dealer for its state. */
	public static function packages_need_ffl( array $packages ): bool {
		$classifier = new CartClassifier();
		foreach ( $packages as $package ) {
			$state = self::package_state( (array) $package );
			foreach ( (array) ( $package['contents'] ?? array() ) as $row ) {
				$product = $row['data'] ?? null;
				if ( $product instanceof \WC_Product && $classifier->item_requires_ffl( $product, $state ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** A store item with no shipping class that is not a gun (antiques included) and ships. */
	public static function rides_home_from_store( $product ): bool {
		return self::classless_shipped( $product ) && ! ProductMeta::is_gun( $product );
	}

	private static function classless_shipped( $product ): bool {
		return $product instanceof \WC_Product && '' === (string) $product->get_shipping_class()
			&& ( ! method_exists( $product, 'needs_shipping' ) || $product->needs_shipping() );
	}

	/**
	 * The class a store item is re-rated in, 0 = its own. A class-less non-gun
	 * goes to the drop-ship accessory class (ammunition only when it goes home).
	 * An antique going home is a gun parcel of its own (owner ruling 2026-10-10):
	 * the antique class, charged the gun rate again — or, on a store without that
	 * class, the accessory class, never free on the dealer-bound gun's charge.
	 */
	public static function reclass_to( $product, bool $home, int $accessory ): int {
		if ( self::rides_home_from_store( $product ) ) {
			return ( $home || ! ProductMeta::is_ammunition( $product ) ) ? $accessory : 0;
		}
		if ( $home && self::classless_shipped( $product ) && ! ProductMeta::is_firearm( $product ) ) {
			return self::class_id( self::ANTIQUE_CLASS ) ?: $accessory;
		}
		return 0;
	}

	/**
	 * At order creation, after ShippingOverride: record the shopper's own
	 * address when they chose home for a mixed order whose shipping address was
	 * redirected to a dealer; clear it otherwise (a retried checkout reuses the
	 * order).
	 *
	 * @param array<string,string> $typed The shipping address as this request
	 *        set it, read before the override (ShippingOverride's snapshot is
	 *        first-write-wins, so on a retried checkout it is the old address).
	 */
	public static function stamp_order( \WC_Order $order, bool $redirected, array $breakdown, array $ffl, array $typed ): void {
		$order->delete_meta_data( self::META );
		if ( ! $redirected || 'mixed' !== ( $breakdown['shipment_type'] ?? '' ) || self::pickup_or_cr( $ffl ) || ! self::wants_home() ) {
			return;
		}
		// The checkout's own classification (shipping ?: billing state): a
		// non-firearm it sent to the FFL keeps the whole order there.
		foreach ( (array) ( $breakdown['ffl_items'] ?? array() ) as $line ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( (int) ( $line['product_id'] ?? 0 ) ) : null;
			if ( ! $product instanceof \WC_Product || ! ProductMeta::is_firearm( $product ) ) {
				return;
			}
		}
		if ( '' === (string) ( $typed['state'] ?? '' ) ) {
			$typed['state'] = (string) $order->get_billing_state();
		}
		$home = self::home_address(
			$typed,
			(string) $order->get_shipping_first_name(),
			(string) $order->get_shipping_last_name(),
			(string) $order->get_shipping_country()
		);
		if ( null !== $home ) {
			$order->update_meta_data( self::META, $home );
		}
	}

	/**
	 * The shopper's address from ShippingOverride's snapshot; null when it has
	 * no street (nothing to ship to).
	 *
	 * @param array<string,string> $snapshot
	 * @return array<string,string>|null
	 */
	public static function home_address( array $snapshot, string $first, string $last, string $country ): ?array {
		if ( '' === trim( (string) ( $snapshot['address_1'] ?? '' ) ) ) {
			return null;
		}
		return array(
			'first_name' => $first,
			'last_name'  => $last,
			'address_1'  => (string) ( $snapshot['address_1'] ?? '' ),
			'address_2'  => (string) ( $snapshot['address_2'] ?? '' ),
			'city'       => (string) ( $snapshot['city'] ?? '' ),
			'state'      => (string) ( $snapshot['state'] ?? '' ),
			'postcode'   => (string) ( $snapshot['postcode'] ?? '' ),
			'country'    => $country,
			'phone'      => (string) ( $snapshot['phone'] ?? '' ),
		);
	}

	/**
	 * `woocommerce_shipstation_orders_controller_get_order_data`: for a
	 * ship-home order, the store's parcel becomes two requested fulfillments —
	 * FFL-bound lines to the dealer, the rest to the shopper.
	 *
	 * @param mixed $data
	 * @param mixed $order
	 * @return mixed
	 */
	public static function export_order_data( $data, $order = null ) {
		if ( ! is_array( $data ) || ! $order instanceof \WC_Order ) {
			return $data;
		}
		$home = $order->get_meta( self::META );
		if ( ! is_array( $home ) || empty( $home['address_1'] ) ) {
			return $data;
		}
		$classifier = new CartClassifier();
		$ffl_lines  = array();
		foreach ( $order->get_items() as $item_id => $item ) {
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			// Judged against the shopper's state: what may not go to their door
			// (ammunition in a compliance state) stays in the dealer's parcel.
			if ( $product instanceof \WC_Product && $classifier->item_requires_ffl( $product, (string) $home['state'] ) ) {
				$ffl_lines[] = (int) $item_id;
			}
		}
		return self::split_fulfillments( $data, $ffl_lines, $home, (int) $order->get_id() );
	}

	/**
	 * Pure: split the single requested fulfillment by line item. Unchanged when
	 * nothing goes home or the export already has more than one fulfillment;
	 * readdressed home whole when nothing in it is for the dealer.
	 *
	 * @param array<string,mixed>  $data      ShipStation sales-order payload.
	 * @param array<int,int>       $ffl_lines Line item ids that must go to the FFL.
	 * @param array<string,string> $home      home_address() output.
	 * @return array<string,mixed>
	 */
	public static function split_fulfillments( array $data, array $ffl_lines, array $home, int $order_id ): array {
		$fulfillments = $data['requested_fulfillments'] ?? null;
		if ( ! is_array( $fulfillments ) || 1 !== count( $fulfillments ) ) {
			return $data;
		}
		$base    = $fulfillments[0];
		$to_ffl  = array();
		$to_home = array();
		foreach ( (array) ( $base['items'] ?? array() ) as $item ) {
			$product = (array) ( $item['product'] ?? array() );
			// Fees carry no product: they ride with the dealer's parcel.
			if ( empty( $product ) || in_array( (int) ( $item['line_item_id'] ?? 0 ), $ffl_lines, true ) ) {
				$to_ffl[] = $item;
			} else {
				$to_home[] = $item;
			}
		}
		if ( ! $to_home ) {
			return $data;
		}
		$door_to = array(
			'name'           => trim( $home['first_name'] . ' ' . $home['last_name'] ),
			'company'        => '',
			'phone'          => $home['phone'],
			'address_line_1' => $home['address_1'],
			'address_line_2' => $home['address_2'],
			'city'           => $home['city'],
			'state_province' => $home['state'],
			'postal_code'    => $home['postcode'],
			'country_code'   => $home['country'],
		);
		// The firearm ships from a distributor, so the store's parcel is all
		// the shopper's: send it home whole.
		if ( ! array_filter( $to_ffl, static fn( $i ) => ! empty( $i['product'] ) ) ) {
			$data['requested_fulfillments'][0]['ship_to'] = $door_to;
			return $data;
		}
		$ffl                             = $base;
		$ffl['requested_fulfillment_id'] = $order_id . '-ffl';
		$ffl['items']                    = $to_ffl;
		$door                            = $base;
		$door['requested_fulfillment_id'] = $order_id . '-home';
		$door['items']                   = $to_home;
		$door['ship_to']                 = $door_to;
		$data['requested_fulfillments'] = array( $ffl, $door );
		return $data;
	}
}
