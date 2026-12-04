<?php
/**
 * PO Box guard: distributors ship by carrier and refuse PO Boxes, so a
 * drop-ship line to the customer's address is stopped at checkout.
 */
declare( strict_types=1 );

use FflCore\PoBoxGuard;
use FflCore\ProductMeta;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-fulfillment-profile.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states-guard.php';
require_once __DIR__ . '/../../opengunstore/includes/class-po-box-guard.php';

if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) { return $GLOBALS['__ffl_test_products'][ (int) $id ] ?? false; }
}

final class PoBoxFakeProduct extends \WC_Product {
	/** @param array<string,string> $meta */
	public function __construct( private string $name, private array $meta = array() ) {}
	public function get_name(): string { return $this->name; }
	public function get_meta( $key = '', $single = true, $context = 'view' ) { return $this->meta[ $key ] ?? ''; }
	public function is_in_stock(): bool { return true; }
	public function get_parent_id(): int { return 0; }
	public function get_id(): int { return 0; }
}

final class PoBoxFakeErrors {
	/** @var array<int,array{0:string,1:string}> */
	public array $added = array();
	public function add( $code, $message ): void { $this->added[] = array( (string) $code, (string) $message ); }
}

final class PoBoxFakeCustomer {
	public function __construct( private string $ship1 = '', private string $ship2 = '', private string $bill1 = '', private string $state = 'TX', private string $city = '' ) {}
	public function get_shipping_city(): string { return $this->city; }
	public function get_billing_city(): string { return $this->city; }
	public function get_shipping_address_1(): string { return $this->ship1; }
	public function get_shipping_address_2(): string { return $this->ship2; }
	public function get_billing_address_1(): string { return $this->bill1; }
	public function get_billing_address_2(): string { return ''; }
	public function get_shipping_state(): string { return $this->state; }
	public function get_billing_state(): string { return $this->state; }
}

final class PoBoxFakeSession {
	/** @param array<string,mixed> $data */
	public function __construct( private array $data = array() ) {}
	public function get( $key ) { return $this->data[ $key ] ?? null; }
}

final class PoBoxFakeCart {
	/** @param array<int,mixed> $rows */
	public function __construct( private array $rows ) {}
	public function get_cart(): array { return $this->rows; }
}

final class PoBoxGuardTest extends TestCase {

	protected function tearDown(): void {
		// The states table is process-global; leave it as we found it for suites
		// that assert against a site WITHOUT one.
		unset( $GLOBALS['__ffl_test_wc'] );
	}

	protected function setUp(): void {
		FflCoreTestWc::install( array( 'US' => array( 'TX' => 'Texas', 'CA' => 'California' ) ) );
		$GLOBALS['__ffl_test_options'] = array();
	}

	/** @dataProvider addresses */
	public function test_po_box_detection( string $line1, string $line2, bool $expected ): void {
		$this->assertSame( $expected, PoBoxGuard::is_po_box( $line1, $line2 ), "$line1 | $line2" );
	}

	public static function addresses(): array {
		return array(
			'PO Box'            => array( 'PO Box 123', '', true ),
			'P.O. Box'          => array( 'P.O. Box 123', '', true ),
			'P O Box spaced'    => array( 'P O Box 9', '', true ),
			'lowercase'         => array( 'po box 4', '', true ),
			'Post Office Box'   => array( 'Post Office Box 77', '', true ),
			'POB'               => array( 'POB 77', '', true ),
			'P.O.B. 77'         => array( 'P.O.B. 77', '', true ),
			'Box 12 at start'   => array( 'Box 12', '', true ),
			'in line 2'         => array( '100 Main St', 'PO Box 5', true ),
			'street'            => array( '100 Main St', 'Apt 4', false ),
			'Boxwood Lane'      => array( '12 Boxwood Ln', '', false ),
			'Box Elder Ct'      => array( '12 Box Elder Ct', '', false ),
			'PO in a name'      => array( '5 Poplar Box Rd', '', false ),
			'empty'             => array( '', '', false ),
		);
	}

	private function row( string $name, string $mode, bool $firearm = false ): array {
		return array( 'data' => new PoBoxFakeProduct( $name, array(
			'_osa_fulfillment_mode'  => $mode,
			ProductMeta::KEY_FIREARM => $firearm ? 'yes' : 'no',
		) ) );
	}

	/** @dataProvider militaryAddresses */
	public function test_military_mail_is_refused( string $line1, string $city, string $state, bool $expected ): void {
		$this->assertSame( $expected, PoBoxGuard::is_refused_address( $line1, '', $city, $state ) );
	}

	public static function militaryAddresses(): array {
		return array(
			'PSC box, APO AE'     => array( 'PSC 1234 Box 5678', 'APO', 'AE', true ),
			'unit box'            => array( 'Unit 2050 Box 4190', 'Anytown', 'TX', true ),
			'CMR box'             => array( 'CMR 450, Box 12', 'Anytown', 'TX', true ),
			'AP state alone'      => array( '100 Main St', 'Anytown', 'AP', true ),
			'FPO city'            => array( '100 Main St', 'FPO', 'TX', true ),
			'dotted D.P.O.'       => array( '100 Main St', 'D.P.O.', 'TX', true ),
			'Apopka is a city'    => array( '100 Main St', 'Apopka', 'FL', false ),
			'apartment unit'      => array( '12 Oak St Unit 5', 'Austin', 'TX', false ),
			'street address'      => array( '100 Main St', 'Austin', 'TX', false ),
		);
	}

	public function test_store_api_checkout_refuses_an_apo_address(): void {
		$GLOBALS['__ffl_test_wc']->cart = new PoBoxFakeCart( array( $this->row( 'Direct holster', 'Direct' ) ) );
		$order = new \WC_Order( 5 );
		$order->shipping_address_1 = 'PSC 1234 Box 5678';
		$order->shipping_city      = 'APO';
		$order->shipping_state     = 'AE';
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessageMatches( '/APO\/FPO/' );
		( new PoBoxGuard() )->validate_store_api( $order );
	}

	public function test_only_direct_lines_to_the_customer_count(): void {
		$rows = array(
			$this->row( 'Store mag', '' ),
			$this->row( 'To-store scope', 'To Store' ),
			$this->row( 'Direct pistol', 'Direct', true ),   // goes to the FFL, not the box
			$this->row( 'Direct holster', 'Direct' ),
			array( 'data' => null ),
		);
		$this->assertSame( array( 'Direct holster' ), PoBoxGuard::direct_to_customer_lines( $rows, 'TX' ) );
		$this->assertSame( array(), PoBoxGuard::direct_to_customer_lines( array( $this->row( 'Direct pistol', 'Direct', true ) ), 'TX' ) );
	}

	public function test_classic_checkout_adds_an_error_only_for_a_po_box_with_a_direct_line(): void {
		$GLOBALS['__ffl_test_wc']->cart = new PoBoxFakeCart( array( $this->row( 'Direct holster', 'Direct' ), $this->row( 'Store mag', '' ) ) );
		$guard = new PoBoxGuard();

		$errors = new PoBoxFakeErrors();
		$guard->validate_classic( array( 'billing_address_1' => 'PO Box 12', 'billing_state' => 'TX' ), $errors );
		$this->assertSame( PoBoxGuard::ERROR_CODE, $errors->added[0][0] );
		$this->assertStringContainsString( 'Direct holster', $errors->added[0][1] );
		$this->assertStringContainsString( 'PO Box', $errors->added[0][1] );

		$errors = new PoBoxFakeErrors();
		$guard->validate_classic( array( 'billing_address_1' => '100 Main St', 'billing_state' => 'TX' ), $errors );
		$this->assertSame( array(), $errors->added );

		// Ship-to-different-address wins over billing.
		$errors = new PoBoxFakeErrors();
		$guard->validate_classic( array( 'billing_address_1' => 'PO Box 12', 'ship_to_different_address' => 1, 'shipping_address_1' => '100 Main St', 'shipping_state' => 'TX' ), $errors );
		$this->assertSame( array(), $errors->added );

		// In-store pickup: no address to judge.
		$errors = new PoBoxFakeErrors();
		$guard->validate_classic( array( 'billing_address_1' => 'PO Box 12', 'billing_state' => 'TX', 'shipping_method' => array( 'local_pickup:3' ) ), $errors );
		$this->assertSame( array(), $errors->added );
	}

	public function test_classic_checkout_ignores_a_po_box_when_nothing_ships_direct(): void {
		$GLOBALS['__ffl_test_wc']->cart = new PoBoxFakeCart( array( $this->row( 'Store mag', '' ), $this->row( 'To-store scope', 'To Store' ) ) );
		$errors = new PoBoxFakeErrors();
		( new PoBoxGuard() )->validate_classic( array( 'billing_address_1' => 'PO Box 12', 'billing_state' => 'TX' ), $errors );
		$this->assertSame( array(), $errors->added );
	}

	public function test_store_api_checkout_aborts_with_the_message(): void {
		$GLOBALS['__ffl_test_wc']->cart = new PoBoxFakeCart( array( $this->row( 'Direct holster', 'Direct' ) ) );
		$order = new \WC_Order( 5 );
		$order->shipping_address_1 = 'P.O. Box 8';
		$order->shipping_state     = 'TX';
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessageMatches( '/Direct holster.*PO Box/' );
		( new PoBoxGuard() )->validate_store_api( $order );
	}

	public function test_store_api_checkout_passes_a_street_address(): void {
		$GLOBALS['__ffl_test_wc']->cart = new PoBoxFakeCart( array( $this->row( 'Direct holster', 'Direct' ) ) );
		$order = new \WC_Order( 5 );
		$order->shipping_address_1 = '100 Main St';
		$order->shipping_state     = 'TX';
		( new PoBoxGuard() )->validate_store_api( $order );
		$this->addToAssertionCount( 1 );
	}

	public function test_pickup_method_ids(): void {
		$this->assertTrue( PoBoxGuard::is_pickup_method( 'local_pickup:3' ) );
		$this->assertTrue( PoBoxGuard::is_pickup_method( 'pickup_location:1' ) );
		$this->assertFalse( PoBoxGuard::is_pickup_method( 'flat_rate:2' ) );
	}

	// --------------------------------------------------- Blocks cart pre-check

	private function precheck( PoBoxFakeCustomer $customer, string $route = '/wc/store/v1/cart/update-customer', array $session = array() ): PoBoxFakeErrors {
		$GLOBALS['__ffl_test_wc']->cart     = new PoBoxFakeCart( array( $this->row( 'Direct holster', 'Direct' ) ) );
		$GLOBALS['__ffl_test_wc']->customer = $customer;
		$GLOBALS['__ffl_test_wc']->session  = new PoBoxFakeSession( $session );
		$guard = new PoBoxGuard();
		$req   = new class( $route ) { public function __construct( private string $r ) {} public function get_route(): string { return $this->r; } };
		// One capture for every cart pre-check: RestrictedStatesGuard's.
		( new \FflCore\RestrictedStatesGuard() )->capture_rest_route( null, null, $req );
		$errors = new PoBoxFakeErrors();
		$guard->precheck_store_api_cart( $errors );
		return $errors;
	}

	public function test_cart_precheck_warns_early_on_a_po_box_shipping_address(): void {
		$errors = $this->precheck( new PoBoxFakeCustomer( 'PO Box 3' ) );
		$this->assertSame( PoBoxGuard::ERROR_CODE, $errors->added[0][0] ?? '' );
	}

	public function test_cart_precheck_falls_back_to_billing_when_shipping_is_blank(): void {
		$this->assertNotEmpty( $this->precheck( new PoBoxFakeCustomer( '', '', 'PO Box 3' ) )->added );
		$this->assertSame( array(), $this->precheck( new PoBoxFakeCustomer( '100 Main St', '', 'PO Box 3' ) )->added );
	}

	public function test_cart_precheck_stands_down_on_the_checkout_route_and_for_pickup(): void {
		$this->assertSame( array(), $this->precheck( new PoBoxFakeCustomer( 'PO Box 3' ), '/wc/store/v1/checkout' )->added );
		$this->assertSame( array(), $this->precheck( new PoBoxFakeCustomer( 'PO Box 3' ), '/wc/store/v1/cart', array( 'chosen_shipping_methods' => array( 'pickup_location:1' ) ) )->added );
	}
}
