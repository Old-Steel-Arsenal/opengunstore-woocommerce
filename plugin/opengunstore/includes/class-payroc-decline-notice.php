<?php
/**
 * Payroc card declines: show the shopper a readable message instead of a crash.
 *
 * Payroc Gateway for WooCommerce (2.8.0) answers a declined or errored card
 * on its XML path by queuing a notice and returning null from
 * process_payment(). The Blocks checkout then hits
 * `array_merge( $payment_details, null )` in StoreApi/Legacy.php and dies with
 * a TypeError, so the shopper sees "WordPress Error" and never learns the card
 * was declined (10-26: #16256 expired card + bad CVV, two lost attempts).
 *
 * Fix without editing the vendor plugin: swap the registered gateway class for
 * a thin subclass (PayrocDeclineGateway) whose process_payment() turns a null
 * result into `['result' => 'failure']`, rewriting Payroc's terse notice into
 * one that tells the shopper to check the card details and call their bank.
 * WooCommerce then shows that notice through its normal failure path. Same
 * gateway id, so settings, saved cards and the Blocks integration are untouched.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class PayrocDeclineNotice {

	public const VENDOR_CLASS = 'Payroc_Gateway';
	public const LOG_SOURCE   = 'ffl-core-payroc';

	public function register(): void {
		// Payroc adds its class name at the default priority.
		add_filter( 'woocommerce_payment_gateways', array( $this, 'swap_gateway' ), 20 );
	}

	/**
	 * @param mixed $methods Gateway class names / instances.
	 * @return mixed
	 */
	public function swap_gateway( $methods ) {
		if ( ! is_array( $methods ) || ! class_exists( self::VENDOR_CLASS ) ) {
			return $methods;
		}
		$i = array_search( self::VENDOR_CLASS, $methods, true );
		if ( false === $i ) {
			return $methods;
		}
		require_once __DIR__ . '/class-payroc-decline-gateway.php';
		$methods[ $i ] = PayrocDeclineGateway::class;
		return $methods;
	}

	/**
	 * Shopper-facing text for one of Payroc's error notices. Decline and
	 * gateway-error notices are rewritten; anything else (misconfiguration,
	 * invalid response hash, expired session) is returned unchanged.
	 */
	public static function rewrite( string $notice ): string {
		$text = trim( wp_strip_all_tags( $notice ) );

		if ( preg_match( '/^PAYMENT DECLINED!.*?Bank response:\s*(.*)$/s', $text, $m ) ) {
			$reason = trim( $m[1] );
			return 'Your card was declined by your bank'
				. ( '' !== $reason ? ' (bank response: ' . $reason . ')' : '' )
				. '. You have not been charged. Please check that the card number, expiration date and security code (CVV) are correct.'
				. ' If they are, please call the phone number on the back of your card: your bank can tell you why the payment was declined and approve it.'
				. ' Then try again, or use a different card.';
		}

		// Gateway error details are raw validation text (e.g. "cvc-minLength-valid: …"),
		// so they go to the order note and log only, not to the shopper.
		if ( str_starts_with( $text, 'AN ERROR OCCURED!' ) ) {
			return 'We could not process your card. You have not been charged. Please check that the card number, expiration date and security code (CVV) are correct and try again.'
				. ' If it still fails, please call the phone number on the back of your card to make sure your bank allows this payment, or use a different card.';
		}

		return $text;
	}

	/**
	 * Plain text of a Payroc notice that is safe to store. Gateway-error details
	 * are XML validation text that can echo the rejected card number or CVV, so
	 * their digit runs are masked; decline and hash notices carry only the bank
	 * response, terminal id and Payroc reference, which staff need.
	 */
	public static function redact( string $notice ): string {
		$text = trim( wp_strip_all_tags( $notice ) );
		return str_starts_with( $text, 'AN ERROR OCCURED!' ) ? preg_replace( '/\d{3,}/', '[n]', $text ) : $text;
	}

	/**
	 * Whether Payroc says outright that no charge was made. Anything else, above
	 * all a response it could not verify, is for a person to check.
	 *
	 * @param array<int,string> $messages Raw error notices.
	 */
	private static function not_charged( array $messages ): bool {
		$declined = false;
		foreach ( $messages as $raw ) {
			$text = trim( wp_strip_all_tags( $raw ) );
			if ( str_contains( $text, 'INVALID RESPONSE HASH' ) ) {
				return false;
			}
			$declined = $declined || str_starts_with( $text, 'PAYMENT DECLINED!' ) || str_starts_with( $text, 'AN ERROR OCCURED!' );
		}
		return $declined;
	}

	/**
	 * Called when Payroc returned null: rewrite the queued error notices, note
	 * the order for staff, log it. Card data is masked before it is stored.
	 *
	 * @param mixed $order WC_Order or false.
	 */
	public static function handle_null_result( $order ): array {
		$messages = array();
		foreach ( (array) wc_get_notices( 'error' ) as $notice ) {
			$raw = is_array( $notice ) ? (string) ( $notice['notice'] ?? '' ) : (string) $notice;
			if ( '' !== trim( $raw ) ) {
				$messages[] = $raw;
			}
		}
		$not_charged = self::not_charged( $messages );
		if ( ! $messages ) {
			// Should not happen, but the shopper still needs to hear something.
			$messages[] = 'AN ERROR OCCURED! Your transaction was not processed. Error details: ';
		}

		// Replace only the error notices; keep any other notice types queued this request.
		$kept = array();
		foreach ( (array) wc_get_notices() as $type => $notices ) {
			if ( 'error' !== $type ) {
				$kept[ $type ] = (array) $notices;
			}
		}
		wc_clear_notices();
		foreach ( $kept as $type => $notices ) {
			foreach ( $notices as $notice ) {
				wc_add_notice( is_array( $notice ) ? ( $notice['notice'] ?? '' ) : (string) $notice, $type, is_array( $notice ) ? ( $notice['data'] ?? array() ) : array() );
			}
		}
		foreach ( $messages as $raw ) {
			wc_add_notice( self::rewrite( $raw ), 'error' );
		}

		$summary = implode( ' | ', array_map( array( self::class, 'redact' ), $messages ) );
		// A bad response hash means Payroc may have approved the charge.
		$label = str_contains( $summary, 'INVALID RESPONSE HASH' )
			? 'Payroc response could not be verified; the card MAY have been charged, check Payroc before charging again: '
			: 'Payroc card payment not approved: ';
		if ( is_object( $order ) && method_exists( $order, 'add_order_note' ) ) {
			$order->add_order_note( $label . $summary );
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			$id = is_object( $order ) && method_exists( $order, 'get_id' ) ? $order->get_id() : 0;
			wc_get_logger()->log( 'warning', 'Order ' . $id . ': ' . $summary, array( 'source' => self::LOG_SOURCE ) );
		}
		if ( $not_charged && is_object( $order ) && method_exists( $order, 'get_id' ) ) {
			FailedCheckout::decline( $order->get_id() );
		}

		return array( 'result' => 'failure' );
	}
}
