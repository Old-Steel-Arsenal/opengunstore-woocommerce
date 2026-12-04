<?php
/**
 * FflCore\ShipmentEmail — note suppression and card rendering, no WP runtime.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-order-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-order-tracking.php';
require_once __DIR__ . '/../../opengunstore/includes/class-shipment-email.php';

use FflCore\OrderTracking;
use FflCore\ShipmentEmail;

// The ShipStation Order_Util double is namespaced and therefore lives in
// tests/stubs/shipstation-order-util.php, required from bootstrap.php.
use WooCommerce\Shipping\ShipStation\Order_Util;

if ( ! function_exists( 'wc_get_order_notes' ) ) {
	function wc_get_order_notes( $args = array() ) {
		return $GLOBALS['__ffl_test_order_notes'] ?? array();
	}
}

final class ShipmentEmailTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_order_notes'] = array();
		ffl_test_reset_hooks();
		Order_Util::$count = 0;
	}

	private function order( array $meta = array() ): \WC_Order {
		$o       = new \WC_Order();
		$o->meta = $meta;
		return $o;
	}

	// --- registration -------------------------------------------------------

	public function test_registers_both_hooks(): void {
		( new ShipmentEmail() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_shipstation_shipnotify_send_tracking_note', 'suppress_duplicate_note' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_email_before_order_table', 'render' ) );
	}

	// --- suppression --------------------------------------------------------

	public function test_suppresses_when_shipment_completes_the_order(): void {
		Order_Util::$count = 2;
		$order             = $this->order( array( '_shipstation_shipped_item_count' => 2 ) );
		$this->assertFalse( ShipmentEmail::suppress_duplicate_note( true, 'note', $order, array() ) );
	}

	public function test_passes_through_on_partial_shipment(): void {
		// Package 1 of 2: the completed-order email will not fire, so the note
		// email is the customer's only notification and must survive.
		Order_Util::$count = 2;
		$order             = $this->order( array( '_shipstation_shipped_item_count' => 1 ) );
		$this->assertTrue( ShipmentEmail::suppress_duplicate_note( true, 'note', $order, array() ) );
	}

	public function test_suppresses_when_nothing_is_shippable(): void {
		Order_Util::$count = 0;
		$this->assertFalse( ShipmentEmail::suppress_duplicate_note( true, 'note', $this->order(), array() ) );
	}

	public function test_passes_through_without_an_order(): void {
		$this->assertTrue( ShipmentEmail::suppress_duplicate_note( true, 'note', null, array() ) );
	}

	public function test_preserves_an_incoming_false(): void {
		Order_Util::$count = 2;
		$order             = $this->order( array( '_shipstation_shipped_item_count' => 1 ) );
		$this->assertFalse( ShipmentEmail::suppress_duplicate_note( false, 'note', $order, array() ) );
	}

	// --- render guards ------------------------------------------------------

	private function shipped_order( array $extra = array() ): \WC_Order {
		return $this->order(
			array_merge(
				array(
					OrderTracking::META_SHIPMENTS => array(
						array( 'number' => '1Z999AA10123456784', 'carrier' => 'ups', 'ts' => 1785000000 ),
					),
				),
				$extra
			)
		);
	}

	private function render( \WC_Order $order, bool $admin = false, bool $plain = false, string $email_id = ShipmentEmail::EMAIL_ID ): string {
		ob_start();
		ShipmentEmail::render( $order, $admin, $plain, new \WC_Email( $email_id ) );
		return (string) ob_get_clean();
	}

	public function test_renders_nothing_for_another_email(): void {
		$this->assertSame( '', $this->render( $this->shipped_order(), false, false, 'customer_processing_order' ) );
	}

	public function test_renders_nothing_for_admin_copies(): void {
		$this->assertSame( '', $this->render( $this->shipped_order(), true ) );
	}

	public function test_renders_nothing_without_shipments(): void {
		$this->assertSame( '', $this->render( $this->order() ) );
	}

	public function test_renders_nothing_without_an_order(): void {
		ob_start();
		ShipmentEmail::render( null, false, false, new \WC_Email( ShipmentEmail::EMAIL_ID ) );
		$this->assertSame( '', (string) ob_get_clean() );
	}

	// --- html ---------------------------------------------------------------

	public function test_html_shows_number_carrier_and_links(): void {
		$html = $this->render( $this->shipped_order() );
		$this->assertStringContainsString( '1Z999AA10123456784', $html );
		$this->assertStringContainsString( 'UPS', $html );
		$this->assertStringContainsString( 'ups.com', $html );
		$this->assertStringContainsString( '/order-tracking/', $html );
	}

	public function test_html_uses_classes_not_inline_styles(): void {
		$html = $this->render( $this->shipped_order() );
		$this->assertStringContainsString( 'osa-ship__k', $html );
		$this->assertStringContainsString( 'osa-ship__num', $html );
		$this->assertStringNotContainsString( 'style=', $html );
	}

	public function test_html_labels_packages_when_split(): void {
		$order = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => 'A1', 'carrier' => 'ups', 'ts' => 0 ),
					array( 'number' => 'B2', 'carrier' => 'fedex', 'ts' => 0 ),
				),
			)
		);
		$html = $this->render( $order );
		$this->assertStringContainsString( 'Package 1', $html );
		$this->assertStringContainsString( 'Package 2', $html );
	}

	public function test_html_names_the_ffl_dealer(): void {
		$html = $this->render(
			$this->shipped_order(
				array(
					\FflCore\OrderMeta::KEY_NAME         => 'Lone Star Arms',
					\FflCore\OrderMeta::KEY_PREMISE_CITY => 'Austin',
				)
			)
		);
		$this->assertStringContainsString( 'FFL Dealer', $html );
		$this->assertStringContainsString( 'Lone Star Arms', $html );
	}

	public function test_html_escapes_hostile_values(): void {
		$order = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => '<script>x</script>', 'carrier' => 'ups', 'ts' => 0 ),
				),
			)
		);
		$this->assertStringNotContainsString( '<script>', $this->render( $order ) );
	}

	// --- states from the design spec (S1-S7) --------------------------------

	public function test_single_package_has_no_count_cell_and_no_package_number(): void {
		// S1: "Package 1 of 1" is noise; the count cell would be too.
		$html = $this->render( $this->shipped_order() );
		$this->assertStringNotContainsString( 'osa-ship__count', $html );
		$this->assertStringNotContainsString( 'Package 1 of', $html );
		$this->assertStringContainsString( 'UPS', $html );
	}

	public function test_split_shipment_shows_a_package_count(): void {
		// S5.
		$order = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => 'A1', 'carrier' => 'ups', 'ts' => 0 ),
					array( 'number' => 'B2', 'carrier' => 'fedex', 'ts' => 0 ),
					array( 'number' => 'C3', 'carrier' => 'usps', 'ts' => 0 ),
				),
			)
		);
		$html = $this->render( $order );
		$this->assertStringContainsString( '3 packages', $html );
		$this->assertStringContainsString( 'Package 1 of 3', $html );
		$this->assertStringContainsString( 'Package 3 of 3', $html );
	}

	public function test_residential_orders_say_ship_to(): void {
		// S2.
		$o                 = $this->shipped_order();
		$o->shipping_name  = 'Jane Roe';
		$o->shipping_city  = 'Dallas';
		$html              = $this->render( $o );
		$this->assertStringContainsString( 'Ship To', $html );
		$this->assertStringNotContainsString( 'FFL Dealer', $html );
	}

	public function test_missing_timestamp_degrades_to_carrier_only(): void {
		// S3.
		$order = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => 'A1', 'carrier' => 'ups', 'ts' => 0 ),
				),
			)
		);
		$html = $this->render( $order );
		$this->assertStringContainsString( 'UPS', $html );
		$this->assertStringNotContainsString( 'Shipped ', $html );
	}

	public function test_unrecognised_carrier_still_names_itself_but_gets_no_button(): void {
		// S4. carrier_label() uppercases anything it does not recognise rather
		// than returning empty, and naming the carrier beats hiding it -- the
		// customer learns who has the parcel. What S4 is really about is that a
		// carrier with no deep link renders NO call to action: an empty button
		// or a link to nowhere is worse than none.
		$order = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => 'X1', 'carrier' => 'pigeon', 'ts' => 0 ),
				),
			)
		);
		$html = $this->render( $order );
		$this->assertStringContainsString( 'PIGEON', $html );
		$this->assertStringContainsString( 'X1', $html );
		$this->assertStringNotContainsString( 'osa-ship__cta', $html );
	}

	public function test_absent_carrier_falls_back_to_a_generic_label(): void {
		// The other end of the degradation chain: no carrier string at all.
		$order = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => 'X1', 'carrier' => '', 'ts' => 0 ),
				),
			)
		);
		$html = $this->render( $order );
		$this->assertStringContainsString( 'Tracking number', $html );
		$this->assertStringNotContainsString( 'osa-ship__cta', $html );
	}

	public function test_missing_ship_to_omits_the_destination_block(): void {
		// S7.
		$html = $this->render( $this->shipped_order() );
		$this->assertStringNotContainsString( 'osa-ship__sub', $html );
		$this->assertStringContainsString( 'osa-ship__num', $html );
	}

	public function test_last_block_drops_its_hairline(): void {
		// F3: the foot carries an ink rule; a hairline on the last block above
		// it stacks into a doubled 2px line -- the exact defect the redesign
		// existed to remove.
		$order = $this->order(
			array(
				OrderTracking::META_SHIPMENTS => array(
					array( 'number' => 'A1', 'carrier' => 'ups', 'ts' => 0 ),
					array( 'number' => 'B2', 'carrier' => 'fedex', 'ts' => 0 ),
				),
			)
		);
		$html = $this->render( $order );
		$this->assertSame( 1, substr_count( $html, 'osa-ship__block--last' ) );
		// It must be the final block, not the first.
		$this->assertGreaterThan( strpos( $html, 'A1' ), strpos( $html, 'osa-ship__block--last' ) );
	}

	public function test_single_block_is_also_the_last_block(): void {
		$this->assertStringContainsString( 'osa-ship__block--last', $this->render( $this->shipped_order() ) );
	}

	// --- plain text ---------------------------------------------------------

	public function test_plain_text_has_no_markup(): void {
		$text = $this->render( $this->shipped_order(), false, true );
		$this->assertStringContainsString( '1Z999AA10123456784', $text );
		$this->assertStringNotContainsString( '<', $text );
	}
}
