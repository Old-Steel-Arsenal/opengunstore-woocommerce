<?php
/**
 * Double for the ShipStation integration's Order_Util.
 *
 * Lives in its own file because it is namespaced: a test file that mixes
 * top-level declare/use/require_once with a braced `namespace X { … }` block
 * is a PHP parse error, and the unbraced form would capture the whole file.
 *
 * Tests set Order_Util::$count to the number of shippable items on the order
 * under test.
 */

declare( strict_types=1 );

namespace WooCommerce\Shipping\ShipStation;

if ( ! class_exists( '\WooCommerce\Shipping\ShipStation\Order_Util' ) ) {
	class Order_Util {
		public static int $count = 0;

		public static function order_items_to_ship_count( $order ): int {
			return self::$count;
		}
	}
}
