<?php
/**
 * "Add-on Services" on the cart page: a short list of store-configured products
 * (e.g. a compliance service) the customer can add before checkout. The products
 * are ordinary WooCommerce products — this only renders WooCommerce's own
 * add-to-cart link under the cart table, so pricing, tax, quantity and order
 * lines are all core behavior.
 *
 * Configured by product ID in OpenGunstore settings; an empty list is "off".
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class CartAddonServices {

	/** Comma-separated product IDs. Empty = feature off. */
	public const OPTION_IDS = 'ffl_core_cart_addon_product_ids';

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'woocommerce_after_cart_table', array( $this, 'render' ) );
	}

	public function enqueue(): void {
		if ( ! function_exists( 'is_cart' ) || ! is_cart() || array() === self::configured_ids() ) {
			return;
		}
		wp_enqueue_style(
			'ffl-core-cart-addon-services',
			FFL_CORE_URL . 'public/assets/css/cart-addon-services.css',
			array(),
			FFL_CORE_VERSION
		);
	}

	public function render(): void {
		$cart = WC()->cart;
		if ( ! $cart instanceof \WC_Cart ) {
			return;
		}

		$products = array();
		foreach ( self::configured_ids() as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}
			// Already in the cart: the cart table's own quantity box takes over.
			if ( '' !== $cart->find_product_in_cart( $cart->generate_cart_id( $id ) ) ) {
				continue;
			}
			$products[] = $product;
		}
		if ( array() === $products ) {
			return;
		}

		echo '<section class="ffl-core-cart-addons"><h2>' . esc_html__( 'Add-on Services', 'opengunstore' ) . '</h2><ul>';
		foreach ( $products as $product ) {
			printf(
				'<li><div class="ffl-core-cart-addon-info"><strong>%1$s</strong> <span class="ffl-core-cart-addon-price">%2$s</span>%3$s</div><a href="%4$s" class="button wp-element-button" rel="nofollow">%5$s</a></li>',
				esc_html( $product->get_name() ),
				wp_kses_post( $product->get_price_html() ),
				'' !== $product->get_short_description() ? '<div class="ffl-core-cart-addon-desc">' . wp_kses_post( $product->get_short_description() ) . '</div>' : '',
				esc_url( $product->add_to_cart_url() ),
				esc_html( $product->add_to_cart_text() )
			);
		}
		echo '</ul></section>';
	}

	/** @return int[] */
	public static function configured_ids(): array {
		return self::parse_ids( (string) get_option( self::OPTION_IDS, '' ) );
	}

	/** Settings sanitize callback: normalizes to "12, 34". */
	public static function sanitize_ids( $value ): string {
		return implode( ', ', self::parse_ids( is_scalar( $value ) ? (string) $value : '' ) );
	}

	/**
	 * "12, 34,abc,12,-5" → [12, 34]. Pure.
	 *
	 * @return int[]
	 */
	public static function parse_ids( string $raw ): array {
		$ids = array();
		foreach ( explode( ',', $raw ) as $part ) {
			$part = trim( $part );
			if ( ctype_digit( $part ) && (int) $part > 0 ) {
				$ids[ (int) $part ] = (int) $part;
			}
		}
		return array_values( $ids );
	}
}
