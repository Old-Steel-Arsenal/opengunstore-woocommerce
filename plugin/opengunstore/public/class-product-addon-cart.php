<?php
/**
 * Front-end + cart + order side of per-product add-ons (see ProductAddon for
 * the admin editor). Renders an unchecked checkbox per configured add-on inside
 * the single-product add-to-cart form; on selection the add-on price is folded
 * into the cart line price (server-side, never trusting the client) and a
 * human-readable record is carried into the order line item.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class ProductAddonCart {

	/** Front-end checkbox field name (carries the selected add-on indices). */
	public const POST_FIELD = 'ffl_addons';

	/** Cart-item data key holding the captured base price + selected add-ons. */
	public const CART_KEY = 'ffl_addons';

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_before_add_to_cart_button', array( $this, 'render_checkbox' ) );

		add_filter( 'woocommerce_add_cart_item_data', array( $this, 'capture' ), 10, 3 );
		add_filter( 'woocommerce_get_cart_item_from_session', array( $this, 'restore' ), 20, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( $this, 'apply_price' ), 20, 1 );
		add_filter( 'woocommerce_get_item_data', array( $this, 'item_data' ), 10, 2 );

		// Persist a readable add-on record on the order line item. This single hook
		// fires for BOTH classic and Store-API (block) checkout; line totals already
		// reflect the add-on (set via apply_price), so we only record name + price.
		add_action( 'woocommerce_checkout_create_order_line_item', array( $this, 'add_order_item_meta' ), 10, 4 );
	}

	public function enqueue(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		$product = wc_get_product( get_the_ID() );
		if ( ! $product instanceof \WC_Product || array() === ProductAddon::for_product( $product ) ) {
			return;
		}
		wp_enqueue_style(
			'ffl-core-product-addon',
			FFL_CORE_URL . 'public/assets/css/product-addon.css',
			array(),
			FFL_CORE_VERSION
		);
	}

	public function render_checkbox(): void {
		global $product;
		if ( ! $product instanceof \WC_Product || ! $product->is_type( 'simple' ) ) {
			return;
		}
		$addons = ProductAddon::for_product( $product );
		if ( array() === $addons ) {
			return;
		}

		echo '<div class="ffl-core-addons">';
		foreach ( $addons as $i => $addon ) {
			$name = isset( $addon['name'] ) ? (string) $addon['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$price = isset( $addon['price'] ) ? (float) $addon['price'] : 0.0;
			printf(
				'<label class="ffl-core-addon"><input type="checkbox" name="%1$s[]" value="%2$d" /> <span class="ffl-core-addon-name">%3$s</span> <span class="ffl-core-addon-price">(+%4$s)</span></label>',
				esc_attr( self::POST_FIELD ),
				(int) $i,
				esc_html( $name ),
				esc_html( self::format_price( $price ) )
			);
		}
		echo '</div>';
	}

	/**
	 * Capture the selected add-ons (by index) when adding to cart. The add-on
	 * prices are resolved from the product config server-side — the POST only
	 * ever conveys which checkboxes were ticked.
	 *
	 * @param array $cart_item_data
	 * @param int   $product_id
	 * @param int   $variation_id
	 * @return array
	 */
	public function capture( $cart_item_data, $product_id, $variation_id = 0 ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC add-to-cart is un-nonced by core.
		$indices = isset( $_POST[ self::POST_FIELD ] )
			? array_map( 'intval', (array) wp_unslash( $_POST[ self::POST_FIELD ] ) )
			: array();
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( array() === $indices ) {
			return $cart_item_data;
		}

		$product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( ! $product instanceof \WC_Product ) {
			return $cart_item_data;
		}

		$selected = self::selected_items( ProductAddon::for_product( $product ), $indices );
		if ( array() !== $selected ) {
			$cart_item_data[ self::CART_KEY ] = array(
				'base'  => (float) $product->get_price(),
				'items' => $selected,
			);
		}
		return $cart_item_data;
	}

	/**
	 * Re-attach the add-on data when the cart is rebuilt from the session.
	 *
	 * @param array $cart_item
	 * @param array $values
	 * @return array
	 */
	public function restore( $cart_item, $values ) {
		if ( isset( $values[ self::CART_KEY ] ) ) {
			$payload = $values[ self::CART_KEY ];
			// Refresh the add-on base to the LIVE catalog price each request so a
			// later catalog/sale price change is reflected in the cart (WooCommerce's
			// default behavior). The stored base is only a within-request idempotency
			// anchor for apply_price(), not a price locked at add-to-cart time.
			if ( isset( $cart_item['data'] ) && $cart_item['data'] instanceof \WC_Product ) {
				$payload['base'] = (float) $cart_item['data']->get_price();
			}
			$cart_item[ self::CART_KEY ] = $payload;
		}
		return $cart_item;
	}

	/**
	 * Fold the add-on total into each line's per-unit price. Setting absolutely
	 * from the stored base (not the already-mutated get_price()) makes this
	 * idempotent across WooCommerce's repeated total recalculations.
	 *
	 * @param \WC_Cart $cart
	 */
	public function apply_price( $cart ): void {
		// Skip wp-admin recalcs; DO run during Store-API REST checkout so block totals are correct.
		if ( is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) {
			return;
		}
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}
		foreach ( $cart->get_cart() as $cart_item ) {
			if ( empty( $cart_item[ self::CART_KEY ] ) || empty( $cart_item['data'] ) || ! $cart_item['data'] instanceof \WC_Product ) {
				continue;
			}
			$payload = $cart_item[ self::CART_KEY ];
			$items   = ( isset( $payload['items'] ) && is_array( $payload['items'] ) ) ? $payload['items'] : array();
			$base    = isset( $payload['base'] ) ? (float) $payload['base'] : (float) $cart_item['data']->get_price();
			$cart_item['data']->set_price( self::unit_price( $base, $items ) );
		}
	}

	/**
	 * Show each selected add-on as a "+$price" line under the cart item. The
	 * same filter feeds classic cart, block cart and the mini-cart.
	 *
	 * @param array $item_data
	 * @param array $cart_item
	 * @return array
	 */
	public function item_data( $item_data, $cart_item ) {
		if ( empty( $cart_item[ self::CART_KEY ]['items'] ) || ! is_array( $cart_item[ self::CART_KEY ]['items'] ) ) {
			return $item_data;
		}
		foreach ( $cart_item[ self::CART_KEY ]['items'] as $addon ) {
			$name = isset( $addon['name'] ) ? (string) $addon['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$item_data[] = array(
				'key'   => $name,
				'value' => '+' . self::format_price( (float) ( $addon['price'] ?? 0 ) ),
			);
		}
		return $item_data;
	}

	/**
	 * Record the selected add-ons on the order line item (name => "+$price").
	 * A non-underscore meta key renders automatically on the order screen,
	 * order-received page and emails.
	 *
	 * @param \WC_Order_Item_Product $item
	 * @param string                 $cart_item_key
	 * @param array                  $values
	 * @param \WC_Order              $order
	 */
	public function add_order_item_meta( $item, $cart_item_key, $values, $order ): void {
		if ( ! $item instanceof \WC_Order_Item_Product ) {
			return;
		}
		if ( empty( $values[ self::CART_KEY ]['items'] ) || ! is_array( $values[ self::CART_KEY ]['items'] ) ) {
			return;
		}
		foreach ( $values[ self::CART_KEY ]['items'] as $addon ) {
			$name = isset( $addon['name'] ) ? (string) $addon['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			// unique=false: two add-ons can share a name (both were selected + charged),
			// so both must be recorded on the order line rather than collapsing to one.
			$item->add_meta_data( $name, '+' . self::format_price( (float) ( $addon['price'] ?? 0 ) ), false );
		}
	}

	/**
	 * Plain-text money string for labels / line records (e.g. "$50.00"). wc_price()
	 * emits the currency symbol as an HTML entity ("&#36;"); decoding it here makes
	 * the result safe to esc_html() without double-escaping the ampersand.
	 */
	public static function format_price( float $price ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $price ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Resolve the selected add-on snapshot from the configured list and the posted
	 * indices. Pure: prices come from the configured entries only (the client
	 * never gets to set a price), duplicates and out-of-range indices are dropped.
	 *
	 * @param array $configured Output of ProductAddon::for_product().
	 * @param array $indices    Selected indices from the POST.
	 * @return array<int, array{name:string, price:float}>
	 */
	public static function selected_items( array $configured, array $indices ): array {
		$out  = array();
		$seen = array();
		foreach ( $indices as $i ) {
			$i = (int) $i;
			if ( isset( $seen[ $i ] ) ) {
				continue;
			}
			if ( ! isset( $configured[ $i ] ) || ! is_array( $configured[ $i ] ) ) {
				continue;
			}
			$seen[ $i ] = true;
			$name       = isset( $configured[ $i ]['name'] ) ? (string) $configured[ $i ]['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$out[] = array(
				'name'  => $name,
				'price' => isset( $configured[ $i ]['price'] ) ? (float) $configured[ $i ]['price'] : 0.0,
			);
		}
		return $out;
	}

	/**
	 * Sum of selected add-on prices. Pure.
	 *
	 * @param array $items
	 */
	public static function addons_total( array $items ): float {
		$sum = 0.0;
		foreach ( $items as $addon ) {
			$sum += isset( $addon['price'] ) ? (float) $addon['price'] : 0.0;
		}
		return $sum;
	}

	/**
	 * Per-unit price = base + add-on total. Pure.
	 *
	 * @param float $base
	 * @param array $items
	 */
	public static function unit_price( float $base, array $items ): float {
		return $base + self::addons_total( $items );
	}
}
