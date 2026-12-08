<?php
/**
 * `ffl-core/v1/orders/<id>/serials`: the POS names the gun for one unit.
 *
 * Staff can pick a web order's serial on the POS as well as on the Edit Order
 * screen. The POS writes its pick back here so the two never disagree: left
 * stale, the old value on the order would come back to the POS with the next
 * order update.
 *
 * Only the `firearm_serials` item meta changes. The order is not saved, so no
 * totals are recalculated (wc/v3's PUT with line_items would recalculate
 * taxes) and no order-updated webhook echoes the pick back. A private note
 * records it; nothing goes to the customer.
 *
 * Same authentication as the POS's other route: a WooCommerce REST key whose
 * user can manage WooCommerce, over HTTPS.
 *
 *   PUT { units: [ { item_id, index, serial } ], by? } → { serials: { item_id: [..] } }
 *
 * `serial` '' clears the unit. Every unit is checked before anything is
 * written; one bad unit refuses the whole request.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Pos;

use FflCore\ProductMeta;
use FflCore\Serials;

defined( 'ABSPATH' ) || exit;

final class SerialsRoute {

	public const NAMESPACE = 'ffl-core/v1';
	public const ROUTE     = '/orders/(?P<id>\d+)/serials';

	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'woocommerce_rest_is_request_to_rest_api', array( self::class, 'is_ours' ) );
	}

	public function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'put' ),
				'permission_callback' => array( ConnectionRoute::class, 'allowed' ),
			)
		);
	}

	/**
	 * Let WooCommerce authenticate this route with its REST keys.
	 *
	 * @param bool $is_rest_api_request WooCommerce's own answer.
	 */
	public static function is_ours( $is_rest_api_request ): bool {
		if ( $is_rest_api_request ) {
			return true;
		}
		$uri   = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only matched, never stored or printed.
		$route = '/' . self::NAMESPACE . '/orders/\d+/serials/?';
		// The path itself, or WordPress's own rest_route argument: never a match
		// somewhere else in the query string.
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( 1 === preg_match( '#/' . preg_quote( rest_get_url_prefix(), '#' ) . $route . '$#', rawurldecode( $path ) ) ) {
			return true;
		}
		parse_str( (string) wp_parse_url( $uri, PHP_URL_QUERY ), $query );
		return isset( $query['rest_route'] ) && is_string( $query['rest_route'] )
			&& 1 === preg_match( '#^' . $route . '$#', $query['rest_route'] );
	}

	/** @return \WP_REST_Response|\WP_Error */
	public function put( \WP_REST_Request $request ) {
		$order = wc_get_order( (int) $request->get_param( 'id' ) );
		if ( ! $order instanceof \WC_Order ) {
			return new \WP_Error( 'rest_not_found', __( 'Order not found.', 'opengunstore' ), array( 'status' => 404 ) );
		}
		$body  = (array) $request->get_json_params();
		$units = self::parse( $order, $body['units'] ?? null );
		if ( is_wp_error( $units ) ) {
			return $units;
		}

		$by      = isset( $body['by'] ) && is_string( $body['by'] ) ? substr( trim( sanitize_text_field( $body['by'] ) ), 0, 100 ) : '';
		$items   = $order->get_items();
		$stored  = array();
		$changed = array();
		$lines   = array();
		foreach ( $units as $unit ) {
			$id = $unit['item_id'];
			if ( ! array_key_exists( $id, $stored ) ) {
				$stored[ $id ] = Serials::stored_slots( wc_get_order_item_meta( $id, Serials::META_KEY, true ) );
			}
			$before = $stored[ $id ][ $unit['index'] ] ?? '';
			if ( trim( is_scalar( $before ) ? (string) $before : '' ) === $unit['serial'] ) {
				continue;
			}
			$stored[ $id ]  = Serials::with_slot( $stored[ $id ], $unit['index'], $unit['serial'] );
			$changed[ $id ] = true;
			$lines[]        = self::note_line( $items[ $id ], $unit );
		}
		foreach ( array_keys( $changed ) as $id ) {
			wc_update_order_item_meta( $id, Serials::META_KEY, $stored[ $id ] );
		}
		if ( $lines ) {
			$order->add_order_note(
				( '' !== $by
					/* translators: %s: the POS user who picked the gun */
					? sprintf( __( 'Serial numbers set on the POS by %s:', 'opengunstore' ), $by )
					: __( 'Serial numbers set on the POS:', 'opengunstore' ) )
				. "\n" . implode( "\n", $lines )
			);
		}

		$out = array();
		foreach ( array_keys( $stored ) as $id ) {
			$out[ $id ] = Serials::slots( Serials::stored_slots( wc_get_order_item_meta( $id, Serials::META_KEY, true ) ) );
		}
		return new \WP_REST_Response( array( 'serials' => $out ) );
	}

	/**
	 * The units to write, each checked against the order: its line item, a unit
	 * index the line has, and a serial of at most 50 characters.
	 *
	 * @param mixed $units the `units` value from the body
	 * @return array<int,array{item_id:int,index:int,serial:string}>|\WP_Error
	 */
	public static function parse( \WC_Order $order, $units ) {
		if ( ! is_array( $units ) || array() === $units ) {
			return new \WP_Error( 'rest_missing_param', __( 'Missing units.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		$items = $order->get_items();
		$out   = array();
		foreach ( $units as $unit ) {
			$item_id = is_array( $unit ) && isset( $unit['item_id'] ) && is_numeric( $unit['item_id'] ) ? (int) $unit['item_id'] : 0;
			$item    = $items[ $item_id ] ?? null;
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				return new \WP_Error( 'rest_invalid_param', __( 'That line is not on this order.', 'opengunstore' ), array( 'status' => 400 ) );
			}
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product || ! ProductMeta::is_gun( $product ) ) {
				return new \WP_Error( 'rest_invalid_param', __( 'That line is not a firearm.', 'opengunstore' ), array( 'status' => 400 ) );
			}
			$index = isset( $unit['index'] ) && is_numeric( $unit['index'] ) ? (int) $unit['index'] : -1;
			$held  = Serials::stored_slots( wc_get_order_item_meta( $item_id, Serials::META_KEY, true ) );
			if ( $index < 0 || $index >= max( (int) $item->get_quantity(), count( $held ) ) ) {
				return new \WP_Error( 'rest_invalid_param', __( 'That unit is not on this line.', 'opengunstore' ), array( 'status' => 400 ) );
			}
			// Required: '' clears the unit, so a missing key must not read as one.
			$raw    = array_key_exists( 'serial', $unit ) ? $unit['serial'] : null;
			$serial = ( is_string( $raw ) || is_numeric( $raw ) ) ? trim( sanitize_text_field( (string) $raw ) ) : null;
			if ( null === $serial || strlen( $serial ) > 50 ) {
				return new \WP_Error( 'rest_invalid_param', __( 'A serial number is at most 50 characters.', 'opengunstore' ), array( 'status' => 400 ) );
			}
			$out[] = array( 'item_id' => $item_id, 'index' => $index, 'serial' => $serial );
		}
		return $out;
	}

	/** @param array{item_id:int,index:int,serial:string} $unit */
	private static function note_line( \WC_Order_Item_Product $item, array $unit ): string {
		$name = $item->get_quantity() > 1
			/* translators: 1: product name, 2: unit number on the line */
			? sprintf( __( '%1$s, unit %2$d', 'opengunstore' ), $item->get_name(), $unit['index'] + 1 )
			: $item->get_name();
		return '' === $unit['serial']
			/* translators: %s: product name (and unit) */
			? sprintf( __( '%s: cleared', 'opengunstore' ), $name )
			: $name . ': ' . $unit['serial'];
	}
}
