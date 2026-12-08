<?php
/**
 * AjaxHandler::handle_save_serials() and the inline serial inputs it serves.
 *
 * The endpoint is the only writer of the per-unit serials the POS reads off the
 * order-updated webhook, so the cases here are the ones that would lose or
 * misplace a serial: ownership of the line item, blank slots staying in place,
 * the 50-char cap, and the save() that fires the webhook.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\AjaxHandler;
use FflCore\OrderScreen;
use FflCore\Serials;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'FFL_CORE_VERSION' ) ) { define( 'FFL_CORE_VERSION', 'test' ); }

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $t, $d = null ) { return esc_attr( $t ); }
}
// Order-item meta, over a bag: item id => key => value.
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

require_once __DIR__ . '/../HookStubs.php';
require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-api-client.php';
require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-document-storage.php';
require_once __DIR__ . '/../../opengunstore/includes/class-order-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../opengunstore/public/class-ajax-handler.php';
require_once __DIR__ . '/../../opengunstore/admin/class-order-screen.php';

final class SaveSerialsAjaxTest extends TestCase {

	private const ORDER_ID = 601;
	private const ITEM     = 11;
	private const OTHER    = 99; // a line item that belongs to some other order

	private \WC_Order $order;

	protected function setUp(): void {
		$GLOBALS['__ffl_test_caps']      = array( 'edit_shop_orders' => true );
		$GLOBALS['__ffl_test_item_meta'] = array();
		$GLOBALS['__ffl_test_orders']    = array();
		$_POST                           = array();

		$this->order                 = new \WC_Order();
		$this->order->id             = self::ORDER_ID;
		$this->order->items          = array( self::ITEM => new \WC_Order_Item_Product( null, 'Colt 1911', 1, 900.0 ) );
		$GLOBALS['__ffl_test_orders'][ self::ORDER_ID ] = $this->order;
	}

	protected function tearDown(): void {
		$GLOBALS['__ffl_test_caps']      = array();
		$GLOBALS['__ffl_test_item_meta'] = array();
		$GLOBALS['__ffl_test_orders']    = array();
		$_POST                           = array();
	}

	private function post( array $serials, array $extra = array() ): void {
		$_POST = array_merge(
			array(
				'_nonce'   => wp_create_nonce( AjaxHandler::NONCE_ADMIN ),
				'order_id' => (string) self::ORDER_ID,
				'serials'  => json_encode( $serials ),
			),
			$extra
		);
	}

	private function call(): FflCoreTestJsonResponse {
		try {
			( new AjaxHandler() )->handle_save_serials();
		} catch ( FflCoreTestJsonResponse $r ) {
			return $r;
		}
		$this->fail( 'handle_save_serials() returned without sending a JSON response' );
	}

	private function saved( int $item = self::ITEM ) {
		return $GLOBALS['__ffl_test_item_meta'][ $item ][ Serials::META_KEY ] ?? null;
	}

	// ------------------------------------------------------------ the gate

	public function test_the_action_is_registered(): void {
		ffl_test_reset_hooks();
		( new AjaxHandler() )->register();
		$this->assertNotNull( ffl_test_hook( 'wp_ajax_' . AjaxHandler::ACTION_SAVE_SERIALS, 'handle_save_serials' ) );
	}

	public function test_without_the_capability_nothing_is_written(): void {
		$GLOBALS['__ffl_test_caps'] = array();
		$this->post( array( self::ITEM => array( 'SN1' ) ) );
		$r = $this->call();

		$this->assertFalse( $r->success );
		$this->assertSame( 403, $r->status );
		$this->assertNull( $this->saved() );
		$this->assertSame( 0, $this->order->save_count );
	}

	public function test_manage_woocommerce_alone_is_enough(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );
		$this->post( array( self::ITEM => array( 'SN1' ) ) );
		$this->assertTrue( $this->call()->success );
	}

	public function test_a_wrong_nonce_is_refused(): void {
		$this->post( array( self::ITEM => array( 'SN1' ) ), array( '_nonce' => wp_create_nonce( OrderScreen::ACTION_CHANGE_FFL ) ) );
		$r = $this->call();

		$this->assertSame( 403, $r->status );
		$this->assertNull( $this->saved() );
	}

	public function test_an_unknown_order_is_a_404(): void {
		$this->post( array( self::ITEM => array( 'SN1' ) ), array( 'order_id' => '12345' ) );
		$this->assertSame( 404, $this->call()->status );
	}

	public function test_a_payload_that_is_not_json_is_a_422(): void {
		$this->post( array(), array( 'serials' => 'not json' ) );
		$r = $this->call();

		$this->assertSame( 422, $r->status );
		$this->assertNull( $this->saved() );
	}

	// ------------------------------------------------------------ what gets written

	public function test_a_line_item_of_another_order_is_ignored(): void {
		$this->post( array( self::OTHER => array( 'STOLEN' ), self::ITEM => array( 'SN1' ) ) );
		$r = $this->call();

		$this->assertTrue( $r->success );
		$this->assertSame( 1, $r->data['updated'] );
		$this->assertSame( array( 'SN1' ), $this->saved() );
		$this->assertNull( $this->saved( self::OTHER ), 'an item id that is not on this order must not be written' );
	}

	public function test_values_are_trimmed_and_tags_stripped(): void {
		$this->post( array( self::ITEM => array( '  AB-123  ', '<b>XY9</b>' ) ) );
		$this->call();

		$this->assertSame( array( 'AB-123', 'XY9' ), $this->saved() );
	}

	public function test_blank_slots_in_the_middle_stay_in_place_and_trailing_ones_go(): void {
		// Unit #2's serial must still be unit #2's on reload, so the gap stays.
		$this->post( array( self::ITEM => array( 'SN1', '', 'SN3', '', '' ) ) );
		$this->call();

		$this->assertSame( array( 'SN1', '', 'SN3' ), $this->saved() );
	}

	public function test_a_unit_this_screen_did_not_change_keeps_a_later_pos_pick(): void {
		// The page loaded with both units blank; the POS has since named unit #2.
		$GLOBALS['__ffl_test_item_meta'][ self::ITEM ][ Serials::META_KEY ] = array( '', 'POS-2' );
		$this->post( array( self::ITEM => array( 'WOO-1', '' ) ), array( 'before' => json_encode( array( self::ITEM => array( '', '' ) ) ) ) );
		$this->assertTrue( $this->call()->success );
		$this->assertSame( array( 'WOO-1', 'POS-2' ), $this->saved() );
	}

	public function test_clearing_every_field_stores_an_empty_list(): void {
		$this->post( array( self::ITEM => array( '', '  ' ) ) );
		$this->call();

		$this->assertSame( array(), $this->saved() );
	}

	public function test_a_value_over_50_characters_is_dropped_not_truncated(): void {
		$this->post( array( self::ITEM => array( str_repeat( 'A', 50 ), str_repeat( 'B', 51 ) ) ) );
		$this->call();

		// 50 is allowed; 51 becomes a blank slot (and, being last, goes entirely).
		$this->assertSame( array( str_repeat( 'A', 50 ) ), $this->saved() );
	}

	public function test_numeric_serials_are_kept_as_strings_and_junk_types_blank(): void {
		$this->post( array( self::ITEM => array( 12345, array( 'nested' ), 'SN3' ) ) );
		$this->call();

		$this->assertSame( array( '12345', '', 'SN3' ), $this->saved() );
	}

	public function test_a_non_list_for_an_item_is_skipped(): void {
		$this->post( array( self::ITEM => 'SN1' ) );
		$r = $this->call();

		$this->assertSame( 0, $r->data['updated'] );
		$this->assertNull( $this->saved() );
	}

	public function test_it_notes_the_change_and_saves_the_order_so_the_pos_hears_about_it(): void {
		$this->post( array( self::ITEM => array( 'SN1' ) ) );
		$this->call();

		$this->assertSame( array( 'Firearm serial numbers updated (1 item(s)).' ), $this->order->notes );
		$this->assertSame( 1, $this->order->save_count, 'WC_Order::save() is what fires the order.updated webhook' );
	}

	// ------------------------------------------------------------ the inline inputs

	private function inputs( int $qty, array $saved, bool $firearm = true ): string {
		$GLOBALS['__ffl_test_item_meta'][ self::ITEM ][ Serials::META_KEY ] = $saved;
		$product = new FflCoreCrFakeProduct( array( '_firearm_product' => $firearm ? 'yes' : 'no' ) );
		$item    = new \WC_Order_Item_Product( $product, 'Colt 1911', $qty, 900.0 );
		ob_start();
		( new OrderScreen() )->render_serial_inputs_inline( self::ITEM, $item, $product );
		return (string) ob_get_clean();
	}

	public function test_one_input_per_unit_with_the_cap_and_no_save_button(): void {
		$html = $this->inputs( 3, array() );

		$this->assertSame( 3, substr_count( $html, 'class="ffl-core-serial-input"' ) );
		$this->assertSame( 3, substr_count( $html, 'maxlength="50"' ) );
		$this->assertStringContainsString( 'Serial numbers', $html );
		$this->assertStringContainsString( '#3', $html );
		$this->assertStringNotContainsString( '<button', $html, 'serials save on blur or Enter' );
		$this->assertStringContainsString( 'role="status"', $html );
	}

	public function test_saved_values_are_prefilled_and_a_single_unit_has_no_index(): void {
		$html = $this->inputs( 1, array( 'SN-ONE' ) );

		$this->assertSame( 1, substr_count( $html, 'class="ffl-core-serial-input"' ) );
		$this->assertStringContainsString( 'value="SN-ONE"', $html );
		$this->assertStringNotContainsString( 'ffl-core-idx', $html );
	}

	public function test_rows_never_drop_below_the_serials_already_on_record(): void {
		// Quantity was reduced to 1 after two serials were entered: both stay visible.
		$html = $this->inputs( 1, array( 'SN-A', 'SN-B' ) );

		$this->assertSame( 2, substr_count( $html, 'class="ffl-core-serial-input"' ) );
		$this->assertStringContainsString( 'value="SN-A"', $html );
		$this->assertStringContainsString( 'value="SN-B"', $html );
	}

	public function test_a_non_firearm_line_gets_no_inputs(): void {
		$this->assertSame( '', $this->inputs( 2, array(), false ) );
	}

	// ------------------------------------------------------------ the autosave script

	private function script(): string {
		$m = new \ReflectionMethod( OrderScreen::class, 'serial_inline_js' );
		return (string) $m->invoke( new OrderScreen() );
	}

	public function test_it_saves_once_per_line_when_focus_leaves_it_or_on_enter(): void {
		$js = $this->script();

		// Not per input: no change listener, and moving between a line's own inputs is skipped.
		$this->assertStringNotContainsString( "addEventListener('change'", $js );
		$this->assertStringContainsString( "addEventListener('focusout'", $js );
		$this->assertStringContainsString( 'block.contains(e.relatedTarget)', $js );
		$this->assertStringContainsString( "save(e.target.closest('.ffl-core-serial-block'), true)", $js );
		// An edit made while a save is in flight is queued, not raced.
		$this->assertStringContainsString( 'block._again = true', $js );
	}

	public function test_removing_a_saved_serial_waits_for_enter(): void {
		$js = $this->script();

		$this->assertStringContainsString( 'if (removes && !confirmed && !block._confirmed)', $js );
		$this->assertStringContainsString( 'Press Enter to remove the serial', $js );
	}

	public function test_the_scripts_words_are_translatable_strings(): void {
		$js = $this->script();

		$this->assertStringContainsString( 'var T = {"saving":', $js );
		foreach ( array( 'T.saving', 'T.saved', 'T.failed', 'T.confirm' ) as $use ) {
			$this->assertStringContainsString( $use, $js );
		}
		// No English left as a literal inside a say() call.
		$this->assertDoesNotMatchRegularExpression( "/say\\(block, '[A-Za-z]/", $js );
	}
}
