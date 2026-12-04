<?php
/**
 * Pre-fill the public `firearm_serials` order-item meta from a per-gun SKU
 * (`item_code::serial`) at order creation, so the WooCommerce field is the
 * authoritative serial source for every firearm type (per-gun SKU + uniform).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class SerialPrefill {

	public function register(): void {
		// Classic checkout — fires per line item during order creation.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'prefill_classic' ), 10, 4 );
		// Block / Store-API checkout — fires after the order is built from the cart.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'prefill_store_api' ), 10, 1 );
	}

	/**
	 * Decide the serials meta to set for a product, or null to skip.
	 * Pure (no WC/WP calls beyond the product's own getters) so it is unit-testable.
	 *
	 * @param object       $product  anything exposing get_sku()/get_meta()
	 * @param mixed        $existing current firearm_serials meta on the item
	 * @return string[]|null
	 */
	public static function serials_meta_for_product( $product, $existing ): ?array {
		if ( ! ProductMeta::is_firearm( $product ) ) {
			return null;
		}
		if ( ! empty( $existing ) ) {
			return null; // already set — never overwrite
		}
		$serial = Serials::serial_from_sku( (string) $product->get_sku() );
		return null === $serial ? null : array( $serial );
	}

	/**
	 * @param \WC_Order_Item_Product $item
	 * @param string                 $cart_item_key
	 * @param array                  $values
	 * @param \WC_Order              $order
	 */
	public function prefill_classic( $item, $cart_item_key, $values, $order ): void {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		$product = $item->get_product();
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		$meta = self::serials_meta_for_product( $product, $item->get_meta( Serials::META_KEY ) );
		if ( null !== $meta ) {
			$item->add_meta_data( Serials::META_KEY, $meta, true );
		}
	}

	/**
	 * @param \WC_Order $order
	 */
	public function prefill_store_api( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$dirty = false;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$meta = self::serials_meta_for_product( $product, $item->get_meta( Serials::META_KEY ) );
			if ( null !== $meta ) {
				$item->add_meta_data( Serials::META_KEY, $meta, true );
				$item->save();
				$dirty = true;
			}
		}
		if ( $dirty ) {
			$order->save();
		}
	}
}
