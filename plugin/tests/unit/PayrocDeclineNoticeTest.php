<?php
/**
 * Payroc returns null on a declined card, which crashes the Blocks checkout;
 * the gateway subclass turns that into a failure with a readable notice.
 */
declare( strict_types=1 );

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
}
