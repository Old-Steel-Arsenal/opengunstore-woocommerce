<?php
/**
 * Storefront fulfillment hint on the cart and checkout pages: the per-line
 * "Pre-order · ships Dec" (pre-orders) and "Cannot ship to: …" (restricted
 * products) under the product's name, via
 * `woocommerce_get_item_data` — the one item-data channel BOTH carts render
 * (classic under the name; the Store API carries it as `item_data` for the
 * Blocks cart, mini-cart and checkout summary). Informational: the real gate
 * is RestrictedStatesGuard at checkout.
 *
 * The "Your order ships in N parcels" banner was removed (owner, 2026-09-25).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class FulfillmentNotice {

	public function register(): void {
		add_filter( 'woocommerce_get_item_data', array( $this, 'add_line_restriction' ), 10, 2 );
		add_filter( 'woocommerce_get_availability_text', array( $this, 'hide_preorder_stock_line' ), 10, 2 );
	}

	/**
	 * `woocommerce_get_availability_text`: a pre-order's stock quantity is the
	 * remaining pre-order slots, not units on the shelf, so the product page
	 * must not print "3 in stock" for it. An empty text makes wc_get_stock_html()
	 * (and the variation availability_html) print nothing. Everything else is
	 * passed through untouched.
	 *
	 * @param mixed $text    WooCommerce's availability text.
	 * @param mixed $product WC_Product.
	 * @return mixed
	 */
	public function hide_preorder_stock_line( $text, $product = null ) {
		$profile = FulfillmentProfile::for_product( $product );
		// Sold out keeps WooCommerce's "Out of stock".
		return $profile['preorder'] && $profile['in_stock'] ? '' : $text;
	}

	/**
	 * `woocommerce_get_item_data`: append the restriction as an item-data row.
	 *
	 * @param mixed $item_data Rows WooCommerce will render ({key, value}[]).
	 * @param mixed $cart_item The cart row.
	 * @return array<int,array<string,string>>
	 */
	public function add_line_restriction( $item_data, $cart_item = null ) {
		$rows    = is_array( $item_data ) ? $item_data : array();
		$product = is_array( $cart_item ) ? ( $cart_item['data'] ?? null ) : null;
		foreach ( array( self::line_preorder_row( $product ), self::line_restriction_row( $product ) ) as $row ) {
			if ( null !== $row ) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	// ------------------------------------------------------- pure renderers

	/**
	 * The item-data row for an in-stock pre-order — the same sentence as the
	 * product page (FulfillmentProfile::promise_text) — or null otherwise.
	 *
	 * @param mixed $product WC_Product|null.
	 * @return array{key:string,value:string}|null
	 */
	public static function line_preorder_row( $product ): ?array {
		$profile = FulfillmentProfile::for_product( $product );
		$text    = empty( $profile['preorder'] ) ? '' : FulfillmentProfile::promise_text( $profile );
		if ( '' === $text ) {
			return null;
		}
		return array( 'key' => __( 'Availability', 'opengunstore' ), 'value' => $text );
	}

	/**
	 * The item-data row for a restricted product, or null when unrestricted.
	 * Plain text: WooCommerce escapes item data itself on both carts.
	 *
	 * @param mixed $product WC_Product|null.
	 * @return array{key:string,value:string}|null
	 */
	public static function line_restriction_row( $product ): ?array {
		$text = FulfillmentProfile::restriction_text( FulfillmentProfile::for_product( $product ) );
		if ( '' === $text ) {
			return null;
		}
		return array( 'key' => __( 'Shipping', 'opengunstore' ), 'value' => $text );
	}

}
