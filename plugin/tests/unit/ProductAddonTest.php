<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../opengunstore/includes/class-product-addon.php';

use FflCore\ProductAddon;

// Stub WC_Product when running outside WooCommerce so the double can extend it
// and satisfy ProductAddon::for_product( \WC_Product $product ).
if ( ! class_exists( '\WC_Product' ) ) {
	class WC_Product {}
}

/** Minimal product double returning a fixed meta value for any key. */
final class AddonFakeProduct extends \WC_Product {
	/** @param mixed $meta */
	public function __construct( private $meta ) {}
	public function get_meta( $key = '', $single = true, $context = 'view' ) { return $this->meta; }
}

final class ProductAddonTest extends TestCase {

	public function test_sanitize_rows_keeps_valid_rows(): void {
		$out = ProductAddon::sanitize_rows(
			array(
				array( 'name' => 'Handpick', 'price' => '50' ),
				array( 'name' => 'Gift wrap', 'price' => 10.5 ),
			)
		);
		$this->assertSame(
			array(
				array( 'name' => 'Handpick', 'price' => 50.0 ),
				array( 'name' => 'Gift wrap', 'price' => 10.5 ),
			),
			$out
		);
	}

	public function test_drops_rows_with_empty_or_whitespace_name(): void {
		$out = ProductAddon::sanitize_rows(
			array(
				array( 'name' => '   ', 'price' => '5' ),
				array( 'name' => '', 'price' => '5' ),
				array( 'price' => '5' ),
				array( 'name' => 'Keep', 'price' => '1' ),
			)
		);
		$this->assertSame( array( array( 'name' => 'Keep', 'price' => 1.0 ) ), $out );
	}

	public function test_negative_and_non_numeric_price_clamped_to_zero(): void {
		$out = ProductAddon::sanitize_rows(
			array(
				array( 'name' => 'A', 'price' => '-5' ),
				array( 'name' => 'B', 'price' => 'abc' ),
				array( 'name' => 'C' ),
			)
		);
		$this->assertSame(
			array(
				array( 'name' => 'A', 'price' => 0.0 ),
				array( 'name' => 'B', 'price' => 0.0 ),
				array( 'name' => 'C', 'price' => 0.0 ),
			),
			$out
		);
	}

	public function test_skips_non_array_rows_and_reindexes(): void {
		$out = ProductAddon::sanitize_rows(
			array(
				'x' => array( 'name' => 'A', 'price' => '1' ),
				'y' => 'not-an-array',
				'z' => array( 'name' => 'B', 'price' => '2' ),
			)
		);
		$this->assertSame(
			array(
				array( 'name' => 'A', 'price' => 1.0 ),
				array( 'name' => 'B', 'price' => 2.0 ),
			),
			$out
		);
	}

	public function test_for_product_returns_stored_list(): void {
		$rows = array( array( 'name' => 'Handpick', 'price' => 50.0 ) );
		$this->assertSame( $rows, ProductAddon::for_product( new AddonFakeProduct( $rows ) ) );
	}

	public function test_for_product_non_array_meta_returns_empty(): void {
		$this->assertSame( array(), ProductAddon::for_product( new AddonFakeProduct( '' ) ) );
		$this->assertSame( array(), ProductAddon::for_product( new AddonFakeProduct( null ) ) );
	}
}
