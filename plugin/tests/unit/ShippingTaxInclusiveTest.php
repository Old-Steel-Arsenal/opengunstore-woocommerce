<?php
/**
 * ShippingTaxInclusive: the S-inclusive split (CPA ruling 2026-09-26 row 3),
 * rate pinning + switch (Texas only), the recalculation guards, and the
 * display rewrites (Store API cart, cart rows, order rows, Track an Order).
 */
declare( strict_types=1 );

use FflCore\ShippingTaxInclusive;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'FFL_CORE_VERSION' ) ) { define( 'FFL_CORE_VERSION', 'test' ); }
require_once __DIR__ . '/../WcStubs.php';

if ( ! function_exists( 'wc_price' ) ) {
	function wc_price( $amount, $args = array() ) { return ( (float) $amount < 0 ? '-' : '' ) . '$' . number_format( abs( (float) $amount ), 2 ); }
}
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $s ) { return $s; }
}
// Same body as SellSubmissionTest's guarded copy.
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $title ): string {
		return strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9]+/', '-', (string) $title ), '-' ) );
	}
}
if ( ! class_exists( 'WC_Tax' ) ) {
	class WC_Tax {
		public static function _get_tax_rate( $id ) { return $GLOBALS['__ffl_test_tax_rates'][ (int) $id ] ?? array(); }
		/** The rates a test says apply at $location['state']. */
		public static function find_shipping_rates( $location = array() ) { return $GLOBALS['__ffl_test_ship_rates'][ $location['state'] ?? '' ] ?? array(); }
		public static function calc_tax( $price, $rates, $incl = false ) {
			$out = array();
			foreach ( $rates as $id => $r ) { $out[ $id ] = (float) $price * (float) $r['rate'] / 100; }
			return $out;
		}
	}
}
if ( ! class_exists( 'WC_Shipping_Rate' ) ) {
	class WC_Shipping_Rate {
		private array $meta = array();
		public function __construct( public string $id = '', public string $label = '', public $cost = 0, public array $taxes = array() ) {}
		public function get_cost() { return $this->cost; }
		public function set_cost( $c ): void { $this->cost = $c; }
		public function get_taxes(): array { return $this->taxes; }
		public function set_taxes( $t ): void { $this->taxes = $t; }
		public function get_shipping_tax(): float { return (float) array_sum( $this->taxes ); }
		public function get_label(): string { return $this->label; }
		public function get_meta_data(): array { return $this->meta; }
		public function add_meta_data( $k, $v ): void { $this->meta[ $k ] = $v; }
	}
}
if ( ! class_exists( 'WC_Order_Item_Shipping' ) ) {
	class WC_Order_Item_Shipping {
		public function __construct( public $total = 0, public array $taxes = array(), public array $meta = array() ) {}
		public function get_total() { return $this->total; }
		public function set_total( $t ): void { $this->total = $t; }
		public function get_taxes(): array { return array( 'total' => $this->taxes ); }
		public function set_taxes( $t ): void { $this->taxes = is_array( $t ) ? ( $t['total'] ?? array() ) : array(); }
		public function get_meta( $k, $single = true ) { return $this->meta[ $k ] ?? ''; }
		public function update_meta_data( $k, $v ): void { $this->meta[ $k ] = $v; }
		public function delete_meta_data( $k ): void { unset( $this->meta[ $k ] ); }
	}
}
if ( ! class_exists( 'WC_Cart' ) ) {
	class WC_Cart {
		public bool $incl = false;
		public array $methods = array();
		public float $taxes_total = 0.0;
		public function display_prices_including_tax(): bool { return $this->incl; }
		public function get_shipping_methods(): array { return $this->methods; }
		public function get_taxes_total( $compound = true, $display = true ) { return $this->taxes_total; }
	}
}

final class StiFakeOrder extends \WC_Order {
	public array $ship_items  = array();
	public float $ship_total  = 0.0;
	public array $tax_totals  = array();
	public float $tax_total   = 0.0;
	public float $order_total = 758.36;
	public function get_items( $types = 'line_item' ): array { return 'shipping' === $types ? $this->ship_items : array(); }
	public function get_currency(): string { return 'USD'; }
	public function get_shipping_total() { return $this->ship_total; }
	public function set_shipping_total( $v ): void { $this->ship_total = (float) $v; }
	public function get_tax_totals(): array { return $this->tax_totals; }
	public function get_total_tax() { return $this->tax_total; }
	public function get_total() { return $this->order_total; }
	public function set_total( $v ): void { $this->order_total = (float) $v; }
	public function get_subtotal() { return 658.99; }
	public function get_total_discount() { return 0; }
	public function get_shipping_method(): string { return 'Standard Insured'; }
}

final class StiFakeRoute {
	public function __construct( private string $route ) {}
	public function get_route(): string { return $this->route; }
}

final class ShippingTaxInclusiveTest extends TestCase {

	private const TX = array( 'country' => 'US', 'state' => 'TX', 'postcode' => '78701', 'city' => 'Austin', 'tax_class' => '' );
	private const FL = array( 'country' => 'US', 'state' => 'FL', 'postcode' => '33101', 'city' => 'Miami', 'tax_class' => '' );
	private const CA = array( 'country' => 'US', 'state' => 'CA', 'postcode' => '90001', 'city' => 'LA', 'tax_class' => '' );

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array( 'woocommerce_tax_display_cart' => 'excl', 'woocommerce_tax_total_display' => 'itemized' );
		// Never vary a row between tests: rate rows are memoized per request.
		$GLOBALS['__ffl_test_tax_rates'] = array(
			1 => array( 'tax_rate' => '8.2500', 'tax_rate_compound' => 0, 'tax_rate_state' => 'TX' ),
			2 => array( 'tax_rate' => '6.2500', 'tax_rate_compound' => 0, 'tax_rate_state' => 'TX' ),
			3 => array( 'tax_rate' => '2.0000', 'tax_rate_compound' => 0, 'tax_rate_state' => 'TX' ),
			5 => array( 'tax_rate' => '7.2500', 'tax_rate_compound' => 0, 'tax_rate_state' => 'CA' ),
			9 => array( 'tax_rate' => '1.0000', 'tax_rate_compound' => 1, 'tax_rate_state' => 'TX' ),
		);
		$GLOBALS['__ffl_test_ship_rates'] = array( 'CA' => array( 5 => array( 'rate' => 7.25 ) ) );
		FflCoreTestWc::install( array() );
	}

	protected function tearDown(): void {
		FflCoreTestWc::uninstall();
	}

	/* --- formula -------------------------------------------------------- */

	/** @return array<string,array{float,array<int,float>,array<int,float>,string}> */
	public static function cents_table(): array {
		return array(
			'45'          => array( 45.0, array( 1 => 8.25 ), array( 1 => 3.43 ), '41.57' ),
			'34.99'       => array( 34.99, array( 1 => 8.25 ), array( 1 => 2.67 ), '32.32' ),
			'29.99'       => array( 29.99, array( 1 => 8.25 ), array( 1 => 2.29 ), '27.70' ),
			'24.99'       => array( 24.99, array( 1 => 8.25 ), array( 1 => 1.90 ), '23.09' ),
			'30'          => array( 30.0, array( 1 => 8.25 ), array( 1 => 2.29 ), '27.71' ),
			'60'          => array( 60.0, array( 1 => 8.25 ), array( 1 => 4.57 ), '55.43' ),
			'16.99 (from S, not net)' => array( 16.99, array( 1 => 8.25 ), array( 1 => 1.29 ), '15.70' ),
			'split 45'    => array( 45.0, array( 2 => 6.25, 3 => 2.0 ), array( 2 => 2.60, 3 => 0.83 ), '41.57' ),
			'split 29.99' => array( 29.99, array( 2 => 6.25, 3 => 2.0 ), array( 2 => 1.73, 3 => 0.55 ), '27.71' ),
		);
	}

	/** @dataProvider cents_table */
	public function test_pin_matches_cpa_table( float $s, array $percents, array $taxes, string $cost ): void {
		$pin = ShippingTaxInclusive::pin( $s, $percents );
		$this->assertSame( $taxes, $pin['taxes'] );
		$this->assertSame( $cost, $pin['cost'] );
		$this->assertSame( (int) round( $s * 100 ), (int) round( ( (float) $pin['cost'] + array_sum( $pin['taxes'] ) ) * 100 ), 'S is conserved' );
	}

	public function test_pin_conserves_s_for_every_cent_10_to_70(): void {
		for ( $c = 1000; $c <= 7000; $c++ ) {
			$pin = ShippingTaxInclusive::pin( $c / 100, array( 1 => 8.25 ) );
			$this->assertSame( $c, (int) round( ( (float) $pin['cost'] + array_sum( $pin['taxes'] ) ) * 100 ) );
		}
	}

	/* --- rates ---------------------------------------------------------- */

	private static function taxed_rate( float $cost = 45.0, array $taxes = array( 1 => 3.71 ) ): WC_Shipping_Rate {
		return new WC_Shipping_Rate( 'flat_rate:3', 'Standard Insured', $cost, $taxes );
	}

	public function test_package_rates_pins_taxed_rate(): void {
		$rate = self::taxed_rate();
		ShippingTaxInclusive::pin_package_rates( array( 'flat_rate:3' => $rate ) );
		$this->assertSame( '41.57', $rate->get_cost() );
		$this->assertSame( array( 1 => 3.43 ), $rate->get_taxes() );
		$this->assertSame( '45.00', $rate->get_meta_data()[ ShippingTaxInclusive::META ] );
		$this->assertSame( '41.57', $rate->get_meta_data()[ ShippingTaxInclusive::META_NET ] );

		// Idempotent: a second pass leaves it alone.
		ShippingTaxInclusive::pin_package_rates( array( $rate ) );
		$this->assertSame( '41.57', $rate->get_cost() );
	}

	public function test_package_rates_leaves_untaxed_compound_non_texas_and_switched_off(): void {
		$fl = self::taxed_rate( 45.0, array() );
		ShippingTaxInclusive::pin_package_rates( array( $fl ) );
		$this->assertSame( 45.0, $fl->get_cost() );
		$this->assertSame( array(), $fl->get_meta_data() );

		$compound = self::taxed_rate( 45.0, array( 1 => 3.71, 9 => 0.49 ) );
		ShippingTaxInclusive::pin_package_rates( array( $compound ) );
		$this->assertSame( 45.0, $compound->get_cost() );

		// The ruling is Texas-only: a California rate that taxes shipping is left alone.
		$ca = self::taxed_rate( 45.0, array( 5 => 3.26 ) );
		ShippingTaxInclusive::pin_package_rates( array( $ca ) );
		$this->assertSame( 45.0, $ca->get_cost() );
		$this->assertSame( array( 5 => 3.26 ), $ca->get_taxes() );
		$this->assertSame( array(), $ca->get_meta_data() );

		$GLOBALS['__ffl_test_options'][ ShippingTaxInclusive::OPTION ] = '';
		$off = self::taxed_rate();
		ShippingTaxInclusive::pin_package_rates( array( $off ) );
		$this->assertSame( 45.0, $off->get_cost() );
		$this->assertSame( array( 1 => 3.71 ), $off->get_taxes() );
		$this->assertSame( array(), $off->get_meta_data() );
	}

	public function test_switch_defaults_on(): void {
		$this->assertTrue( ShippingTaxInclusive::enabled() );
		$GLOBALS['__ffl_test_options'][ ShippingTaxInclusive::OPTION ] = '1';
		$this->assertTrue( ShippingTaxInclusive::enabled() );
		$GLOBALS['__ffl_test_options'][ ShippingTaxInclusive::OPTION ] = '';
		$this->assertFalse( ShippingTaxInclusive::enabled() );
	}

	/* --- recalculation -------------------------------------------------- */

	private static function line( string $total, array $taxes, string $gross = '45.00', ?string $net = '41.57' ): WC_Order_Item_Shipping {
		$meta = array( ShippingTaxInclusive::META => $gross );
		if ( null !== $net ) {
			$meta[ ShippingTaxInclusive::META_NET ] = $net;
		}
		return new WC_Order_Item_Shipping( $total, $taxes, $meta );
	}

	private static function order_with( WC_Order_Item_Shipping $item, float $ship_total, float $order_total ): StiFakeOrder {
		$order              = new StiFakeOrder();
		$order->ship_items  = array( $item );
		$order->ship_total  = $ship_total;
		$order->order_total = $order_total;
		return $order;
	}

	public function test_repin_restores_taxes_from_s(): void {
		// WooCommerce recomputed 15.70 × 8.25% = 1.30; the pin says 1.29.
		$item = self::line( '15.70', array( 1 => 1.30 ), '16.99', '15.70' );
		ShippingTaxInclusive::repin_order_item( $item, self::TX );
		$this->assertSame( array( 1 => 1.29 ), $item->taxes );
		$this->assertSame( '15.70', $item->total );
		$this->assertSame( '16.99', $item->get_meta( ShippingTaxInclusive::META ) );
	}

	public function test_repin_follows_a_different_texas_rate_and_keeps_s(): void {
		// Address override to a 6.25% Texas locale: WooCommerce taxed the old net.
		$item = self::line( '41.57', array( 2 => 2.60 ) );
		ShippingTaxInclusive::repin_order_item( $item, self::TX );
		$this->assertSame( array( 2 => 2.65 ), $item->taxes );
		$this->assertSame( '42.35', $item->total );
		$this->assertSame( '42.35', $item->get_meta( ShippingTaxInclusive::META_NET ) );
		$this->assertSame( '45.00', $item->get_meta( ShippingTaxInclusive::META ) );

		// calculate_totals() summed shipping before taxes: the order is re-summed.
		$order = self::order_with( $item, 41.57, 757.58 ); // what WC set: old net + new tax
		ShippingTaxInclusive::settle_order( true, $order );
		$this->assertSame( 42.35, $order->ship_total );
		$this->assertSame( 758.36, round( $order->order_total, 2 ) ); // 658.99 + 42.35 + 54.37 + 2.65
		ShippingTaxInclusive::settle_order( true, $order ); // idempotent
		$this->assertSame( 42.35, $order->ship_total );
	}

	public function test_moved_out_of_texas_goes_back_to_s_and_re_pins_on_return(): void {
		// FL: WooCommerce found no shipping tax.
		$item = self::line( '41.57', array() );
		ShippingTaxInclusive::repin_order_item( $item, self::FL );
		$this->assertSame( '45.00', $item->total );
		$this->assertSame( '45.00', $item->get_meta( ShippingTaxInclusive::META_NET ) );
		$this->assertSame( '45.00', $item->get_meta( ShippingTaxInclusive::META ), 'kept for a later re-pin' );
		$order = self::order_with( $item, 41.57, 658.99 + 41.57 );
		ShippingTaxInclusive::settle_order( true, $order );
		$this->assertSame( 45.0, $order->ship_total );
		$this->assertSame( 703.99, round( $order->order_total, 2 ) );
		$this->assertNull( ShippingTaxInclusive::split_for_display( $order ), 'untaxed: shown as plain $45.00' );

		// Back to Texas: WooCommerce taxes 45 at 8.25% → re-pinned from S.
		$item->set_taxes( array( 'total' => array( 1 => 3.7125 ) ) );
		ShippingTaxInclusive::repin_order_item( $item, self::TX );
		$this->assertSame( '41.57', $item->total );
		$this->assertSame( array( 1 => 3.43 ), $item->taxes );
	}

	public function test_moved_to_a_non_texas_taxing_state_is_taxed_on_s(): void {
		$item = self::line( '41.57', array( 5 => 3.01 ) );
		ShippingTaxInclusive::repin_order_item( $item, self::CA );
		$this->assertSame( '45.00', $item->total );
		$this->assertEqualsWithDelta( 3.2625, $item->taxes[5], 1e-9 );
		$order              = self::order_with( $item, 41.57, 0 );
		$order->tax_total   = 3.26;
		$this->assertNull( ShippingTaxInclusive::split_for_display( $order ), 'not Texas: never shown as tax-included' );
	}

	public function test_a_staff_cost_edit_wins_and_missing_net_is_treated_as_one(): void {
		$edited = self::line( '50.00', array( 1 => 4.13 ) );
		ShippingTaxInclusive::repin_order_item( $edited, self::TX );
		$this->assertSame( '50.00', $edited->total );
		$this->assertSame( array( 1 => 4.13 ), $edited->taxes );
		$this->assertSame( array(), $edited->meta );

		$no_net = self::line( '41.57', array( 1 => 3.43 ), '45.00', null );
		ShippingTaxInclusive::repin_order_item( $no_net, self::TX );
		$this->assertSame( array(), $no_net->meta );

		// Old / switched-off orders carry no meta: untouched.
		$old = new WC_Order_Item_Shipping( '45.00', array( 1 => 3.71 ) );
		ShippingTaxInclusive::repin_order_item( $old, self::TX );
		$this->assertSame( array( 1 => 3.71 ), $old->taxes );
		$this->assertSame( '45.00', $old->total );
	}

	public function test_vat_exempt_zeroing_without_the_item_hook_goes_back_to_s(): void {
		// Order::calculate_taxes() set_taxes( false ) — no item hook fired.
		$item = self::line( '41.57', array() );
		$order = self::order_with( $item, 41.57, 658.99 + 41.57 );
		ShippingTaxInclusive::settle_order( true, $order );
		$this->assertSame( '45.00', $item->total );
		$this->assertSame( 45.0, $order->ship_total );
		$this->assertSame( 703.99, round( $order->order_total, 2 ) );

		// Exemption removed: the normal path re-pins.
		$item->set_taxes( array( 'total' => array( 1 => 3.7125 ) ) );
		ShippingTaxInclusive::repin_order_item( $item, self::TX );
		$this->assertSame( '41.57', $item->total );
		$this->assertSame( array( 1 => 3.43 ), $item->taxes );

		// A staff edit while exempt: their cost stays, pin dropped, nothing re-summed by us.
		$edited = self::line( '30.00', array() );
		$order  = self::order_with( $edited, 30.0, 688.99 );
		ShippingTaxInclusive::settle_order( true, $order );
		$this->assertSame( '30.00', $edited->total );
		$this->assertSame( array(), $edited->meta );
		$this->assertSame( 30.0, $order->ship_total );
	}

	public function test_settle_leaves_orders_without_pins_alone(): void {
		$order = self::order_with( new WC_Order_Item_Shipping( '45.00', array() ), 44.0, 700.0 );
		ShippingTaxInclusive::settle_order( true, $order );
		$this->assertSame( 44.0, $order->ship_total );
	}

	/* --- Store API ------------------------------------------------------ */

	/** Store API cart, minor units: 658.99 goods (54.37) + Standard 45. */
	private static function store_cart(): array {
		return array(
			'shipping_rates' => array(
				array(
					'package_id'     => 0,
					'shipping_rates' => array(
						array( 'rate_id' => 'flat_rate:3', 'name' => 'Standard Insured', 'price' => '4157', 'taxes' => '343', 'selected' => true ),
						array( 'rate_id' => 'local_pickup:4', 'name' => 'Pickup', 'price' => '0', 'taxes' => '0', 'selected' => false ),
					),
				),
			),
			'totals'         => (object) array(
				'total_shipping'     => '4157',
				'total_shipping_tax' => '343',
				'total_tax'          => '5780',
				'total_price'        => '75836',
				'tax_lines'          => array( array( 'name' => 'TX Sales Tax', 'price' => '5437', 'rate' => '8.25%' ) ),
			),
		);
	}

	public function test_store_cart_rewrite(): void {
		$out  = ShippingTaxInclusive::rewrite_store_cart( self::store_cart(), array( '0' => array( 'flat_rate:3' => true ) ) );
		$rate = $out['shipping_rates'][0]['shipping_rates'][0];
		$this->assertSame( '4500', $rate['price'] );
		$this->assertSame( '0', $rate['taxes'] );
		$this->assertSame( 'Standard Insured (sales tax included)', $rate['name'] );
		$this->assertSame( 'Pickup', $out['shipping_rates'][0]['shipping_rates'][1]['name'] );
		$this->assertIsObject( $out['totals'] );
		$this->assertSame( '4500', $out['totals']->total_shipping );
		$this->assertSame( '0', $out['totals']->total_shipping_tax );
		$this->assertSame( '5437', $out['totals']->total_tax );
		$this->assertSame( '75836', $out['totals']->total_price );
		$this->assertSame( 75836, 65899 + (int) $out['totals']->total_tax + (int) $out['totals']->total_shipping );
	}

	public function test_store_cart_rewrite_moves_nothing_when_unselected_or_unpinned(): void {
		$data = self::store_cart();
		$this->assertEquals( $data, ShippingTaxInclusive::rewrite_store_cart( $data, array( '0' => array( 'other:1' => true ) ) ) );

		$data['shipping_rates'][0]['shipping_rates'][0]['selected'] = false;
		$out = ShippingTaxInclusive::rewrite_store_cart( $data, array( '0' => array( 'flat_rate:3' => true ) ) );
		$this->assertSame( '4500', $out['shipping_rates'][0]['shipping_rates'][0]['price'] );
		$this->assertSame( '5780', $out['totals']->total_tax );
	}

	public function test_store_cart_response_ignores_other_routes_and_a_missing_cart(): void {
		$res = new WP_REST_Response( self::store_cart() );
		ShippingTaxInclusive::store_cart_response( $res, null, new StiFakeRoute( '/wc/store/v1/products/20' ) );
		$this->assertEquals( self::store_cart(), $res->get_data() );
		// Cart route, but no live cart: unchanged, no error.
		ShippingTaxInclusive::store_cart_response( $res, null, new StiFakeRoute( '/wc/store/v1/cart' ) );
		$this->assertEquals( self::store_cart(), $res->get_data() );
		$this->assertSame( array( 'x' ), ShippingTaxInclusive::store_cart_response( array( 'x' ), null, new StiFakeRoute( '/wc/store/v1/cart' ) ) );
	}

	/* --- cart ----------------------------------------------------------- */

	private static function pinned_cart(): WC_Cart {
		$rate = self::taxed_rate();
		ShippingTaxInclusive::pin_package_rates( array( $rate ) );
		$cart          = new WC_Cart();
		$cart->methods = array( $rate );
		return $cart;
	}

	public function test_cart_tax_totals_drop_the_pinned_shipping_tax(): void {
		$cart = self::pinned_cart();
		$tax  = (object) array( 'tax_rate_id' => 1, 'amount' => 57.80, 'label' => 'TX Sales Tax', 'formatted_amount' => '$57.80' );
		$out  = ShippingTaxInclusive::cart_tax_totals( array( 'US-TX-TX SALES TAX-1' => $tax ), $cart );
		$this->assertSame( 54.37, $out['US-TX-TX SALES TAX-1']->amount );
		$this->assertSame( '$54.37', $out['US-TX-TX SALES TAX-1']->formatted_amount );
		$this->assertSame( 57.80, $tax->amount, 'the original row object is not mutated' );

		$cart->methods = array( self::taxed_rate() ); // switched off: nothing pinned
		$same          = array( 'x' => $tax );
		$this->assertSame( $same, ShippingTaxInclusive::cart_tax_totals( $same, $cart ) );
	}

	public function test_cart_single_tax_row_and_its_guard(): void {
		$this->assertSame( '<b>x</b>', ShippingTaxInclusive::cart_taxes_total_html( '<b>x</b>' ), 'no cart' );
		FflCoreTestWc::uninstall();
		$this->assertSame( '<b>x</b>', ShippingTaxInclusive::cart_taxes_total_html( '<b>x</b>' ), 'no WooCommerce' );
		FflCoreTestWc::install( array() );
		$cart                            = self::pinned_cart();
		$cart->taxes_total               = 57.80;
		$GLOBALS['__ffl_test_wc']->cart = $cart;
		$this->assertSame( '$54.37', ShippingTaxInclusive::cart_taxes_total_html( '<b>x</b>' ) );
	}

	public function test_classic_label_matches_blocks_wording(): void {
		$cart                            = self::pinned_cart();
		$GLOBALS['__ffl_test_wc']->cart = $cart;
		$this->assertSame( 'Standard Insured (sales tax included): $45.00', ShippingTaxInclusive::cart_rate_label( 'Standard Insured: $41.57', $cart->methods[0] ) );
		$this->assertSame( 'Standard Insured: $45.00', ShippingTaxInclusive::cart_rate_label( 'Standard Insured: $45.00', self::taxed_rate() ) );
		$cart->incl = true;
		$this->assertSame( 'as is', ShippingTaxInclusive::cart_rate_label( 'as is', $cart->methods[0] ) );
	}

	/* --- orders --------------------------------------------------------- */

	private static function order( bool $pinned ): StiFakeOrder {
		$order             = new StiFakeOrder();
		$order->ship_items = array( new WC_Order_Item_Shipping( '41.57', array( 1 => 3.43 ), $pinned ? array( ShippingTaxInclusive::META => '45.00', ShippingTaxInclusive::META_NET => '41.57' ) : array() ) );
		$order->ship_total = 41.57;
		$order->tax_total  = 57.80;
		$order->tax_totals = array( 'US-TX-TX SALES TAX-1' => (object) array( 'rate_id' => 1, 'amount' => 57.80, 'label' => 'TX Sales Tax' ) );
		return $order;
	}

	private static function rows(): array {
		return array(
			'cart_subtotal'        => array( 'label' => 'Subtotal:', 'value' => '$658.99' ),
			'shipping'             => array( 'label' => 'Shipping:', 'value' => 'from order_shipping_to_display' ),
			'us-tx-tx-sales-tax-1' => array( 'label' => 'TX Sales Tax:', 'value' => '$57.80' ),
			'order_total'          => array( 'label' => 'Total:', 'value' => '$758.36' ),
		);
	}

	public function test_order_shipping_to_display(): void {
		$via = '&nbsp;<small class="shipped_via">via Standard Insured</small>';
		$this->assertSame( '$45.00 <small class="tax_label">(sales tax included)</small>' . $via, ShippingTaxInclusive::order_shipping_to_display( 'core', self::order( true ), 'excl' ) );
		$this->assertSame( 'core', ShippingTaxInclusive::order_shipping_to_display( 'core', self::order( false ), 'excl' ) );
		$this->assertSame( 'core', ShippingTaxInclusive::order_shipping_to_display( 'core', self::order( true ), 'incl' ) );
		$this->assertSame( '$45.00 <small class="tax_label">(sales tax included)</small>' . $via, ShippingTaxInclusive::order_shipping_to_display( 'core', self::order( true ), '' ), 'blank = the store setting (excl)' );
	}

	public function test_order_item_totals_show_goods_tax(): void {
		$out = ShippingTaxInclusive::order_item_totals( self::rows(), self::order( true ), 'excl' );
		$this->assertSame( '$54.37', $out['us-tx-tx-sales-tax-1']['value'] );
		$this->assertSame( '$758.36', $out['order_total']['value'] );

		$GLOBALS['__ffl_test_options']['woocommerce_tax_total_display'] = 'single';
		$rows        = self::rows();
		$rows['tax'] = array( 'label' => 'Tax:', 'value' => '$57.80' );
		$out         = ShippingTaxInclusive::order_item_totals( $rows, self::order( true ), '' );
		$this->assertSame( '$54.37', $out['tax']['value'] );
	}

	public function test_order_item_totals_untouched_without_meta_or_incl(): void {
		$this->assertSame( self::rows(), ShippingTaxInclusive::order_item_totals( self::rows(), self::order( false ), 'excl' ) );
		$this->assertSame( self::rows(), ShippingTaxInclusive::order_item_totals( self::rows(), self::order( true ), 'incl' ) );
		// The switch does not matter for orders: the meta does.
		$GLOBALS['__ffl_test_options'][ ShippingTaxInclusive::OPTION ] = '';
		$this->assertNotSame( self::rows(), ShippingTaxInclusive::order_item_totals( self::rows(), self::order( true ), 'excl' ) );
	}

	public function test_an_unpinned_taxed_line_is_not_claimed(): void {
		$order               = self::order( true );
		$order->ship_items[] = new WC_Order_Item_Shipping( '10.00', array( 1 => 0.83 ) ); // staff-added line
		$order->ship_total   = 51.57;
		$order->tax_total    = 58.63;
		$order->tax_totals   = array( 'US-TX-TX SALES TAX-1' => (object) array( 'rate_id' => 1, 'amount' => 58.63, 'label' => 'TX Sales Tax' ) );
		$this->assertStringStartsWith( '$45.00 <small class="tax_label">(sales tax included)</small> + $10.00&nbsp;', ShippingTaxInclusive::order_shipping_to_display( 'core', $order, 'excl' ) );
		$out = ShippingTaxInclusive::order_item_totals( self::rows(), $order, 'excl' );
		$this->assertSame( '$55.20', $out['us-tx-tx-sales-tax-1']['value'] );
		$this->assertSame( 769.19, round( 658.99 + 45 + 10 + 55.20, 2 ), '= 658.99 + 51.57 + 58.63' );
	}

	public function test_split_for_display(): void {
		$this->assertNull( ShippingTaxInclusive::split_for_display( self::order( false ) ) );
		$this->assertNull( ShippingTaxInclusive::split_for_display( self::order( true ), 'incl' ) );
		$this->assertSame(
			array( 'gross' => 45.0, 'other' => 0.0, 'taxes' => array( 1 => 3.43 ), 'moved' => 3.43, 'tax' => 54.37 ),
			ShippingTaxInclusive::split_for_display( self::order( true ) )
		);
		// Goods untaxed, only the shipping tax: 0.00, never -0.00.
		$order            = self::order( true );
		$order->tax_total = 3.43;
		$split            = ShippingTaxInclusive::split_for_display( $order );
		$this->assertSame( '$0.00', wc_price( $split['tax'] ) );
	}

	public function test_tracking_summary_uses_the_same_split(): void {
		$m = new ReflectionMethod( \FflCore\OrderTracking::class, 'render_totals' );
		ob_start();
		$m->invoke( null, self::order( true ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '$45.00 <small class="tax_label">(sales tax included)</small>', $html );
		$this->assertStringContainsString( '>$54.37<', $html );
		$this->assertStringNotContainsString( '41.57', $html );
		$this->assertStringNotContainsString( '57.80', $html );

		$order            = self::order( true );
		$order->tax_total = 3.43;
		ob_start();
		$m->invoke( null, $order );
		$this->assertStringContainsString( '>$0.00<', (string) ob_get_clean() );

		$GLOBALS['__ffl_test_options']['woocommerce_tax_display_cart'] = 'incl';
		ob_start();
		$m->invoke( null, self::order( true ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '>$41.57<', $html );
		$this->assertStringContainsString( '>$57.80<', $html );

		$GLOBALS['__ffl_test_options']['woocommerce_tax_display_cart'] = 'excl';
		ob_start();
		$m->invoke( null, self::order( false ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '>$41.57<', $html );
		$this->assertStringContainsString( '>$57.80<', $html );
	}

	/* --- cache ---------------------------------------------------------- */

	public function test_rerate_runs_on_admin_init_and_keys_on_pricing_version(): void {
		ffl_test_reset_hooks();
		( new ShippingTaxInclusive() )->register();
		$this->assertSame( array( 'admin_init' ), ffl_test_hooks_for( 'rerate_after_upgrade' ) );
		$this->assertContains( 'update_option_' . ShippingTaxInclusive::OPTION, ffl_test_hooks_for( 'rerate' ) );

		$GLOBALS['__ffl_test_options']['ffl_core_shipping_rerated_version'] = '0.15.0';
		ShippingTaxInclusive::rerate_after_upgrade();
		$this->assertSame( ShippingTaxInclusive::PRICING_VERSION, get_option( 'ffl_core_shipping_rerated_version' ) );
		ffl_test_reset_hooks();
	}
}
