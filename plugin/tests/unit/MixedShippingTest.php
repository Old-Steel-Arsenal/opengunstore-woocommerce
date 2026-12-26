<?php
/**
 * Mixed cart: the ShipStation split, the shopper's address and the cheaper
 * all-to-FFL drop-ship rate.
 */
declare( strict_types=1 );

use FflCore\MixedShipping;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';
require_once __DIR__ . '/../../opengunstore/includes/class-mixed-shipping.php';

final class MixedShippingTest extends TestCase {

	private function home(): array {
		return MixedShipping::home_address(
			array( 'address_1' => '9 Elm St', 'address_2' => 'Apt 2', 'city' => 'Plano', 'state' => 'TX', 'postcode' => '75024', 'phone' => '2145550100' ),
			'Jane',
			'Doe',
			'US'
		);
	}

	private function export(): array {
		return array(
			'order_id'               => 77,
			'requested_fulfillments' => array(
				array(
					'requested_fulfillment_id' => '',
					'ship_to'                  => array( 'company' => 'Acme Guns', 'address_line_1' => '1 Main St' ),
					'items'                    => array(
						array( 'line_item_id' => 10, 'product' => array( 'sku' => 'GUN' ) ),
						array( 'line_item_id' => 11, 'product' => array( 'sku' => 'MAG' ) ),
						array( 'line_item_id' => 12, 'description' => 'Fee' ),
					),
					'shipping_preferences'     => array( 'gift' => false ),
				),
			),
		);
	}

	public function test_home_address_needs_a_street(): void {
		$this->assertNull( MixedShipping::home_address( array( 'city' => 'Plano' ), 'Jane', 'Doe', 'US' ) );
		$this->assertSame( '9 Elm St', $this->home()['address_1'] );
		$this->assertSame( 'Jane', $this->home()['first_name'] );
	}

	public function test_split_sends_firearms_to_the_dealer_and_the_rest_home(): void {
		$out = MixedShipping::split_fulfillments( $this->export(), array( 10 ), $this->home(), 77 );
		[ $ffl, $home ] = $out['requested_fulfillments'];

		$this->assertSame( '77-ffl', $ffl['requested_fulfillment_id'] );
		$this->assertSame( array( 10, 12 ), array_column( $ffl['items'], 'line_item_id' ) );
		$this->assertSame( 'Acme Guns', $ffl['ship_to']['company'] );

		$this->assertSame( '77-home', $home['requested_fulfillment_id'] );
		$this->assertSame( array( 11 ), array_column( $home['items'], 'line_item_id' ) );
		$this->assertSame( 'Jane Doe', $home['ship_to']['name'] );
		$this->assertSame( '', $home['ship_to']['company'] );
		$this->assertSame( '9 Elm St', $home['ship_to']['address_line_1'] );
		$this->assertSame( 'TX', $home['ship_to']['state_province'] );
		$this->assertSame( 'US', $home['ship_to']['country_code'] );
		$this->assertSame( array( 'gift' => false ), $home['shipping_preferences'] );
	}

	public function test_no_split_when_nothing_goes_home(): void {
		$data = $this->export();
		// Every product line FFL-bound (e.g. the accessory went direct and is not exported).
		$this->assertSame( $data, MixedShipping::split_fulfillments( $data, array( 10, 11 ), $this->home(), 77 ) );
	}

	public function test_store_parcel_without_a_firearm_goes_home_whole(): void {
		// The gun ships from a distributor (not exported): the accessory must not follow the FFL address.
		$data = $this->export();
		unset( $data['requested_fulfillments'][0]['items'][0] );
		$out = MixedShipping::split_fulfillments( $data, array(), $this->home(), 77 );
		$this->assertCount( 1, $out['requested_fulfillments'] );
		$this->assertSame( '9 Elm St', $out['requested_fulfillments'][0]['ship_to']['address_line_1'] );
		$this->assertSame( '', $out['requested_fulfillments'][0]['ship_to']['company'] );
	}

	public function test_no_split_of_an_export_already_split(): void {
		$data = MixedShipping::split_fulfillments( $this->export(), array( 10 ), $this->home(), 77 );
		$this->assertSame( $data, MixedShipping::split_fulfillments( $data, array( 10 ), $this->home(), 77 ) );
	}

	public function test_ffl_rate_only_for_a_mixed_cart_going_all_to_the_ffl(): void {
		$eligible = array( 'mixed' => true, 'eligible' => true );
		$this->assertTrue( MixedShipping::ffl_rate_applies( $eligible, false ) );
		$this->assertFalse( MixedShipping::ffl_rate_applies( $eligible, true ) );
		$this->assertFalse( MixedShipping::ffl_rate_applies( array( 'mixed' => false, 'eligible' => false ), false ) );
		// Chose home but not allowed (ammo in a compliance state): all to the FFL, FFL rate.
		$this->assertTrue( MixedShipping::ffl_rate_applies( array( 'mixed' => true, 'eligible' => false ), true ) );
	}

	public function test_classify_blocks_home_when_a_non_firearm_must_go_to_an_ffl(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_compliance_states_v2'] = json_encode( array( 'ammunition' => array( 'CA' ), 'all_non_firearms' => array() ) );
		$gun  = new FflCoreCrFakeProduct( array( '_firearm_product' => 'yes' ), 1 );
		$ammo = new FflCoreCrFakeProduct( array( '_ammunition_product' => 'yes' ), 2 );
		$mag  = new FflCoreCrFakeProduct( array(), 3 );

		$yes = array( 'ffl' => true, 'mixed' => true, 'eligible' => true );
		$this->assertSame( $yes, MixedShipping::classify( array( $gun, $mag ), 'TX' ) );
		$this->assertSame( $yes, MixedShipping::classify( array( $gun, $ammo, $mag ), 'TX' ) );
		$this->assertSame( array( 'ffl' => true, 'mixed' => true, 'eligible' => false ), MixedShipping::classify( array( $gun, $ammo, $mag ), 'CA' ) );
		$this->assertSame( array( 'ffl' => false, 'mixed' => false, 'eligible' => false ), MixedShipping::classify( array( $mag ), 'TX' ) );
		// A service ships nowhere: gun + service is not a mixed shipment.
		$service = new class() extends WC_Product {
			public function get_meta( $key, $single = true ) { return ''; }
			public function get_parent_id(): int { return 0; }
			public function needs_shipping(): bool { return false; }
		};
		$this->assertSame( array( 'ffl' => true, 'mixed' => false, 'eligible' => false ), MixedShipping::classify( array( $gun, $service ), 'TX' ) );
		unset( $GLOBALS['__ffl_test_options']['ffl_core_compliance_states_v2'] );
	}

	public function test_pickup_and_cr_never_ship_home(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_in_store_pickup_license'] = '1-11-111-01-1A-11111';
		$this->assertTrue( MixedShipping::pickup_or_cr( array( 'license_number' => '1-11-111-01-1A-11111' ) ) );
		$this->assertTrue( MixedShipping::pickup_or_cr( array( 'is_cr' => true ) ) );
		$this->assertFalse( MixedShipping::pickup_or_cr( array( 'license_number' => '5-22-222-01-2B-22222' ) ) );
		$this->assertFalse( MixedShipping::pickup_or_cr( array() ) );
		unset( $GLOBALS['__ffl_test_options']['ffl_core_in_store_pickup_license'] );
	}

	/** WooCommerce announces the order before it charges the card, and empties the cart only once it is placed. */
	public function test_the_ship_home_choice_survives_a_declined_card(): void {
		$fire = static function ( string $hook ): void {
			foreach ( $GLOBALS['__ffl_test_hooks'][ $hook ] ?? array() as $row ) {
				( $row['callback'] )( new WC_Order() );
			}
		};
		FflCoreTestWc::install( array() );
		WC()->session = new FflCoreTestSession();
		ffl_test_reset_hooks();
		( new MixedShipping() )->register();
		try {
			MixedShipping::set_wants_home( true );
			$fire( 'woocommerce_store_api_checkout_order_processed' );
			$fire( 'woocommerce_checkout_order_processed' );
			$this->assertTrue( MixedShipping::wants_home(), 'the retry ships as the page still says' );
			$fire( 'woocommerce_cart_emptied' );
			$this->assertFalse( MixedShipping::wants_home(), 'the next cart starts from the default' );
		} finally {
			FflCoreTestWc::uninstall();
		}
	}

	public function test_only_classless_shippable_non_firearms_ride_home_from_the_store(): void {
		$make = static fn( string $class, bool $ships, bool $gun ) => new class( $class, $ships, $gun ) extends WC_Product {
			public function __construct( private string $c, private bool $s, private bool $g ) {}
			public function get_shipping_class() { return $this->c; }
			public function needs_shipping(): bool { return $this->s; }
			public function get_meta( $key, $single = true ) { return ( '_firearm_product' === $key && $this->g ) ? 'yes' : ''; }
			public function get_parent_id(): int { return 0; }
		};
		$this->assertTrue( MixedShipping::rides_home_from_store( $make( '', true, false ) ) );
		$this->assertFalse( MixedShipping::rides_home_from_store( $make( 'dropship-accessory', true, false ) ) );
		$this->assertFalse( MixedShipping::rides_home_from_store( $make( 'freeshipping', true, false ) ) );
		$this->assertFalse( MixedShipping::rides_home_from_store( $make( '', false, false ) ) );
		$this->assertFalse( MixedShipping::rides_home_from_store( $make( '', true, true ) ) );
	}

	public function test_antique_rides_as_a_gun_not_an_accessory(): void {
		// The POS pushes a pre-1899 antique with _firearm_product=no but _osa_serial set
		// (order #15306 was charged the accessory rate for one).
		$antique = new class() extends WC_Product {
			public function get_shipping_class() { return ''; }
			public function needs_shipping(): bool { return true; }
			public function get_meta( $key, $single = true ) { return '_osa_serial' === $key ? 'S87836' : 'no'; }
			public function get_parent_id(): int { return 0; }
		};
		$this->assertFalse( MixedShipping::rides_home_from_store( $antique ) );
	}

	public function test_antique_going_home_is_charged_as_a_gun_parcel_of_its_own(): void {
		$make    = static fn( array $meta ) => new class( $meta ) extends WC_Product {
			public function __construct( private array $m ) {}
			public function get_shipping_class() { return ''; }
			public function needs_shipping(): bool { return true; }
			public function get_meta( $key, $single = true ) { return $this->m[ $key ] ?? ''; }
			public function get_parent_id(): int { return 0; }
		};
		$antique   = $make( array( '_firearm_product' => 'no', '_osa_serial' => 'S87836' ) );
		$gun       = $make( array( '_firearm_product' => 'yes', '_osa_serial' => '123' ) );
		$accessory = $make( array() );
		$reset     = static fn() => ( new \ReflectionProperty( MixedShipping::class, 'class_ids' ) )->setValue( null, array() );
		try {
			$reset();
			$GLOBALS['__ffl_test_shipping_classes'] = array( 'dropship-accessory' => 153, 'antique-firearm' => 170 );
			// Home (the dealer-bound gun keeps the class-less charge): the antique pays the gun rate again.
			$this->assertSame( 170, MixedShipping::reclass_to( $antique, true, 153 ) );
			$this->assertSame( 0, MixedShipping::reclass_to( $gun, true, 153 ) );
			$this->assertSame( 153, MixedShipping::reclass_to( $accessory, true, 153 ) );
			// Not going home: the antique travels at the class-less gun rate.
			$this->assertSame( 0, MixedShipping::reclass_to( $antique, false, 153 ) );
			$this->assertSame( 153, MixedShipping::reclass_to( $accessory, false, 153 ) );
			// A store without the antique class: the accessory rate, never free.
			$reset();
			$GLOBALS['__ffl_test_shipping_classes'] = array( 'dropship-accessory' => 153 );
			$this->assertSame( 153, MixedShipping::reclass_to( $antique, true, 153 ) );
		} finally {
			unset( $GLOBALS['__ffl_test_shipping_classes'] );
			$reset();
		}
	}

	public function test_store_accessories_are_rated_as_accessories_when_nothing_goes_to_a_dealer(): void {
		$make = static fn( string $meta ) => new class( $meta ) extends WC_Product {
			public int $class_id = 0;
			public function __construct( private string $m ) {}
			public function get_shipping_class() { return ''; }
			public function needs_shipping(): bool { return true; }
			public function get_meta( $key, $single = true ) { return $key === $this->m ? 'yes' : ''; }
			public function get_parent_id(): int { return 0; }
			public function set_shipping_class_id( $id ): void { $this->class_id = (int) $id; }
		};
		// No live cart or session: nothing is going home.
		$GLOBALS['__ffl_test_wc'] = (object) array( 'cart' => null, 'session' => null, 'customer' => null );
		$rate = static function ( array $products ): array {
			$contents = array();
			foreach ( $products as $i => $p ) {
				$contents[ $i ] = array( 'data' => $p );
			}
			$out = MixedShipping::tag_packages( array( array( 'contents' => $contents, 'destination' => array( 'state' => 'TX' ) ) ) );
			return array_map( static fn( $row ) => $row['data']->class_id, $out[0]['contents'] );
		};
		// Accessory alone: accessory class.
		$this->assertSame( array( 153 ), $rate( array( $make( '' ) ) ) );
		// With class-less ammunition the accessory stays with it: one class-less charge, not two.
		$this->assertSame( array( 0, 0 ), $rate( array( $make( '' ), $make( '_ammunition_product' ) ) ) );
		// A firearm in the cart: everything travels with it, nothing re-classed.
		$this->assertSame( array( 0, 0 ), $rate( array( $make( '' ), $make( '_firearm_product' ) ) ) );
		// An antique (per-serial, no FFL) is rated as a gun, and the accessory travels with it.
		$this->assertSame( array( 0 ), $rate( array( $make( '_osa_serial' ) ) ) );
		$this->assertSame( array( 0, 0 ), $rate( array( $make( '' ), $make( '_osa_serial' ) ) ) );
		unset( $GLOBALS['__ffl_test_wc'] );
	}
}
