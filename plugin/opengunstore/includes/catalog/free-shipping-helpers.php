<?php
/**
 * Global helper for the Free Shipping badge (global namespace on purpose,
 * same pattern as condition-helpers.php: themes/templates call plain
 * functions, the namespaced class stays an implementation detail).
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'ffl_core_product_ships_free' ) ) {
	/**
	 * Whether a product ships free (shipping class check).
	 *
	 * @param mixed $product WC_Product (anything else returns false).
	 */
	function ffl_core_product_ships_free( $product ): bool {
		return \FflCore\Catalog\FreeShippingBadge::ships_free( $product );
	}
}
