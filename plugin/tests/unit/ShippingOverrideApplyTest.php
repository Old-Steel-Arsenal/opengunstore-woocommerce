<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) {
		return $GLOBALS['__ffl_test_options'][ $name ] ?? $default;
	}
}

if ( ! class_exists( 'WC_Order' ) ) {
	/** Minimal WC_Order stub recording shipping setter calls. */
	class WC_Order {
		public array $shipping = array();
		public function set_shipping_company( $v ): void { $this->shipping['company'] = $v; }
		public function set_shipping_address_1( $v ): void { $this->shipping['address_1'] = $v; }
		public function set_shipping_address_2( $v ): void { $this->shipping['address_2'] = $v; }
		public function set_shipping_city( $v ): void { $this->shipping['city'] = $v; }
		public function set_shipping_state( $v ): void { $this->shipping['state'] = $v; }
		public function set_shipping_postcode( $v ): void { $this->shipping['postcode'] = $v; }
		public function set_shipping_phone( $v ): void { $this->shipping['phone'] = $v; }
	}
}

require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';

use FflCore\ShippingOverride;

final class ShippingOverrideApplyTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array();
	}

	private function ffl(): array {
		return array(
			'license_name'   => 'ACME GUNS LLC',
			'trade_name'     => 'Acme Storefront',
			'premise_street' => '123 Main St',
			'premise_city'   => 'Austin',
			'premise_state'  => 'TX',
			'premise_zip'    => '78701',
			'phone'          => '5125551234',
		);
	}

	public function test_mode_defaults_to_ffl_only(): void {
		$this->assertSame( ShippingOverride::MODE_FFL_ONLY, ShippingOverride::mode() );
	}

	public function test_mode_reads_always_from_option(): void {
		$GLOBALS['__ffl_test_options'][ ShippingOverride::OPTION_MODE ] = ShippingOverride::MODE_ALWAYS;
		$this->assertSame( ShippingOverride::MODE_ALWAYS, ShippingOverride::mode() );
	}

	public function test_unknown_option_value_normalizes_to_ffl_only(): void {
		$GLOBALS['__ffl_test_options'][ ShippingOverride::OPTION_MODE ] = 'garbage';
		$this->assertSame( ShippingOverride::MODE_FFL_ONLY, ShippingOverride::mode() );
	}

	public function test_apply_writes_ffl_address_for_ffl_only_order(): void {
		$order   = new WC_Order();
		$changed = ShippingOverride::apply_to_order( $order, $this->ffl(), 'ffl_only' );
		$this->assertTrue( $changed );
		$this->assertSame( 'Acme Storefront', $order->shipping['company'] );
		$this->assertSame( '123 Main St', $order->shipping['address_1'] );
		$this->assertSame( '', $order->shipping['address_2'] );
		$this->assertSame( 'Austin', $order->shipping['city'] );
		$this->assertSame( 'TX', $order->shipping['state'] );
		$this->assertSame( '78701', $order->shipping['postcode'] );
		$this->assertSame( '5125551234', $order->shipping['phone'] );
	}

	public function test_apply_is_noop_for_regular_only_order(): void {
		$order   = new WC_Order();
		$changed = ShippingOverride::apply_to_order( $order, $this->ffl(), 'regular_only' );
		$this->assertFalse( $changed );
		$this->assertSame( array(), $order->shipping );
	}

	public function test_apply_keeps_customer_address_for_mixed_in_default_mode(): void {
		$order   = new WC_Order();
		$changed = ShippingOverride::apply_to_order( $order, $this->ffl(), 'mixed' );
		$this->assertFalse( $changed );
		$this->assertSame( array(), $order->shipping );
	}

	public function test_apply_overrides_mixed_when_mode_is_always(): void {
		$GLOBALS['__ffl_test_options'][ ShippingOverride::OPTION_MODE ] = ShippingOverride::MODE_ALWAYS;
		$order   = new WC_Order();
		$changed = ShippingOverride::apply_to_order( $order, $this->ffl(), 'mixed' );
		$this->assertTrue( $changed );
		$this->assertSame( '123 Main St', $order->shipping['address_1'] );
	}
}
