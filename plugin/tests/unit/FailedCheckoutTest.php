<?php
/**
 * A failed Store API checkout payment: marked failed, then cancelled at once so
 * its stock hold is released; only those declines get the advice email, once
 * per address a day and under a store-wide hourly cap; the store's own failed
 * email for them has the same cap, and a held email leaves an order note.
 */
declare( strict_types=1 );

use FflCore\FailedCheckout;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-store-identity.php';
require_once __DIR__ . '/../../opengunstore/includes/class-failed-checkout.php';

if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 3600 );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

final class FailedCheckoutOrder extends \WC_Order {
	public string $created_via = 'store-api';
	public $date_paid          = null;
	public string $txn         = '';
	/** @var array<int,string> */
	public array $updates = array();

	public function get_created_via(): string { return $this->created_via; }
	public function get_date_paid() { return $this->date_paid; }
	public function get_transaction_id(): string { return $this->txn; }
	public function has_status( $s ): bool { return in_array( $this->status, (array) $s, true ); }
	public function update_status( $to, $note = '' ): void { $this->updates[] = (string) $to; $this->status = $to; }
}

/** Shaped like WooCommerce's: protected props, read through __get only. */
final class FailedCheckoutContext {
	public function __construct( protected $order ) {}
	public function __get( $n ) { return 'order' === $n ? $this->order : null; }
}
final class FailedCheckoutResult {
	public function __construct( protected string $status ) {}
	public function __get( $n ) { return 'status' === $n ? $this->status : null; }
}

final class FailedCheckoutTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_transients'] = array();
	}

	private function order( string $status = 'pending' ): FailedCheckoutOrder {
		$o                = new FailedCheckoutOrder();
		$o->status        = $status;
		$o->billing_email = 'Buyer@Example.com';
		return $o;
	}

	private function decline( FailedCheckoutOrder $o, string $status = 'failure' ): void {
		$result = new FailedCheckoutResult( $status );
		( new FailedCheckout() )->on_store_api_payment( new FailedCheckoutContext( $o ), $result );
	}

	private function declined_order( string $email = 'Buyer@Example.com' ): FailedCheckoutOrder {
		$o                = $this->order();
		$o->billing_email = $email;
		$this->decline( $o );
		return $o;
	}

	public function test_store_api_decline_fails_then_cancels_and_marks_the_order(): void {
		foreach ( array( 'failure', 'error' ) as $status ) {
			$o = $this->order();
			$this->decline( $o, $status );
			$this->assertSame( array( 'failed', 'cancelled' ), $o->updates );
			$this->assertTrue( FailedCheckout::is_declined( $o ) );
		}
	}

	public function test_success_non_pending_and_paid_orders_are_left_alone(): void {
		$ok = $this->order();
		$this->decline( $ok, 'success' );
		$held = $this->order( 'on-hold' );
		$this->decline( $held );
		$paid      = $this->order();
		$paid->txn = 'UNIQ123';
		$this->decline( $paid );
		$admin              = $this->order();
		$admin->created_via = 'admin';
		$this->decline( $admin );
		foreach ( array( $ok, $held, $paid, $admin ) as $o ) {
			$this->assertSame( array(), $o->updates );
			$this->assertFalse( FailedCheckout::is_declined( $o ) );
		}
	}

	public function test_email_once_per_address_per_day(): void {
		$fc = new FailedCheckout();
		$o  = $this->declined_order();
		$this->assertTrue( $fc->email_enabled( true, $o ) );
		$fc->email_sent( true, FailedCheckout::EMAIL_ID, (object) array( 'object' => $o ) );
		$this->assertFalse( $fc->email_enabled( true, $this->declined_order( ' buyer@example.COM ' ) ) );
		$this->assertFalse( $fc->email_enabled( false, $this->declined_order( 'other@example.com' ) ) );
	}

	public function test_store_wide_hourly_cap(): void {
		$fc = new FailedCheckout();
		for ( $i = 0; $i < FailedCheckout::HOURLY_CAP; $i++ ) {
			$o = $this->declined_order( "bot{$i}@example.com" );
			$this->assertTrue( $fc->email_enabled( true, $o ), "send {$i}" );
			$fc->email_sent( true, FailedCheckout::EMAIL_ID, (object) array( 'object' => $o ) );
		}
		$this->assertFalse( $fc->email_enabled( true, $this->declined_order( 'next@example.com' ) ) );
	}

	public function test_held_email_leaves_a_note(): void {
		$fc = new FailedCheckout();
		$o  = $this->declined_order();
		$fc->email_sent( true, FailedCheckout::EMAIL_ID, (object) array( 'object' => $o ) );
		$again = $this->declined_order();
		$this->assertFalse( $fc->email_enabled( true, $again ) );
		$this->assertCount( 1, $again->notes );
		$this->assertStringContainsString( 'already got one today', $again->notes[0] );
	}

	public function test_store_failed_order_email_has_its_own_hourly_cap(): void {
		$fc = new FailedCheckout();
		for ( $i = 0; $i < FailedCheckout::HOURLY_CAP; $i++ ) {
			$o = $this->declined_order( "bot{$i}@example.com" );
			$this->assertTrue( $fc->admin_email_enabled( true, $o ), "send {$i}" );
			$fc->email_sent( true, FailedCheckout::ADMIN_EMAIL_ID, (object) array( 'object' => $o ) );
		}
		$next = $this->declined_order( 'next@example.com' );
		$this->assertFalse( $fc->admin_email_enabled( true, $next ) );
		$this->assertStringContainsString( 'hourly limit', $next->notes[0] );
		$this->assertTrue( $fc->email_enabled( true, $next ), 'the customer email keeps its own count' );
		$this->assertTrue( $fc->admin_email_enabled( true, $this->order( 'failed' ) ), 'other failed orders always reach the store' );
		$this->assertFalse( $fc->admin_email_enabled( false, $next ) );
	}

	public function test_reopening_a_declined_order_drops_the_flag(): void {
		$fc = new FailedCheckout();
		$o  = $this->declined_order();
		$fc->on_status_changed( 1, 'failed', 'cancelled', $o );
		$this->assertTrue( FailedCheckout::is_declined( $o ) );
		$fc->on_status_changed( 1, 'cancelled', 'pending', $o );
		$this->assertFalse( FailedCheckout::is_declined( $o ) );
		$this->assertSame( 'See you soon.', $fc->email_content( 'See you soon.', $o ) );
	}

	public function test_failed_send_does_not_throttle(): void {
		$fc = new FailedCheckout();
		$o  = $this->declined_order();
		$fc->email_sent( false, FailedCheckout::EMAIL_ID, (object) array( 'object' => $o ) );
		$this->assertTrue( $fc->email_enabled( true, $o ) );
	}

	public function test_other_failed_orders_keep_the_stock_email(): void {
		$fc        = new FailedCheckout();
		$admin_set = $this->order( 'failed' );
		$this->assertSame( 'See you soon.', $fc->email_content( 'See you soon.', $admin_set ) );
		$this->assertTrue( $fc->email_enabled( true, $admin_set ) );
		$fc->email_sent( true, FailedCheckout::EMAIL_ID, (object) array( 'object' => $admin_set ) );
		$this->assertTrue( $fc->email_enabled( true, $this->declined_order() ), 'a non-decline send does not throttle' );
	}

	public function test_advice_names_phone_and_keeps_store_text(): void {
		$this->assertStringContainsString( 'Call us at (555) 010-0000', FailedCheckout::advice( '(555) 010-0000' ) );
		$this->assertStringContainsString( 'Questions? Reply to this email.', FailedCheckout::advice( '' ) );
		$out = ( new FailedCheckout() )->email_content( 'See you soon.', $this->declined_order() );
		$this->assertStringStartsWith( 'Common reasons a card is declined:', $out );
		$this->assertStringEndsWith( "\n\nSee you soon.", $out );
	}
}
