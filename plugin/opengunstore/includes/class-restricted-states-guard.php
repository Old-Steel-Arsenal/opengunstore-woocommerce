<?php
/**
 * Ship-restriction guard: WooCommerce wiring around {@see RestrictedStates}.
 *
 * Two jobs:
 *
 *   1. Build the line list for a cart / order — each line's raw
 *      `_osa_restricted_states` meta plus whether it ships to the dealer (so
 *      the decision layer knows which address to judge it against).
 *   2. Own the fail-safe HOLD: an order whose restriction check could not be
 *      completed is created, flagged, and parked in `on-hold` instead of being
 *      released to fulfilment. Staff review it, then move it on — our hook
 *      applies the hold exactly once and never drags it back.
 *
 * The hold is split in two on purpose. The staff NOTE is written at order
 * creation (status-neutral, safe before payment); the STATUS change happens
 * only after money has been taken. Parking an order before the gateway runs
 * makes WC_Order::needs_payment() false, and WooCommerce then completes the
 * checkout via process_without_payment() — the order comes back marked paid
 * with no charge behind it.
 *
 * A definitive BLOCK is NOT handled here: it belongs to the checkout callers
 * (Validator for classic, OrderMeta for the Store API), each of which has its
 * own way of aborting.
 *
 * WHERE THIS APPLIES (v1 boundary — read before assuming coverage)
 * ---------------------------------------------------------------
 * Enforced: the two shopper checkout paths — classic
 * (`woocommerce_checkout_create_order`) and Blocks/Store API
 * (`woocommerce_store_api_checkout_update_order_from_request`).
 *
 * NOT enforced: orders that never pass through them — orders created by staff
 * in wp-admin, `order-pay` re-payment of an order created elsewhere, CSV/API
 * imports, and programmatic orders from other plugins. Such an order is never
 * flagged, so neither the block nor the hold applies to it. Extending the
 * guard to admin-created orders is a deliberate follow-up decision, not an
 * oversight.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class RestrictedStatesGuard {

	/** Set once the hold has been applied, so review decisions stick. */
	public const APPLIED_META = '_ffl_restricted_states_hold_applied';

	/** Set once the staff note has been written, so it is not repeated. */
	public const NOTED_META = '_ffl_restricted_states_hold_noted';

	public const ACTION_NONE = 'none';
	public const ACTION_NOTE = 'note';
	public const ACTION_HOLD = 'hold';

	public const HOLD_STATUS = 'on-hold';

	/**
	 * Statuses from which WooCommerce still expects to take money — mirrors
	 * core's `woocommerce_valid_order_statuses_for_payment`. Moving an order out
	 * of one of these before the gateway runs makes WC_Order::needs_payment()
	 * false, and the Store API then routes the checkout to
	 * process_without_payment(): the order is marked paid and never charged.
	 */
	private const UNPAID_STATUSES = array( 'pending', 'failed', 'checkout-draft' );

	/**
	 * Priority for the after-the-fact hold.
	 *
	 * Must beat every fulfilment-ish listener on the same transition. Measured
	 * on osa-local: core sits at 10 (stock, sales counts, coupon usage, PayPal
	 * capture) and osa-growth's `osa_ga4_send_purchase` / `osa_buyer_sync` sit
	 * at 20 — at the original priority 20 all of them saw `processing` for an
	 * order that was about to be held.
	 */
	private const HOLD_PRIORITY = -9999;

	public function register(): void {
		// A flagged order must not be released by a successful payment. The
		// bracketing actions mark when a real payment is in flight, so the filter
		// cannot hijack WooCommerce's speculative "what would payment produce?"
		// query (which would stamp date_paid on an unpaid order).
		add_action( 'woocommerce_pre_payment_complete', array( $this, 'mark_payment_completing' ), 10, 1 );
		add_action( 'woocommerce_payment_complete', array( $this, 'clear_payment_completing' ), 99, 1 );
		// payment_complete()'s else branch (and any throw inside it) never reaches
		// the action above, so the mark would otherwise outlive the call it was
		// armed for. Two cleanups: the next status transition, and request end.
		add_action( 'woocommerce_order_status_changed', array( $this, 'clear_payment_completing' ), 999, 1 );
		add_action( 'shutdown', array( $this, 'clear_all_payment_completing' ), 10, 0 );
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'filter_payment_complete_status' ), 10, 3 );

		// Gateways that never call payment_complete() decide the status themselves.
		// Answering at INTENT keeps a flagged order out of `processing` entirely —
		// the only way to stop the fulfilment listeners and the customer's
		// "processing" email from ever seeing it. COD is the built-in offender;
		// cheque/BACS already choose on-hold on their own.
		add_filter( 'woocommerce_cod_process_payment_order_status', array( $this, 'filter_gateway_intent_status' ), 10, 2 );

		// Annotate as soon as the order exists — status-neutral, so it is safe to
		// run before payment (the note cannot be written at checkout_create_order,
		// where the order has no ID yet).
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'note_hold_by_id' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'note_hold' ), 20, 1 );

		// Backstop for anything that still lands on a released status (exotic
		// gateways, an admin bulk edit). Only reachable after payment.
		add_action( 'woocommerce_order_status_processing', array( $this, 'enforce_hold_by_id' ), self::HOLD_PRIORITY, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'enforce_hold_by_id' ), self::HOLD_PRIORITY, 1 );

		// WooCommerce captures a status transition before our callback runs, so
		// the "your order is processing" mail still goes out for an order we just
		// pulled back. Suppress it — the shopper gets the on-hold mail instead,
		// which is what actually happened.
		add_filter( 'woocommerce_email_enabled_customer_processing_order', array( $this, 'filter_processing_email_enabled' ), 10, 2 );

		// Surface a definitive block while the shopper is still in the cart,
		// matching what classic checkout reports at after_checkout_validation.
		// The route capture keeps it off the checkout route — see
		// should_precheck_cart().
		add_filter( 'rest_pre_dispatch', array( $this, 'capture_rest_route' ), 10, 3 );
		add_action( 'woocommerce_store_api_cart_errors', array( $this, 'collect_store_api_cart_errors' ), 10, 2 );
	}

	/**
	 * Cart-level pre-check for the Blocks/Store API path.
	 *
	 * Advisory only: it reports a definitive BLOCK early so the shopper is not
	 * told at Place Order, after filling the whole form in. The authoritative
	 * gate stays at order creation, which uses the backend-VERIFIED dealer
	 * record; this one reads the client's session selection, which is fine for
	 * telling someone sooner but not for deciding whether an order may exist.
	 *
	 * A HOLD is deliberately silent here — it is not the shopper's problem.
	 *
	 * @param mixed $errors WP_Error accumulator supplied by WooCommerce.
	 * @param mixed $cart   WC_Cart (unused; we read the live cart).
	 */
	public function collect_store_api_cart_errors( $errors, $cart = null ): void {
		if ( ! is_object( $errors ) || ! method_exists( $errors, 'add' ) ) {
			return;
		}
		if ( ! self::should_precheck_cart( self::$rest_route ) ) {
			return;
		}
		$customer = ( function_exists( 'WC' ) && is_object( WC() ) && isset( WC()->customer ) ) ? WC()->customer : null;
		if ( ! is_object( $customer ) ) {
			return;
		}
		$ship_state = (string) ( $customer->get_shipping_state() ?: $customer->get_billing_state() );
		// Decide "is this a C&R selection?" with the SAME three conditions the
		// order-create gate uses, rather than trusting the raw `is_cr` flag in
		// the session. Not because the pre-check is a security boundary — it is
		// advisory, and session_ffl() has always let the client self-report a
		// premise_state — but because a pre-check that answers under different
		// rules than the gate is a pre-check that tells shoppers the wrong thing
		// (most visibly once the lane is switched off).
		$selection = self::session_ffl();
		$is_cr     = class_exists( '\\FflCore\\OrderMeta' ) && OrderMeta::is_cr_selection( $selection );
		$result    = self::check_cart(
			$ship_state,
			self::guard_ffl_for_selection( $is_cr ? array( 'is_cr' => true ) : $selection, $ship_state ),
			(string) ( $customer->get_shipping_country() ?: $customer->get_billing_country() )
		);
		if ( RestrictedStates::BLOCK === $result['outcome'] ) {
			$errors->add( 'ffl_core_restricted_state', RestrictedStates::block_message( $result, $is_cr ) );
		}
	}

	/** Route of the REST request being served, for should_precheck_cart(). */
	private static string $rest_route = '';

	/** The captured route — shared with other cart pre-checks (PoBoxGuard). */
	public static function current_rest_route(): string {
		return self::$rest_route;
	}

	/**
	 * Remember which REST route is being served.
	 *
	 * @param mixed $result  Short-circuit response (passed through untouched).
	 * @param mixed $server  REST server.
	 * @param mixed $request WP_REST_Request.
	 * @return mixed
	 */
	public function capture_rest_route( $result, $server = null, $request = null ) {
		if ( is_object( $request ) && method_exists( $request, 'get_route' ) ) {
			self::$rest_route = (string) $request->get_route();
		}
		return $result;
	}

	/**
	 * Routes where the cart pre-check must stand down.
	 *
	 * All of them share one shape: WooCommerce validates the cart BEFORE the
	 * request's posted addresses are applied, so a pre-check there judges the
	 * session's PREVIOUS address and can reject a perfectly good order. Order
	 * creation sees the posted address and is the authority on those routes.
	 *
	 * Kept deliberately narrow — each entry names a leaf that completes an
	 * order, never a whole route family. Excluding more than that would quietly
	 * drop the early report on routes that have no stale-address problem, and
	 * the shopper would be back to learning at the last step.
	 */
	private const PRECHECK_EXCLUDED_ROUTES = array(
		// Blocks checkout.
		'#/checkout/?$#',
		// Agentic checkout completion (F-11). Scoped to the `complete` leaf under
		// a `checkout_sessions` parent; the family's other endpoints still get
		// the pre-check.
		'#/checkout_sessions/[^/]+/complete/?$#',
	);

	/**
	 * Whether the cart pre-check should evaluate on this route.
	 *
	 * @see self::PRECHECK_EXCLUDED_ROUTES for why a route would be excluded.
	 */
	public static function should_precheck_cart( string $route ): bool {
		foreach ( self::PRECHECK_EXCLUDED_ROUTES as $pattern ) {
			if ( 1 === preg_match( $pattern, $route ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The shopper's current FFL selection from the WC session, as stashed by the
	 * checkout block. Unverified — see collect_store_api_cart_errors().
	 *
	 * @return array<string,string>
	 */
	private static function session_ffl(): array {
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! isset( WC()->session ) || ! is_object( WC()->session ) ) {
			return array();
		}
		$selection = WC()->session->get( 'ffl_core_selection' );
		return is_array( $selection ) ? $selection : array();
	}

	/**
	 * The FFL record the decision layer should judge a selection against.
	 *
	 * RestrictedStates evaluates dealer-bound lines against the FFL's premise
	 * state and everything else against the customer's. A C&R (Type 03)
	 * selection has no dealer and therefore no premise state — leaving it blank
	 * makes every firearm line evaluate as `unknown_destination`, which parks a
	 * perfectly legal order on hold.
	 *
	 * For a C&R order the firearm's physical destination IS the customer's
	 * address, so that is the state to judge it against. This makes the check
	 * MORE accurate, not more lenient: a California collector buying a
	 * CA-restricted firearm is blocked exactly as a California dealer would be.
	 *
	 * Pure, and deliberately NOT the place where "is this really a C&R order?"
	 * is decided — it answers only "given that it is, which state applies?".
	 * Both callers establish C&R-ness first, via OrderMeta::is_cr_selection()
	 * (site switch + 03 regex + the flag), and hand this function a selection
	 * they already trust. Keeping the two concerns apart is what lets the rule
	 * live in one function while the gate that guards it stays where the
	 * authority is.
	 *
	 * @param array<string,mixed> $selection  Client selection (`is_cr` is the only key read).
	 * @param string              $ship_state Customer's ship-to state.
	 * @return array<string,mixed>
	 */
	public static function guard_ffl_for_selection( array $selection, string $ship_state ): array {
		if ( empty( $selection['is_cr'] ) ) {
			return $selection;
		}
		$selection['premise_state'] = $ship_state;
		return $selection;
	}

	// ------------------------------------------------------------------ decisions

	/**
	 * Status a payment completion may move a held order to.
	 *
	 * Only answers "on-hold" during a REAL payment completion.
	 * WC_Abstract_Order::maybe_set_date_paid() applies the same filter
	 * speculatively to ask "what would payment completion produce?", and stamps
	 * date_paid when the answer is on-hold — so answering outside a payment
	 * marks unpaid cheque/BACS orders as paid.
	 *
	 * @param string $status             Status WooCommerce intends to set.
	 * @param string $hold_reason        Value of the hold meta ('' when not held).
	 * @param bool   $completing_payment Whether WC_Order::payment_complete() is running.
	 */
	public static function status_for( string $status, string $hold_reason, bool $completing_payment ): string {
		if ( ! $completing_payment || '' === trim( $hold_reason ) ) {
			return $status;
		}
		return self::HOLD_STATUS;
	}

	/**
	 * Whether the staff note still has to be written. Status-neutral, so this is
	 * safe to act on before payment.
	 *
	 * @param string $hold_reason Value of the hold meta ('' when not held).
	 * @param string $noted       Value of the noted meta ('yes' once written).
	 *
	 * @return string self::ACTION_NONE | self::ACTION_NOTE
	 */
	public static function note_action( string $hold_reason, string $noted ): string {
		if ( '' === trim( $hold_reason ) || 'yes' === $noted ) {
			return self::ACTION_NONE;
		}
		return self::ACTION_NOTE;
	}

	/**
	 * Whether the order still has to be parked.
	 *
	 * Deliberately refuses to act on an order that still needs payment: holding
	 * it there would skip the charge entirely (see self::UNPAID_STATUSES). The
	 * hold belongs after the money is in.
	 *
	 * An order already sitting on-hold needs no change AND must not be recorded
	 * as applied — otherwise the release that eventually moves it to processing
	 * would sail straight past this guard.
	 *
	 * @param string $hold_reason Value of the hold meta ('' when not held).
	 * @param string $applied     Value of the applied meta ('yes' once done).
	 * @param string $status      The order's current status, unprefixed.
	 *
	 * @return string self::ACTION_NONE | self::ACTION_HOLD
	 */
	public static function hold_action( string $hold_reason, string $applied, string $status ): string {
		if ( '' === trim( $hold_reason ) ) {
			return self::ACTION_NONE;
		}
		if ( 'yes' === $applied ) {
			return self::ACTION_NONE; // Already parked once — staff own it now.
		}
		if ( self::HOLD_STATUS === $status ) {
			return self::ACTION_NONE;
		}
		if ( in_array( $status, self::UNPAID_STATUSES, true ) ) {
			return self::ACTION_NONE; // Never before the gateway has run.
		}
		return self::ACTION_HOLD;
	}

	// -------------------------------------------------------------------- checks

	/**
	 * Evaluate the current WooCommerce cart.
	 *
	 * @param string               $ship_state   Customer ship-to state.
	 * @param array<string,string> $ffl          Verified dealer record (uses `premise_state`).
	 * @param string               $ship_country Customer ship-to country.
	 *
	 * @return array{outcome:string,blocked:array,held:array}
	 */
	public static function check_cart( string $ship_state, array $ffl, string $ship_country = 'US' ): array {
		$lines = array();
		$wc    = function_exists( 'WC' ) ? WC() : null;
		if ( is_object( $wc ) && isset( $wc->cart ) && is_object( $wc->cart ) ) {
			$classifier = self::classifier();
			$ship_state = self::classifier_state( $ship_state, $ship_country );
			foreach ( $wc->cart->get_cart() as $item ) {
				$product = is_array( $item ) ? ( $item['data'] ?? null ) : null;
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}
				$line = self::line( $classifier, $product, (string) $product->get_name(), $ship_state );
				if ( null !== $line ) {
					$lines[] = $line;
				}
			}
		}
		return RestrictedStates::evaluate( $lines, $ship_state, (string) ( $ffl['premise_state'] ?? '' ), $ship_country );
	}

	/**
	 * Evaluate an order being created.
	 *
	 * Must run BEFORE ShippingOverride rewrites the shipping address to the FFL
	 * premise — otherwise every accessory would be judged against the dealer's
	 * state instead of the customer's.
	 *
	 * @param array<string,string> $ffl Verified dealer record (uses `premise_state`).
	 *
	 * @return array{outcome:string,blocked:array,held:array}
	 */
	public static function check_order( \WC_Order $order, array $ffl ): array {
		$ship_state   = (string) ( $order->get_shipping_state() ?: $order->get_billing_state() );
		$ship_country = (string) ( $order->get_shipping_country() ?: $order->get_billing_country() );

		$lines            = array();
		$classifier       = self::classifier();
		$classifier_state = self::classifier_state( $ship_state, $ship_country );
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$line = self::line( $classifier, $product, (string) $item->get_name(), $classifier_state );
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		return RestrictedStates::evaluate( $lines, $ship_state, (string) ( $ffl['premise_state'] ?? '' ), $ship_country );
	}

	/**
	 * Flag an order whose check could not be completed. The status change itself
	 * happens in apply_hold(), once the order actually exists.
	 *
	 * @param array{held?:array} $result evaluate() output.
	 */
	public static function mark_hold( \WC_Order $order, array $result ): void {
		$note = RestrictedStates::hold_note( $result );
		if ( '' === $note ) {
			return;
		}
		$order->update_meta_data( RestrictedStates::HOLD_META, $note );
	}

	// --------------------------------------------------------------------- hooks

	/**
	 * @param string $status   Status WooCommerce intends to set.
	 * @param int    $order_id Order id.
	 * @param mixed  $order    WC_Order, when the caller supplies it.
	 * @return string
	 */
	public function filter_payment_complete_status( $status, $order_id = 0, $order = null ) {
		$reason = ( is_object( $order ) && method_exists( $order, 'get_meta' ) )
			? (string) $order->get_meta( RestrictedStates::HOLD_META )
			: '';
		$held = self::status_for( (string) $status, $reason, self::consume_payment_completing( (int) $order_id ) );
		if ( self::HOLD_STATUS === $held && (string) $status !== $held ) {
			// We are the ones parking it, so record that the hold has been applied
			// — payment_complete() saves the order immediately after this filter.
			// Without this the first staff release would just bounce back.
			self::record_applied( $order );
		}
		return $held;
	}

	/**
	 * Status a gateway that bypasses payment_complete() intends to set (COD).
	 *
	 * @param string $status Status the gateway would use.
	 * @param mixed  $order  WC_Order.
	 * @return string
	 */
	public function filter_gateway_intent_status( $status, $order = null ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return $status;
		}
		if ( '' === trim( (string) $order->get_meta( RestrictedStates::HOLD_META ) ) ) {
			return $status;
		}
		if ( self::HOLD_STATUS === (string) $status ) {
			return $status;
		}
		self::record_applied( $order );
		return self::HOLD_STATUS;
	}

	/**
	 * Whether the "your order is processing" mail should still go out.
	 *
	 * @param bool   $enabled        What WooCommerce decided.
	 * @param string $hold_reason    Value of the hold meta ('' when not held).
	 * @param string $current_status The order's status right now.
	 */
	public static function processing_email_enabled( bool $enabled, string $hold_reason, string $current_status ): bool {
		if ( ! $enabled || '' === trim( $hold_reason ) ) {
			return $enabled;
		}
		// Suppress only while the order really is parked — one released after
		// review is genuinely processing and must still get its mail.
		return self::HOLD_STATUS !== $current_status;
	}

	/**
	 * Suppress the "your order is processing" mail for an order we have parked.
	 *
	 * @param mixed $enabled Whether WooCommerce would send it.
	 * @param mixed $order   WC_Order the mail is about.
	 * @return mixed
	 */
	public function filter_processing_email_enabled( $enabled, $order = null ) {
		if ( ! $enabled || ! $order instanceof \WC_Order ) {
			return $enabled;
		}
		// Deliberately NOT $order->get_status(): the object handed to the mailer
		// is the snapshot captured when the transition began, so it still reads
		// `processing` after our hold has moved the real order to `on-hold`.
		// Re-reading gives the status as it actually stands.
		$fresh   = function_exists( 'wc_get_order' ) ? wc_get_order( $order->get_id() ) : null;
		$current = $fresh instanceof \WC_Order ? (string) $fresh->get_status() : (string) $order->get_status();

		return self::processing_email_enabled(
			(bool) $enabled,
			(string) $order->get_meta( RestrictedStates::HOLD_META ),
			$current
		);
	}

	/** @param mixed $order WC_Order. */
	private static function record_applied( $order ): void {
		if ( is_object( $order ) && method_exists( $order, 'update_meta_data' ) ) {
			$order->update_meta_data( self::APPLIED_META, 'yes' );
		}
	}

	/**
	 * Order ids currently inside WC_Order::payment_complete(), so the status
	 * filter can tell a real payment from a speculative "what if" query.
	 *
	 * @var array<int,bool>
	 */
	private static array $completing_payment = array();

	/** @param int|string $order_id */
	public function mark_payment_completing( $order_id ): void {
		self::$completing_payment[ (int) $order_id ] = true;
	}

	/** @param int|string $order_id */
	public function clear_payment_completing( $order_id ): void {
		unset( self::$completing_payment[ (int) $order_id ] );
	}

	/** Request-end backstop: payment_complete()'s else branch clears nothing. */
	public static function clear_all_payment_completing(): void {
		self::$completing_payment = array();
	}

	/**
	 * Whether a real payment completion is in flight for this order — and if so,
	 * consume the mark.
	 *
	 * Consuming matters: payment_complete() applies this filter exactly once (it
	 * sets date_paid beforehand, so the save()'s maybe_set_date_paid() query
	 * short-circuits). Leaving the mark armed would let a later, unrelated save
	 * in the same request pick it up and stamp date_paid on an unpaid order.
	 */
	public static function consume_payment_completing( int $order_id ): bool {
		if ( ! isset( self::$completing_payment[ $order_id ] ) ) {
			return false;
		}
		unset( self::$completing_payment[ $order_id ] );
		return true;
	}

	/**
	 * @param int|string $order_id
	 */
	public function note_hold_by_id( $order_id ): void {
		$order = self::resolve_order( $order_id );
		if ( null !== $order ) {
			$this->note_hold( $order );
		}
	}

	/**
	 * Leave staff the reason on a flagged order. Idempotent, and never touches
	 * the status — this runs before payment.
	 *
	 * @param mixed $order WC_Order.
	 */
	public function note_hold( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$reason = (string) $order->get_meta( RestrictedStates::HOLD_META );
		if ( self::ACTION_NOTE !== self::note_action( $reason, (string) $order->get_meta( self::NOTED_META ) ) ) {
			return;
		}
		$order->update_meta_data( self::NOTED_META, 'yes' );
		$order->add_order_note( $reason );
		$order->save();
	}

	/**
	 * @param int|string $order_id
	 */
	public function enforce_hold_by_id( $order_id ): void {
		$order = self::resolve_order( $order_id );
		if ( null !== $order ) {
			$this->enforce_hold( $order );
		}
	}

	/**
	 * Park a flagged order that has just been released to fulfilment. Runs only
	 * from post-payment transitions; hold_action() refuses unpaid statuses as a
	 * second line of defence.
	 *
	 * @param mixed $order WC_Order.
	 */
	public function enforce_hold( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$reason = (string) $order->get_meta( RestrictedStates::HOLD_META );
		$action = self::hold_action( $reason, (string) $order->get_meta( self::APPLIED_META ), (string) $order->get_status() );
		if ( self::ACTION_HOLD !== $action ) {
			return;
		}
		$order->update_meta_data( self::APPLIED_META, 'yes' );
		// update_status() persists the order, meta included.
		$order->update_status( self::HOLD_STATUS, $reason );
	}

	/**
	 * @param int|string $order_id
	 */
	private static function resolve_order( $order_id ): ?\WC_Order {
		if ( ! function_exists( 'wc_get_order' ) ) {
			return null;
		}
		$order = wc_get_order( $order_id );
		return $order instanceof \WC_Order ? $order : null;
	}

	// ------------------------------------------------------------------ internals

	/**
	 * One evaluate() line for a product, or null when the product carries no
	 * restriction at all.
	 *
	 * Skipping unrestricted products here is not a policy decision — evaluate()
	 * skips them too (an absent key and the canonical "" both mean "no
	 * restriction", §17). It just keeps an ordinary retail cart from paying for
	 * a classification it cannot use.
	 *
	 * `ffl_bound` reuses the CartClassifier predicate rather than a private
	 * firearm test, so "which items go to the dealer" has exactly one answer in
	 * this plugin — firearms always, plus anything the configured compliance
	 * rules route there.
	 *
	 * @return array{name:string,restricted:string,ffl_bound:bool}|null
	 */
	private static function line( CartClassifier $classifier, \WC_Product $product, string $name, string $ship_state ): ?array {
		$restricted = self::restricted_meta( $product );
		if ( '' === trim( $restricted ) ) {
			return null;
		}
		return array(
			'name'       => $name,
			'restricted' => $restricted,
			'ffl_bound'  => $classifier->item_requires_ffl( $product, $ship_state ),
		);
	}

	/**
	 * One CartClassifier per request — it re-reads the compliance-state option on
	 * every predicate call, so there is no reason to keep building new ones.
	 */
	private static ?CartClassifier $classifier = null;

	private static function classifier(): CartClassifier {
		return self::$classifier ??= new CartClassifier();
	}

	/**
	 * The state code to hand CartClassifier.
	 *
	 * The classifier compares the state literally against the configured
	 * compliance lists, so a spelled-out "California" would silently fail those
	 * rules while the restriction check (which normalizes) treats it as CA.
	 * Normalizing both halves of the same decision removes that asymmetry.
	 * Falls back to the raw value when it cannot be resolved, so the classifier
	 * is never handed less than it has today.
	 */
	private static function classifier_state( string $ship_state, string $ship_country ): string {
		$normalized = RestrictedStates::normalize_state( $ship_state, '' === trim( $ship_country ) ? 'US' : $ship_country );
		return '' !== $normalized ? $normalized : $ship_state;
	}

	/**
	 * The product's raw restriction CSV, falling back to the parent product.
	 *
	 * A WC_Product_Variation does not inherit the parent's custom meta (the same
	 * trap ProductMeta::has_flag documents), so without the fallback a restricted
	 * product could be bought as a variation with no check at all.
	 */
	private static function restricted_meta( \WC_Product $product ): string {
		$value = $product->get_meta( RestrictedStates::META_KEY );
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			return $value;
		}
		if ( ! method_exists( $product, 'get_parent_id' ) || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id <= 0 ) {
			return '';
		}
		$parent = wc_get_product( $parent_id );
		if ( ! $parent instanceof \WC_Product ) {
			return '';
		}
		$parent_value = $parent->get_meta( RestrictedStates::META_KEY );
		return is_string( $parent_value ) ? $parent_value : '';
	}
}
