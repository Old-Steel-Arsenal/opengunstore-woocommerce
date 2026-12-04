<?php
/**
 * FFL search/select widget rendered on the WooCommerce checkout page.
 *
 * Only renders + enqueues assets when the cart contains at least one product
 * flagged as a firearm. Submits selection via hidden inputs so checkout POSTs
 * carry the chosen FFL fields for the order-meta save hook (Task 7).
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class FflWidget {

	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		// Render BEFORE the customer details section — outside the shipping_address
		// div which is hidden by default when ship-to-different-address is unchecked.
		add_action( 'woocommerce_checkout_before_customer_details', array( $this, 'render' ) );
	}

	public function enqueue_assets(): void {
		if ( ! is_checkout() ) {
			return;
		}
		if ( ! $this->cart_requires_ffl() ) {
			return;
		}
		wp_enqueue_style(
			'ffl-core-widget',
			FFL_CORE_URL . 'public/assets/css/ffl-widget.css',
			array(),
			FFL_CORE_VERSION
		);
		wp_enqueue_script(
			'ffl-core-widget',
			FFL_CORE_URL . 'public/assets/js/ffl-widget.js',
			array( 'jquery' ),
			FFL_CORE_VERSION,
			true
		);
		wp_localize_script(
			'ffl-core-widget',
			'fflCoreConfig',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => AjaxHandler::ACTION_SEARCH,
				'nonce'   => AjaxHandler::build_nonce(),
			)
		);
	}

	public function render(): void {
		if ( ! $this->cart_requires_ffl() ) {
			return;
		}
		$in_store_license = (string) get_option( 'ffl_core_in_store_pickup_license', '' );
		?>
		<div id="ffl-core-widget" class="ffl-core-widget">
			<?php
			if ( $this->cart_is_mixed() ) {
				echo '<div style="background:#fff8e1;border:1px solid #ffd54f;padding:10px 12px;margin:0 0 12px 0;border-radius:4px;">';
				echo '<strong>⚠️ ' . esc_html__( 'Mixed shipment', 'opengunstore' ) . '</strong>';
				echo '<p style="margin:4px 0 0 0;font-size:13px;">' . esc_html__( 'Firearms ship to your selected FFL dealer. Other items ship to your shipping address.', 'opengunstore' ) . '</p>';
				echo '</div>';
			}
			?>
			<h3><?php esc_html_e( 'Select an FFL Dealer', 'opengunstore' ); ?></h3>
			<p class="ffl-core-intro"><?php
				esc_html_e( 'Firearms ship to a licensed dealer near you. Find one below:', 'opengunstore' );
				if ( ! empty( FulfillmentProfile::live_cart_summary()['direct_firearm'] ) ) {
					echo ' ' . esc_html__( 'A firearm on this order ships from our distributor directly to the dealer you choose.', 'opengunstore' );
				}
			?></p>
			<p class="ffl-core-transfer-notice" style="background:#fff8e1;border:1px solid #ffd54f;padding:8px 12px;border-radius:4px;font-weight:600;"><?php
				esc_html_e( 'Before you order, contact your FFL dealer to confirm they will accept the transfer.', 'opengunstore' );
			?></p>

			<?php if ( '' !== $in_store_license ) : ?>
				<p>
					<label>
						<input type="checkbox" id="ffl-core-instore" />
						<?php esc_html_e( 'I want to pick up at the store', 'opengunstore' ); ?>
					</label>
				</p>
				<input type="hidden" id="ffl-core-instore-license" value="<?php echo esc_attr( $in_store_license ); ?>" />
			<?php endif; ?>

			<div class="ffl-core-search-row">
				<label>
					<?php esc_html_e( 'ZIP', 'opengunstore' ); ?>
					<input type="text" id="ffl-core-zip" maxlength="5" pattern="\d{5}" inputmode="numeric" />
				</label>
				<label>
					<?php esc_html_e( 'Radius (mi)', 'opengunstore' ); ?>
					<select id="ffl-core-radius">
						<option value="10">10</option>
						<option value="25" selected>25</option>
						<option value="50">50</option>
						<option value="100">100</option>
					</select>
				</label>
				<label>
					<?php esc_html_e( 'Name (optional)', 'opengunstore' ); ?>
					<input type="text" id="ffl-core-name" />
				</label>
				<button type="button" id="ffl-core-search-btn" class="button"><?php esc_html_e( 'Search', 'opengunstore' ); ?></button>
			</div>

			<div id="ffl-core-status" class="ffl-core-status" role="status" aria-live="polite"></div>
			<ul id="ffl-core-results" class="ffl-core-results"></ul>

			<!-- Hidden fields submitted with checkout. Order-meta save hook reads them in Task 7. -->
			<input type="hidden" name="ffl_core_license_number" id="ffl-core-license-number" value="" />
			<input type="hidden" name="ffl_core_name" id="ffl-core-name-hidden" value="" />
			<input type="hidden" name="ffl_core_phone" id="ffl-core-phone" value="" />
			<input type="hidden" name="ffl_core_premise_street" id="ffl-core-premise-street" value="" />
			<input type="hidden" name="ffl_core_premise_city" id="ffl-core-premise-city" value="" />
			<input type="hidden" name="ffl_core_premise_state" id="ffl-core-premise-state" value="" />
			<input type="hidden" name="ffl_core_premise_zip" id="ffl-core-premise-zip" value="" />
			<input type="hidden" name="ffl_core_expiration" id="ffl-core-expiration" value="" />

			<div id="ffl-core-documents" class="ffl-core-documents" style="margin-top:16px;border-top:1px solid #ddd;padding-top:12px;">
				<div class="ffl-core-doc-row" data-doc-type="other" style="margin-bottom:6px;">
					<label style="display:block;font-size:13px;margin-bottom:6px;font-weight:600;"><?php esc_html_e( 'Upload Document', 'opengunstore' ); ?></label>
					<input type="file" class="ffl-core-doc-input" accept="application/pdf,image/jpeg,image/png" data-doc-type="other" />
					<span class="ffl-core-doc-status" style="margin-left:8px;font-size:13px;"></span>
				</div>
				<p style="margin:6px 0 0 0;font-size:11px;color:#888;"><?php esc_html_e( 'PDF, JPG, or PNG. Optional — upload only if required.', 'opengunstore' ); ?></p>
				<p class="ffl-core-doc-error" style="color:#a00;margin:4px 0 0 0;display:none;"></p>
			</div>
		</div>
		<?php
	}

	/**
	 * True when any line in the current cart is a firearm product.
	 *
	 * Safe to call before WC is bootstrapped; returns false in that case so the
	 * widget simply doesn't render rather than erroring.
	 */
	private function cart_is_mixed(): bool {
		if ( ! function_exists( 'WC' ) || WC()->cart === null ) {
			return false;
		}
		$has_firearm = false;
		$has_non = false;
		foreach ( WC()->cart->get_cart() as $item ) {
			$p = $item['data'] ?? null;
			if ( ! $p instanceof \WC_Product ) {
				continue;
			}
			if ( ProductMeta::is_firearm( $p ) ) {
				$has_firearm = true;
			} else {
				$has_non = true;
			}
		}
		return $has_firearm && $has_non;
	}


	private function cart_requires_ffl(): bool {
		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			return false;
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( $product instanceof \WC_Product && ProductMeta::is_firearm( $product ) ) {
				return true;
			}
		}
		return false;
	}
}
