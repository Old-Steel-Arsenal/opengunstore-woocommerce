<?php
/**
 * ShipStation sees only what the store ships (plan A): the export filters,
 * the store's own unit count, and the status the POS's metas call for.
 */
declare( strict_types=1 );

use FflCore\Dropship\ShipstationLanes;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( '_x' ) ) {
	function _x( $t, $c, $d = null ) { return $t; }
}

require_once __DIR__ . '/../../../opengunstore/includes/class-order-tracking.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-shipstation-lanes.php';

/** A product with just what the lanes read. */
final class LanesFakeProduct extends WC_Product {
	public function __construct( private bool $ships = true, private string $mode = '' ) {}
	public function needs_shipping(): bool { return $this->ships; }
	public function get_parent_id(): int { return 0; }
	public function get_meta( $key ) { return ShipstationLanes::META_MODE === $key ? $this->mode : ''; }
}

/** WC_Order with refunds and a status change recorded. */
final class LanesFakeOrder extends WC_Order {
	/** @var array<int,int> */
	public array $refunded = array();
	public ?string $moved_to = null;
	public function get_qty_refunded_for_item( $id ): int { return -( $this->refunded[ $id ] ?? 0 ); }
	public function update_status( $to, $note = '' ): void { $this->moved_to = $to; $this->status = $to; }
	public function read_meta_data( $force = false ): void {}
}

final class ShipstationLanesTest extends TestCase {

	/** Items keyed by line id: 11 store gun-less accessory x2, 12 direct x1, 13 virtual service. */
	private function order( ?array $lanes = null, string $mode = '' ): LanesFakeOrder {
		$order     = new LanesFakeOrder();
		$order->id = 501;
		$order->items = array(
			11 => new WC_Order_Item_Product( new LanesFakeProduct( true, $mode ), 'Sight', 2 ),
			12 => new WC_Order_Item_Product( new LanesFakeProduct( true, $mode ), 'Light', 1 ),
			13 => new WC_Order_Item_Product( new LanesFakeProduct( false ), 'Service', 1 ),
		);
		if ( null !== $lanes ) {
			$order->meta[ ShipstationLanes::META_LANES ] = json_encode( $lanes );
		}
		$GLOBALS['__ffl_test_orders'][501] = $order;
		return $order;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ffl_test_orders'][501] );
	}

	public function test_store_units_leave_out_the_distributors_and_the_refunded(): void {
		$order = $this->order( array( 11 => 'local', 12 => 'direct', 13 => 'local' ) );
		$this->assertSame( 2, ShipstationLanes::store_units( $order, ShipstationLanes::lanes( $order ) ) );
		$order->refunded[11] = 1;
		$this->assertSame( 1, ShipstationLanes::store_units( $order, ShipstationLanes::lanes( $order ) ) );
		$this->assertSame( 2, ShipstationLanes::store_units( $order, null ), 'unstamped: ShipStation\'s own count' );
	}

	public function test_export_waits_for_the_pos_only_on_a_dropship_product(): void {
		$this->assertTrue( ShipstationLanes::export_order( true, $this->order()->id ), 'a store order, as before' );
		$this->assertFalse( ShipstationLanes::export_order( true, $this->order( null, 'Direct' )->id ) );
		$this->assertTrue( ShipstationLanes::export_order( true, $this->order( array( 11 => 'to_store', 12 => 'direct' ), 'Direct' )->id ) );
		$this->assertFalse( ShipstationLanes::export_order( true, $this->order( array( 11 => 'direct', 12 => 'fds', 13 => 'local' ) )->id ),
			'nothing of the store\'s to ship: a service line alone does not export it' );
		$this->assertFalse( ShipstationLanes::export_order( false, $this->order()->id ), 'another filter\'s no stands' );
	}

	public function test_settled_only_matters_with_a_distributor_line(): void {
		$order = $this->order( array( 11 => 'to_store', 12 => 'local' ) );
		$this->assertTrue( ShipstationLanes::settled( $order, ShipstationLanes::lanes( $order ) ) );
		$order = $this->order( array( 11 => 'local', 12 => 'direct' ) );
		$this->assertFalse( ShipstationLanes::settled( $order, ShipstationLanes::lanes( $order ) ) );
		$order->meta[ ShipstationLanes::META_SETTLED ] = '1';
		$this->assertTrue( ShipstationLanes::settled( $order, ShipstationLanes::lanes( $order ) ) );
	}

	public function test_store_shipped_first_waits_for_the_distributor(): void {
		$order = $this->order( array( 11 => 'local', 12 => 'direct' ) );
		$order->meta[ ShipstationLanes::META_SHIPPED_COUNT ] = 1;
		$this->assertFalse( ShipstationLanes::order_shipped( true, $order ), 'one of two store units' );
		$order->meta[ ShipstationLanes::META_SHIPPED_COUNT ] = 2;
		$this->assertFalse( ShipstationLanes::order_shipped( true, $order ) );
		$this->assertSame( '1', $order->meta[ ShipstationLanes::META_STORE_SHIPPED ] );
		$order->meta[ ShipstationLanes::META_SETTLED ] = '1';
		ShipstationLanes::apply( $order );
		$this->assertSame( 'completed', $order->moved_to, 'the settle completes it' );
	}

	public function test_distributor_first_the_store_shipment_completes(): void {
		$order = $this->order( array( 11 => 'local', 12 => 'direct' ) );
		$order->meta[ ShipstationLanes::META_SETTLED ]      = '1';
		$order->meta[ ShipstationLanes::META_SHIPPED_COUNT ] = 2;
		$this->assertTrue( ShipstationLanes::order_shipped( false, $order ) );
	}

	public function test_an_unstamped_order_keeps_shipstations_answer(): void {
		$this->assertTrue( ShipstationLanes::order_shipped( true, $this->order() ) );
		$this->assertFalse( ShipstationLanes::order_shipped( false, $this->order() ) );
	}

	public function test_next_status(): void {
		$this->assertSame( 'awaiting-stock', ShipstationLanes::next_status( 'processing', true, true, false ) );
		$this->assertSame( 'processing', ShipstationLanes::next_status( 'awaiting-stock', false, true, false ) );
		$this->assertNull( ShipstationLanes::next_status( 'processing', false, false, false ) );
		$this->assertSame( 'completed', ShipstationLanes::next_status( 'processing', false, true, true ) );
		$this->assertNull( ShipstationLanes::next_status( 'on-hold', true, true, true ), 'a human\'s hold is left alone' );
		$this->assertNull( ShipstationLanes::next_status( 'completed', true, true, true ) );
	}

	public function test_the_status_is_paid_and_listed_after_processing(): void {
		$this->assertContains( 'awaiting-stock', ShipstationLanes::paid_statuses( array( 'processing', 'completed' ) ) );
		$this->assertSame( array( 'wc-pending', 'wc-processing', 'wc-awaiting-stock', 'wc-completed' ),
			array_keys( ShipstationLanes::order_statuses( array( 'wc-pending' => 'P', 'wc-processing' => 'Pr', 'wc-completed' => 'C' ) ) ) );
	}
}
