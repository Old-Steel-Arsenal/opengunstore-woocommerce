<?php
/**
 * Checkout validator: reject orders that need an FFL but have none selected.
 *
 * Hooked at `woocommerce_after_checkout_validation` (priority 20). The
 * "cart requires FFL" logic duplicates FflWidget intentionally; Plan 5 will
 * consolidate both into a Compliance class.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class Validator {

	public function register(): void {
		add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 20, 2 );
	}

	/**
	 * @param array<string,mixed> $data   The posted checkout data (already validated by WC core).
	 * @param \WP_Error           $errors Accumulator for any new validation errors.
	 */
	public function validate( array $data, \WP_Error $errors ): void {
		$ship_state = $this->effective_ship_state( $data );
		$ffl        = array();

		if ( $this->cart_requires_ffl( $ship_state ) ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC checkout nonce handled upstream.
			$license = isset( $_POST['ffl_core_license_number'] )
				? sanitize_text_field( wp_unslash( (string) $_POST['ffl_core_license_number'] ) )
				: '';
			// phpcs:enable WordPress.Security.NonceVerification.Missing

			// Verify presence, format, AND existence against the backend — the client
			// widget is not a trust boundary. verify_ffl() is memoized, so the record
			// is reused (no second round-trip) when OrderMeta::save() runs next.
			$verified = OrderMeta::verify_ffl( array( 'license_number' => $license ) );
			if ( is_wp_error( $verified ) ) {
				$errors->add( 'ffl_core_' . $verified->get_error_code(), $verified->get_error_message() );
			} else {
				// Only a VERIFIED premise state may decide a firearm's destination;
				// an unverified one leaves it undeterminable, which fails safe.
				$ffl = $verified;
			}
		}

		// Ship-restriction guard runs for EVERY cart, not just FFL ones — an
		// accessory carries `_osa_restricted_states` on its own. Only a definitive
		// hit is a checkout error; an undeterminable one becomes an order hold at
		// order-create time (see RestrictedStatesGuard).
		$restricted = RestrictedStatesGuard::check_cart( $ship_state, $ffl, $this->effective_ship_country( $data ) );
		if ( RestrictedStates::BLOCK === $restricted['outcome'] ) {
			// block_message()'s C&R variant is deliberately not reachable here:
			// the Curio & Relic lane exists only in the Blocks checkout, so a
			// selection arriving on this classic path is always a dealer one and
			// the dealer wording is always right.
			//
			// Written down because that correctness rests on a condition living
			// outside this file. If classic checkout ever gains a C&R entry
			// point, this line goes back to telling collectors to "choose a
			// different transfer dealer" — the exact defect QA raised — and it
			// will do it silently, since nothing here would fail. Route it
			// through the same OrderMeta::is_cr_selection() decision the other
			// two callers use.
			$errors->add( 'ffl_core_restricted_state', RestrictedStates::block_message( $restricted ) );
		}
	}

	/**
	 * The state the order will ship to, from the posted checkout data (falling
	 * back to the WC customer). Needed so ammunition / compliance-state rules are
	 * judged the same way CartClassifier judges them.
	 *
	 * @param array<string,mixed> $data
	 */
	private function effective_ship_state( array $data ): string {
		if ( ! empty( $data['ship_to_different_address'] ) && ! empty( $data['shipping_state'] ) ) {
			return (string) $data['shipping_state'];
		}
		if ( ! empty( $data['billing_state'] ) ) {
			return (string) $data['billing_state'];
		}
		if ( function_exists( 'WC' ) && WC()->customer ) {
			return (string) ( WC()->customer->get_shipping_state() ?: WC()->customer->get_billing_state() );
		}
		return '';
	}

	/**
	 * The country the order will ship to, resolved the same way as the state.
	 * Restrictions are a US-state vocabulary, so the country decides whether the
	 * destination is judgeable at all.
	 *
	 * @param array<string,mixed> $data
	 */
	private function effective_ship_country( array $data ): string {
		if ( ! empty( $data['ship_to_different_address'] ) && ! empty( $data['shipping_country'] ) ) {
			return (string) $data['shipping_country'];
		}
		if ( ! empty( $data['billing_country'] ) ) {
			return (string) $data['billing_country'];
		}
		if ( function_exists( 'WC' ) && WC()->customer ) {
			return (string) ( WC()->customer->get_shipping_country() ?: WC()->customer->get_billing_country() );
		}
		return '';
	}

	/**
	 * True when any cart line requires an FFL. Delegates to CartClassifier so
	 * classic checkout can't diverge from it — this covers firearms AND (unlike
	 * the old firearm-only check) ammunition or any product shipped to a
	 * configured compliance state.
	 */
	private function cart_requires_ffl( string $ship_state ): bool {
		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			return false;
		}
		$classifier = new CartClassifier();
		foreach ( WC()->cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( $product instanceof \WC_Product && $classifier->item_requires_ffl( $product, $ship_state ) ) {
				return true;
			}
		}
		return false;
	}
}
