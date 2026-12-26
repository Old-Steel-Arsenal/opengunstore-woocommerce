<?php
/**
 * FflCore\OrderTracking discovery + ship-to helpers, exercised without a WP
 * runtime. Only the network-free paths are covered here; the V1/V2 API layers
 * are not reachable from these entry points by design.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-order-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-order-tracking.php';

use FflCore\OrderMeta;
use FflCore\OrderTracking;

if ( ! function_exists( 'wc_get_order_notes' ) ) {
	function wc_get_order_notes( $args = array() ) {
		return $GLOBALS['__ffl_test_order_notes'] ?? array();
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $v ) { return is_string( $v ) && false !== @unserialize( $v ) ? unserialize( $v ) : $v; }
}

/** An order whose data store holds rows another request saved after it was loaded. */
final class OrderTrackingStaleOrder extends \WC_Order {
	/** @param array<int,array<string,mixed>> $stored */
	public function __construct( private array $stored ) { $this->id = 7; }
	public function get_data_store() {
		$rows = array( (object) array( 'meta_key' => OrderTracking::META_SHIPMENTS, 'meta_value' => serialize( $this->stored ) ) );
		return new class( $rows ) {
			public function __construct( private array $rows ) {}
			public function read_meta( $order ) { return $this->rows; }
		};
	}
}

/** An order with the two dates the board reads. */
final class OrderTrackingBoardOrder extends \WC_Order {
	public function __construct( string $status, private bool $paid ) { $this->id = 8; $this->status = $status; }
	public function get_date_paid() { return $this->paid ? new \DateTime( '2026-01-05' ) : null; }
	public function get_date_completed() { return null; }
	public function get_order_number(): string { return '8'; }
}

/** An order with the shipping method the carrier line falls back to. */
final class OrderTrackingMethodOrder extends \WC_Order {
	public function get_shipping_method(): string { return 'USPS Ground'; }
}

final class OrderTrackingShipmentsTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['__ffl_test_options'][ OrderTracking::OPTION_API ] );
	}

	protected function setUp(): void {
		$GLOBALS['__ffl_test_order_notes'] = array();
	}

	private function order( array $meta = array() ): \WC_Order {
		$o       = new \WC_Order();
		$o->meta = $meta;
		return $o;
	}

	private function note( string $content ): object {
		return (object) array( 'content' => $content );
	}

	// --- capture: the whole-array write ---------------------------------------

	public function test_capture_keeps_a_number_another_request_stored_meanwhile(): void {
		$o = new OrderTrackingStaleOrder( array( array( 'number' => 'DROP1', 'carrier' => '', 'ts' => 1 ) ) );
		$this->assertTrue( OrderTracking::capture_shipnotify( $o, array( 'tracking_number' => 'STORE1', 'carrier' => 'UPS', 'ship_date' => 2 ) ) );
		$this->assertSame( array( 'DROP1', 'STORE1' ), array_column( $o->get_meta( OrderTracking::META_SHIPMENTS ), 'number' ) );
		// A number already stored is not added twice.
		$this->assertFalse( OrderTracking::capture_shipnotify( $o, array( 'tracking_number' => 'DROP1' ) ) );
	}

	public function test_shipstation_notify_captures_under_the_order_lock(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			public array $sql = array();
			public function prepare( string $q, ...$a ): string { return vsprintf( str_replace( '%s', "'%s'", $q ), $a ); }
			public function get_var( string $q ) { $this->sql[] = $q; return '1'; }
			public function query( string $q ) { $this->sql[] = $q; return 1; }
		};
		$o     = new \WC_Order();
		$o->id = 9;
		OrderTracking::on_shipnotify( $o, array( 'tracking_number' => '1Z9', 'carrier' => 'ups' ) );
		$this->assertSame( '1Z9', $o->get_meta( OrderTracking::META_SHIPMENTS )[0]['number'] );
		$this->assertStringStartsWith( 'SELECT GET_LOCK(', $GLOBALS['wpdb']->sql[0] );
		$this->assertStringStartsWith( 'SELECT RELEASE_LOCK(', end( $GLOBALS['wpdb']->sql ) );
	}

	// --- layer 1: _osa_shipments meta --------------------------------------

	public function test_reads_hook_meta_first(): void {
		$o = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => '1Z999', 'carrier' => 'ups', 'ts' => 100 ),
				),
			)
		);
		$s = OrderTracking::shipments_for( $o );
		$this->assertCount( 1, $s );
		$this->assertSame( '1Z999', $s[0]['number'] );
	}

	public function test_keeps_every_package_from_hook_meta(): void {
		$o = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => 'A1', 'carrier' => 'ups', 'ts' => 1 ),
					array( 'number' => 'B2', 'carrier' => 'fedex', 'ts' => 2 ),
				),
			)
		);
		$this->assertCount( 2, OrderTracking::shipments_for( $o ) );
	}

	// --- layer 2: legacy Shipment Tracking meta ----------------------------

	public function test_falls_back_to_legacy_meta(): void {
		$o = $this->order(
			array(
				'_tracking_number'   => '9400111',
				'_tracking_provider' => 'USPS',
				'_date_shipped'      => 555,
			)
		);
		$s = OrderTracking::shipments_for( $o );
		$this->assertSame( '9400111', $s[0]['number'] );
		$this->assertSame( 'usps', $s[0]['carrier'] );
		$this->assertSame( 555, $s[0]['ts'] );
	}

	// --- layer 3: order-note parsing ---------------------------------------

	public function test_parses_shipstation_note(): void {
		$GLOBALS['__ffl_test_order_notes'] = array(
			$this->note( 'Items shipped via UPS on July 24, 2026 with tracking number 1Z8888 (Shipstation).' ),
		);
		$s = OrderTracking::shipments_for( $this->order() );
		$this->assertSame( '1Z8888', $s[0]['number'] );
		$this->assertSame( 'ups', $s[0]['carrier'] );
	}

	public function test_dedupes_repeated_note_numbers(): void {
		$GLOBALS['__ffl_test_order_notes'] = array(
			$this->note( 'Items shipped via UPS on July 24, 2026 with tracking number 1Z8888 (Shipstation).' ),
			$this->note( 'Items shipped via UPS on July 24, 2026 with tracking number 1Z8888 (Shipstation).' ),
		);
		$this->assertCount( 1, OrderTracking::shipments_for( $this->order() ) );
	}

	public function test_returns_empty_when_nothing_discoverable(): void {
		$this->assertSame( array(), OrderTracking::shipments_for( $this->order() ) );
	}

	public function test_makes_no_http_request(): void {
		// The whole point of shipments_for(): it is called while a
		// transactional email renders, so it must never reach the network.
		// bootstrap.php routes wp_remote_* into HttpRecorder, so a request
		// would land in its public $calls log.
		\FflCore\Tests\HttpRecorder::reset();
		OrderTracking::shipments_for( $this->order( array( '_tracking_number' => 'X1' ) ) );
		$this->assertSame( array(), \FflCore\Tests\HttpRecorder::$calls );
	}

	// --- carrier helpers are public for the email renderer -----------------

	public function test_carrier_label_is_public(): void {
		$this->assertSame( 'UPS', OrderTracking::carrier_label( 'ups' ) );
		$this->assertSame( 'FedEx', OrderTracking::carrier_label( 'fedex ground' ) );
		$this->assertSame( '', OrderTracking::carrier_label( '' ) );
	}

	public function test_carrier_url_is_public(): void {
		$this->assertStringContainsString( 'ups.com', OrderTracking::carrier_url( 'ups', '1Z1' ) );
		$this->assertStringContainsString( 'usps.com', OrderTracking::carrier_url( 'usps', '94001' ) );
		$this->assertSame( '', OrderTracking::carrier_url( 'pigeon', 'X' ) );
	}

	// --- ship-to ------------------------------------------------------------

	public function test_ship_to_uses_ffl_dealer_when_present(): void {
		$o = $this->order(
			array(
				OrderMeta::KEY_NAME          => 'Lone Star Arms',
				OrderMeta::KEY_PREMISE_CITY  => 'Austin',
				OrderMeta::KEY_PREMISE_STATE => 'TX',
				OrderMeta::KEY_PREMISE_ZIP   => '78704',
			)
		);
		$to = OrderTracking::ship_to( $o );
		$this->assertSame( 'Ship To — FFL Dealer', $to['label'] );
		$this->assertSame( 'Lone Star Arms', $to['name'] );
		$this->assertSame( 'Austin, TX 78704', $to['city'] );
	}

	public function test_ship_to_uses_customer_address_otherwise(): void {
		$o                    = $this->order();
		$o->shipping_name     = 'Jane Roe';
		$o->shipping_city     = 'Dallas';
		$o->shipping_state    = 'TX';
		$o->shipping_postcode = '75201';
		$to                   = OrderTracking::ship_to( $o );
		$this->assertSame( 'Ship To', $to['label'] );
		$this->assertSame( 'Jane Roe', $to['name'] );
		$this->assertSame( 'Dallas, TX 75201', $to['city'] );
	}

	// --- the carrier line ---------------------------------------------------

	/** The Shipping panel of an order holding these products, typed as checkout types it. */
	private function shipping_panel( array $products, string $dealer = '' ): string {
		$o = new OrderTrackingMethodOrder();
		foreach ( $products as $product ) {
			$o->items[] = new \WC_Order_Item_Product( $product, 'Item' );
		}
		if ( $products ) {
			$o->update_meta_data( '_order_shipment_type', ( new \FflCore\CartClassifier() )->classify_order( $o )['shipment_type'] );
		}
		if ( $dealer ) {
			$o->update_meta_data( OrderMeta::KEY_NAME, $dealer );
		}
		ob_start();
		( new \ReflectionMethod( OrderTracking::class, 'render_shipping' ) )->invoke( null, $o, array() );
		return (string) ob_get_clean();
	}

	public function test_only_a_firearm_parcel_is_called_insured_with_signature(): void {
		$gun     = new FflCoreCrFakeProduct( array( \FflCore\ProductMeta::KEY_FIREARM => 'yes' ) );
		$holster = new FflCoreCrFakeProduct( array(), 7, 'Holster' );

		$this->assertStringContainsString( 'USPS Ground · Insured · Signature', $this->shipping_panel( array( $gun ) ), 'C&R: no dealer name' );
		$this->assertStringContainsString( 'USPS Ground · Insured · Signature', $this->shipping_panel( array( $gun, $holster ), 'Lone Star Arms' ) );

		$accessory = $this->shipping_panel( array( $holster ) );
		$this->assertStringContainsString( 'USPS Ground', $accessory );
		$this->assertStringNotContainsString( 'Insured', $accessory );
		// A dealer left on the order by an earlier purchase does not change what was bought.
		$this->assertStringNotContainsString( 'Insured', $this->shipping_panel( array( $holster ), 'Lone Star Arms' ) );
	}

	public function test_an_order_without_a_recorded_type_goes_by_its_dealer(): void {
		$this->assertStringNotContainsString( 'Insured', $this->shipping_panel( array() ) );
		$this->assertStringContainsString( 'Insured · Signature', $this->shipping_panel( array(), 'Lone Star Arms' ) );
	}

	// --- the board's status line --------------------------------------------

	/** @param array<int,array<string,mixed>> $shipments */
	private function board( string $status, bool $paid, array $shipments = array() ): array {
		return ( new \ReflectionMethod( OrderTracking::class, 'board_state' ) )->invoke( null, new OrderTrackingBoardOrder( $status, $paid ), $shipments );
	}

	public function test_a_paid_order_waiting_for_stock_is_never_asked_to_pay(): void {
		$state = $this->board( 'awaiting-stock', true );
		$this->assertSame( 'Waiting for Stock', $state['badge'] );
		$this->assertSame( 2, $state['current'], 'past Paid, like an order being prepared' );
		$this->assertStringNotContainsStringIgnoringCase( 'payment', $state['est'] );
	}

	public function test_waiting_for_stock_outlasts_a_parcel_already_delivered(): void {
		// The distributor's parcel arrived; the ship-to-store item has not.
		$state = $this->board( 'awaiting-stock', true, array( array( 'number' => '1Z9', 'ts' => 5, 'status' => 'delivered', 'delivered_ts' => 9 ) ) );
		$this->assertSame( 'Waiting for Stock', $state['badge'] );
		$this->assertFalse( $state['done'] );
	}

	public function test_only_an_unpaid_order_is_told_to_complete_payment(): void {
		$this->assertSame( 'Awaiting Payment', $this->board( 'pending', false )['badge'] );
		$this->assertSame( 'Awaiting Payment', $this->board( 'some-plugin-status', false )['badge'] );

		$state = $this->board( 'some-plugin-status', true );
		$this->assertSame( array( 1, 'Received', '' ), array( $state['current'], $state['badge'], $state['est'] ) );

		$this->assertSame( 'Preparing', $this->board( 'processing', true )['badge'] );
	}

	public function test_shipments_are_looked_up_while_waiting_for_stock(): void {
		$GLOBALS['__ffl_test_options'][ OrderTracking::OPTION_API ] = array( 'key' => 'k', 'secret' => 's' );
		$lookup = new \ReflectionMethod( OrderTracking::class, 'api_shipments' );
		foreach ( array( 'awaiting-stock' => 1, 'pending' => 0 ) as $status => $calls ) {
			$GLOBALS['__ffl_test_transients'] = array();
			\FflCore\Tests\HttpRecorder::reset();
			$lookup->invoke( null, new OrderTrackingBoardOrder( $status, true ) );
			$this->assertCount( $calls, \FflCore\Tests\HttpRecorder::$calls, $status );
		}
	}
}
