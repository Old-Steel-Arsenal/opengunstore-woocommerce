<?php
/**
 * "No location by default" that still knows the country.
 *
 * With WooCommerce's default customer location set to the shop base, every
 * visitor's cart is taxed as if shipping inside the store's state until they
 * enter an address. Setting it to "No location by default" fixes that, but also
 * leaves the checkout's Country field blank, so every buyer has to pick the one
 * country we ship to before the State list even appears. Under that setting this
 * fills in the base country and leaves the state empty.
 *
 * WooCommerce hands this filter "" only under "No location by default" (every
 * other setting passes the shop base, "CC:SS"), so the input alone says which.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class DefaultLocation {

	public function register(): void {
		add_filter( 'woocommerce_customer_default_location', array( $this, 'filter' ) );
	}

	/** @param mixed $location "CC" or "CC:SS"; "" under "No location by default". */
	public function filter( $location ) {
		return ( '' === (string) $location && function_exists( 'WC' ) && WC() && isset( WC()->countries ) )
			? (string) WC()->countries->get_base_country()
			: $location;
	}
}
