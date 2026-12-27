<?php
/**
 * Order meta: copy selected FFL fields from the checkout POST into the order.
 *
 * Hooked at `woocommerce_checkout_create_order` (priority 20) so WC core has
 * already populated the order with the standard fields. Uses
 * `$order->update_meta_data()` for HPOS compatibility.
 *
 * WC core verifies the `woocommerce-process-checkout-nonce` for the checkout
 * POST itself, so we only sanitize input here.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

/**
 * ── DISCIPLINE: bump_ffl_rev() is the ONLY exit for FFL meta writes ───────────
 *
 * The POS (ffl_woo_sync) decides whether an incoming `order.updated` webhook
 * carries an AUTHORITATIVE FFL change by looking at one thing: whether
 * `ffl_core_ffl_rev` is strictly greater than the revision it already holds.
 * Anything else it leaves alone, because ordinary order edits (status changes,
 * refunds, serial-number backfill) must never disturb a dealer already on file.
 *
 * Consequence: writing any `_shipping_ffl*` meta WITHOUT calling
 * bump_ffl_rev() afterwards produces a change this site can see and the POS
 * never will — the shipment then goes out against the old FFL, silently. Do not
 * reach for `update_post_meta()` or `$order->update_meta_data()` on these keys
 * from anywhere else; go through write_ffl_meta()/clear_ffl_meta() + a bump,
 * and finish with `$order->save()` (which is what actually fires the webhook).
 * Spec §4.6.2 / risk R4.
 */
final class OrderMeta {

	public const KEY_LICENSE        = '_shipping_fflno';
	public const KEY_EXPIRATION     = '_shipping_fflexp';
	public const KEY_NAME           = '_shipping_ffl_name';
	public const KEY_PHONE          = '_shipping_ffl_phone';
	public const KEY_PREMISE_STREET = '_shipping_ffl_premise_street';
	public const KEY_PREMISE_CITY   = '_shipping_ffl_premise_city';
	public const KEY_PREMISE_STATE  = '_shipping_ffl_premise_state';
	public const KEY_PREMISE_ZIP    = '_shipping_ffl_premise_zip';

	/** Marks an order whose receiving licensee is the customer's own Type 03. */
	public const KEY_IS_CR = '_shipping_ffl_is_cr';

	/**
	 * Monotonic revision + state enum for the POS backfill signal (contract C1).
	 *
	 * Deliberately WITHOUT a leading underscore. WooCommerce treats
	 * underscore-prefixed order meta as "protected", and whether protected meta
	 * appears in a webhook payload varies by version — the POS already carries a
	 * whole REST fallback for that. These two keys are the only signal the POS
	 * has for "should I overwrite?", so they must be in EVERY delivery. Neither
	 * carries PII (an integer and a three-value enum); the license number itself
	 * stays in the protected `_shipping_fflno`.
	 */
	public const KEY_FFL_REV   = 'ffl_core_ffl_rev';
	public const KEY_FFL_STATE = 'ffl_core_ffl_state';

	/** The three values `ffl_core_ffl_state` may ever hold (contract C1). */
	public const STATE_FFL  = 'ffl';
	public const STATE_CR   = 'cr';
	public const STATE_NONE = 'none';

	/** Site-level kill switch for the C&R lane. Default OFF (spec §3.1 D-6). */
	public const OPTION_CR_ENABLED = 'ffl_core_cr_transfer_enabled';

	/** FFL license format, e.g. `1-22-061-01-00-12345`. */
	public const LICENSE_REGEX = '/^\d-\d{2}-\d{3}-\d{2}-[0-9A-Za-z]{2}-\d{5}$/';

	/**
	 * C&R (ATF Type 03) license format — LICENSE_REGEX with group 4 pinned to
	 * the literal `03`, e.g. `1-23-456-03-7C-89012`.
	 *
	 * CONTRACT C2 (spec §4.2.3) — FROZEN. The same pattern lives in
	 * `block/src/cr-license.mjs`, the POS `ffl_core/compliance/ffl_number.py`,
	 * and the POS dispose dialog. Loosening it here alone produces orders this
	 * site accepts and the POS refuses to dispose.
	 *
	 * The `/D` modifier is NOT decoration: without it PHP's `$` also matches
	 * before a trailing newline, so "…89012\n" would validate and reach the POS
	 * as a 21-character number. LICENSE_REGEX above lacks /D — a pre-existing
	 * wart the new constant deliberately does not inherit.
	 */
	public const CR_LICENSE_REGEX = '/^\d-\d{2}-\d{3}-03-[0-9A-Za-z]{2}-\d{5}$/D';

	public function register(): void {
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save' ), 20, 1 );
		add_filter( 'is_protected_meta', array( self::class, 'hide_from_custom_fields' ), 10, 3 );
		add_action( 'woocommerce_cart_emptied', array( self::class, 'forget_selection' ) );
	}

	/** Order meta this plugin owns that staff must not edit by hand. */
	private const HIDDEN_KEYS = array( self::KEY_FFL_REV, self::KEY_FFL_STATE, 'ffl_core_uploaded_documents' );

	/**
	 * Keep these keys out of the order screen's Custom Fields box. WooCommerce's
	 * orders REST API and webhooks do not consult is_protected_meta, so the POS
	 * still receives them (contract C1).
	 *
	 * @param bool        $protected Current verdict.
	 * @param string      $key       Meta key.
	 * @param string|null $type      Meta type: 'order' (HPOS list), 'post' (legacy order storage),
	 *                               or '' (HPOS add/update handlers pass no type).
	 */
	public static function hide_from_custom_fields( $protected, $key, $type = null ): bool {
		return (bool) $protected || ( in_array( (string) $type, array( 'order', 'post', '' ), true ) && in_array( $key, self::HIDDEN_KEYS, true ) );
	}

	/**
	 * Whether the C&R lane is switched on for this site.
	 *
	 * Checked SERVER-side (not merely used to hide the checkbox) so the option
	 * is a real kill switch: flip it off and the lane stops working even if a
	 * stale frontend bundle is still posting `is_cr`.
	 */
	public static function cr_enabled(): bool {
		return (bool) get_option( self::OPTION_CR_ENABLED, false );
	}

	/**
	 * THE ONLY DOOR into the branch that skips backend FFL verification.
	 *
	 * All three conditions are load-bearing, and each closes a different hole:
	 *
	 *  1. `is_cr` present  — a plain dealer selection can never drift into the
	 *     C&R branch by accident.
	 *  2. the site switch  — one setting disables the lane server-side.
	 *  3. the 03 regex     — the decisive one. A 01/02/07 number cannot pass, so
	 *     flagging a real dealer's number `is_cr:true` (which would otherwise
	 *     skip verification AND let the client dictate the premise address)
	 *     falls straight back to verify_ffl(). Conversely a genuine 03 number
	 *     sent WITHOUT the flag fails verification, because ATF's monthly file
	 *     carries no Type 03 records. The two lanes are mutually exclusive and
	 *     both converge on a definitive answer.
	 *
	 * A false return is never "allow" — it means "hand this to verify_ffl()",
	 * which blocks a missing or unverifiable license exactly as it does today.
	 *
	 * @param mixed $ffl Client-submitted selection.
	 */
	public static function is_cr_selection( $ffl ): bool {
		if ( ! is_array( $ffl ) || empty( $ffl['is_cr'] ) ) {
			return false;
		}
		if ( ! self::cr_enabled() ) {
			return false;
		}
		$license = trim( (string) ( $ffl['license_number'] ?? '' ) );
		return 1 === preg_match( self::CR_LICENSE_REGEX, $license );
	}

	/**
	 * The ONLY field set a C&R order may carry: the collector's license number,
	 * and blanks everywhere else (contract C3).
	 *
	 * Blank rather than absent is deliberate — every downstream consumer already
	 * branches on "is the dealer name / premise empty?", so blanking makes them
	 * degrade to the correct C&R behaviour with no changes at all:
	 * ShippingOverride::plan() returns null (no address rewrite),
	 * OrderTracking::ship_to() falls back to the customer, and the order-screen
	 * card hides the Expires / Phone / Address rows.
	 *
	 * The number is normalized here (uppercased, whitespace stripped) because
	 * this is the last point before it becomes `_shipping_fflno` — the value the
	 * POS reads verbatim and FastBound de-hyphenates to exactly 15 characters.
	 *
	 * @return array<string,string>
	 */
	public static function cr_fields( string $license ): array {
		return array(
			'license_number'  => strtoupper( (string) preg_replace( '/\s+/', '', $license ) ),
			'expiration_date' => '',
			'license_name'    => '',
			'trade_name'      => '',
			'phone'           => '',
			'premise_street'  => '',
			'premise_city'    => '',
			'premise_state'   => '',
			'premise_zip'     => '',
		);
	}

	/**
	 * Every meta key describing "which FFL is this order going to".
	 *
	 * One list, so Remove FFL cannot drift out of sync with what checkout writes
	 * — a key left behind after a removal is a stale dealer the POS may still
	 * act on.
	 *
	 * @return array<int,string>
	 */
	public static function ffl_meta_keys(): array {
		return array(
			self::KEY_LICENSE,
			self::KEY_EXPIRATION,
			self::KEY_NAME,
			self::KEY_PHONE,
			self::KEY_PREMISE_STREET,
			self::KEY_PREMISE_CITY,
			self::KEY_PREMISE_STATE,
			self::KEY_PREMISE_ZIP,
			self::KEY_IS_CR,
		);
	}

	/**
	 * Delete (not blank) every FFL key.
	 *
	 * delete, because the POS distinguishes "absent" from "empty string" when
	 * deciding whether a field was supplied at all; writing '' here would make
	 * "no FFL" indistinguishable from "an FFL with no name". The authoritative
	 * "this order has no FFL" signal is `ffl_core_ffl_state = none`, written by
	 * the bump that must follow this call.
	 *
	 * Cart-composition meta (`_ffl_shipment_items`, `_order_shipment_type`) and
	 * uploaded documents are deliberately untouched: they are facts about what
	 * was bought, not about who receives it.
	 */
	public static function clear_ffl_meta( \WC_Order $order ): void {
		foreach ( self::ffl_meta_keys() as $key ) {
			$order->delete_meta_data( $key );
		}
	}

	/**
	 * Advance the POS backfill signal. See the class-level DISCIPLINE note.
	 *
	 * @param string $state One of STATE_FFL / STATE_CR / STATE_NONE.
	 * @return int The new revision.
	 */
	public static function bump_ffl_rev( \WC_Order $order, string $state ): int {
		// max(0, …) guards the one failure mode that actually hurts: the POS
		// discards any revision that is not strictly greater than the one it
		// holds, so a rev that went backwards (or a junk value casting to 0 or
		// negative) would disable backfill for that order from then on.
		$next = max( 0, (int) $order->get_meta( self::KEY_FFL_REV ) ) + 1;
		$order->update_meta_data( self::KEY_FFL_REV, (string) $next );
		$order->update_meta_data( self::KEY_FFL_STATE, self::normalize_ffl_state( $order, $state ) );
		return $next;
	}

	/**
	 * Coerce a caller-supplied state to the frozen three-value enum.
	 *
	 * An unrecognized value is a programming error, and both available reflexes
	 * are wrong: writing it verbatim hands the POS an enum it cannot read
	 * (it would fall through to "no signal" and never backfill), while throwing
	 * would abort a shopper's checkout over an internal typo. So we derive the
	 * state from the meta that was just written — the same thing the POS would
	 * have to infer, and always consistent with what is actually on the order.
	 */
	private static function normalize_ffl_state( \WC_Order $order, string $state ): string {
		if ( in_array( $state, array( self::STATE_FFL, self::STATE_CR, self::STATE_NONE ), true ) ) {
			return $state;
		}
		if ( '' === trim( (string) $order->get_meta( self::KEY_LICENSE ) ) ) {
			return self::STATE_NONE;
		}
		return 'yes' === (string) $order->get_meta( self::KEY_IS_CR ) ? self::STATE_CR : self::STATE_FFL;
	}

	/**
	 * Verify a client-submitted FFL selection against the backend and return the
	 * AUTHORITATIVE dealer record (never the client's premise), or a WP_Error
	 * describing why the order must be blocked. Memoized per-request so the two
	 * checkout callbacks (validation + order create) share one backend round-trip.
	 *
	 * Fails closed when the backend is unreachable — a firearm must not ship to an
	 * unverified address. An operator who accepts that risk during an outage can
	 * opt into a degraded fallback via the `ffl_core_allow_unverified_ffl_on_backend_error`
	 * filter; that fallback never bypasses a definitive "not found" rejection.
	 *
	 * @param array<string,mixed>|null $ffl Client-submitted selection (must carry `license_number`).
	 * @return array<string,string>|\WP_Error Normalized dealer record, or error.
	 */
	public static function verify_ffl( ?array $ffl ) {
		static $cache = array();

		$license = is_array( $ffl ) ? trim( (string) ( $ffl['license_number'] ?? '' ) ) : '';
		if ( '' === $license ) {
			return new \WP_Error( 'required', __( 'You must select an FFL dealer to ship firearms to.', 'opengunstore' ) );
		}
		if ( ! preg_match( self::LICENSE_REGEX, $license ) ) {
			return new \WP_Error( 'bad_format', __( 'The selected FFL number has an invalid format.', 'opengunstore' ) );
		}
		if ( array_key_exists( $license, $cache ) ) {
			return $cache[ $license ];
		}

		$result = FflLookup::get( $license );
		if ( is_wp_error( $result ) ) {
			error_log( 'ffl-core: FFL backend verification failed for ' . $license . ': ' . $result->get_error_message() );
			if ( is_array( $ffl ) && apply_filters( 'ffl_core_allow_unverified_ffl_on_backend_error', false, $license ) ) {
				$cache[ $license ] = $ffl; // Degraded: accept the posted selection as-is.
			} else {
				$cache[ $license ] = new \WP_Error( 'unverified', __( 'We could not verify the selected FFL right now. Please try again in a moment.', 'opengunstore' ) );
			}
			return $cache[ $license ];
		}
		if ( ! is_array( $result ) || empty( $result['license_number'] ) ) {
			$cache[ $license ] = new \WP_Error( 'not_found', __( 'The selected FFL could not be found. Please choose a valid dealer.', 'opengunstore' ) );
			return $cache[ $license ];
		}

		// Normalize the backend record (which uses `voice_phone`) to the field
		// names the meta writer / shipping override expect.
		$cache[ $license ] = array(
			'license_number'  => (string) $result['license_number'],
			'expiration_date' => (string) ( $result['expiration_date'] ?? '' ),
			'license_name'    => (string) ( $result['license_name'] ?? '' ),
			'trade_name'      => (string) ( $result['trade_name'] ?? '' ),
			'phone'           => (string) ( $result['voice_phone'] ?? '' ),
			'premise_street'  => (string) ( $result['premise_street'] ?? '' ),
			'premise_city'    => (string) ( $result['premise_city'] ?? '' ),
			'premise_state'   => (string) ( $result['premise_state'] ?? '' ),
			'premise_zip'     => (string) ( $result['premise_zip'] ?? '' ),
		);
		return $cache[ $license ];
	}

	private function consume_uploaded_documents( \WC_Order $order ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$docs = WC()->session->get( 'ffl_core_documents' );
		if ( ! is_array( $docs ) || empty( $docs ) ) {
			return;
		}
		$docs = ( new DocumentStorage() )->keep( $docs );
		if ( $docs ) {
			$order->update_meta_data( 'ffl_core_uploaded_documents', $docs );
		}
		WC()->session->set( 'ffl_core_documents', null );
	}

	/**
	 * Classic-checkout order create. When the cart requires an FFL, the posted
	 * selection is replaced with the backend-verified dealer record (the
	 * Validator, which runs first, has already blocked an invalid/missing one).
	 * We never persist the client-supplied premise for a firearm order.
	 */
	public function save( \WC_Order $order ): void {
		// Compute the breakdown from the customer's shipping state BEFORE any
		// override so compliance isn't judged against the FFL's own state.
		$classifier = new CartClassifier();
		$breakdown  = $classifier->classify_order( $order );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WC checkout nonce handled upstream.
		$fields = $this->ffl_fields_from_post();
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$verified_ffl = array();
		if ( ! empty( $breakdown['ffl_items'] ) ) {
			$verified = self::verify_ffl( $fields );
			if ( ! is_wp_error( $verified ) ) {
				$fields       = $verified; // authoritative dealer record
				$verified_ffl = $verified;
			} else {
				// The Validator (priority 20, before this hook) should already have
				// blocked this; if we somehow still get here, keep the posted data so
				// the order isn't silently FFL-less, and log for follow-up.
				error_log( 'ffl-core: classic checkout FFL unverified at save: ' . $verified->get_error_message() );
			}
		}

		// Ship restrictions, before the address override rewrites the destination.
		$this->guard_restricted_states( $order, $verified_ffl, false );

		self::write_ffl_meta( $order, $fields );
		// Classic checkout has no C&R lane (spec §3) — but it still has to open
		// the POS backfill signal, otherwise `ffl_core_ffl_state` would be
		// present on Blocks orders and absent on classic ones, and nobody
		// downstream could tell "classic order" from "order predating this
		// feature". Always STATE_FFL/STATE_NONE here; never STATE_CR.
		self::bump_ffl_rev( $order, empty( $breakdown['ffl_items'] ) ? self::STATE_NONE : self::STATE_FFL );
		$this->consume_uploaded_documents( $order );

		$order->update_meta_data( '_ffl_shipment_items', $breakdown['ffl_items'] );
		$order->update_meta_data( '_regular_shipment_items', $breakdown['regular_items'] );
		$order->update_meta_data( '_order_shipment_type', $breakdown['shipment_type'] );

		// True right now and nowhere else for free: WooCommerce has just filled
		// the order in from what the shopper typed. apply_to_order() flips it if
		// it actually redirects the package to a dealer.
		ShippingOverride::mark_customer_address( $order );

		// Override the order's shipping address with the selected FFL so firearms
		// ship to the dealer (subject to the configured mode for mixed carts).
		$typed      = ShippingOverride::read_shipping_fields( $order );
		$redirected = ShippingOverride::apply_to_order( $order, $this->override_fields( $fields ), $breakdown['shipment_type'] );
		MixedShipping::stamp_order( $order, $redirected, $breakdown, $fields, $typed );
	}

	/**
	 * Enforce `_osa_restricted_states` on an order being created (spec §11/§17).
	 *
	 * A definitive hit aborts the checkout; an undeterminable one flags the order
	 * so RestrictedStatesGuard parks it in `on-hold` for a human instead of
	 * letting it flow to fulfilment. Called BEFORE ShippingOverride so accessory
	 * lines are still judged against the customer's own address.
	 *
	 * @param array<string,string> $ffl       VERIFIED dealer record; empty when the
	 *                                        dealer could not be verified, which
	 *                                        leaves a firearm's destination unknown
	 *                                        (→ hold, never a silent pass).
	 * @param bool                 $store_api Abort via the Store API exception.
	 *
	 * @throws \RuntimeException When the order must be rejected (classic checkout).
	 */
	private function guard_restricted_states( \WC_Order $order, array $ffl, bool $store_api ): void {
		$result = RestrictedStatesGuard::check_order( $order, $ffl );

		if ( RestrictedStates::HOLD === $result['outcome'] ) {
			RestrictedStatesGuard::mark_hold( $order, $result );
			return;
		}
		if ( RestrictedStates::BLOCK !== $result['outcome'] ) {
			return;
		}

		// `is_cr` is set only by the C&R branch above, which builds this array
		// itself — so it reflects the SERVER's decision, not the client's claim.
		$message = RestrictedStates::block_message( $result, ! empty( $ffl['is_cr'] ) );
		if ( $store_api ) {
			$this->abort_store_api_checkout( new \WP_Error( 'restricted_state', $message ) );
		}
		// WC_Checkout::create_order() catches this and shows it as a checkout error,
		// so no order is created.
		throw new \RuntimeException( $message );
	}

	/**
	 * Collect the posted `ffl_core_*` fields, normalized to the shared field
	 * names used by verify_ffl() / write_ffl_meta() / override_fields().
	 *
	 * @return array<string,string>
	 */
	private function ffl_fields_from_post(): array {
		$keys = array(
			'license_number'  => 'ffl_core_license_number',
			'expiration_date' => 'ffl_core_expiration',
			'license_name'    => 'ffl_core_name',
			'phone'           => 'ffl_core_phone',
			'premise_street'  => 'ffl_core_premise_street',
			'premise_city'    => 'ffl_core_premise_city',
			'premise_state'   => 'ffl_core_premise_state',
			'premise_zip'     => 'ffl_core_premise_zip',
		);
		$out = array();
		foreach ( $keys as $field => $post_key ) {
			if ( isset( $_POST[ $post_key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce.
				$out[ $field ] = sanitize_text_field( wp_unslash( (string) $_POST[ $post_key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce.
			}
		}
		return $out;
	}

	/**
	 * The licence number with the real expiration code in group 5.
	 *
	 * Checkout can store the number with a `00` placeholder there and the real
	 * 2-char code in KEY_EXPIRATION. eZ Check accepts either, but FastBound and
	 * the distributors want the whole number — so anything sent downstream as
	 * "the FFL" is the spliced form. Same rule as the POS webhook's
	 * _canonical_ffl_number: only a `00` group is rewritten.
	 */
	public static function canonical_license( string $license, string $expiration ): string {
		$license = trim( $license );
		$exp     = strtoupper( trim( $expiration ) );
		if ( 1 !== preg_match( self::LICENSE_REGEX, $license ) || 2 !== strlen( $exp ) || '00' === $exp ) {
			return $license;
		}
		$parts = explode( '-', $license );
		if ( '00' === $parts[4] ) {
			$parts[4] = $exp;
		}
		return implode( '-', $parts );
	}

	/**
	 * Write the normalized FFL fields onto the order's `_shipping_ffl_*` meta.
	 *
	 * Public + static so the order screen's Add C&R action writes the exact same
	 * keys through the exact same mapping as checkout does — two writers with
	 * two key lists is how a field ends up stale on one path only.
	 *
	 * Callers MUST follow this with bump_ffl_rev(); see the class DISCIPLINE note.
	 *
	 * @param array<string,string> $fields
	 */
	public static function write_ffl_meta( \WC_Order $order, array $fields ): void {
		$map = array(
			self::KEY_LICENSE        => 'license_number',
			self::KEY_EXPIRATION     => 'expiration_date',
			self::KEY_NAME           => 'license_name',
			self::KEY_PHONE          => 'phone',
			self::KEY_PREMISE_STREET => 'premise_street',
			self::KEY_PREMISE_CITY   => 'premise_city',
			self::KEY_PREMISE_STATE  => 'premise_state',
			self::KEY_PREMISE_ZIP    => 'premise_zip',
		);
		foreach ( $map as $meta_key => $field ) {
			if ( isset( $fields[ $field ] ) ) {
				$order->update_meta_data( $meta_key, sanitize_text_field( (string) $fields[ $field ] ) );
			}
		}
	}

	/**
	 * Shape the normalized FFL fields into the array ShippingOverride expects.
	 * Classic checkout carries no trade name, so company falls back to license.
	 *
	 * @param array<string,string> $fields
	 * @return array<string,string>
	 */
	private function override_fields( array $fields ): array {
		return array(
			'license_name'   => (string) ( $fields['license_name'] ?? '' ),
			'trade_name'     => (string) ( $fields['trade_name'] ?? '' ),
			'premise_street' => (string) ( $fields['premise_street'] ?? '' ),
			'premise_city'   => (string) ( $fields['premise_city'] ?? '' ),
			'premise_state'  => (string) ( $fields['premise_state'] ?? '' ),
			'premise_zip'    => (string) ( $fields['premise_zip'] ?? '' ),
			'phone'          => (string) ( $fields['phone'] ?? '' ),
		);
	}

	public function register_store_api(): void {
		add_action(
			'woocommerce_store_api_checkout_update_order_from_request',
			array( $this, 'save_from_store_api' ),
			10,
			2
		);
		// Never let LiteSpeed / any full-page or REST cache store the per-session
		// WooCommerce Store API responses. With "Cache REST API" enabled, LiteSpeed
		// otherwise caches GET /wc/store/v1/cart publicly under a URL-only key
		// (ignoring the session/cart cookie), leaking one shopper's cart into
		// another's block-checkout Order Summary. See prevent_store_api_page_cache().
		add_action( 'rest_api_init', array( $this, 'prevent_store_api_page_cache' ), 5 );
	}

	/**
	 * Flag the current request as non-cacheable when it targets the WooCommerce
	 * Store API (`/wc/store/...`). Those responses are per-session (cart, checkout)
	 * and must never be publicly cached.
	 *
	 * Uses LiteSpeed's documented control action; also emits standard no-cache
	 * headers as a fallback for other caches / when LiteSpeed is inactive (e.g.
	 * local dev), where `do_action` is simply a harmless no-op.
	 */
	public function prevent_store_api_page_cache(): void {
		$uri = isset( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) )
			: '';
		if ( '' === $uri || false === strpos( $uri, '/wc/store' ) ) {
			return;
		}
		do_action( 'litespeed_control_set_nocache', 'WooCommerce Store API is per-session (ffl-core)' );
		nocache_headers();
	}

	/**
	 * Called when a Block checkout order is being created. The request carries
	 * extensionData under `ffl-core` namespace if the customer used our widget.
	 *
	 * @param \WC_Order        $order WooCommerce order object.
	 * @param \WP_REST_Request $request Store API request.
	 */
	public function save_from_store_api( \WC_Order $order, \WP_REST_Request $request ): void {
		// Classify FIRST (from the customer's shipping state, before any override)
		// so we know whether this order legally requires an FFL.
		$classifier = new CartClassifier();
		$breakdown  = $classifier->classify_order( $order );

		$fields = $this->read_client_ffl( $request );
		$is_cr  = self::is_cr_selection( $fields ) && ! empty( $breakdown['ffl_items'] );

		// Server-side compliance gate. The client-side widget can be bypassed
		// (this endpoint is a public REST route), so a firearm/compliance order
		// MUST carry a license that verifies against the backend. On failure we
		// throw, which aborts the Store API checkout and shows the message to the
		// shopper. We use the authoritative record and never trust the posted
		// premise address.
		$guard_ffl = array();
		if ( ! empty( $breakdown['ffl_items'] ) ) {
			if ( $is_cr ) {
				// A Type 03 collector IS the receiving licensee, and ATF's
				// monthly file (our backend's only source) excludes Type 03 —
				// so there is no record to fetch and nothing to verify against.
				// Everything the client sent EXCEPT the number is thrown away:
				// that is what stops a forged premise from rewriting the
				// shipping address or slipping past the restriction check.
				$fields = self::cr_fields( (string) ( $fields['license_number'] ?? '' ) );
				// The package physically goes to the collector, so the state the
				// restriction layer must judge firearm lines against is the
				// customer's own — not a blank premise, which would read as
				// unknown_destination and hold every legal C&R order.
				$guard_ffl = RestrictedStatesGuard::guard_ffl_for_selection(
					array( 'is_cr' => true ),
					(string) ( $order->get_shipping_state() ?: $order->get_billing_state() )
				);
			} else {
				$verified = self::verify_ffl( $fields );
				if ( is_wp_error( $verified ) ) {
					$this->abort_store_api_checkout( self::checkout_error_for( $verified, $fields ) );
				}
				$fields    = $verified;
				$guard_ffl = $verified;
			}
		}

		// Ship restrictions, before the address override rewrites the destination.
		$this->guard_restricted_states( $order, $guard_ffl, true );

		// A retried checkout reuses the order: drop what an earlier attempt wrote.
		self::clear_ffl_meta( $order );
		if ( ! empty( $breakdown['ffl_items'] ) ) {
			self::write_ffl_meta( $order, $fields );
		}
		if ( $is_cr ) {
			$order->update_meta_data( self::KEY_IS_CR, 'yes' );
		}
		// Opens the POS backfill signal at rev 1. Must come AFTER the meta
		// writes above — normalize_ffl_state() reads them.
		self::bump_ffl_rev(
			$order,
			empty( $breakdown['ffl_items'] ) ? self::STATE_NONE : ( $is_cr ? self::STATE_CR : self::STATE_FFL )
		);

		$this->consume_uploaded_documents( $order );

		$order->update_meta_data( '_ffl_shipment_items', $breakdown['ffl_items'] );
		$order->update_meta_data( '_regular_shipment_items', $breakdown['regular_items'] );
		$order->update_meta_data( '_order_shipment_type', $breakdown['shipment_type'] );

		// Override the order's shipping address with the selected FFL so firearms
		// ship to the dealer (subject to the configured mode for mixed carts).
		// See the twin call in save(): true right now, and flipped by
		// apply_to_order() below if the package is redirected to a dealer.
		ShippingOverride::mark_customer_address( $order );

		$typed      = ShippingOverride::read_shipping_fields( $order );
		$redirected = is_array( $fields )
			&& ShippingOverride::apply_to_order( $order, $this->override_fields( $fields ), $breakdown['shipment_type'] );
		MixedShipping::stamp_order( $order, $redirected, $breakdown, $is_cr ? array( 'is_cr' => true ) : (array) $fields, $typed );
	}

	/**
	 * Read the client-submitted FFL selection: the session value stashed by the
	 * React widget's extensionCartUpdate, else the request's `ffl-core` extension
	 * payload (when the customer posted directly).
	 *
	 * @return array<string,mixed>|null
	 */
	private function read_client_ffl( \WP_REST_Request $request ): ?array {
		$selection = self::session_selection();
		if ( null !== $selection ) {
			return $selection;
		}
		$extensions = (array) $request->get_param( 'extensions' );
		$payload    = $extensions['ffl-core'] ?? null;
		if ( is_array( $payload ) && isset( $payload['ffl'] ) && is_array( $payload['ffl'] ) ) {
			return $payload['ffl'];
		}
		return null;
	}

	/** @return array<string,mixed>|null The choice the widget stored for the live session. */
	private static function session_selection(): ?array {
		$selection = function_exists( 'WC' ) && WC()->session ? WC()->session->get( 'ffl_core_selection' ) : null;
		return is_array( $selection ) ? $selection : null;
	}

	/** `woocommerce_cart_emptied`: the choice belonged to that cart, the next one starts blank. */
	public static function forget_selection(): void {
		if ( function_exists( 'WC' ) && WC()->session ) {
			WC()->session->set( 'ffl_core_selection', null );
		}
	}

	/**
	 * Re-word a verification failure for a shopper who is standing in the C&R lane.
	 *
	 * Someone who has just ticked "I am a licensed Curio & Relic collector" and
	 * mistyped their number gets told "You must select an FFL dealer to ship
	 * firearms to." — an answer to a question they did not ask, and one that
	 * points them at a control the C&R panel has hidden.
	 *
	 * Scoped tightly on purpose. It fires ONLY when the lane is open and the
	 * client actually claimed it, and only for the two codes that mean "no
	 * usable number at all". `not_found` keeps its dealer wording, because a
	 * well-formed number that missed is a dealer-lane answer to a dealer-lane
	 * number. This changes wording only — every one of these still aborts.
	 *
	 * @param array<string,mixed>|null $client Raw client selection.
	 */
	private static function checkout_error_for( \WP_Error $error, $client ): \WP_Error {
		$claimed_cr = is_array( $client ) && ! empty( $client['is_cr'] ) && self::cr_enabled();
		if ( ! $claimed_cr || ! in_array( $error->get_error_code(), array( 'required', 'bad_format' ), true ) ) {
			return $error;
		}
		return new \WP_Error(
			$error->get_error_code(),
			__( 'Enter your full C&R license number in the format X-XX-XXX-03-XX-XXXXX.', 'opengunstore' )
		);
	}

	/**
	 * Abort a Store API checkout with a shopper-facing message. WooCommerce
	 * catches RouteException (and any Exception) thrown from the checkout hook and
	 * returns it as the error response, so no order is placed.
	 */
	private function abort_store_api_checkout( \WP_Error $error ): void {
		$message = (string) $error->get_error_message();
		$code    = 'ffl_core_' . (string) $error->get_error_code();
		if ( class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( $code, $message, 400 );
		}
		throw new \RuntimeException( $message );
	}

	/**
	 * The `ffl-core` Store API extension schema.
	 *
	 * Extracted from the registration closure so it can be asserted directly:
	 * a property missing here is silently dropped from the payload before
	 * OrderMeta ever sees it, which for `is_cr` would mean a C&R order quietly
	 * falling back to dealer verification with no error anywhere.
	 *
	 * @return array<string,mixed>
	 */
	public static function store_api_ffl_schema(): array {
		// Every field is nullable: the Store API fills an omitted key with null
		// and then type-checks it, so a headless checkout that sends only the
		// dealer would otherwise be refused over the read-only flags.
		return array(
			'ffl' => array(
				'description' => 'Selected FFL dealer info',
				'type'        => array( 'object', 'null' ),
				'properties'  => array(
					'license_number'  => array( 'type' => array( 'string', 'null' ) ),
					'license_name'    => array( 'type' => array( 'string', 'null' ) ),
					'trade_name'      => array( 'type' => array( 'string', 'null' ) ),
					'phone'           => array( 'type' => array( 'string', 'null' ) ),
					'premise_street'  => array( 'type' => array( 'string', 'null' ) ),
					'premise_city'    => array( 'type' => array( 'string', 'null' ) ),
					'premise_state'   => array( 'type' => array( 'string', 'null' ) ),
					'premise_zip'     => array( 'type' => array( 'string', 'null' ) ),
					'expiration_date' => array( 'type' => array( 'string', 'null' ) ),
					// Type 03 (Curio & Relic) marker. Advisory only — the server
					// re-decides via is_cr_selection(), which also demands the
					// site switch and a matching 03 number.
					'is_cr'           => array( 'type' => array( 'boolean', 'null' ) ),
				),
			),
			// Mixed cart: ship the non-firearm items to the shopper (MixedShipping).
			'ship_home' => array(
				'description' => 'Ship non-firearm items to the shipping address',
				'type'        => array( 'boolean', 'null' ),
			),
			'to_ffl'             => array(
				'description' => 'Something in the cart goes to the FFL (override mode always)',
				'type'        => array( 'boolean', 'null' ),
				'readonly'    => true,
			),
			'mixed'              => array(
				'description' => 'Mixed cart redirected to the FFL (override mode always)',
				'type'        => array( 'boolean', 'null' ),
				'readonly'    => true,
			),
			'ship_home_eligible' => array(
				'description' => 'The cart may split: a firearm for the FFL and items that may go home',
				'type'        => array( 'boolean', 'null' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * What the `ffl-core` extension answers on the cart and the checkout: the
	 * choice the server holds (the widget shows it after a reload) and how the
	 * cart ships.
	 *
	 * @return array<string,mixed>
	 */
	public static function store_api_data(): array {
		$cart = MixedShipping::cart_state();
		return array(
			'ffl'                => self::session_selection(),
			'ship_home'          => MixedShipping::wants_home(),
			'to_ffl'             => $cart['ffl'],
			'mixed'              => $cart['mixed'],
			'ship_home_eligible' => $cart['eligible'],
		);
	}

	/**
	 * Register our extension data namespace with the WC Store API so the
	 * frontend extensionCartUpdate calls go through cleanly + schema validates.
	 */
	public function register_store_api_extensions(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		// extensionCartUpdate() posts to /wc/store/v1/cart/extensions which
		// validates against CartSchema, not CheckoutSchema. We register on BOTH
		// so the same payload is recognized when the cart endpoint accepts it AND
		// when the checkout endpoint serializes it for order creation.
		$schema_callback = static function () {
			return self::store_api_ffl_schema();
		};
		$data_callback = static function () {
			return self::store_api_data();
		};

		$endpoints = array();
		if ( class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\CartSchema' ) ) {
			$endpoints[] = \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER;
		}
		if ( class_exists( '\\Automattic\\WooCommerce\\StoreApi\\Schemas\\V1\\CheckoutSchema' ) ) {
			$endpoints[] = \Automattic\WooCommerce\StoreApi\Schemas\V1\CheckoutSchema::IDENTIFIER;
		}
		foreach ( $endpoints as $endpoint ) {
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => $endpoint,
					'namespace'       => 'ffl-core',
					'schema_callback' => $schema_callback,
					'data_callback'   => $data_callback,
				)
			);
		}

		// CRITICAL: extensionCartUpdate() posts to /cart/extensions which uses a
		// SEPARATE registry (callback_methods, populated by register_update_callback).
		// Without this, the route rejects writes with "no such namespace registered".
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			$self = $this;
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => 'ffl-core',
					'callback'  => static function ( $data ) use ( $self ) {
						$self->store_ffl_in_session( $data );
					},
				)
			);
		}
	}

	/**
	 * Called by the /cart/extensions update endpoint when the React widget posts
	 * a selection via extensionCartUpdate. We stash it in the WC session so the
	 * subsequent /checkout request (order create) can read + persist it.
	 *
	 * @param array $data Payload's data field from the request.
	 */
	public function store_ffl_in_session( $data ): void {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		// A ship-home toggle arrives on its own and must not wipe the dealer.
		if ( is_array( $data ) && array_key_exists( 'ship_home', $data ) ) {
			MixedShipping::set_wants_home( (bool) $data['ship_home'] );
			if ( ! array_key_exists( 'ffl', $data ) ) {
				return;
			}
		}
		$ffl = is_array( $data ) ? ( $data['ffl'] ?? null ) : null;
		WC()->session->set( 'ffl_core_selection', $ffl );
	}
}
