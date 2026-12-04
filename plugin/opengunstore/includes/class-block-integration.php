<?php
declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

final class BlockIntegration implements IntegrationInterface {

	public function get_name() {
		return 'ffl-core';
	}

	/**
	 * Handles auto-registered by register_block_type() from our block.json:
	 *   viewScript  → ffl-core-checkout-widget-view-script
	 *   editorScript → ffl-core-checkout-widget-editor-script
	 * We piggy-back on those (don't re-register) and attach localize data + an
	 * inline style override hook so they actually carry our config to the page.
	 */
	private const HANDLE_VIEW   = 'ffl-core-checkout-widget-view-script';
	private const HANDLE_EDITOR = 'ffl-core-checkout-widget-editor-script';
	private const HANDLE_STYLE  = 'ffl-core-checkout-widget-style';

	public function initialize() {
		// We use a direct wp_footer / admin_print_footer_scripts echo for the
		// runtime config (nonce, ajax URL, etc.) because wp_localize_script
		// against the auto-registered view-script handle proved unreliable when
		// WC Blocks orchestrates the script loading. Inline <script> in footer
		// is guaranteed to land before our frontend.js runs (which sits at the
		// bottom of body).
		add_action( 'wp_footer', array( $this, 'print_runtime_config' ), 5 );
		add_action( 'admin_print_footer_scripts', array( $this, 'print_runtime_config' ), 5 );
	}

	/**
	 * Whether this page gets the selector's stylesheet: exactly where
	 * frontend.js mounts it — the front-end checkout (not its order-received
	 * endpoint) with a firearm in the cart. Woo initializes this integration
	 * on any page that loads checkout block data (shop, product, wp-admin), so
	 * the integration being live is not enough.
	 */
	public static function style_wanted( bool $front_end, bool $checkout_page, bool $has_firearm ): bool {
		return $front_end && $checkout_page && $has_firearm;
	}

	public function print_runtime_config(): void {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		// Only on pages that host the checkout: the checkout page itself, or any
		// page the selector's script was enqueued on. Everywhere else it would be
		// a query, a walk through the cart and a nonce in a cached page, for nothing.
		if ( ! is_admin() && ! ( function_exists( 'is_checkout' ) && is_checkout() ) && ! wp_script_is( self::HANDLE_VIEW, 'enqueued' ) ) {
			return;
		}
		$printed = true;
		$cart_meta = $this->compute_cart_meta();
		// block.json's `style` is only enqueued when the block itself renders,
		// and the selector mounts whether or not it was placed on the Checkout
		// page (a fresh install has no block). wp_footer 5 is before the late
		// styles print at 20.
		if ( self::style_wanted(
			! is_admin(),
			function_exists( 'is_checkout' ) && is_checkout() && ! ( function_exists( 'is_wc_endpoint_url' ) && is_wc_endpoint_url() ),
			$cart_meta['hasFirearm']
		) ) {
			wp_enqueue_style( self::HANDLE_STYLE );
		}
		$config = array(
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'action'    => AjaxHandler::ACTION_SEARCH,
			'nonce'     => AjaxHandler::build_nonce(),
			'pickupFfl' => (string) get_option( 'ffl_core_in_store_pickup_license', '' ),
			// Whether to offer the Curio & Relic (Type 03) lane at all. Hiding
			// the checkbox is only the visible half — OrderMeta::is_cr_selection()
			// checks the same option server-side, so turning it off is a real
			// kill switch rather than a cosmetic one.
			'crEnabled' => OrderMeta::cr_enabled(),
			'storeName' => wp_specialchars_decode( StoreIdentity::name(), ENT_QUOTES ),
			'cartMeta'  => $cart_meta,
		);
		echo '<script id="ffl-core-block-config">window.fflCoreBlockConfig = ';
		echo wp_json_encode( $config );
		echo ';</script>';
	}

	public function get_script_handles() {
		return array( self::HANDLE_VIEW );
	}

	public function get_editor_script_handles() {
		return array( self::HANDLE_EDITOR );
	}

	public function get_script_data() {
		return array();
	}

	/**
	 * Snapshot of cart classification for the runtime config.
	 *
	 * `fulfillment` is FulfillmentProfile::summarize_cart(): how the lines split
	 * across store / direct / to-store lanes, the direct lane's lead time, and
	 * whether a firearm ships direct (the widget's FDS sentence keys off it).
	 *
	 * @return array{hasFirearm:bool,hasNonFirearm:bool,isMixed:bool,fulfillment:array<string,mixed>}
	 */
	private function compute_cart_meta(): array {
		$out = array(
			'hasFirearm'    => false,
			'hasNonFirearm' => false,
			'isMixed'       => false,
			'fulfillment'   => FulfillmentProfile::summarize_cart( array() ),
		);
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return $out;
		}
		$out['fulfillment'] = FulfillmentProfile::live_cart_summary();
		foreach ( WC()->cart->get_cart() as $item ) {
			$p = $item['data'] ?? null;
			if ( ! $p instanceof \WC_Product ) {
				continue;
			}
			if ( ProductMeta::is_firearm( $p ) ) {
				$out['hasFirearm'] = true;
			} else {
				$out['hasNonFirearm'] = true;
			}
		}
		$out['isMixed'] = $out['hasFirearm'] && $out['hasNonFirearm'];
		return $out;
	}

}
