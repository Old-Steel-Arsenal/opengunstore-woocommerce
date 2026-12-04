<?php
/**
 * Cart Classifier: splits an order's items into FFL-required vs. regular.
 *
 * Used at order-create to persist a deterministic breakdown to order meta
 * (_ffl_shipment_items, _regular_shipment_items, _order_shipment_type) so the
 * rest of the plugin can render mixed-cart UI and split shipments without
 * recomputing per-request.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore;

defined( 'ABSPATH' ) || exit;

final class CartClassifier {

	public function classify_order( \WC_Order $order ): array {
		$ffl = array();
		$regular = array();
		$ship_state = $order->get_shipping_state() ?: $order->get_billing_state();
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			$entry = array(
				'product_id' => $product->get_id(),
				'name'       => $item->get_name(),
				'sku'        => $product->get_sku(),
				'qty'        => $item->get_quantity(),
				'line_total' => (float) $item->get_total(),
			);
			if ( $this->item_requires_ffl( $product, (string) $ship_state ) ) {
				$ffl[] = $entry;
			} else {
				$regular[] = $entry;
			}
		}
		return array(
			'ffl_items'     => $ffl,
			'regular_items' => $regular,
			'shipment_type' => $this->shipment_type( $ffl, $regular ),
		);
	}

	public function item_requires_ffl( \WC_Product $product, string $ship_state ): bool {
		if ( ProductMeta::is_firearm( $product ) ) {
			return true;
		}
		$compliance = $this->get_compliance_states();
		if ( ProductMeta::is_ammunition( $product ) && in_array( $ship_state, $compliance['ammunition'] ?? array(), true ) ) {
			return true;
		}
		if ( in_array( $ship_state, $compliance['all_non_firearms'] ?? array(), true ) ) {
			return true;
		}
		return false;
	}

	private function shipment_type( array $ffl, array $regular ): string {
		if ( ! empty( $ffl ) && ! empty( $regular ) ) {
			return 'mixed';
		}
		if ( ! empty( $ffl ) ) {
			return 'ffl_only';
		}
		return 'regular_only';
	}

	private function get_compliance_states(): array {
		$raw = get_option( 'ffl_core_compliance_states_v2', '' );
		if ( is_string( $raw ) && $raw !== '' ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				return $decoded;
			}
		}
		$alt = get_option( 'ffl_core_compliance_states', array() );
		$bucket = array( 'ammunition' => array(), 'all_non_firearms' => array() );
		if ( is_array( $alt ) ) {
			foreach ( $alt as $row ) {
				if ( isset( $row['code'], $row['type'] ) && isset( $bucket[ $row['type'] ] ) ) {
					$bucket[ $row['type'] ][] = $row['code'];
				}
			}
		}
		return $bucket;
	}
}
