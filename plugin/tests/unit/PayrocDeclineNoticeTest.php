<?php
/**
 * Payroc returns null on a declined card, which crashes the Blocks checkout;
 * the gateway subclass turns that into a failure with a readable notice.
 */
declare( strict_types=1 );

use FflCore\FailedCheckout;
use FflCore\PayrocDeclineGateway;
use FflCore\PayrocDeclineNotice;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'wc_get_notices' ) ) {
	function wc_get_notices( $type = '' ) {
		$all = $GLOBALS['__ffl_test_notices'] ?? array();
		if ( '' !== $type ) {
			return array_values( array_filter( $all, static fn ( $n ) => $n['type'] === $type ) );
		}
		$grouped = array(); // Real WC: array keyed by notice type.
		foreach ( $all as $n ) {
			$grouped[ $n['type'] ][] = $n;
		}
		return $grouped;
	}
}
if ( ! function_exists( 'wc_clear_notices' ) ) {
	function wc_clear_notices() { $GLOBALS['__ffl_test_notices'] = array(); }
}
if ( ! function_exists( 'wc_add_notice' ) ) {
	function wc_add_notice( $message, $type = 'success', $data = array() ) {
		$GLOBALS['__ffl_test_notices'][] = array( 'notice' => $message, 'type' => $type, 'data' => $data );
	}
}

// Stand-in for the vendor gateway: returns whatever the test queues.
if ( ! class_exists( 'Payroc_Gateway' ) ) {
	class Payroc_Gateway {
		public static $next = null;
		public function process_payment( $order_id, $retry = true, $force_customer = false ) {
			return self::$next;
		}
	}
}

require_once __DIR__ . '/../../opengunstore/includes/class-payroc-decline-notice.php';
require_once __DIR__ . '/../../opengunstore/includes/class-payroc-decline-gateway.php';

final class PayrocDeclineFakeOrder {
	public array $notes = array();
	public function get_id(): int { return 16256; }
	public function add_order_note( $note ): void { $this->notes[] = $note; }
}

/** A pending order from the block checkout, recording each status it is given. */
final class PayrocDeclineCheckoutOrder extends \WC_Order {
	/** @var array<int,string> */
	public array $updates = array();
	public function get_created_via(): string { return 'store-api'; }
	public function get_date_paid() { return null; }
	public function get_transaction_id(): string { return ''; }
	public function has_status( $s ): bool { return in_array( $this->status, (array) $s, true ); }
	public function update_status( $to, $note = '' ): void {
		$from            = $this->status;
		$this->updates[] = (string) $to;
		$this->status    = (string) $to;
		( new FailedCheckout() )->on_status_changed( $this->id, $from, $to, $this );
	}
}

final class PayrocDeclineNoticeTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_notices'] = array();
		$GLOBALS['__ffl_test_orders']  = array( 16256 => new PayrocDeclineFakeOrder() );
		Payroc_Gateway::$next          = null;
	}

	public function test_registers_after_payroc_and_swaps_class_name(): void {
		ffl_test_reset_hooks();
		( new PayrocDeclineNotice() )->register();
		$hook = ffl_test_hook( 'woocommerce_payment_gateways', 'swap_gateway' );
		$this->assertNotNull( $hook );
		$this->assertGreaterThan( 10, $hook['priority'] );

		$out = ( new PayrocDeclineNotice() )->swap_gateway( array( 'WC_Gateway_BACS', 'Payroc_Gateway' ) );
		$this->assertSame( array( 'WC_Gateway_BACS', PayrocDeclineGateway::class ), $out );
		$this->assertSame( array( 'WC_Gateway_BACS' ), ( new PayrocDeclineNotice() )->swap_gateway( array( 'WC_Gateway_BACS' ) ) );
	}

	public function test_decline_tells_shopper_to_check_card_and_call_bank(): void {
		$msg = PayrocDeclineNotice::rewrite( 'PAYMENT DECLINED! Please try again with another card. Bank response: Do Not Honor' );
		$this->assertStringContainsString( 'declined by your bank (bank response: Do Not Honor)', $msg );
		$this->assertStringContainsString( 'expiration date and security code (CVV)', $msg );
		$this->assertStringContainsString( 'call the phone number on the back of your card', $msg );
		$this->assertStringContainsString( 'not been charged', $msg );
	}

	public function test_gateway_error_is_rewritten_and_other_notices_pass_through(): void {
		$msg = PayrocDeclineNotice::rewrite( 'AN ERROR OCCURED! Your transaction was not processed. Error details: INVALID CARDEXPIRY' );
		$this->assertStringStartsWith( 'We could not process your card. You have not been charged.', $msg );
		$this->assertStringNotContainsString( 'INVALID CARDEXPIRY', $msg );
		$this->assertStringContainsString( 'call the phone number on the back of your card', $msg );

		$other = 'Payment plugin misconfigured: terminal for current currency not available.';
		$this->assertSame( $other, PayrocDeclineNotice::rewrite( $other ) );
	}

	public function test_null_result_becomes_failure_with_rewritten_notice_and_order_note(): void {
		wc_add_notice( 'PAYMENT DECLINED! Please try again with another card. Bank response: Do Not Honor', 'error' );

		$result = ( new PayrocDeclineGateway() )->process_payment( 16256 );

		$this->assertSame( array( 'result' => 'failure' ), $result );
		$notices = wc_get_notices( 'error' );
		$this->assertCount( 1, $notices );
		$this->assertStringStartsWith( 'Your card was declined by your bank', $notices[0]['notice'] );
		$this->assertStringContainsString( 'Do Not Honor', $GLOBALS['__ffl_test_orders'][16256]->notes[0] );
	}

	public function test_null_result_without_notice_still_tells_shopper(): void {
		$this->assertSame( array( 'result' => 'failure' ), ( new PayrocDeclineGateway() )->process_payment( 16256 ) );
		$this->assertStringStartsWith( 'We could not process your card.', wc_get_notices( 'error' )[0]['notice'] );
	}

	public function test_array_result_passes_through_untouched(): void {
		Payroc_Gateway::$next = array( 'result' => 'success', 'redirect' => 'https://example.test/thanks' );
		wc_add_notice( 'keep me', 'error' );
		$this->assertSame( Payroc_Gateway::$next, ( new PayrocDeclineGateway() )->process_payment( 16256 ) );
		$this->assertSame( 'keep me', wc_get_notices( 'error' )[0]['notice'] );
	}

	public function test_gateway_error_digits_are_masked_before_note(): void {
		wc_add_notice( "AN ERROR OCCURED! Your transaction was not processed. Error details: cvc-pattern-valid: Value '4111111111111111' is not facet-valid; Value '123' for CVV", 'error' );
		( new PayrocDeclineGateway() )->process_payment( 16256 );
		$note = $GLOBALS['__ffl_test_orders'][16256]->notes[0];
		$this->assertStringNotContainsString( '4111111111111111', $note );
		$this->assertStringNotContainsString( '123', $note );
		$this->assertStringContainsString( 'cvc-pattern-valid', $note );
	}

	public function test_invalid_hash_note_warns_card_may_be_charged(): void {
		wc_add_notice( 'PAYMENT FAILED: INVALID RESPONSE HASH. Please contact a@b.c.Please quote Payroc Terminal ID: 4001, and Unique Reference: ABC1234567 when mailing or calling.', 'error' );
		( new PayrocDeclineGateway() )->process_payment( 16256 );
		$note = $GLOBALS['__ffl_test_orders'][16256]->notes[0];
		$this->assertStringContainsString( 'MAY have been charged', $note );
		$this->assertStringContainsString( 'ABC1234567', $note ); // Staff need the reference.
	}

	public function test_non_error_notices_survive(): void {
		wc_add_notice( 'Coupon applied.', 'success' );
		wc_add_notice( 'PAYMENT DECLINED! Please try again with another card. Bank response: Do Not Honor', 'error' );
		( new PayrocDeclineGateway() )->process_payment( 16256 );
		$this->assertSame( 'Coupon applied.', wc_get_notices( 'success' )[0]['notice'] );
		$this->assertCount( 1, wc_get_notices( 'error' ) );
	}

	/**
	 * Pay for the order the way the block checkout does: every callback on the
	 * payment hook in priority order, with WooCommerce's gateway bridge at 999,
	 * which throws the gateway's error notice and so ends the hook there.
	 */
	private function pay_at_the_block_checkout( PayrocDeclineCheckoutOrder $order, string $notice ): string {
		$GLOBALS['__ffl_test_orders'][ $order->id ] = $order;
		$hook = 'woocommerce_rest_checkout_process_payment_with_context';
		ffl_test_reset_hooks();
		( new FailedCheckout() )->register();
		add_action(
			$hook,
			static function ( $context ) use ( $notice ): void {
				wc_clear_notices();
				wc_add_notice( $notice, 'error' );
				( new PayrocDeclineGateway() )->process_payment( $context->order->get_id() );
				throw new RuntimeException( wc_get_notices( 'error' )[0]['notice'] );
			},
			999
		);
		$callbacks = $GLOBALS['__ffl_test_hooks'][ $hook ];
		usort( $callbacks, static fn( $a, $b ) => $a['priority'] <=> $b['priority'] );
		$context = (object) array( 'order' => $order );
		$result  = (object) array( 'status' => '' );
		try {
			foreach ( $callbacks as $row ) {
				$row['callback']( ...array_slice( array( $context, &$result ), 0, $row['accepted_args'] ) );
			}
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		$this->fail( 'WooCommerce throws the notice.' );
	}

	private function checkout_order(): PayrocDeclineCheckoutOrder {
		$order         = new PayrocDeclineCheckoutOrder();
		$order->id     = 501;
		$order->status = 'pending';
		return $order;
	}

	/** Failed is what mails the customer and the store, and what the next try can reuse. */
	public function test_a_declined_card_at_the_block_checkout_fails_the_order(): void {
		foreach ( array( 'PAYMENT DECLINED! Please try again with another card. Bank response: Do Not Honor', 'AN ERROR OCCURED! Your transaction was not processed. Error details: INVALID CARDEXPIRY' ) as $notice ) {
			$order = $this->checkout_order();
			$order->update_meta_data( 'ffl_core_uploaded_documents', array( 'license.pdf' ) );

			$this->assertStringContainsString( 'You have not been charged', $this->pay_at_the_block_checkout( $order, $notice ) );

			$this->assertSame( array( 'failed' ), $order->updates, 'not cancelled: the retry keeps the number and the uploads' );
			$this->assertTrue( FailedCheckout::is_declined( $order ) );
			$this->assertSame( array( 'license.pdf' ), $order->get_meta( 'ffl_core_uploaded_documents' ) );
		}
	}

	public function test_the_next_try_on_a_declined_order_starts_clean(): void {
		$order = $this->checkout_order();
		$this->pay_at_the_block_checkout( $order, 'PAYMENT DECLINED! Bank response: Do Not Honor' );
		$order->update_status( 'pending' ); // WooCommerce, on the next Place Order.
		$this->assertFalse( FailedCheckout::is_declined( $order ) );
		$this->pay_at_the_block_checkout( $order, 'PAYMENT DECLINED! Bank response: Do Not Honor' );
		$this->assertTrue( FailedCheckout::is_declined( $order ) );
	}

	/** The card may have been charged, or nothing says why it failed: a person has to look. */
	public function test_an_unclear_payment_leaves_the_order_pending(): void {
		foreach ( array( 'PAYMENT FAILED: INVALID RESPONSE HASH. Please contact a@b.c', 'Payment plugin misconfigured: terminal for current currency not available.' ) as $notice ) {
			$order = $this->checkout_order();
			$this->pay_at_the_block_checkout( $order, $notice );
			$this->assertSame( array(), $order->updates, $notice );
			$this->assertFalse( FailedCheckout::is_declined( $order ) );
		}
	}

	/** Classic checkout and the pay-for-order page run the same gateway outside that hook. */
	public function test_a_decline_outside_the_block_checkout_leaves_the_order_alone(): void {
		$paid_later = $this->checkout_order();
		$this->pay_at_the_block_checkout( $paid_later, 'PAYMENT DECLINED! Bank response: Do Not Honor' );

		$order     = $this->checkout_order();
		$order->id = 502;
		$GLOBALS['__ffl_test_orders'][502] = $order;
		wc_clear_notices();
		wc_add_notice( 'PAYMENT DECLINED! Bank response: Do Not Honor', 'error' );
		( new PayrocDeclineGateway() )->process_payment( 502 );
		$this->assertSame( array(), $order->updates );
	}
}
