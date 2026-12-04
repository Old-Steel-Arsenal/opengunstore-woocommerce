<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';

use FflCore\ShippingOverride;

final class ShippingOverrideTest extends TestCase {

	private function ffl( array $over = array() ): array {
		return array_merge(
			array(
				'license_name'   => 'ACME GUNS LLC',
				'trade_name'     => '',
				'premise_street' => '123 Main St',
				'premise_city'   => 'Austin',
				'premise_state'  => 'TX',
				'premise_zip'    => '78701',
				'phone'          => '5125551234',
			),
			$over
		);
	}

	public function test_ffl_only_returns_address_fields(): void {
		$plan = ShippingOverride::plan( $this->ffl(), 'ffl_only', 'ffl_only' );
		$this->assertIsArray( $plan );
		$this->assertSame( '123 Main St', $plan['address_1'] );
		$this->assertSame( 'Austin', $plan['city'] );
		$this->assertSame( 'TX', $plan['state'] );
		$this->assertSame( '78701', $plan['postcode'] );
		$this->assertSame( '5125551234', $plan['phone'] );
	}

	public function test_company_falls_back_to_license_name_when_no_trade_name(): void {
		$plan = ShippingOverride::plan( $this->ffl(), 'ffl_only', 'ffl_only' );
		$this->assertSame( 'ACME GUNS LLC', $plan['company'] );
	}

	public function test_company_uses_trade_name_when_present(): void {
		$plan = ShippingOverride::plan( $this->ffl( array( 'trade_name' => 'Acme Storefront' ) ), 'ffl_only', 'ffl_only' );
		$this->assertSame( 'Acme Storefront', $plan['company'] );
	}

	public function test_customer_name_is_not_overridden(): void {
		$plan = ShippingOverride::plan( $this->ffl(), 'ffl_only', 'ffl_only' );
		$this->assertArrayNotHasKey( 'first_name', $plan );
		$this->assertArrayNotHasKey( 'last_name', $plan );
	}

	public function test_address_2_is_cleared(): void {
		// Customer may have entered an apartment number we must not keep.
		$plan = ShippingOverride::plan( $this->ffl(), 'ffl_only', 'ffl_only' );
		$this->assertArrayHasKey( 'address_2', $plan );
		$this->assertSame( '', $plan['address_2'] );
	}

	public function test_regular_only_never_overrides(): void {
		$this->assertNull( ShippingOverride::plan( $this->ffl(), 'regular_only', 'ffl_only' ) );
		$this->assertNull( ShippingOverride::plan( $this->ffl(), 'regular_only', 'always' ) );
	}

	public function test_mixed_keeps_customer_address_in_ffl_only_mode(): void {
		$this->assertNull( ShippingOverride::plan( $this->ffl(), 'mixed', 'ffl_only' ) );
	}

	public function test_mixed_overrides_in_always_mode(): void {
		$plan = ShippingOverride::plan( $this->ffl(), 'mixed', 'always' );
		$this->assertIsArray( $plan );
		$this->assertSame( '123 Main St', $plan['address_1'] );
	}

	public function test_empty_premise_street_skips_override(): void {
		// In-store pickup selects a license but carries no premise address —
		// must not wipe the customer's existing shipping address.
		$plan = ShippingOverride::plan( $this->ffl( array( 'premise_street' => '' ) ), 'ffl_only', 'always' );
		$this->assertNull( $plan );
	}

	public function test_missing_keys_are_tolerated(): void {
		$plan = ShippingOverride::plan(
			array( 'premise_street' => '500 Oak Ave', 'license_name' => 'Solo FFL' ),
			'ffl_only',
			'ffl_only'
		);
		$this->assertSame( '500 Oak Ave', $plan['address_1'] );
		$this->assertSame( 'Solo FFL', $plan['company'] );
		$this->assertSame( '', $plan['city'] );
		$this->assertSame( '', $plan['phone'] );
	}
}
