<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../opengunstore/includes/class-product-addon.php';
require_once __DIR__ . '/../../opengunstore/public/class-product-addon-cart.php';

use FflCore\ProductAddonCart;

final class ProductAddonCartTest extends TestCase {

	/** @return array<int, array{name:string, price:float}> */
	private function configured(): array {
		return array(
			array( 'name' => 'Handpick', 'price' => 50.0 ),
			array( 'name' => 'Gift wrap', 'price' => 10.0 ),
		);
	}

	public function test_selected_items_picks_by_index(): void {
		$this->assertSame(
			array( array( 'name' => 'Handpick', 'price' => 50.0 ) ),
			ProductAddonCart::selected_items( $this->configured(), array( 0 ) )
		);
	}

	public function test_selected_items_ignores_out_of_range_and_duplicates(): void {
		$this->assertSame(
			array( array( 'name' => 'Gift wrap', 'price' => 10.0 ) ),
			ProductAddonCart::selected_items( $this->configured(), array( 1, 1, 9, -1 ) )
		);
	}

	public function test_selected_items_uses_configured_price_only(): void {
		// Indices select; prices always come from the configured list (never the client).
		$selected = ProductAddonCart::selected_items( $this->configured(), array( 0, 1 ) );
		$this->assertSame( 60.0, ProductAddonCart::addons_total( $selected ) );
	}

	public function test_selected_items_empty_when_no_indices(): void {
		$this->assertSame( array(), ProductAddonCart::selected_items( $this->configured(), array() ) );
	}

	public function test_addons_total_sums_prices(): void {
		$this->assertSame( 60.0, ProductAddonCart::addons_total( array( array( 'price' => 50 ), array( 'price' => 10 ) ) ) );
		$this->assertSame( 0.0, ProductAddonCart::addons_total( array() ) );
	}

	public function test_unit_price_adds_base_and_addons(): void {
		$this->assertSame( 160.0, ProductAddonCart::unit_price( 100.0, array( array( 'price' => 50 ), array( 'price' => 10 ) ) ) );
		$this->assertSame( 100.0, ProductAddonCart::unit_price( 100.0, array() ) );
	}
}
