<?php
/**
 * `ffl-core/v1/orders/<id>/serials`: the POS writes one unit's serial back.
 *
 * The cases are the ones that would put a serial on the wrong gun or lose one:
 * a line from another order, a unit the line does not have, the other units of
 * the line left alone, and nothing written when any unit is bad. The order is
 * never saved (that would recalculate nothing here, but fire the webhook that
 * echoes the pick back to the POS).
 */
declare( strict_types=1 );

use FflCore\Pos\SerialsRoute;
use FflCore\Serials;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wc_update_order_item_meta' ) ) {
	function wc_update_order_item_meta( $item_id, $key, $value ) {
		$GLOBALS['__ffl_test_item_meta'][ (int) $item_id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wc_get_order_item_meta' ) ) {
	function wc_get_order_item_meta( $item_id, $key, $single = true ) {
		return $GLOBALS['__ffl_test_item_meta'][ (int) $item_id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'rest_get_url_prefix' ) ) {
	function rest_get_url_prefix(): string { return 'wp-json'; }
}

require_once __DIR__ . '/../../WcStubs.php';
require_once __DIR__ . '/../../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../../opengunstore/includes/pos/class-connection-route.php';
require_once __DIR__ . '/../../../opengunstore/includes/pos/class-serials-route.php';

final class SerialsRouteJsonRequest extends WP_REST_Request {
	public function __construct( private array $json, array $params = array() ) { parent::__construct( $params ); }
	public function get_json_params(): array { return $this->json; }
}

final class SerialsRouteTest extends TestCase {

	private const ORDER = 701;
	private const RIFLE = 21; // qty 2
	private const SCOPE = 22; // qty 1
	private const AMMO  = 23; // not a firearm

	private \WC_Order $order;

	protected function setUp(): void {
		$GLOBALS['__ffl_test_item_meta'] = array();
		$GLOBALS['__ffl_test_orders']    = array();
		$this->order        = new \WC_Order();
		$this->order->id    = self::ORDER;
		$gun                = new FflCoreCrFakeProduct( array( \FflCore\ProductMeta::KEY_FIREARM => 'yes' ) );
		$this->order->items = array(
			self::RIFLE => new \WC_Order_Item_Product( $gun, 'Surplus Rifle', 2, 600.0 ),
			self::SCOPE => new \WC_Order_Item_Product( $gun, 'Pistol', 1, 400.0 ),
			self::AMMO  => new \WC_Order_Item_Product( new FflCoreCrFakeProduct( array(), 9, 'Ammo' ), 'Ammo', 1, 30.0 ),
		);
		$GLOBALS['__ffl_test_orders'][ self::ORDER ] = $this->order;
	}

	protected function tearDown(): void {
		$GLOBALS['__ffl_test_item_meta'] = array();
		$GLOBALS['__ffl_test_orders']    = array();
	}

	private function put( array $units, ?string $by = 'clerk', int $order = self::ORDER ) {
		$body = array( 'units' => $units );
		if ( null !== $by ) {
			$body['by'] = $by;
		}
		return ( new SerialsRoute() )->put( new SerialsRouteJsonRequest( $body, array( 'id' => (string) $order ) ) );
	}

	private function stored( int $item ) {
		return $GLOBALS['__ffl_test_item_meta'][ $item ][ Serials::META_KEY ] ?? null;
	}

	public function test_a_unit_is_set_and_the_line_s_other_unit_is_left_alone(): void {
		$GLOBALS['__ffl_test_item_meta'][ self::RIFLE ][ Serials::META_KEY ] = array( 'A1' );
		$r = $this->put( array( array( 'item_id' => self::RIFLE, 'index' => 1, 'serial' => ' B2 ' ) ) );

		$this->assertInstanceOf( WP_REST_Response::class, $r );
		$this->assertSame( array( 'A1', 'B2' ), $this->stored( self::RIFLE ) );
		$this->assertSame( array( self::RIFLE => array( 'A1', 'B2' ) ), $r->get_data()['serials'] );
		$this->assertSame( 0, $this->order->save_count );
	}

	public function test_a_later_unit_keeps_its_slot_when_the_earlier_one_is_blank(): void {
		$this->put( array( array( 'item_id' => self::RIFLE, 'index' => 1, 'serial' => 'B2' ) ) );
		$this->assertSame( array( '', 'B2' ), $this->stored( self::RIFLE ) );
	}

	public function test_an_empty_serial_clears_the_unit(): void {
		$GLOBALS['__ffl_test_item_meta'][ self::RIFLE ][ Serials::META_KEY ] = array( 'A1', 'B2' );
		$this->put( array( array( 'item_id' => self::RIFLE, 'index' => 1, 'serial' => '' ) ) );
		$this->assertSame( array( 'A1' ), $this->stored( self::RIFLE ) );
		$this->assertStringContainsString( 'cleared', end( $this->order->notes ) );
	}

	public function test_the_change_is_noted_privately_with_who_made_it(): void {
		$this->put( array( array( 'item_id' => self::SCOPE, 'index' => 0, 'serial' => 'P9' ) ) );
		$this->assertCount( 1, $this->order->notes );
		$this->assertStringContainsString( 'clerk', $this->order->notes[0] );
		$this->assertStringContainsString( 'Pistol: P9', $this->order->notes[0] );
	}

	public function test_writing_what_is_already_there_adds_no_note(): void {
		$GLOBALS['__ffl_test_item_meta'][ self::SCOPE ][ Serials::META_KEY ] = array( 'P9' );
		$this->put( array( array( 'item_id' => self::SCOPE, 'index' => 0, 'serial' => 'P9' ) ) );
		$this->assertSame( array(), $this->order->notes );
	}

	public function test_a_line_of_another_order_is_refused(): void {
		$r = $this->put( array( array( 'item_id' => 999, 'index' => 0, 'serial' => 'X' ) ) );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( 400, $r->get_error_data()['status'] );
	}

	public function test_a_unit_the_line_does_not_have_is_refused(): void {
		foreach ( array( -1, 2, 'x' ) as $index ) {
			$r = $this->put( array( array( 'item_id' => self::RIFLE, 'index' => $index, 'serial' => 'X' ) ) );
			$this->assertInstanceOf( WP_Error::class, $r, (string) $index );
		}
	}

	public function test_one_bad_unit_writes_nothing(): void {
		$r = $this->put( array(
			array( 'item_id' => self::SCOPE, 'index' => 0, 'serial' => 'P9' ),
			array( 'item_id' => self::RIFLE, 'index' => 0, 'serial' => str_repeat( 'x', 51 ) ),
		) );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertNull( $this->stored( self::SCOPE ) );
		$this->assertSame( array(), $this->order->notes );
	}

	public function test_a_unit_without_a_serial_key_is_refused_not_cleared(): void {
		$GLOBALS['__ffl_test_item_meta'][ self::SCOPE ][ Serials::META_KEY ] = array( 'P9' );
		$r = $this->put( array( array( 'item_id' => self::SCOPE, 'index' => 0 ) ) );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( 'P9' ), $this->stored( self::SCOPE ) );
	}

	public function test_a_line_that_is_not_a_firearm_is_refused(): void {
		$r = $this->put( array( array( 'item_id' => self::AMMO, 'index' => 0, 'serial' => 'X' ) ) );
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertNull( $this->stored( self::AMMO ) );
	}

	public function test_an_older_string_value_keeps_its_serial(): void {
		foreach ( array( 'A1', '["A1"]' ) as $legacy ) {
			$GLOBALS['__ffl_test_item_meta'][ self::RIFLE ][ Serials::META_KEY ] = $legacy;
			$this->put( array( array( 'item_id' => self::RIFLE, 'index' => 1, 'serial' => 'B2' ) ) );
			$this->assertSame( array( 'A1', 'B2' ), $this->stored( self::RIFLE ), $legacy );
		}
	}

	public function test_an_unchanged_unit_writes_nothing(): void {
		$GLOBALS['__ffl_test_item_meta'][ self::SCOPE ][ Serials::META_KEY ] = 'P9';
		$this->put( array( array( 'item_id' => self::SCOPE, 'index' => 0, 'serial' => 'P9' ) ) );
		$this->assertSame( 'P9', $this->stored( self::SCOPE ) );
		$this->put( array( array( 'item_id' => self::RIFLE, 'index' => 0, 'serial' => '' ) ) );
		$this->assertNull( $this->stored( self::RIFLE ) );
	}

	public function test_missing_units_and_unknown_orders(): void {
		$this->assertSame( 400, $this->put( array() )->get_error_data()['status'] );
		$this->assertSame( 404, $this->put( array( array( 'item_id' => self::SCOPE, 'index' => 0, 'serial' => 'P9' ) ), null, 12345 )->get_error_data()['status'] );
	}

	public function test_woocommerce_authenticates_only_this_route(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/orders/701/serials';
		$this->assertTrue( SerialsRoute::is_ours( false ) );
		$_SERVER['REQUEST_URI'] = '/?rest_route=/ffl-core/v1/orders/701/serials';
		$this->assertTrue( SerialsRoute::is_ours( false ) );
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/orders/701';
		$this->assertFalse( SerialsRoute::is_ours( false ) );
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php?x=/wp-json/ffl-core/v1/orders/701/serials';
		$this->assertFalse( SerialsRoute::is_ours( false ), 'only the path or rest_route itself' );
		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_slots_keep_inner_blanks_and_drop_trailing_ones(): void {
		$this->assertSame( array( '', 'B' ), Serials::slots( array( null, ' B ', '', str_repeat( 'x', 51 ) ) ) );
		$this->assertSame( array( '', '', 'C' ), Serials::with_slot( '', 2, 'C' ) );
		$this->assertSame( array( 'POS', 'Woo' ), Serials::merge_edits( array( 'POS', '' ), array( '', '' ), array( '', 'Woo' ) ),
			'a unit the screen did not change keeps what was stored since' );
		$this->assertSame( array(), Serials::merge_edits( array( 'A' ), array( 'A' ), array( '' ) ), 'a cleared unit clears' );
	}
}
