<?php
/**
 * A checkout whose payment fails does not stay pending: while it does, the
 * stock, the POS's copy of the order and the customer all wait for a payment
 * that is not coming. A Store API checkout ends one of two ways:
 *
 *  - The gateway declines with an error notice (Payroc's direct XML integration).
 *    WooCommerce turns the notice into an exception and frees the held stock
 *    itself; decline() marks the order failed. The shopper's next Place Order
 *    reuses a failed order, with its number and the files they uploaded.
 *  - The gateway returns a failure and no notice. Nothing frees the hold, so
 *    on_store_api_payment() marks the order failed and then cancels it, which
 *    releases the reservation, puts reduced stock back and frees coupons. The
 *    next Place Order starts a new order.
 *
 * Orders a gateway marks failed on its own (Payroc's 3DS / HPP redirects) are
 * left alone: Payroc can still report success for them later, and only accepts
 * that while the order is pending or failed.
 *
 * The failed step also sends WooCommerce's own "order unsuccessful" email to
 * the customer; for these declines only, the reasons a card is declined and
 * what to do are added to it. One per address a day and a store-wide cap an
 * hour, so card-testing runs don't mail inbox after inbox. The store's own
 * "Failed order" email for these declines is held to the same hourly cap.
 * An email held back leaves a note on the order.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class FailedCheckout {

	public const EMAIL_ID = 'customer_failed_order';

	/** WooCommerce's email to the store about a failed order. */
	public const ADMIN_EMAIL_ID = 'failed_order';

	/** Order meta: this order is a checkout decline that FailedCheckout ended. */
	public const DECLINED_META = '_ffl_core_checkout_declined';

	/** Transient prefix: one failure email per billing address per day. */
	private const THROTTLE = 'ffl_core_failmail_';

	/** Store-wide: at most this many decline emails of each kind an hour. */
	public const HOURLY_CAP    = 20;
	private const HOURLY_COUNT = 'ffl_core_failmail_hour_';

	/** The order whose block-checkout payment is running in this request. */
	private static ?\WC_Order $paying = null;

	// lazy: Blocks checkout only (the store's checkout), classic checkout's declines still wait for the hold timer; to cover it, do the same from a woocommerce_checkout_order_processed hook when process_payment returns no success.
	public function register(): void {
		add_action( 'woocommerce_rest_checkout_process_payment_with_context', array( self::class, 'note_order' ), 1 );
		// After WooCommerce's legacy gateway bridge (999) has filled the result; never
		// reached when the bridge throws a gateway's error notice, see decline().
		add_action( 'woocommerce_rest_checkout_process_payment_with_context', array( $this, 'on_store_api_payment' ), 1000, 2 );
		add_filter( 'woocommerce_email_enabled_' . self::EMAIL_ID, array( $this, 'email_enabled' ), 10, 2 );
		add_filter( 'woocommerce_email_enabled_' . self::ADMIN_EMAIL_ID, array( $this, 'admin_email_enabled' ), 10, 2 );
		add_action( 'woocommerce_order_status_changed', array( $this, 'on_status_changed' ), 10, 4 );
		add_filter( 'woocommerce_email_additional_content_' . self::EMAIL_ID, array( $this, 'email_content' ), 10, 2 );
		add_action( 'woocommerce_email_sent', array( $this, 'email_sent' ), 10, 3 );
	}

	/** @param mixed $context PaymentContext (->order). */
	public static function note_order( $context ): void {
		$order        = is_object( $context ) ? ( $context->order ?? null ) : null;
		self::$paying = $order instanceof \WC_Order ? $order : null;
	}

	/**
	 * A gateway declined this order and the card was not charged. Only while the
	 * block checkout is paying for it: classic checkout and the pay-for-order page
	 * keep the order as it is.
	 */
	public static function decline( int $order_id ): void {
		$order = self::$paying;
		if ( ! $order || $order_id !== $order->get_id() || ! $order->has_status( 'pending' ) || ! self::should_cancel( $order ) ) {
			return;
		}
		self::mark_failed( $order );
	}

	private static function mark_failed( \WC_Order $order ): void {
		// Marked before the failed email goes out, so the email knows it is one of these.
		$order->update_meta_data( self::DECLINED_META, '1' );
		$order->update_status( 'failed', 'Payment failed at checkout.' );
	}

	/**
	 * @param mixed $context PaymentContext (->order).
	 * @param mixed $result  PaymentResult (->status).
	 */
	public function on_store_api_payment( $context, &$result ): void {
		$order = is_object( $context ) ? ( $context->order ?? null ) : null;
		if ( ! $order instanceof \WC_Order || ! is_object( $result ) ) {
			return;
		}
		// lazy: orders a gateway marks failed itself (Payroc 3DS / HPP) keep their stock held until the hold timer; to cover them, cancel from a scheduled check once the gateway's late-success window has passed.
		if ( ! in_array( (string) ( $result->status ?? '' ), array( 'failure', 'error' ), true ) ) {
			return;
		}
		if ( ! $order->has_status( 'pending' ) || ! self::should_cancel( $order ) ) {
			return;
		}
		self::mark_failed( $order );
		$order->update_status( 'cancelled', 'Checkout payment failed: cancelled at once to release held stock.' );
	}

	/**
	 * A declined order that is tried again, or that staff reopen, is no longer one
	 * ended here, so a later failure does not tell the customer the items went back.
	 *
	 * @param mixed $id    Order ID.
	 * @param mixed $from  Old status.
	 * @param mixed $to    New status.
	 * @param mixed $order The order.
	 */
	public function on_status_changed( $id, $from, $to, $order = null ): void {
		if ( ! in_array( $from, array( 'failed', 'cancelled' ), true ) || 'cancelled' === $to || ! self::is_declined( $order ) ) {
			return;
		}
		$order->delete_meta_data( self::DECLINED_META );
		$order->save();
	}

	/** Whether this order is a checkout decline ended here. */
	public static function is_declined( $order ): bool {
		return $order instanceof \WC_Order && '1' === (string) $order->get_meta( self::DECLINED_META );
	}

	/** Pure. Only an unpaid order the shopper placed; admin, POS and paid orders are left alone. */
	public static function should_cancel( \WC_Order $order ): bool {
		if ( ! in_array( $order->get_created_via(), array( 'checkout', 'store-api' ), true ) ) {
			return false;
		}
		if ( $order->get_date_paid() || '' !== (string) $order->get_transaction_id() ) {
			return false;
		}
		return true;
	}

	/**
	 * @param mixed $enabled Whether the email is on.
	 * @param mixed $order   The order being mailed.
	 */
	public function email_enabled( $enabled, $order = null ): bool {
		if ( ! $enabled || ! self::is_declined( $order ) ) {
			return (bool) $enabled;
		}
		if ( self::sent_this_hour( self::EMAIL_ID ) >= self::HOURLY_CAP ) {
			return self::held( $order, 'Decline email to the customer not sent: the hourly limit for these emails was reached.' );
		}
		$key = self::throttle_key( $order->get_billing_email() );
		if ( '' !== $key && false !== get_transient( $key ) ) {
			return self::held( $order, 'Decline email to the customer not sent: this address already got one today.' );
		}
		return true;
	}

	/**
	 * @param mixed $enabled Whether the email is on.
	 * @param mixed $order   The order being mailed.
	 */
	public function admin_email_enabled( $enabled, $order = null ): bool {
		if ( ! $enabled || ! self::is_declined( $order ) ) {
			return (bool) $enabled;
		}
		if ( self::sent_this_hour( self::ADMIN_EMAIL_ID ) >= self::HOURLY_CAP ) {
			return self::held( $order, 'Failed order email to the store not sent: the hourly limit for these emails was reached.' );
		}
		return true;
	}

	/** Notes why an email was held back; always false. */
	private static function held( \WC_Order $order, string $why ): bool {
		$order->add_order_note( $why );
		return false;
	}

	/** Decline emails of this kind sent in the current hour window. */
	private static function sent_this_hour( string $id ): int {
		$w = get_transient( self::HOURLY_COUNT . $id );
		return is_array( $w ) && time() - (int) ( $w['start'] ?? 0 ) < HOUR_IN_SECONDS ? (int) ( $w['n'] ?? 0 ) : 0;
	}

	/**
	 * @param mixed $sent  Whether wp_mail succeeded.
	 * @param mixed $id    Email ID.
	 * @param mixed $email WC_Email.
	 */
	public function email_sent( $sent, $id = '', $email = null ): void {
		if ( ! $sent || ! in_array( $id, array( self::EMAIL_ID, self::ADMIN_EMAIL_ID ), true ) || ! is_object( $email ) || ! self::is_declined( $email->object ?? null ) ) {
			return;
		}
		if ( self::EMAIL_ID === $id ) {
			$key = self::throttle_key( $email->object->get_billing_email() );
			if ( '' !== $key ) {
				set_transient( $key, 1, DAY_IN_SECONDS );
			}
		}
		// lazy: read-then-write counter, two sends in the same instant can both count once; fine as a flood brake, use an atomic option increment if it must be exact.
		$w = get_transient( self::HOURLY_COUNT . $id );
		if ( ! is_array( $w ) || time() - (int) ( $w['start'] ?? 0 ) >= HOUR_IN_SECONDS ) {
			$w = array( 'start' => time(), 'n' => 0 );
		}
		$w['n'] = (int) $w['n'] + 1;
		set_transient( self::HOURLY_COUNT . $id, $w, HOUR_IN_SECONDS );
	}

	/** Pure. '' when there is no address to throttle. */
	public static function throttle_key( string $email ): string {
		$email = strtolower( trim( $email ) );
		return '' === $email ? '' : self::THROTTLE . md5( $email );
	}

	/**
	 * @param mixed $content What the store set for the email's additional content.
	 * @param mixed $order   The order being mailed.
	 */
	public function email_content( $content, $order = null ): string {
		if ( ! self::is_declined( $order ) ) {
			return (string) $content;
		}
		$extra = trim( (string) $content );
		return self::advice( StoreIdentity::phone() ) . ( '' !== $extra ? "\n\n" . $extra : '' );
	}

	/** Pure. Plain text; WooCommerce wraps it in paragraphs. */
	public static function advice( string $phone ): string {
		$contact = '' !== $phone
			? 'Questions? Call us at ' . $phone . ' or reply to this email.'
			: 'Questions? Reply to this email.';

		return implode(
			"\n",
			array(
				'Common reasons a card is declined:',
				'- The billing address or ZIP code does not match what your bank has on file.',
				'- The card number, expiration date or security code (CVV) was mistyped.',
				'- The total is over the card\'s available balance or daily limit.',
				'- Your bank\'s fraud filter stopped it. Some banks hold large online purchases or purchases from firearm retailers until you approve them.',
				'',
				'How to fix it:',
				'- Enter your billing address exactly as it appears on your card statement.',
				'- Call the number on the back of your card, tell them you made this purchase, then place the order again.',
				'- Or use a different card.',
				'',
				'We did not take payment for this order. The items went back into stock, so place your order again soon. ' . $contact,
			)
		);
	}
}
