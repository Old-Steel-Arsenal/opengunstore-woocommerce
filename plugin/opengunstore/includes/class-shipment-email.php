<?php
/**
 * One email per shipment.
 *
 * A single ShipStation ship-notify callback used to send two emails: a
 * customer-note email carrying the tracking number, then the completed-order
 * email carrying none. This class suppresses the first and renders the
 * tracking into the second.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class ShipmentEmail {

	/** The email this card is rendered into. */
	public const EMAIL_ID = 'customer_completed_order';

	/** ShipStation's own running total of items it has shipped for an order. */
	private const META_SHIPPED_COUNT = '_shipstation_shipped_item_count';

	public function register(): void {
		add_filter( 'woocommerce_shipstation_shipnotify_send_tracking_note', array( self::class, 'suppress_duplicate_note' ), 10, 4 );
		add_action( 'woocommerce_email_before_order_table', array( self::class, 'render' ), 10, 4 );
	}

	/**
	 * Drop the tracking note email only when this shipment also completes the
	 * order — because only then does the completed-order email fire and carry
	 * the tracking instead.
	 *
	 * On a partial shipment the note email is the customer's only notification,
	 * so it is left alone. If the ShipStation integration is missing or has
	 * renamed its helper, the incoming value passes through: the failure
	 * direction is a duplicate email, never silence.
	 *
	 * @param bool   $is_customer_note Whether the note emails the customer.
	 * @param string $note             Note text (unused).
	 * @param mixed  $order            WC_Order, per the integration's filter.
	 * @param array  $tracking_data    Tracking payload (unused).
	 */
	public static function suppress_duplicate_note( $is_customer_note, $note = '', $order = null, $tracking_data = array() ) {
		if ( ! $order instanceof \WC_Order ) {
			return $is_customer_note;
		}

		$util = '\WooCommerce\Shipping\ShipStation\Order_Util';
		if ( ! class_exists( $util ) ) {
			return $is_customer_note;
		}

		// The distributors' lines never reach ShipStation: the store's own units
		// are the total once the POS has said who ships what.
		$lanes = class_exists( '\FflCore\Dropship\ShipstationLanes' )
			? \FflCore\Dropship\ShipstationLanes::lanes( $order ) : null;
		$total = null === $lanes
			? (int) $util::order_items_to_ship_count( $order )
			: \FflCore\Dropship\ShipstationLanes::store_units( $order, $lanes );
		if ( $total <= 0 ) {
			return false;
		}

		$shipped = (int) $order->get_meta( self::META_SHIPPED_COUNT );

		return $shipped >= $total ? false : $is_customer_note;
	}

	/**
	 * Render the tracking card above the order table of the completed-order
	 * email. Renders nothing when there is no shipment to report, so orders
	 * completed at the counter keep their unchanged email.
	 *
	 * @param mixed $order         WC_Order.
	 * @param bool  $sent_to_admin Whether this copy goes to staff.
	 * @param bool  $plain_text    Whether the plain-text variant is rendering.
	 * @param mixed $email         WC_Email instance.
	 */
	public static function render( $order, $sent_to_admin = false, $plain_text = false, $email = null ): void {
		if ( $sent_to_admin || ! $order instanceof \WC_Order ) {
			return;
		}
		if ( ! $email instanceof \WC_Email || self::EMAIL_ID !== $email->id ) {
			return;
		}

		$shipments = OrderTracking::shipments_for( $order );
		if ( ! $shipments ) {
			return;
		}

		// Both branches escape at interpolation; nothing below is raw input.
		$body = $plain_text ? self::plain( $order, $shipments ) : self::html( $order, $shipments );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- see above.
	}

	/** The /order-tracking/ page, or a sensible guess if it has been renamed. */
	private static function tracking_url(): string {
		$page = function_exists( 'get_page_by_path' ) ? get_page_by_path( OrderTracking::PAGE_SLUG ) : null;
		if ( $page && function_exists( 'get_permalink' ) ) {
			$url = get_permalink( $page );
			if ( $url ) {
				return (string) $url;
			}
		}
		return home_url( '/' . OrderTracking::PAGE_SLUG . '/' );
	}

	/**
	 * Single-column, label-over-value — the shape `.trk-kv` uses on the
	 * /order-tracking/ page. Stacking removes the need for `white-space:
	 * nowrap` on a 27-character label, which is what pinned the old two-column
	 * card to a ~411px floor and overflowed a 360px viewport. Narrow-safe by
	 * structure, which is the only way to be responsive when media queries
	 * cannot be inlined.
	 *
	 * @param array<int, array{number:string, carrier:string, ts:int}> $shipments
	 */
	private static function html( \WC_Order $order, array $shipments ): string {
		$to    = OrderTracking::ship_to( $order );
		$total = count( $shipments );
		$multi = $total > 1;

		$head = '<td class="osa-ship__head"' . ( $multi ? '' : ' colspan="2"' ) . '>'
			. esc_html__( 'Shipping & Tracking', 'opengunstore' ) . '</td>';
		if ( $multi ) {
			/* translators: %d: number of packages. */
			$head .= '<td class="osa-ship__count">' . esc_html( sprintf( __( '%d packages', 'opengunstore' ), $total ) ) . '</td>';
		}
		$rows = '<tr>' . $head . '</tr>';

		if ( $to['name'] ) {
			$dest = '<span class="osa-ship__k">' . esc_html( $to['label'] ) . '</span>'
				. '<span class="osa-ship__v">' . esc_html( $to['name'] ) . '</span>';
			if ( $to['city'] ) {
				$dest .= '<span class="osa-ship__sub">' . esc_html( $to['city'] ) . '</span>';
			}
			$rows .= '<tr><td class="osa-ship__block" colspan="2">' . $dest . '</td></tr>';
		}

		$last = array_key_last( $shipments );

		foreach ( $shipments as $i => $ship ) {
			$number  = (string) $ship['number'];
			$carrier = OrderTracking::carrier_label( (string) $ship['carrier'] );
			$url     = OrderTracking::carrier_url( (string) $ship['carrier'], $number );

			$block = '<span class="osa-ship__k">' . esc_html( self::meta_line( $i + 1, $total, $carrier, (int) ( $ship['ts'] ?? 0 ) ) ) . '</span>'
				. '<span class="osa-ship__num">' . esc_html( $number ) . '</span>';

			// No deep link for this carrier means no CTA at all — an empty
			// button or a dead link is worse than none.
			if ( $url ) {
				/* translators: %s: carrier name. */
				$cta    = sprintf( __( 'Track with %s', 'opengunstore' ), $carrier );
				$block .= '<table class="osa-ship__cta" cellpadding="0" cellspacing="0" border="0" role="presentation"><tr>'
					. '<td class="osa-ship__cta-cell"><a class="osa-ship__cta-a" href="' . esc_url( $url ) . '">'
					. esc_html( $cta ) . ' ↗</a></td></tr></table>';
			}

			// The last block drops its hairline: the foot below carries an ink
			// rule, and the two would otherwise stack into a doubled 2px line.
			$cls   = 'osa-ship__block' . ( $i === $last ? ' osa-ship__block--last' : '' );
			$rows .= '<tr><td class="' . esc_attr( $cls ) . '" colspan="2">' . $block . '</td></tr>';
		}

		$rows .= '<tr><td class="osa-ship__foot" colspan="2">'
			. '<a class="osa-ship__link" href="' . esc_url( self::tracking_url() ) . '">'
			. esc_html__( 'View full order status', 'opengunstore' ) . ' →</a></td></tr>';

		return '<table class="osa-ship" cellpadding="0" cellspacing="0" border="0" width="100%" role="presentation">'
			. $rows
			. '</table>';
	}

	/**
	 * One meta line per package, degrading cleanly as fields go missing:
	 * "Package 1 of 2 · UPS · Shipped Jul 25, 2026" → "UPS · Shipped …" →
	 * "UPS" → "Tracking number · Shipped …" → "Tracking number".
	 *
	 * Replaces three separate rows that each repeated "— Package N".
	 */
	private static function meta_line( int $n, int $total, string $carrier, int $ts ): string {
		$parts = array();
		if ( $total > 1 ) {
			/* translators: 1: package number, 2: total packages. */
			$parts[] = sprintf( __( 'Package %1$d of %2$d', 'opengunstore' ), $n, $total );
		}
		$parts[] = $carrier ?: __( 'Tracking number', 'opengunstore' );
		if ( $ts ) {
			/* translators: %s: ship date. */
			$parts[] = sprintf( __( 'Shipped %s', 'opengunstore' ), date_i18n( 'M j, Y', $ts ) );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * @param array<int, array{number:string, carrier:string, ts:int}> $shipments
	 */
	private static function plain( \WC_Order $order, array $shipments ): string {
		$to    = OrderTracking::ship_to( $order );
		$multi = count( $shipments ) > 1;
		$out   = "\n" . __( 'SHIPPING & TRACKING', 'opengunstore' ) . "\n";

		if ( $to['name'] ) {
			$out .= $to['label'] . ': ' . trim( $to['name'] . ' ' . $to['city'] ) . "\n";
		}

		foreach ( $shipments as $i => $ship ) {
			$number  = (string) $ship['number'];
			$carrier = OrderTracking::carrier_label( (string) $ship['carrier'] );
			$url     = OrderTracking::carrier_url( (string) $ship['carrier'], $number );
			/* translators: %d: package number. */
			$label   = $multi ? sprintf( __( 'Tracking Number — Package %d', 'opengunstore' ), $i + 1 ) : __( 'Tracking Number', 'opengunstore' );

			$out .= $label . ': ' . $number . ( $carrier ? ' (' . $carrier . ')' : '' ) . "\n";
			if ( ! empty( $ship['ts'] ) ) {
				$out .= __( 'Shipped', 'opengunstore' ) . ': ' . date_i18n( 'M j, Y', (int) $ship['ts'] ) . "\n";
			}
			if ( $url ) {
				$out .= $url . "\n";
			}
		}

		return $out . __( 'Full order status', 'opengunstore' ) . ': ' . self::tracking_url() . "\n\n";
	}
}
