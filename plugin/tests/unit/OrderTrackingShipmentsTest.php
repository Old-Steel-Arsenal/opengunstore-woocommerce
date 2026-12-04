<?php
/**
 * FflCore\OrderTracking discovery + ship-to helpers, exercised without a WP
 * runtime. Only the network-free paths are covered here; the V1/V2 API layers
 * are not reachable from these entry points by design.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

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

final class OrderTrackingShipmentsTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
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
}
