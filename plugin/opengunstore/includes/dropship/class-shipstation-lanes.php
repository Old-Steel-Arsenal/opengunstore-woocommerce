<?php
/**
 * ShipStation sees only what the store ships (plan A, owner ruling 2026-09-24).
 *
 * The POS writes, per web order, who ships each line and where the order
 * stands (gunstore-pos `distributor/web_lanes.py`, through the WC REST API):
 *
 *   _osa_lanes             JSON { line item id: "local" | "to_store" | "direct" | "fds" }
 *   _osa_awaiting_stock    "1" while a ship-to-store line's goods have not arrived
 *   _osa_dropship_settled  "1" once every distributor leg has shipped to the buyer
 *
 * With those this class:
 *   - registers the "Ship to Store" order status (slug `awaiting-stock`; a paid order; the
 *     ShipStation integration maps it to On Hold);
 *   - moves a processing order to Ship to Store and back as the POS says;
 *   - leaves the distributor's lines (direct / fds) out of the export, and the
 *     whole order when none of its shippable units is the store's;
 *   - holds back an order carrying a drop-ship product (the
 *     `_osa_fulfillment_mode` meta) until the POS has said who ships it;
 *   - completes the order once the store's own units have shipped AND the
 *     distributor legs are settled, whichever comes last.
 *
 * An order the POS never stamped and that carries no drop-ship product is
 * left exactly as before.
 *
 * @package FflCore\Dropship
 */

declare( strict_types=1 );

namespace FflCore\Dropship;

use FflCore\OrderTracking;

defined( 'ABSPATH' ) || exit;

final class ShipstationLanes {

	public const STATUS             = 'awaiting-stock';
	public const META_LANES         = '_osa_lanes';
	public const META_AWAITING      = '_osa_awaiting_stock';
	public const META_SETTLED       = '_osa_dropship_settled';
	public const META_STORE_SHIPPED = '_osa_store_shipped';
	public const META_MODE          = '_osa_fulfillment_mode';
	/** ShipStation's own running total of units it has shipped for an order. */
	public const META_SHIPPED_COUNT = '_shipstation_shipped_item_count';
	/** Lanes a distributor ships to the buyer: never the store's parcel. */
	public const DROPSHIP_LANES = array( 'direct', 'fds' );

	public function register(): void {
		add_action( 'init', array( self::class, 'register_status' ) );
		add_filter( 'wc_order_statuses', array( self::class, 'order_statuses' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( self::class, 'paid_statuses' ) );
		add_filter( 'woocommerce_reports_order_statuses', array( self::class, 'report_statuses' ) );
		add_filter( 'woocommerce_shipstation_export_order', array( self::class, 'export_order' ), 10, 2 );
		add_filter( 'woocommerce_shipstation_no_shipping_item', array( self::class, 'skip_item' ), 10, 3 );
		add_filter( 'woocommerce_shipstation_shipnotify_order_shipped', array( self::class, 'order_shipped' ), 10, 3 );
		add_action( 'woocommerce_rest_insert_shop_order_object', array( self::class, 'after_rest_update' ), 10, 1 );
	}

	public static function register_status(): void {
		register_post_status(
			'wc-' . self::STATUS,
			array(
				'label'                     => _x( 'Ship to Store', 'Order status', 'opengunstore' ),
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				/* translators: %s: number of orders */
				'label_count'               => _n_noop( 'Ship to Store <span class="count">(%s)</span>', 'Ship to Store <span class="count">(%s)</span>', 'opengunstore' ),
			)
		);
	}

	/**
	 * Right after Processing in every status list.
	 *
	 * @param array<string,string> $statuses
	 * @return array<string,string>
	 */
	public static function order_statuses( $statuses ): array {
		$label = _x( 'Ship to Store', 'Order status', 'opengunstore' );
		$out   = array();
		foreach ( (array) $statuses as $key => $name ) {
			$out[ $key ] = $name;
			if ( 'wc-processing' === $key ) {
				$out[ 'wc-' . self::STATUS ] = $label;
			}
		}
		$out[ 'wc-' . self::STATUS ] = $label;
		return $out;
	}

	/**
	 * @param array<int,string> $statuses
	 * @return array<int,string>
	 */
	public static function paid_statuses( $statuses ): array {
		$statuses   = (array) $statuses;
		$statuses[] = self::STATUS;
		return array_values( array_unique( $statuses ) );
	}

	/**
	 * @param mixed $statuses Array of statuses, or false (all).
	 * @return mixed
	 */
	public static function report_statuses( $statuses ) {
		return is_array( $statuses ) ? self::paid_statuses( $statuses ) : $statuses;
	}

	/**
	 * `{ line item id: lane }` as the POS wrote it, or null when it has not.
	 *
	 * @return array<int,string>|null
	 */
	public static function lanes( \WC_Order $order ): ?array {
		$raw = $order->get_meta( self::META_LANES );
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $id => $lane ) {
			$out[ (int) $id ] = (string) $lane;
		}
		return $out;
	}

	/** Is this line shipped by a distributor to the buyer? */
	public static function is_dropship_line( ?array $lanes, int $item_id ): bool {
		return null !== $lanes && in_array( $lanes[ $item_id ] ?? '', self::DROPSHIP_LANES, true );
	}

	/** Does the order carry a product the POS lists from a distributor? */
	public static function has_dropship_product( \WC_Order $order ): bool {
		foreach ( $order->get_items() as $item ) {
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : null;
			if ( '' !== (string) $product->get_meta( self::META_MODE )
				|| ( $parent instanceof \WC_Product && '' !== (string) $parent->get_meta( self::META_MODE ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Units the store ships itself — ShipStation's own count
	 * (`Order_Util::order_items_to_ship_count`) less the distributors' lines.
	 */
	public static function store_units( \WC_Order $order, ?array $lanes ): int {
		$units = 0;
		foreach ( $order->get_items() as $item_id => $item ) {
			$product = is_callable( array( $item, 'get_product' ) ) ? $item->get_product() : null;
			if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() ) {
				continue;
			}
			if ( self::is_dropship_line( $lanes, (int) $item_id ) ) {
				continue;
			}
			$units += (int) $item->get_quantity() - abs( (int) $order->get_qty_refunded_for_item( $item_id ) );
		}
		return $units;
	}

	/** Every distributor leg shipped to the buyer (true when there is none). */
	public static function settled( \WC_Order $order, ?array $lanes ): bool {
		if ( null === $lanes || ! array_intersect( $lanes, self::DROPSHIP_LANES ) ) {
			return true;
		}
		return '1' === (string) $order->get_meta( self::META_SETTLED );
	}

	/**
	 * `woocommerce_shipstation_export_order`: hold back an order the POS has not
	 * stamped yet when it carries a drop-ship product; leave out one with no
	 * unit of the store's own to ship.
	 *
	 * @param bool $export
	 * @param int  $order_id
	 */
	public static function export_order( $export, $order_id ): bool {
		if ( ! $export ) {
			return false;
		}
		$order = function_exists( 'wc_get_order' ) ? wc_get_order( (int) $order_id ) : null;
		if ( ! $order instanceof \WC_Order ) {
			return (bool) $export;
		}
		$lanes = self::lanes( $order );
		if ( null === $lanes ) {
			return ! self::has_dropship_product( $order );
		}
		return self::store_units( $order, $lanes ) > 0;
	}

	/**
	 * `woocommerce_shipstation_no_shipping_item`: a distributor's line is not in
	 * the store's parcel.
	 *
	 * @param bool  $exclude
	 * @param mixed $product
	 * @param mixed $item    WC_Order_Item.
	 */
	public static function skip_item( $exclude, $product = null, $item = null ): bool {
		if ( $exclude || ! $item instanceof \WC_Order_Item ) {
			return (bool) $exclude;
		}
		$order = $item->get_order();
		return $order instanceof \WC_Order && self::is_dropship_line( self::lanes( $order ), (int) $item->get_id() );
	}

	/**
	 * `woocommerce_shipstation_shipnotify_order_shipped`: done when the store's
	 * own units have shipped and the distributor legs are settled. Store shipped
	 * first: remembered, and the POS's settle completes the order
	 * (`after_rest_update`). Under the order lock the status webhook and the
	 * tracking capture take, reading the metas fresh, so the two can never both
	 * miss the other.
	 *
	 * @param bool  $shipped
	 * @param mixed $order
	 * @param array $tracking
	 */
	public static function order_shipped( $shipped, $order = null, $tracking = array() ): bool {
		if ( ! $order instanceof \WC_Order ) {
			return (bool) $shipped;
		}
		$id = (int) $order->get_id();
		if ( ! OrderTracking::lock_order( $id ) ) {
			return (bool) $shipped;
		}
		try {
			$order->read_meta_data( true );
			$lanes = self::lanes( $order );
			if ( null === $lanes ) {
				return (bool) $shipped;
			}
			$store = self::store_units( $order, $lanes );
			if ( (int) $order->get_meta( self::META_SHIPPED_COUNT ) < $store ) {
				return false;
			}
			if ( self::settled( $order, $lanes ) ) {
				return true;
			}
			$order->update_meta_data( self::META_STORE_SHIPPED, '1' );
			$order->save_meta_data();
			$order->add_order_note( __( 'The store’s parcel has shipped; the order completes when the distributor’s shipment is done.', 'opengunstore' ) );
			return false;
		} finally {
			OrderTracking::unlock_order( $id );
		}
	}

	/**
	 * After a REST update (the POS writing the metas): follow Ship to Store,
	 * and complete an order whose store parcel already left once its
	 * distributor legs settle.
	 *
	 * @param mixed $order
	 */
	public static function after_rest_update( $order ): void {
		if ( ! $order instanceof \WC_Order || null === self::lanes( $order ) ) {
			return;
		}
		$id = (int) $order->get_id();
		if ( ! OrderTracking::lock_order( $id ) ) {
			return;
		}
		try {
			$order = wc_get_order( $id );
			if ( $order instanceof \WC_Order ) {
				self::apply( $order );
			}
		} finally {
			OrderTracking::unlock_order( $id );
		}
	}

	/** The status the metas call for. Pure over the order's state. */
	public static function next_status( string $status, bool $awaiting, bool $settled, bool $store_shipped ): ?string {
		if ( ! in_array( $status, array( 'processing', self::STATUS ), true ) ) {
			return null;
		}
		if ( $store_shipped && $settled ) {
			return 'completed';
		}
		if ( 'processing' === $status && $awaiting ) {
			return self::STATUS;
		}
		if ( self::STATUS === $status && ! $awaiting ) {
			return 'processing';
		}
		return null;
	}

	public static function apply( \WC_Order $order ): void {
		$lanes = self::lanes( $order );
		if ( null === $lanes ) {
			return;
		}
		$next = self::next_status(
			(string) $order->get_status(),
			'1' === (string) $order->get_meta( self::META_AWAITING ),
			self::settled( $order, $lanes ),
			'1' === (string) $order->get_meta( self::META_STORE_SHIPPED )
		);
		$notes = array(
			'completed'  => __( 'The distributor’s shipment is done and the store’s parcel had shipped: order complete.', 'opengunstore' ),
			self::STATUS => __( 'Waiting for ship-to-store goods to arrive (POS).', 'opengunstore' ),
			'processing' => __( 'Ship-to-store goods received (POS): ready to ship.', 'opengunstore' ),
		);
		if ( null !== $next ) {
			$order->update_status( $next, $notes[ $next ] );
		}
	}
}
