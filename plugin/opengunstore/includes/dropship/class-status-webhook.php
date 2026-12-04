<?php
/**
 * Inbound drop-ship status webhook: POS → this shop.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

use FflCore\OrderTracking;
use FflCore\Pos\Connection;
use FflCore\Pos\Signature;

defined( 'ABSPATH' ) || exit;

/*
 * The POS posts one signed JSON event whenever a Distributor Order that
 * fulfils a web order changes to a status worth knowing (Placed / Hold /
 * Partially Shipped / Complete / Cancelled / Error). Until now the only thing
 * the shop heard was a private order note per parcel, after shipping; this
 * route gives the order screen, the tracking page and the customer emails the
 * whole leg, without an operator opening the POS.
 *
 *   POST /wp-json/ffl-core/v1/dropship-status
 *   x-osa-timestamp: <unix seconds>
 *   x-osa-signature: hex(HMAC-SHA256(secret, "<timestamp>.<raw body>"))
 *
 * Verification is the permission callback (WordPress refuses the request
 * before the handler runs), over the RAW body — never a re-encoded one — with
 * a five-minute clock window and a constant-time compare. The secret is the
 * fourth value in `ffl_core_dropship_pos` (Dropship → Settings); blank means
 * the route refuses everything, which is every site's state until set.
 *
 * What an accepted event does to the WC order:
 *   - dedupes on `event_id` (`_osa_dropship_events`, last 50 ids kept);
 *   - writes the leg into `_osa_dropship_legs[do_name]` (status, hold reason,
 *     distributor, web ref, lines) — the console reads this when the POS is
 *     unreachable;
 *   - appends every tracking number to `_osa_shipments` through
 *     OrderTracking::capture_shipnotify(), so the tracking page and the
 *     completed-order email pick it up with no further wiring;
 *   - adds a private order note when the leg's status or hold reason changes
 *     or a new tracking number lands. A resend of what is already recorded
 *     (the POS sweep retries with a fresh event_id once a poll has bumped the
 *     DO's `modified`) is stored silently, so the order does not collect an
 *     hourly duplicate note.
 *
 * Events for one order are serialised with OrderTracking's per-order lock
 * (the same one ShipStation's ship-notify takes): apply() read-modify-writes
 * three whole-array metas, and two DOs of one split order can report in the
 * same second. A request that cannot get the lock answers 503; the POS clears
 * its acknowledgement and the hourly sweep resends.
 *
 * It never changes the order status: the POS's completion path already sets
 * `completed`, and a Hold/Error is for a human to read, not for the shop to act on.
 *
 * @package FflCore\Dropship
 */

require_once dirname( __DIR__ ) . '/pos/class-signature.php';
require_once dirname( __DIR__ ) . '/pos/class-connection.php';

final class StatusWebhook {

	public const NAMESPACE_    = 'ffl-core/v1';
	public const ROUTE         = '/dropship-status';
	public const META_LEGS     = '_osa_dropship_legs';
	public const META_EVENTS   = '_osa_dropship_events';
	public const MAX_SKEW      = Signature::MAX_SKEW;
	public const EVENTS_KEPT   = 50;
	public const HEADER_TS     = Signature::HEADER_TS;
	public const HEADER_SIG    = Signature::HEADER_SIG;

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	public function register_route(): void {
		register_rest_route(
			self::NAMESPACE_,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => array( $this, 'permit' ),
			)
		);
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return true|\WP_Error
	 */
	public function permit( $request ) {
		$ok = Connection::verify_inbound(
			(string) $request->get_header( self::HEADER_TS ),
			(string) $request->get_header( self::HEADER_SIG ),
			(string) $request->get_body()
		);
		if ( ! $ok ) {
			return new \WP_Error( 'ffl_dropship_bad_signature', __( 'Signature rejected.', 'opengunstore' ), array( 'status' => 401 ) );
		}
		return true;
	}

	/** Pure: is this request genuinely from the POS? See Pos\Signature::verify. */
	public static function verify( string $secret, string $timestamp, string $signature, string $raw_body, int $now ): bool {
		return Signature::verify( $secret, $timestamp, $signature, $raw_body, $now );
	}

	/**
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle( $request ) {
		$event = json_decode( (string) $request->get_body(), true );
		$event = self::clean_event( is_array( $event ) ? $event : array() );
		if ( '' === $event['event_id'] || 0 === $event['woo_order_id'] || '' === $event['do_name'] ) {
			return new \WP_Error( 'ffl_dropship_bad_event', __( 'Event is missing its id, order or distributor order.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		if ( ! OrderTracking::lock_order( $event['woo_order_id'] ) ) {
			return new \WP_Error( 'ffl_dropship_busy', __( 'Order is busy; retry.', 'opengunstore' ), array( 'status' => 503 ) );
		}
		try {
			// Loaded only once the lock is held, so it carries whatever the
			// previous event for this order saved.
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $event['woo_order_id'] ) : null;
			if ( ! $order instanceof \WC_Order ) {
				return new \WP_Error( 'ffl_dropship_no_order', __( 'No such order.', 'opengunstore' ), array( 'status' => 404 ) );
			}
			return rest_ensure_response( self::apply( $order, $event ) );
		} finally {
			OrderTracking::unlock_order( $event['woo_order_id'] );
		}
	}

	/**
	 * Coerce an untrusted event into the shape apply() relies on. Everything is
	 * scalar-cleaned; unknown keys are dropped.
	 *
	 * @param array<string,mixed> $raw
	 * @return array<string,mixed>
	 */
	public static function clean_event( array $raw ): array {
		$lines = array();
		foreach ( (array) ( $raw['lines'] ?? array() ) as $line ) {
			if ( ! is_array( $line ) ) {
				continue;
			}
			$numbers = array();
			foreach ( (array) ( $line['tracking'] ?? array() ) as $n ) {
				if ( is_scalar( $n ) && '' !== trim( (string) $n ) ) {
					$numbers[] = self::text( $n );
				}
			}
			$lines[] = array(
				'item_code'   => self::text( $line['item_code'] ?? '' ),
				'sku'         => self::text( $line['sku'] ?? '' ),
				'qty'         => (int) ( $line['qty'] ?? 0 ),
				'fulfillment' => self::text( $line['fulfillment'] ?? '' ),
				'line_status' => self::text( $line['line_status'] ?? '' ),
				'tracking'    => $numbers,
			);
		}
		$tracking = array();
		foreach ( (array) ( $raw['tracking'] ?? array() ) as $t ) {
			if ( ! is_array( $t ) || '' === trim( (string) ( $t['number'] ?? '' ) ) ) {
				continue;
			}
			$tracking[] = array(
				'number'     => self::text( $t['number'] ),
				'carrier'    => self::text( $t['carrier'] ?? '' ),
				'shipped_at' => self::text( $t['shipped_at'] ?? '' ),
			);
		}
		return array(
			'event_id'     => self::text( $raw['event_id'] ?? '' ),
			'do_name'      => self::text( $raw['do_name'] ?? '' ),
			'woo_order_id' => (int) ( $raw['woo_order_id'] ?? 0 ),
			'site'         => self::text( $raw['site'] ?? '' ),
			'distributor'  => self::text( $raw['distributor'] ?? '' ),
			'status'       => self::text( $raw['status'] ?? '' ),
			'hold_reason'  => self::text( $raw['hold_reason'] ?? '' ),
			'web_ref'      => self::text( $raw['web_ref'] ?? '' ),
			// The DO's own clock, for ordering: a retried older event must not
			// roll a leg back. '' from a POS that predates the field.
			'modified'     => self::text( $raw['modified'] ?? '' ),
			'placed_at'    => self::text( $raw['placed_at'] ?? '' ),
			'lines'        => $lines,
			'tracking'     => $tracking,
		);
	}

	/**
	 * Record one event on the order. Idempotent on event_id.
	 *
	 * Write order is deliberate, because the parcels are saved one by one
	 * (capture_shipnotify persists as it goes): the note first (written at
	 * once), the event id last. A crash part-way therefore leaves a resend
	 * that is not a duplicate — its parcels still land — and at worst repeats
	 * a note; it never swallows one.
	 *
	 * @param array<string,mixed> $event clean_event() output.
	 * @return array{ok:bool,duplicate:bool,stale:bool,noted:bool,event_id:string,shipments_added:int}
	 */
	public static function apply( \WC_Order $order, array $event ): array {
		$result = array(
			'ok'              => true,
			'duplicate'       => false,
			'stale'           => false,
			'noted'           => false,
			'event_id'        => $event['event_id'],
			'shipments_added' => 0,
		);
		$seen = $order->get_meta( self::META_EVENTS );
		$seen = is_array( $seen ) ? array_values( array_filter( $seen, 'is_string' ) ) : array();
		if ( in_array( $event['event_id'], $seen, true ) ) {
			$result['duplicate'] = true;
			return $result;
		}

		$legs = $order->get_meta( self::META_LEGS );
		$legs = is_array( $legs ) ? $legs : array();
		$prev = is_array( $legs[ $event['do_name'] ] ?? null ) ? $legs[ $event['do_name'] ] : null;
		// Out-of-order delivery (a retried Placed landing after Complete) may
		// not roll the leg back: an event older than what is recorded is noted
		// but does not overwrite. Both stamps absent → last writer wins, as before.
		$stale = self::is_older( $event['modified'], (string) ( $prev['modified'] ?? '' ) );
		// Something a clerk has not read yet: a first word on this leg, a
		// different status / hold reason from the one recorded, or a parcel
		// number the order does not have.
		$known = array_column( OrderTracking::merge_shipments( $order->get_meta( OrderTracking::META_SHIPMENTS ), array() ), 'number' );
		$fresh = array_diff( array_column( $event['tracking'], 'number' ), $known );
		$noted = null === $prev
			|| (string) ( $prev['status'] ?? '' ) !== $event['status']
			|| (string) ( $prev['hold_reason'] ?? '' ) !== $event['hold_reason']
			|| array() !== $fresh;

		if ( $noted ) {
			$order->add_order_note( self::note_text( $event ) . ( $stale ? ' ' . __( '(arrived late; a newer status is already recorded)', 'opengunstore' ) : '' ) );
		}
		if ( ! $stale ) {
			$legs[ $event['do_name'] ] = array(
				'status'      => $event['status'],
				'hold_reason' => $event['hold_reason'],
				'distributor' => $event['distributor'],
				'web_ref'     => $event['web_ref'],
				'placed_at'   => $event['placed_at'],
				'modified'    => $event['modified'],
				'lines'       => $event['lines'],
				'updated'     => time(),
			);
			$order->update_meta_data( self::META_LEGS, $legs );
		}

		$added = 0;
		foreach ( $event['tracking'] as $parcel ) {
			$captured = OrderTracking::capture_shipnotify(
				$order,
				array(
					'tracking_number' => $parcel['number'],
					'carrier'         => $parcel['carrier'],
					'ship_date'       => ( '' !== $parcel['shipped_at'] ? strtotime( $parcel['shipped_at'] ) : false ) ?: time(),
				)
			);
			$added += $captured ? 1 : 0;
		}

		$seen[] = $event['event_id'];
		$order->update_meta_data( self::META_EVENTS, array_slice( $seen, -self::EVENTS_KEPT ) );
		$order->save();

		return array_merge( $result, array( 'stale' => $stale, 'noted' => $noted, 'shipments_added' => $added ) );
	}

	/**
	 * Is `$incoming` strictly older than `$recorded`? Both are the POS's
	 * `modified` stamps ("YYYY-MM-DD HH:MM:SS[.ffffff]"), which sort as text.
	 * Either side blank → not older (nothing to compare against).
	 */
	public static function is_older( string $incoming, string $recorded ): bool {
		return '' !== $incoming && '' !== $recorded && strcmp( $incoming, $recorded ) < 0;
	}

	/**
	 * The private note for one event — status, house, reference, and for a
	 * hold its reason, so the clerk reads the why without opening the POS.
	 *
	 * @param array<string,mixed> $event
	 */
	public static function note_text( array $event ): string {
		$who = '' !== $event['distributor'] ? $event['distributor'] : __( 'the distributor', 'opengunstore' );
		/* translators: 1: distributor order name, 2: status, 3: distributor name */
		$text = sprintf( __( 'Drop-ship %1$s: %2$s at %3$s', 'opengunstore' ), $event['do_name'], $event['status'], $who );
		if ( '' !== $event['web_ref'] ) {
			/* translators: %s: the distributor's own order reference */
			$text .= ' ' . sprintf( __( '(ref %s)', 'opengunstore' ), $event['web_ref'] );
		}
		if ( '' !== $event['hold_reason'] ) {
			$text .= ' — ' . $event['hold_reason'];
		}
		$numbers = array_column( $event['tracking'], 'number' );
		if ( array() !== $numbers ) {
			/* translators: %s: comma-separated tracking numbers */
			$text .= '. ' . sprintf( __( 'Tracking: %s', 'opengunstore' ), implode( ', ', $numbers ) );
		}
		return $text . '.';
	}

	/**
	 * The legs recorded so far, for the console's offline view.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function legs_for( \WC_Order $order ): array {
		$legs = $order->get_meta( self::META_LEGS );
		return is_array( $legs ) ? $legs : array();
	}

	/** @param mixed $v */
	private static function text( $v ): string {
		return is_scalar( $v ) ? sanitize_text_field( (string) $v ) : '';
	}
}
