<?php
/**
 * Shipping-address override: when an FFL is selected, the firearm portion of
 * the order ships to the dealer, so the order's WooCommerce shipping address
 * should reflect the FFL's premise address (not what the customer typed).
 *
 * Two modes, switchable in *OpenGunstore → API & Backend → Store*:
 *
 *   ffl_only (default) — only replace the shipping address when the WHOLE order
 *                        ships to the FFL. Mixed carts (firearms + regular
 *                        goods) keep the customer's address because the regular
 *                        items still ship there.
 *   always             — replace the shipping address whenever an FFL is
 *                        selected, including mixed carts.
 *
 * `plan()` is pure (no WordPress/WooCommerce) so it is unit-tested directly.
 * `apply()` writes the planned fields onto a WC_Order. The recipient name is
 * intentionally left as the customer's; only the company is set to the FFL so
 * the dealer knows which package belongs to whom.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class ShippingOverride {

	public const MODE_FFL_ONLY = 'ffl_only';
	public const MODE_ALWAYS   = 'always';

	public const OPTION_MODE = 'ffl_core_shipping_override_mode';

	/**
	 * The customer's own shipping address, captured the first time we overwrote
	 * it with a dealer premise.
	 *
	 * Why this exists: before it, overwriting was one-way. Removing the FFL from
	 * an order (or switching it to a C&R transfer, which ships to the customer)
	 * left the order carrying a DEALER's address with no FFL attached to explain
	 * it — a direct route to shipping a firearm to the wrong place. The snapshot
	 * is what makes those actions reversible.
	 */
	public const SNAPSHOT_META = '_ffl_core_pre_override_shipping';

	/**
	 * Whether the shipping address currently on the order is the CUSTOMER's own.
	 * `'yes'` / `'no'`; ABSENT means unknown.
	 *
	 * The snapshot alone cannot answer this, because restore_customer_address()
	 * consumes it — so "no snapshot" collapses three very different states into
	 * one: never overridden (address is the customer's), overridden before this
	 * feature existed (address is a dealer's), and restored (the customer's
	 * again). Two callers need to tell those apart:
	 *
	 *   - Change FFL, deciding whether it may capture a snapshot. Capturing a
	 *     DEALER address as "the customer's original" makes a later Remove FFL
	 *     restore a firearm's destination to the wrong dealer while reporting
	 *     success.
	 *   - The order-screen note, deciding whether to tell staff the address may
	 *     still be a dealer's. A mixed cart in the default mode is never
	 *     overridden at all, so warning there is a false alarm that dilutes the
	 *     note for the cases where it is real.
	 *
	 * Absent is deliberately NOT treated as "yes": orders that predate this key
	 * are genuinely unknown, and the safe reading of unknown is "do not touch,
	 * tell a human".
	 */
	public const CUSTOMER_ADDRESS_META = '_ffl_core_shipping_is_customer';

	/** The shipping fields the override touches, and therefore must be able to restore. */
	private const SNAPSHOT_FIELDS = array( 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'phone' );

	/**
	 * Record that the address on this order is the customer's own.
	 *
	 * Called at order creation, before any override runs — that is the one
	 * moment the fact is known for free, because WooCommerce has just populated
	 * the order from what the shopper typed.
	 */
	public static function mark_customer_address( \WC_Order $order ): void {
		$order->update_meta_data( self::CUSTOMER_ADDRESS_META, 'yes' );
	}

	/**
	 * Is the shipping address on this order the customer's own?
	 *
	 * @return bool|null True/false when known, null for an order that predates
	 *                   the marker — callers must treat null as "unknown", never
	 *                   as a convenient false.
	 */
	public static function shipping_is_customer_address( \WC_Order $order ): ?bool {
		if ( ! $order->meta_exists( self::CUSTOMER_ADDRESS_META ) ) {
			return null;
		}
		return 'yes' === (string) $order->get_meta( self::CUSTOMER_ADDRESS_META );
	}

	/**
	 * Decide which shipping fields (if any) should be overwritten with the FFL.
	 *
	 * @param array<string,string> $ffl           Normalized FFL fields. Recognized keys:
	 *                                             license_name, trade_name, premise_street,
	 *                                             premise_city, premise_state, premise_zip, phone.
	 * @param string               $shipment_type 'ffl_only' | 'mixed' | 'regular_only'.
	 * @param string               $mode          self::MODE_FFL_ONLY | self::MODE_ALWAYS.
	 *
	 * @return array<string,string>|null Field map keyed by WC shipping suffix
	 *                                   (company, address_1, address_2, city,
	 *                                   state, postcode, phone), or null when no
	 *                                   override should happen.
	 */
	public static function plan( array $ffl, string $shipment_type, string $mode ): ?array {
		$street = trim( (string) ( $ffl['premise_street'] ?? '' ) );
		// No real premise address (e.g. in-store pickup) — never wipe what the
		// customer entered.
		if ( $street === '' ) {
			return null;
		}
		// No firearm/FFL portion at all — nothing to redirect.
		if ( $shipment_type === 'regular_only' ) {
			return null;
		}
		// Mixed cart in the conservative mode keeps the customer's address so
		// the non-firearm items still ship to them.
		if ( $shipment_type === 'mixed' && $mode !== self::MODE_ALWAYS ) {
			return null;
		}

		$trade   = trim( (string) ( $ffl['trade_name'] ?? '' ) );
		$license = trim( (string) ( $ffl['license_name'] ?? '' ) );

		return array(
			'company'   => $trade !== '' ? $trade : $license,
			'address_1' => $street,
			'address_2' => '',
			'city'      => trim( (string) ( $ffl['premise_city'] ?? '' ) ),
			'state'     => trim( (string) ( $ffl['premise_state'] ?? '' ) ),
			'postcode'  => trim( (string) ( $ffl['premise_zip'] ?? '' ) ),
			'phone'     => trim( (string) ( $ffl['phone'] ?? '' ) ),
		);
	}

	/**
	 * Resolve the configured mode from options, normalized to a known value.
	 */
	public static function mode(): string {
		$mode = (string) get_option( self::OPTION_MODE, self::MODE_FFL_ONLY );
		return $mode === self::MODE_ALWAYS ? self::MODE_ALWAYS : self::MODE_FFL_ONLY;
	}

	/**
	 * Plan + write the FFL shipping address onto an order, using the configured
	 * mode. Does NOT save the order — the caller decides when to persist.
	 *
	 * @param array<string,string> $ffl              Normalized FFL fields (see plan()).
	 * @param string               $shipment_type    'ffl_only' | 'mixed' | 'regular_only'.
	 * @param bool                 $capture_original Whether the address currently on
	 *                                               the order is known to be the
	 *                                               CUSTOMER's — see snapshot_original_address().
	 *
	 * @return bool True if the order's shipping address was changed.
	 */
	public static function apply_to_order( \WC_Order $order, array $ffl, string $shipment_type, bool $capture_original = true ): bool {
		$fields = self::plan( $ffl, $shipment_type, self::mode() );
		if ( null === $fields ) {
			return false;
		}
		// Strictly before the first setter runs — afterwards the customer's
		// address is gone and unrecoverable.
		if ( $capture_original ) {
			self::snapshot_original_address( $order );
		}
		// From here the address on the order is a dealer premise, not the
		// customer's. Recorded whether or not we managed to snapshot it, because
		// the two facts answer different questions ("can I put it back?" vs
		// "is what is on the label the customer's?").
		$order->update_meta_data( self::CUSTOMER_ADDRESS_META, 'no' );
		$order->set_shipping_company( $fields['company'] );
		$order->set_shipping_address_1( $fields['address_1'] );
		$order->set_shipping_address_2( $fields['address_2'] );
		$order->set_shipping_city( $fields['city'] );
		$order->set_shipping_state( $fields['state'] );
		$order->set_shipping_postcode( $fields['postcode'] );
		if ( $fields['phone'] !== '' && method_exists( $order, 'set_shipping_phone' ) ) {
			$order->set_shipping_phone( $fields['phone'] );
		}
		return true;
	}

	/**
	 * Record the customer's shipping address, once.
	 *
	 * IDEMPOTENT BY DESIGN. Changing an order from dealer A to dealer B calls
	 * apply_to_order() again, at which point the address on the order is already
	 * dealer A's — re-capturing there would store a DEALER address under the
	 * name "the customer's original address", and a later Remove FFL would
	 * cheerfully "restore" a firearm's destination to the wrong dealer while
	 * telling staff the address was restored. First write wins, always.
	 *
	 * Callers that cannot vouch for the address currently on the order (the
	 * admin Change-FFL action on an order that predates this feature) pass
	 * $capture_original = false rather than guessing — a missing snapshot
	 * degrades to "verify the address manually", which is loud and safe.
	 */
	private static function snapshot_original_address( \WC_Order $order ): void {
		$existing = $order->get_meta( self::SNAPSHOT_META );
		if ( is_array( $existing ) && ! empty( $existing ) ) {
			return;
		}
		$order->update_meta_data( self::SNAPSHOT_META, self::read_shipping_fields( $order ) );
	}

	/**
	 * The order's shipping address right now, in snapshot shape.
	 *
	 * Public because a caller that is about to overwrite the address may need to
	 * record it somewhere other than the snapshot — the order screen writes it
	 * into an order note when it has (correctly) refused to snapshot it. Shared
	 * with snapshot_original_address() so "which fields make up the address"
	 * has one answer; two lists would mean the note and the snapshot could
	 * disagree about what was preserved.
	 *
	 * @return array<string,string>
	 */
	public static function read_shipping_fields( \WC_Order $order ): array {
		$fields = array();
		foreach ( self::SNAPSHOT_FIELDS as $field ) {
			$getter           = 'get_shipping_' . $field;
			$fields[ $field ] = method_exists( $order, $getter ) ? (string) $order->{$getter}() : '';
		}
		return $fields;
	}

	/**
	 * One-line rendering of read_shipping_fields() output, for human reading.
	 *
	 * Deliberately says nothing about WHOSE address it is — callers use it in
	 * contexts where that is precisely the unknown. Empty parts are dropped so a
	 * sparse address does not render as a row of commas.
	 *
	 * @param array<string,string> $fields
	 */
	public static function format_shipping_fields( array $fields ): string {
		$locality = trim(
			implode(
				' ',
				array_filter(
					array(
						trim( (string) ( $fields['city'] ?? '' ) . ( '' !== trim( (string) ( $fields['state'] ?? '' ) ) ? ',' : '' ) ),
						trim( (string) ( $fields['state'] ?? '' ) ),
						trim( (string) ( $fields['postcode'] ?? '' ) ),
					),
					static fn( $part ) => '' !== $part
				)
			)
		);
		$parts = array_filter(
			array(
				trim( (string) ( $fields['company'] ?? '' ) ),
				trim( (string) ( $fields['address_1'] ?? '' ) ),
				trim( (string) ( $fields['address_2'] ?? '' ) ),
				$locality,
			),
			static fn( $part ) => '' !== $part
		);
		$line  = implode( ', ', $parts );
		$phone = trim( (string) ( $fields['phone'] ?? '' ) );
		if ( '' !== $phone ) {
			/* translators: %s is a telephone number. */
			$line .= ' ' . sprintf( __( '(phone %s)', 'opengunstore' ), $phone );
		}
		return $line;
	}

	/**
	 * Put the customer's own address back, if we ever took it away.
	 *
	 * Used by both order-screen actions that end a dealer transfer: Remove FFL
	 * and Add C&R (a Type 03 collector receives the firearm personally). Does
	 * NOT save the order — the caller batches that with its other writes so one
	 * `order.updated` webhook carries the whole change.
	 *
	 * The snapshot is consumed on restore: the address on the order IS the
	 * customer's again, so keeping a stale copy would only give a future
	 * override something wrong to restore later. The next override takes a fresh
	 * one.
	 *
	 * @return bool True when an address was actually restored (false = no
	 *              snapshot, i.e. a legacy order — the caller must warn staff).
	 */
	public static function restore_customer_address( \WC_Order $order ): bool {
		$snapshot = $order->get_meta( self::SNAPSHOT_META );
		if ( ! is_array( $snapshot ) || empty( $snapshot ) ) {
			return false;
		}
		foreach ( self::SNAPSHOT_FIELDS as $field ) {
			$setter = 'set_shipping_' . $field;
			if ( ! method_exists( $order, $setter ) ) {
				continue;
			}
			$order->{$setter}( (string) ( $snapshot[ $field ] ?? '' ) );
		}
		$order->delete_meta_data( self::SNAPSHOT_META );
		// The snapshot is gone, so this marker is now the only record that the
		// address on the order is the customer's — which is exactly what a
		// subsequent Change FFL needs in order to know it may snapshot again.
		self::mark_customer_address( $order );
		return true;
	}
}
