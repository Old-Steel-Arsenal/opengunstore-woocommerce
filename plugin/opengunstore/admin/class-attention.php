<?php
/**
 * "Needs attention" on Home: three kinds of order staff have to come back to,
 * counted for Home and filtered on the orders list (`ogs_attention=<kind>`).
 *
 *   no_ffl   processing / on hold, holds an item that needs an FFL, no dealer
 *            (`ffl_core_ffl_state` = none)
 *   serials  completed in the last 90 days, a firearm line the store shipped
 *            with fewer serial numbers than its quantity (not an in-store
 *            pickup, not a line a distributor shipped to the buyer)
 *   copy     processing, a dealer other than the store itself is set, no signed
 *            copy on file (a C&R order counts its customer's licence upload, as
 *            the order screen does)
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class Attention {

	public const PARAM     = 'ogs_attention';
	public const KINDS     = array( 'no_ffl', 'serials', 'copy' );
	public const TRANSIENT = 'ffl_core_attention_counts';

	/** Completed orders older than this no longer ask for serial numbers. */
	private const SERIAL_DAYS = 90;

	public function register(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_filter( 'woocommerce_shop_order_list_table_prepare_items_query_args', array( self::class, 'filter_hpos_list' ) );
		add_filter( 'request', array( self::class, 'filter_legacy_list' ) );
		add_action( 'admin_notices', array( self::class, 'list_notice' ) );
	}

	/** The kind the orders list is asked to show, or '' (also when the user may not). */
	private static function requested(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a read-only list filter.
		$kind = isset( $_GET[ self::PARAM ] ) ? sanitize_key( wp_unslash( (string) $_GET[ self::PARAM ] ) ) : '';
		return in_array( $kind, self::KINDS, true ) && current_user_can( 'manage_woocommerce' ) ? $kind : '';
	}

	/**
	 * @param array<string,mixed> $args The HPOS orders list query.
	 * @return array<string,mixed>
	 */
	public static function filter_hpos_list( $args ) {
		$kind = self::requested();
		if ( '' !== $kind && is_array( $args ) ) {
			$args['id'] = self::ids( $kind ) ?: array( 0 );
		}
		return $args;
	}

	/**
	 * @param array<string,mixed> $vars The legacy (posts) orders list query.
	 * @return array<string,mixed>
	 */
	public static function filter_legacy_list( $vars ) {
		global $pagenow;
		$kind = self::requested();
		if ( '' !== $kind && 'edit.php' === $pagenow && 'shop_order' === ( $vars['post_type'] ?? '' ) ) {
			$vars['post__in'] = self::ids( $kind ) ?: array( 0 );
		}
		return $vars;
	}

	/** One line over the filtered list, so a short list is not mistaken for all orders. */
	public static function list_notice(): void {
		$kind = self::requested();
		if ( '' === $kind ) {
			return;
		}
		printf(
			'<div class="notice notice-info"><p>%1$s · <a href="%2$s">%3$s</a></p></div>',
			esc_html( self::labels()[ $kind ] ),
			esc_url( remove_query_arg( self::PARAM ) ),
			esc_html__( 'Show all orders', 'opengunstore' )
		);
	}

	/** @return array<string,string> */
	private static function labels(): array {
		return array(
			'no_ffl'  => __( 'Orders with no dealer', 'opengunstore' ),
			'serials' => __( 'Completed orders missing serial numbers', 'opengunstore' ),
			'copy'    => __( 'Orders without a signed FFL copy', 'opengunstore' ),
		);
	}

	/** The orders list showing one kind. */
	public static function url( string $kind ): string {
		$base = self::hpos() ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order';
		return admin_url( $base . '&' . self::PARAM . '=' . rawurlencode( $kind ) );
	}

	/**
	 * Home's counts, each with its list link.
	 * lazy: counts are cached 10 min; switch to event-driven invalidation if stores ask for live numbers.
	 *
	 * @return array<string,array{count:int,url:string}>
	 */
	public static function summary(): array {
		$counts = get_transient( self::TRANSIENT );
		if ( ! is_array( $counts ) ) {
			$counts = array();
			foreach ( self::KINDS as $kind ) {
				$counts[ $kind ] = count( self::ids( $kind ) );
			}
			set_transient( self::TRANSIENT, $counts, 10 * MINUTE_IN_SECONDS );
		}
		$out = array();
		foreach ( self::KINDS as $kind ) {
			$out[ $kind ] = array(
				'count' => (int) ( $counts[ $kind ] ?? 0 ),
				'url'   => self::url( $kind ),
			);
		}
		return $out;
	}

	/**
	 * The order ids of one kind, ascending.
	 *
	 * @return array<int,int>
	 */
	public static function ids( string $kind ): array {
		$ids = array();
		foreach ( self::candidates( $kind ) as $order ) {
			if ( $order instanceof \WC_Order && self::matches( $kind, $order ) ) {
				$ids[] = (int) $order->get_id();
			}
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * The orders the database can narrow a kind to; matches() decides the rest.
	 * lazy: `serials` (and, on the posts order store, every kind) walks the status-matched orders in PHP; move to one query over the order meta if a store's volume makes Home slow.
	 *
	 * @return array<int,mixed>
	 */
	private static function candidates( string $kind ): array {
		$base = array(
			'limit' => -1,
			'type'  => 'shop_order',
		);
		switch ( $kind ) {
			case 'no_ffl':
				$query = array(
					'status'     => array( 'wc-processing', 'wc-on-hold' ),
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed key, admin only, cached.
						array(
							'key'   => OrderMeta::KEY_FFL_STATE,
							'value' => OrderMeta::STATE_NONE,
						),
					),
				);
				break;
			case 'serials':
				$query = array(
					'status'         => array( 'wc-completed' ),
					'date_completed' => '>' . ( time() - self::SERIAL_DAYS * DAY_IN_SECONDS ),
				);
				break;
			case 'copy':
				$query = array(
					'status'     => array( 'wc-processing' ),
					'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed key, admin only, cached.
						array(
							'key'     => OrderMeta::KEY_LICENSE,
							'value'   => '',
							'compare' => '!=',
						),
					),
				);
				break;
			default:
				return array();
		}
		// The posts order store rejects meta_query (a notice, then ignored): there
		// the status narrows and matches() checks the meta on each order.
		if ( ! self::hpos() ) {
			unset( $query['meta_query'] );
		}
		return (array) wc_get_orders( $base + $query );
	}

	private static function hpos(): bool {
		return class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
	}

	/** Pure over the order: does it belong to this kind? */
	public static function matches( string $kind, \WC_Order $order ): bool {
		switch ( $kind ) {
			case 'no_ffl':
				$items = $order->get_meta( '_ffl_shipment_items' );
				return OrderMeta::STATE_NONE === (string) $order->get_meta( OrderMeta::KEY_FFL_STATE )
					&& is_array( $items ) && array() !== $items;
			case 'serials':
				return self::missing_serials( $order );
			case 'copy':
				return self::missing_copy( $order );
		}
		return false;
	}

	/**
	 * A firearm line the store shipped with fewer serial numbers than its
	 * quantity. A pickup is handed over at the counter (its serials live in the
	 * POS), and a line a distributor shipped to the buyer never had a serial in
	 * the store's hands.
	 */
	private static function missing_serials( \WC_Order $order ): bool {
		if ( self::is_pickup( $order ) ) {
			return false;
		}
		$lanes = class_exists( '\FflCore\Dropship\ShipstationLanes' )
			? \FflCore\Dropship\ShipstationLanes::lanes( $order )
			: null;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			if ( null !== $lanes && \FflCore\Dropship\ShipstationLanes::is_dropship_line( $lanes, (int) $item->get_id() ) ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product || ! ProductMeta::is_firearm( $product ) ) {
				continue;
			}
			if ( count( Serials::normalize( $item->get_meta( Serials::META_KEY ) ) ) < (int) $item->get_quantity() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * In-store pickup: the order's dealer is the store's own pickup licence
	 * (checkout stores it like any dealer; there is no separate pickup flag).
	 */
	public static function is_pickup( \WC_Order $order ): bool {
		$pickup = self::license_key( (string) get_option( 'ffl_core_in_store_pickup_license', '' ) );
		return '' !== $pickup && self::license_key( (string) $order->get_meta( OrderMeta::KEY_LICENSE ) ) === $pickup;
	}

	/** A licence number compared loosely: letters and digits only, upper case. */
	private static function license_key( string $license ): string {
		return strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $license ) );
	}

	/**
	 * A dealer is set and nothing is on file for it. On a C&R order the
	 * customer's own licence upload is the copy (OrderScreen::render_ffl_copy()
	 * reads it the same way).
	 */
	private static function missing_copy( \WC_Order $order ): bool {
		$license = trim( (string) $order->get_meta( OrderMeta::KEY_LICENSE ) );
		if ( '' === $license || self::is_pickup( $order ) ) {
			return false;
		}
		if ( null !== ( new DocumentStorage() )->find_ffl_copy( $license ) ) {
			return false;
		}
		if ( 'yes' !== (string) $order->get_meta( OrderMeta::KEY_IS_CR ) ) {
			return true;
		}
		foreach ( (array) $order->get_meta( 'ffl_core_uploaded_documents' ) as $doc ) {
			if ( is_array( $doc ) && 'cr_license' === (string) ( $doc['doc_type'] ?? '' ) && '' !== (string) ( $doc['filename'] ?? '' ) ) {
				return false;
			}
		}
		return true;
	}
}
