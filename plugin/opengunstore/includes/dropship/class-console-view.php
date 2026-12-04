<?php
/**
 * Dropship console — view model.
 *
 * Turns the POS's `fulfillment_options_for_order` payload into exactly what the
 * browser renders. Every rule (the ladder, badges, pills, action matrix) is
 * resolved here through ConsoleData, so the screen has ONE implementation of
 * each — the design forbids the frontend re-deriving them, because a second
 * copy in JavaScript is how a console drifts away from the backend that will
 * actually run (design §5.4).
 *
 * Degrades rather than fatals: a POS response that lost its shape must not take
 * the order edit screen down with it.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

defined( 'ABSPATH' ) || exit;

final class ConsoleView {

	/**
	 * @param array<string,mixed> $payload   POS response.
	 * @param int                 $order_id  Woo order id (for links/labels).
	 * @param int|null            $checked_at Unix time the quote was read.
	 *
	 * @return array<string,mixed>
	 */
	/**
	 * @param array<string,mixed>  $payload       POS response.
	 * @param int                  $order_id      Woo order id (for links/labels).
	 * @param int|null             $checked_at    Unix time the quote was read.
	 * @param array<string,float>  $customer_paid woo_line_id → WC line total.
	 */
	public static function build( array $payload, int $order_id, ?int $checked_at = null, array $customer_paid = array() ): array {
		$orders = self::array_of( $payload, 'distributor_orders' );
		$lines  = self::array_of( $payload, 'lines' );

		$view_lines = array();
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$view_lines[] = self::line( $line, $orders, $customer_paid );
		}

		// Settled = shipped, or at a distributor with every unit of the item on
		// a live distributor order, summed across lines. A partial order, or a
		// second line of the same item, still has something left to order.
		$wanted = array();
		foreach ( $view_lines as $view_line ) {
			$wanted[ $view_line['item_code'] ] = ( $wanted[ $view_line['item_code'] ] ?? 0 ) + $view_line['qty'];
		}
		$ordered = self::ordered_qty( $orders );
		foreach ( $view_lines as $i => $view_line ) {
			$view_lines[ $i ]['settled'] = 'shipped' === $view_line['state']['code']
				|| ( 'at_distributor' === $view_line['state']['code']
					&& ( $ordered[ $view_line['item_code'] ] ?? 0 ) >= $wanted[ $view_line['item_code'] ] );
		}

		$view_orders = array();
		foreach ( $orders as $order ) {
			if ( ! is_array( $order ) ) {
				continue;
			}
			$view_orders[] = self::distributor_order( $order );
		}

		return array(
			'order_id'           => $order_id,
			'pos_order'          => (string) ( $payload['order'] ?? '' ),
			'dropship_status'    => (string) ( $payload['dropship_status'] ?? '' ),
			'lines'              => $view_lines,
			'distributor_orders' => $view_orders,
			// The bar obeys the worst line still to order: one unorderable line
			// stops it, one stale line forces the re-check first (§12.2). A line
			// already at a distributor has nothing left to order, so it cannot.
			'gate'               => ConsoleData::worst_gate(
				array_column( array_column( array_filter( $view_lines, static fn( $l ) => ! $l['settled'] ), 'gate' ), 'mode' )
			),
			'is_empty'           => array() === $view_lines,
			'checked_at'         => null === $checked_at ? time() : $checked_at,
		);
	}

	/**
	 * @param array<string,mixed>      $line
	 * @param array<int,mixed>         $orders
	 * @return array<string,mixed>
	 */
	private static function line( array $line, array $orders, array $customer_paid = array() ): array {
		$qty       = max( 1, (int) ( $line['qty'] ?? 1 ) );
		$item_code = (string) ( $line['item_code'] ?? '' );
		$verdict   = is_array( $line['verdict'] ?? null ) ? $line['verdict'] : array();
		$woo_line  = (string) ( $line['woo_line_id'] ?? '' );
		$auto      = ConsoleData::tri_state( ConsoleData::field( $verdict, 'auto_dropship' ) );
		$rows      = ConsoleData::build_rows( $line, self::dest_state( $line ) );
		$state     = ConsoleData::line_state( $item_code, self::orders_as_arrays( $orders ), $qty );
		$panel     = ConsoleData::ship_restriction(
			is_array( $line['ship_restriction'] ?? null ) ? $line['ship_restriction'] : array(),
			self::restriction_house( $line )
		);

		return array(
			'item_code'        => $item_code,
			'woo_line_id'      => $woo_line,
			'customer_paid'    => (float) ( $customer_paid[ $woo_line ] ?? 0.0 ),
			'description'      => (string) ( $line['description'] ?? $item_code ),
			'qty'              => $qty,
			'is_firearm'       => ! empty( $line['is_firearm'] ),
			'destination'      => self::destination( $line ),
			// Tri-state words, never booleans: a JSON false and a JSON null must
			// not arrive at the template looking alike (spec §25).
			'fulfillable'      => ConsoleData::tri_state( ConsoleData::field( $verdict, 'fulfillable' ) ),
			// §33.2: whether the SYSTEM may route this line to the direct lane by
			// itself. Distinct from `fulfillable`, which the POS deliberately left
			// untouched — a drop-ship the distributor refuses is still perfectly fulfillable
			// via the store. Tri-state because a POS predating the feature sends
			// nothing, and "no signal" is not "refused" (see the view test).
			'auto_dropship'    => $auto,
			'auto_dropship_notice' => ConsoleData::auto_dropship_notice( $auto, $panel ),
			'verdict_reason'   => (string) ( $verdict['reason'] ?? '' ),
			'restricted_state' => ConsoleData::tri_state( ConsoleData::field( $line, 'restricted_state' ) ),
			'gate'             => ConsoleData::gate_for(
				ConsoleData::tri_state( ConsoleData::field( $verdict, 'fulfillable' ) ),
				(string) ( $verdict['reason'] ?? '' )
			),
			// The distributor's own shipping policy for this item and destination
			// (§33). A separate concept from `restricted_state` above, and
			// rendered apart from it: that one is our state-restriction field,
			// this one is what the distributor will and will not carry.
			'ship_restriction' => $panel,
			'rows'             => $rows,
			'state'            => $state,
			// Filled in by build() once every line is known. A settled line is
			// listed under distributor orders only and never gates the bar.
			'settled'          => false,
		);
	}

	/**
	 * The house whose restriction feed the POS consulted for this line: the
	 * first candidate that is carried and has a distributor sku — the same rule
	 * `_ship_restriction_for` applies server-side, so the name on the panel is
	 * the feed that actually answered. '' when no candidate qualifies.
	 *
	 * @param array<string,mixed> $line
	 */
	private static function restriction_house( array $line ): string {
		foreach ( (array) ( $line['candidates'] ?? array() ) as $candidate ) {
			$candidate = (array) $candidate;
			if ( '' === trim( (string) ( $candidate['sku'] ?? '' ) ) || ! empty( $candidate['not_carried'] ) ) {
				continue;
			}
			return trim( (string) ( $candidate['distributor_name'] ?? ( $candidate['distributor'] ?? '' ) ) );
		}
		return '';
	}

	/**
	 * @param array<string,mixed> $order
	 * @return array<string,mixed>
	 */
	private static function distributor_order( array $order ): array {
		$status = (string) ( $order['status'] ?? '' );
		// An FDS leg is the one carrying a transfer FFL — that is what an
		// `Update FFL` action would act on.
		$is_fds = '' !== trim( (string) ( $order['transfer_ffl_license'] ?? '' ) );

		return array_merge(
			$order,
			array(
				'status'   => $status,
				'is_fds'   => $is_fds,
				'actions'  => ConsoleData::do_actions( $status, $is_fds ),
				'progress' => (string) ( $order['progress'] ?? '' ),
			)
		);
	}

	/**
	 * item_code → units asked for on distributor orders that still stand.
	 *
	 * @param array<int,mixed> $orders
	 * @return array<string,int>
	 */
	private static function ordered_qty( array $orders ): array {
		$out = array();
		foreach ( self::orders_as_arrays( $orders ) as $order ) {
			if ( ConsoleData::DO_CANCELLED === (string) ( $order['status'] ?? '' ) ) {
				continue;
			}
			foreach ( (array) ( $order['lines'] ?? array() ) as $do_line ) {
				$code         = (string) ( $do_line['item_code'] ?? '' );
				$out[ $code ] = ( $out[ $code ] ?? 0 ) + (int) ( $do_line['wish_qty'] ?? 0 );
			}
		}
		return $out;
	}

	/** Where this line physically goes — drives the destination badge (§5.2). */
	private static function destination( array $line ): string {
		foreach ( (array) ( $line['candidates'] ?? array() ) as $candidate ) {
			if ( is_array( $candidate ) && 0 === strcasecmp( (string) ( $candidate['mode'] ?? '' ), 'To Store' ) ) {
				return 'to_store';
			}
		}
		return ! empty( $line['is_firearm'] ) ? 'fds' : 'direct';
	}

	/** The state the line was judged against, for the restriction copy. */
	private static function dest_state( array $line ): string {
		return (string) ( $line['destination_state'] ?? '' );
	}

	/**
	 * @param array<int,mixed> $orders
	 * @return array<int,array<string,mixed>>
	 */
	private static function orders_as_arrays( array $orders ): array {
		$out = array();
		foreach ( $orders as $order ) {
			if ( is_array( $order ) ) {
				$out[] = $order;
			}
		}
		return $out;
	}

	/**
	 * @param array<string,mixed> $payload
	 * @return array<int,mixed>
	 */
	private static function array_of( array $payload, string $key ): array {
		$value = $payload[ $key ] ?? array();
		return is_array( $value ) ? $value : array();
	}
}
