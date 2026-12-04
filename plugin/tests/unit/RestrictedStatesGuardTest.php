<?php
/**
 * Restricted-states guard: order-hold state machine.
 *
 * The hold is the fail-safe half of the P5 surface — when the check cannot be
 * completed the order is created but must never be released to fulfilment on
 * its own. These are the pure decisions behind the WooCommerce hooks; the
 * WC_Product / WC_Cart extraction around them is covered by the browser E2E.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../HookStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states-guard.php';
require_once __DIR__ . '/../../opengunstore/includes/class-validator.php';

use FflCore\RestrictedStatesGuard;

final class RestrictedStatesGuardTest extends TestCase {

	protected function setUp(): void {
		ffl_test_reset_hooks();
		RestrictedStatesGuard::clear_all_payment_completing();
	}

	// ------------------------------------------------------------- status_for

	public function test_payment_complete_status_is_untouched_without_a_hold(): void {
		$this->assertSame( 'processing', RestrictedStatesGuard::status_for( 'processing', '', true ) );
	}

	public function test_payment_complete_status_becomes_on_hold_with_a_hold(): void {
		$this->assertSame( 'on-hold', RestrictedStatesGuard::status_for( 'processing', 'could not determine destination', true ) );
	}

	public function test_payment_complete_status_stays_on_hold_with_a_hold(): void {
		$this->assertSame( 'on-hold', RestrictedStatesGuard::status_for( 'completed', 'could not determine destination', true ) );
	}

	/**
	 * WC_Abstract_Order::maybe_set_date_paid() applies the SAME filter
	 * speculatively — "what status would payment completion produce?" — and
	 * stamps date_paid when the answer is on-hold. Answering "on-hold" outside a
	 * real payment therefore marks an unpaid order as paid. Caught on osa-local:
	 * a $59.99 cheque order awaiting a check came back with date_paid set, while
	 * the unflagged control order correctly had none.
	 */
	public function test_a_speculative_status_query_is_not_hijacked(): void {
		$this->assertSame( 'processing', RestrictedStatesGuard::status_for( 'processing', 'could not determine destination', false ) );
	}

	// ------------------------------------------------------------ hold_action

	public function test_no_action_without_a_hold_reason(): void {
		$this->assertSame( 'none', RestrictedStatesGuard::hold_action( '', '', 'processing' ) );
	}

	public function test_a_pending_hold_on_a_released_order_moves_it_to_on_hold(): void {
		$this->assertSame( 'hold', RestrictedStatesGuard::hold_action( 'reason', '', 'processing' ) );
	}

	public function test_an_already_held_order_needs_no_status_change(): void {
		// A cheque/BACS order lands on-hold by itself. Nothing to do — and we
		// must NOT record the hold as applied, or the release-to-processing that
		// follows would sail straight past us.
		$this->assertSame( 'none', RestrictedStatesGuard::hold_action( 'reason', '', 'on-hold' ) );
	}

	public function test_an_applied_hold_is_never_re_applied(): void {
		// Once staff have reviewed and released the order, our own hook must not
		// drag it back to on-hold forever.
		$this->assertSame( 'none', RestrictedStatesGuard::hold_action( 'reason', 'yes', 'processing' ) );
	}

	// ------------------------------------------- regression: never skip payment

	/**
	 * Holding an order that still needs payment BYPASSES THE CHARGE.
	 *
	 * WooCommerce's Store API branches on WC_Order::needs_payment(), which is
	 * false for any status outside pending/failed/checkout-draft. An order moved
	 * to on-hold before the gateway runs therefore takes the
	 * process_without_payment() branch: payment_complete() is called, date_paid
	 * is stamped, and the customer is never charged. Caught on osa-local with a
	 * $59.99 order that came back paid with an empty transaction id.
	 *
	 * The hold belongs strictly after payment.
	 *
	 * @dataProvider unpaid_statuses
	 */
	public function test_an_unpaid_order_is_never_held_because_that_would_skip_payment( string $status ): void {
		$this->assertSame( 'none', RestrictedStatesGuard::hold_action( 'reason', '', $status ) );
	}

	/** @return array<string,array{0:string}> */
	public static function unpaid_statuses(): array {
		return array(
			'pending'        => array( 'pending' ),
			'failed'         => array( 'failed' ),
			'checkout-draft' => array( 'checkout-draft' ),
		);
	}

	public function test_a_paid_order_still_gets_held(): void {
		$this->assertSame( 'hold', RestrictedStatesGuard::hold_action( 'reason', '', 'completed' ) );
	}

	// ------------------------------------------------- wiring contract (M-1/m-5)

	/**
	 * The hold pulls a released order back, but everything already listening on
	 * that same transition has run by then. Measured on osa-local: at priority
	 * 20 the customer "processing" email renders, and `osa_ga4_send_purchase` /
	 * `osa_buyer_sync` (both priority 20, registered earlier) see `processing`.
	 * Running before core's priority-10 listeners is therefore part of the
	 * contract, not a preference.
	 */
	public function test_enforce_hold_runs_before_core_fulfilment_listeners(): void {
		( new RestrictedStatesGuard() )->register();
		foreach ( array( 'woocommerce_order_status_processing', 'woocommerce_order_status_completed' ) as $hook ) {
			$row = ffl_test_hook( $hook, 'enforce_hold_by_id' );
			$this->assertNotNull( $row, "enforce_hold_by_id must be wired to {$hook}" );
			$this->assertLessThan(
				10,
				$row['priority'],
				"enforce_hold_by_id must outrank core's priority-10 listeners on {$hook}"
			);
		}
	}

	/**
	 * The counterpart to the payment-bypass regression: the status-changing
	 * callback must never sit on a hook that runs before the gateway.
	 */
	public function test_enforce_hold_is_not_wired_to_any_pre_payment_hook(): void {
		( new RestrictedStatesGuard() )->register();
		$pre_payment = array( 'woocommerce_checkout_order_processed', 'woocommerce_store_api_checkout_order_processed' );
		foreach ( ffl_test_hooks_for( 'enforce_hold_by_id' ) as $hook ) {
			$this->assertNotContains( $hook, $pre_payment, "enforce_hold_by_id must not run on {$hook}" );
		}
		foreach ( ffl_test_hooks_for( 'enforce_hold' ) as $hook ) {
			$this->assertNotContains( $hook, $pre_payment, "enforce_hold must not run on {$hook}" );
		}
	}

	public function test_the_status_neutral_note_is_wired_to_both_checkout_paths(): void {
		( new RestrictedStatesGuard() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_checkout_order_processed', 'note_hold_by_id' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_store_api_checkout_order_processed', 'note_hold' ) );
	}

	public function test_the_payment_bracket_is_wired_on_both_sides(): void {
		( new RestrictedStatesGuard() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_pre_payment_complete', 'mark_payment_completing' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_payment_complete', 'clear_payment_completing' ) );
		$this->assertNotNull( ffl_test_hook( 'shutdown', 'clear_all_payment_completing' ) );
	}

	public function test_gateways_that_bypass_payment_complete_are_intercepted_at_intent(): void {
		// COD sets `processing` directly instead of calling payment_complete();
		// answering at intent keeps the order out of `processing` altogether,
		// which the after-the-fact hold cannot do.
		( new RestrictedStatesGuard() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_cod_process_payment_order_status', 'filter_gateway_intent_status' ) );
	}

	public function test_the_misleading_processing_email_is_suppressed_for_held_orders(): void {
		( new RestrictedStatesGuard() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_email_enabled_customer_processing_order', 'filter_processing_email_enabled' ) );
	}

	public function test_the_cart_is_pre_checked_so_blocks_surface_before_place_order(): void {
		// Classic checkout reports at `after_checkout_validation`; without this the
		// Blocks shopper only learns at Place Order, after filling everything in.
		( new RestrictedStatesGuard() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_store_api_cart_errors', 'collect_store_api_cart_errors' ) );
	}

	/**
	 * The cart pre-check must not run on the checkout route.
	 *
	 * WooCommerce validates the cart BEFORE it applies the request's posted
	 * addresses, so on that route the pre-check judges the session's previous
	 * address. Caught on osa-local: a cart holding a CA-restricted accessory,
	 * checked out to TX, came back 409 "cannot be shipped to CA" — a legitimate
	 * order rejected on a stale address. Order creation, which does see the
	 * posted address, is the authority there.
	 */
	public function test_the_cart_precheck_defers_to_order_creation_on_the_checkout_route(): void {
		$this->assertFalse( RestrictedStatesGuard::should_precheck_cart( '/wc/store/v1/checkout' ) );
	}

	public function test_the_cart_precheck_runs_on_cart_routes(): void {
		$this->assertTrue( RestrictedStatesGuard::should_precheck_cart( '/wc/store/v1/cart/update-customer' ) );
		$this->assertTrue( RestrictedStatesGuard::should_precheck_cart( '/wc/store/v1/cart' ) );
	}

	/**
	 * F-11: agentic checkout completes through its own route family, which the
	 * original exclusion (`/checkout` only) did not match — so the pre-check ran
	 * there and could false-block on the session's previous address, exactly as
	 * it did on the normal checkout route.
	 *
	 * @dataProvider completion_routes
	 */
	public function test_the_cart_precheck_defers_on_agentic_checkout_completion( string $route ): void {
		$this->assertFalse( RestrictedStatesGuard::should_precheck_cart( $route ) );
	}

	/** @return array<string,array{0:string}> */
	public static function completion_routes(): array {
		return array(
			'completion'                => array( '/wc/store/v1/checkout_sessions/abc123/complete' ),
			'completion trailing slash' => array( '/wc/store/v1/checkout_sessions/abc123/complete/' ),
			'uuid-ish session id'       => array( '/wc/store/v1/checkout_sessions/9f1c-4b2a-8e77/complete' ),
		);
	}

	/**
	 * The exclusion is scoped to the `complete` leaf under a `checkout_sessions`
	 * parent. The rest of the family still gets the early report — widening this
	 * to the whole family would quietly drop the pre-check on routes that have
	 * no stale-address problem.
	 *
	 * @dataProvider non_completion_routes
	 */
	public function test_the_rest_of_the_session_family_still_gets_the_precheck( string $route ): void {
		$this->assertTrue( RestrictedStatesGuard::should_precheck_cart( $route ) );
	}

	/** @return array<string,array{0:string}> */
	public static function non_completion_routes(): array {
		return array(
			'family root'      => array( '/wc/store/v1/checkout_sessions' ),
			'a single session' => array( '/wc/store/v1/checkout_sessions/abc123' ),
			'sibling endpoint' => array( '/wc/store/v1/checkout_sessions/abc123/items' ),
		);
	}

	public function test_the_cart_precheck_runs_when_the_route_is_unknown(): void {
		// Not a REST request at all — err toward checking.
		$this->assertTrue( RestrictedStatesGuard::should_precheck_cart( '' ) );
	}

	/**
	 * Path symmetry: a definitive block must reach the shopper BEFORE Place
	 * Order on both checkout paths.
	 *
	 * Classic has always reported at `after_checkout_validation`; Blocks only
	 * learned to at the cart-errors hook. If either registration is dropped, one
	 * kind of shopper silently goes back to filling in the whole form before
	 * being told — a difference in behaviour that no per-path test would catch,
	 * because each path still "works" on its own.
	 */
	public function test_both_checkout_paths_report_a_block_before_place_order(): void {
		ffl_test_reset_hooks();
		( new \FflCore\Validator() )->register();
		$classic = ffl_test_hook( 'woocommerce_after_checkout_validation', 'validate' );
		$this->assertNotNull( $classic, 'classic checkout must report during checkout validation' );

		ffl_test_reset_hooks();
		( new RestrictedStatesGuard() )->register();
		$blocks = ffl_test_hook( 'woocommerce_store_api_cart_errors', 'collect_store_api_cart_errors' );
		$this->assertNotNull( $blocks, 'Blocks checkout must report at the cart, not only at order creation' );
	}

	/**
	 * Both paths must render the same sentence. They each build it from
	 * RestrictedStates::block_message(), and this pins that they keep doing so —
	 * a second, hand-written copy in one path is exactly how the two drift.
	 */
	public function test_both_checkout_paths_build_the_message_from_one_source(): void {
		$sources = array(
			'classic (Validator)'          => __DIR__ . '/../../opengunstore/includes/class-validator.php',
			'order creation (OrderMeta)'   => __DIR__ . '/../../opengunstore/includes/class-order-meta.php',
			'cart pre-check (Guard)'       => __DIR__ . '/../../opengunstore/includes/class-restricted-states-guard.php',
		);
		foreach ( $sources as $label => $file ) {
			$this->assertStringContainsString(
				'RestrictedStates::block_message(',
				(string) file_get_contents( $file ),
				"{$label} must reuse the shared message builder"
			);
		}
	}

	public function test_the_payment_mark_is_also_cleared_on_a_status_transition(): void {
		( new RestrictedStatesGuard() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_order_status_changed', 'clear_payment_completing' ) );
	}

	// ------------------------------------------------- processing-email gating

	public function test_processing_email_is_untouched_for_an_unflagged_order(): void {
		$this->assertTrue( RestrictedStatesGuard::processing_email_enabled( true, '', 'processing' ) );
	}

	public function test_processing_email_is_suppressed_while_the_order_is_parked(): void {
		// WooCommerce captures the transition before our hold lands, so the mail
		// still fires for an order that is now on-hold. Telling the shopper it is
		// processing would be a lie; they get the on-hold mail instead.
		$this->assertFalse( RestrictedStatesGuard::processing_email_enabled( true, 'reason', 'on-hold' ) );
	}

	public function test_processing_email_is_sent_once_staff_release_the_order(): void {
		// Same order, same flag, but genuinely released after review — the mail
		// is now accurate and must not be swallowed.
		$this->assertTrue( RestrictedStatesGuard::processing_email_enabled( true, 'reason', 'processing' ) );
	}

	public function test_processing_email_stays_off_when_already_disabled(): void {
		$this->assertFalse( RestrictedStatesGuard::processing_email_enabled( false, '', 'processing' ) );
	}

	// --------------------------------------------- payment bracket accounting

	public function test_an_unarmed_order_is_not_completing_payment(): void {
		$this->assertFalse( RestrictedStatesGuard::consume_payment_completing( 42 ) );
	}

	public function test_an_armed_order_is_completing_payment(): void {
		( new RestrictedStatesGuard() )->mark_payment_completing( 42 );
		$this->assertTrue( RestrictedStatesGuard::consume_payment_completing( 42 ) );
	}

	/**
	 * The mark is consumed by the answer it was armed for. Without this,
	 * WC_Order::payment_complete()'s else branch (order already processing, so
	 * `woocommerce_payment_complete` never fires) leaves the mark set for the
	 * rest of the request, and the next save()'s speculative
	 * maybe_set_date_paid() query gets hijacked — the exact shape the date_paid
	 * fix exists to prevent.
	 */
	public function test_the_mark_does_not_survive_the_answer_it_was_armed_for(): void {
		( new RestrictedStatesGuard() )->mark_payment_completing( 42 );
		RestrictedStatesGuard::consume_payment_completing( 42 );
		$this->assertFalse( RestrictedStatesGuard::consume_payment_completing( 42 ) );
	}

	/**
	 * payment_complete()'s else branch: the order is already in a status it
	 * considers paid, so it fires neither the status filter nor
	 * `woocommerce_payment_complete` — nothing consumes or clears the mark. The
	 * transition-level and request-end cleanups exist for exactly this shape.
	 */
	public function test_the_else_branch_of_payment_complete_leaves_no_stale_mark(): void {
		$guard = new RestrictedStatesGuard();
		$guard->mark_payment_completing( 42 );          // pre_payment_complete fired
		// ...no filter call, no woocommerce_payment_complete...
		$guard->clear_payment_completing( 42 );          // order_status_changed / shutdown
		$this->assertFalse(
			RestrictedStatesGuard::consume_payment_completing( 42 ),
			'a stale mark would hijack the next save\'s speculative date_paid query'
		);
	}

	public function test_marks_are_per_order(): void {
		( new RestrictedStatesGuard() )->mark_payment_completing( 42 );
		$this->assertFalse( RestrictedStatesGuard::consume_payment_completing( 43 ) );
		$this->assertTrue( RestrictedStatesGuard::consume_payment_completing( 42 ) );
	}

	public function test_clearing_disarms_without_consuming(): void {
		$guard = new RestrictedStatesGuard();
		$guard->mark_payment_completing( 42 );
		$guard->clear_payment_completing( 42 );
		$this->assertFalse( RestrictedStatesGuard::consume_payment_completing( 42 ) );
	}

	public function test_request_end_clears_every_outstanding_mark(): void {
		$guard = new RestrictedStatesGuard();
		$guard->mark_payment_completing( 42 );
		$guard->mark_payment_completing( 43 );
		RestrictedStatesGuard::clear_all_payment_completing();
		$this->assertFalse( RestrictedStatesGuard::consume_payment_completing( 42 ) );
		$this->assertFalse( RestrictedStatesGuard::consume_payment_completing( 43 ) );
	}

	// ------------------------------------------------------------ note_action

	public function test_no_note_without_a_hold_reason(): void {
		$this->assertSame( 'none', RestrictedStatesGuard::note_action( '', '' ) );
	}

	public function test_a_fresh_hold_earns_a_staff_note(): void {
		// The note is written at order-create — pre-payment, and status-neutral,
		// so staff see the reason even while the order is still awaiting payment.
		$this->assertSame( 'note', RestrictedStatesGuard::note_action( 'reason', '' ) );
	}

	public function test_the_staff_note_is_written_only_once(): void {
		$this->assertSame( 'none', RestrictedStatesGuard::note_action( 'reason', 'yes' ) );
	}
}
