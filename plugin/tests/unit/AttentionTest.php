<?php
/**
 * Needs attention: which orders a kind leaves out. The queries themselves run
 * against real orders on wp-env (tests/live/admin-rest.php); this covers the
 * per-order rules in Attention::matches().
 */
declare( strict_types=1 );

use FflCore\Attention;
use FflCore\Dropship\ShipstationLanes;
use FflCore\OrderMeta;
use FflCore\Serials;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/admin/class-attention.php';

final class AttentionTest extends TestCase {

	private const PICKUP = '1-23-456-78-9A-12345';

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array( 'ffl_core_in_store_pickup_license' => self::PICKUP );
	}

	/** A completed order with one firearm line of $qty carrying $serials. */
	private function gun_order( int $qty, array $serials, string $license = '9-87-654-01-2B-54321', array $meta = array() ): \WC_Order {
		$item           = new \WC_Order_Item_Product( new FflCoreCrFakeProduct( array( '_firearm_product' => 'yes' ) ), 'Pistol', $qty );
		$item->ffl_id   = 7;
		$item->ffl_meta = array( Serials::META_KEY => $serials );
		$order          = new \WC_Order();
		$order->items   = array( $item );
		$order->meta    = array( OrderMeta::KEY_LICENSE => $license ) + $meta;
		return $order;
	}

	public function test_a_shipped_firearm_line_short_of_serials_is_listed(): void {
		$this->assertTrue( Attention::matches( 'serials', $this->gun_order( 2, array( 'A1' ) ) ) );
		$this->assertFalse( Attention::matches( 'serials', $this->gun_order( 2, array( 'A1', 'A2' ) ) ) );
	}

	public function test_an_in_store_pickup_is_not_asked_for_serials(): void {
		$this->assertFalse( Attention::matches( 'serials', $this->gun_order( 2, array(), self::PICKUP ) ) );
	}

	public function test_a_line_a_distributor_shipped_is_not_asked_for_serials(): void {
		foreach ( ShipstationLanes::DROPSHIP_LANES as $lane ) {
			$order = $this->gun_order( 1, array(), '9-87-654-01-2B-54321', array( ShipstationLanes::META_LANES => wp_json_encode( array( 7 => $lane ) ) ) );
			$this->assertFalse( Attention::matches( 'serials', $order ), $lane );
		}
		// The store's own lanes still count.
		foreach ( array( 'local', 'to_store' ) as $lane ) {
			$order = $this->gun_order( 1, array(), '9-87-654-01-2B-54321', array( ShipstationLanes::META_LANES => array( 7 => $lane ) ) );
			$this->assertTrue( Attention::matches( 'serials', $order ), $lane );
		}
	}

	public function test_pickup_is_the_stores_own_licence_however_it_is_written(): void {
		foreach ( array( self::PICKUP, '123456789a12345', ' 1 23 456 78 9A 12345 ' ) as $license ) {
			$this->assertTrue( Attention::is_pickup( $this->gun_order( 1, array(), $license ) ), $license );
		}
		$this->assertFalse( Attention::is_pickup( $this->gun_order( 1, array(), '9-87-654-01-2B-54321' ) ) );
		$this->assertFalse( Attention::is_pickup( $this->gun_order( 1, array(), '' ) ) );

		// No pickup licence configured: nothing is a pickup, not even an empty dealer.
		$GLOBALS['__ffl_test_options'] = array();
		$this->assertFalse( Attention::is_pickup( $this->gun_order( 1, array(), '' ) ) );
	}

	public function test_an_in_store_pickup_is_not_missing_a_signed_copy(): void {
		$order         = $this->gun_order( 1, array( 'A1' ), '123456789A12345' );
		$order->status = 'processing';
		$this->assertFalse( Attention::matches( 'copy', $order ) );
	}
}
