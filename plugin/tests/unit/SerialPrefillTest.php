<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../opengunstore/includes/class-serial-prefill.php';

use FflCore\SerialPrefill;

// Stub WC_Product when running outside WooCommerce so the FakeProduct double can
// extend it and thus satisfy ProductMeta::is_firearm( \WC_Product $product ).
if ( ! class_exists( '\WC_Product' ) ) {
	class WC_Product {}
}

/** Minimal product double exposing the two methods the pre-fill reads. */
final class FakeProduct extends \WC_Product {
	public function __construct( private string $sku, private string $firearm = 'yes' ) {}
	public function get_sku(): string { return $this->sku; }
	public function get_meta( string $key ) { return '_firearm_product' === $key ? $this->firearm : ''; }
}

final class SerialPrefillTest extends TestCase {

	public function test_returns_serial_array_for_firearm_sku(): void {
		$p = new FakeProduct( 'AR15::SN-XYZ' );
		$this->assertSame( array( 'SN-XYZ' ), SerialPrefill::serials_meta_for_product( $p, '' ) );
	}

	public function test_null_when_already_set(): void {
		$p = new FakeProduct( 'AR15::SN-XYZ' );
		$this->assertNull( SerialPrefill::serials_meta_for_product( $p, array( 'SN-EXISTING' ) ) );
	}

	public function test_null_for_non_firearm(): void {
		$p = new FakeProduct( 'AR15::SN-XYZ', 'no' );
		$this->assertNull( SerialPrefill::serials_meta_for_product( $p, '' ) );
	}

	public function test_null_for_plain_sku(): void {
		$p = new FakeProduct( 'GLOCK-19' );
		$this->assertNull( SerialPrefill::serials_meta_for_product( $p, '' ) );
	}
}
