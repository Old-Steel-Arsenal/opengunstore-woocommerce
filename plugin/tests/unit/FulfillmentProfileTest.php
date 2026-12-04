<?php
/**
 * Pure unit tests for FflCore\FulfillmentProfile and FulfillmentNotice — the
 * storefront's read-only view of the POS's fulfillment meta.
 */
declare( strict_types=1 );

use FflCore\FulfillmentProfile;
use FflCore\FulfillmentNotice;
use FflCore\ProductMeta;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-fulfillment-profile.php';
require_once __DIR__ . '/../../opengunstore/public/class-fulfillment-notice.php';

if ( ! function_exists( '_n' ) ) {
	function _n( $single, $plural, $number, $domain = null ) { return 1 === (int) $number ? $single : $plural; }
}
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) {
		return $GLOBALS['__ffl_test_products'][ (int) $id ] ?? false;
	}
}

final class FulfillmentFakeProduct extends \WC_Product {
	/** @param array<string,string> $meta */
	public function __construct( private array $meta = array(), private bool $in_stock = true, private int $parent = 0 ) {}
	public function get_meta( $key = '', $single = true, $context = 'view' ) { return $this->meta[ $key ] ?? ''; }
	public function is_in_stock(): bool { return $this->in_stock; }
	public function get_parent_id(): int { return $this->parent; }
	public function get_id(): int { return 0; }
}

final class FulfillmentProfileTest extends TestCase {

	protected function tearDown(): void {
		// The states table is process-global; leave it as we found it for suites
		// that assert against a site WITHOUT one.
		unset( $GLOBALS['__ffl_test_wc'] );
	}

	protected function setUp(): void {
		FflCoreTestWc::install( array( 'US' => array( 'CA' => 'California', 'NY' => 'New York', 'TX' => 'Texas' ) ) );
		$GLOBALS['__ffl_test_options'] = array();
	}

	// ------------------------------------------------------------- parsing

	/** @dataProvider modes */
	public function test_mode_is_the_pos_spelling_or_store_stock( $raw, string $expected ): void {
		$this->assertSame( $expected, FulfillmentProfile::parse_mode( $raw ) );
	}

	public static function modes(): array {
		return array(
			'direct'        => array( 'Direct', 'direct' ),
			'to store'      => array( 'To Store', 'to_store' ),
			'case/space'    => array( '  direct ', 'direct' ),
			'absent'        => array( '', 'stock' ),
			'null'          => array( null, 'stock' ),
			'garbage'       => array( 'Dropship', 'stock' ),   // fail closed: never a promise from a typo
			'not a string'  => array( array( 'Direct' ), 'stock' ),
		);
	}

	/** @dataProvider leadDays */
	public function test_lead_days_parse_min_max_or_nothing( $raw, ?array $expected ): void {
		$this->assertSame( $expected, FulfillmentProfile::parse_lead_days( $raw ) );
	}

	public static function leadDays(): array {
		return array(
			'range'      => array( '3-7', array( 3, 7 ) ),
			'en dash'    => array( '3–7', array( 3, 7 ) ),
			'spaced'     => array( '3 - 7', array( 3, 7 ) ),
			'single'     => array( '5', array( 5, 5 ) ),
			'int'        => array( 5, array( 5, 5 ) ),
			'zero'       => array( '0', null ),
			'reversed'   => array( '7-3', null ),
			'words'      => array( '3 to 7', null ),
			'empty'      => array( '', null ),
			'null'       => array( null, null ),
		);
	}

	public function test_profile_reads_the_pos_meta_and_the_parent_for_a_variation(): void {
		$parent = new FulfillmentFakeProduct( array( '_osa_fulfillment_mode' => 'Direct', '_osa_lead_days' => '3-7', '_osa_restricted_states' => 'CA,NY' ) );
		$GLOBALS['__ffl_test_products'] = array( 9 => $parent );
		$variation = new FulfillmentFakeProduct( array(), true, 9 );

		$p = FulfillmentProfile::for_product( $variation );
		$this->assertSame( 'direct', $p['mode'] );
		$this->assertSame( array( 3, 7 ), $p['lead_days'] );
		$this->assertSame( array( 'CA', 'NY' ), $p['restricted_states'] );
		$this->assertTrue( $p['in_stock'] );
	}

	public function test_a_non_product_is_store_stock_and_out_of_stock(): void {
		$this->assertSame( FulfillmentProfile::empty(), FulfillmentProfile::for_product( null ) );
		$this->assertSame( 'stock', FulfillmentProfile::empty()['mode'] );
	}

	// ----------------------------------------------------------- sentences

	public function test_promise_names_the_lane_and_the_lead_time(): void {
		$this->assertSame(
			'Ships direct from our distributor · 3–7 business days',
			FulfillmentProfile::promise_text( array( 'mode' => 'direct', 'lead_days' => array( 3, 7 ), 'in_stock' => true ) )
		);
		$this->assertSame(
			'Ships after arriving at our store',
			FulfillmentProfile::promise_text( array( 'mode' => 'to_store', 'lead_days' => null, 'in_stock' => true ) )
		);
		// The house's lead time is its drop-ship window; a to-store unit adds
		// inbound freight and our reship, so it is not promised there.
		$this->assertSame(
			'Ships after arriving at our store',
			FulfillmentProfile::promise_text( array( 'mode' => 'to_store', 'lead_days' => array( 3, 7 ), 'in_stock' => true ) )
		);
		$this->assertSame(
			'Ships direct from our distributor · 1 business day',
			FulfillmentProfile::promise_text( array( 'mode' => 'direct', 'lead_days' => array( 1, 1 ), 'in_stock' => true ) )
		);
	}

	public function test_no_promise_for_store_stock_or_anything_out_of_stock(): void {
		$this->assertSame( '', FulfillmentProfile::promise_text( array( 'mode' => 'stock', 'lead_days' => array( 3, 7 ), 'in_stock' => true ) ) );
		// A lead time next to WooCommerce's own "out of stock" would be a lie.
		$this->assertSame( '', FulfillmentProfile::promise_text( array( 'mode' => 'direct', 'lead_days' => array( 3, 7 ), 'in_stock' => false ) ) );
	}

	// ------------------------------------------------------------ pre-order

	/** @dataProvider preorderFlags */
	public function test_preorder_flag_is_exactly_one( $raw, bool $expected ): void {
		$this->assertSame( $expected, FulfillmentProfile::parse_preorder( $raw ) );
	}

	public static function preorderFlags(): array {
		return array(
			'string 1' => array( '1', true ),
			'int 1'    => array( 1, true ),
			'spaced'   => array( ' 1 ', true ),
			'zero'     => array( '0', false ),
			'empty'    => array( '', false ),
			'null'     => array( null, false ),
			'yes'      => array( 'yes', false ),
			'array'    => array( array( '1' ), false ),
		);
	}

	/** @dataProvider etas */
	public function test_eta_is_a_real_calendar_date_or_nothing( $raw, ?string $expected ): void {
		$this->assertSame( $expected, FulfillmentProfile::parse_eta( $raw ) );
	}

	public static function etas(): array {
		return array(
			'ok'           => array( '2099-12-08', '2099-12-08' ),
			'trimmed'      => array( ' 2099-12-08 ', '2099-12-08' ),
			'empty'        => array( '', null ),
			'null'         => array( null, null ),
			'not a date'   => array( '2099-02-30', null ),
			'wrong format' => array( '12/08/2099', null ),
			'datetime'     => array( '2099-12-08 10:00', null ),
			'not a string' => array( 20991208, null ),
		);
	}

	public function test_profile_reads_the_preorder_meta_and_the_parent_for_a_variation(): void {
		$GLOBALS['__ffl_test_products'] = array( 9 => new FulfillmentFakeProduct( array( '_osa_preorder' => '1', '_osa_preorder_eta' => '2099-12-08' ) ) );
		$p = FulfillmentProfile::for_product( new FulfillmentFakeProduct( array(), true, 9 ) );
		$this->assertTrue( $p['preorder'] );
		$this->assertSame( '2099-12-08', $p['preorder_eta'] );

		$plain = FulfillmentProfile::for_product( new FulfillmentFakeProduct( array( '_osa_preorder' => '' ) ) );
		$this->assertFalse( $plain['preorder'] );
		$this->assertNull( $plain['preorder_eta'] );
	}

	public function test_preorder_promise_with_and_without_an_eta(): void {
		$base = array( 'mode' => 'stock', 'lead_days' => null, 'in_stock' => true, 'preorder' => true );
		$this->assertSame( 'Pre-order · ships Dec', FulfillmentProfile::promise_text( $base + array( 'preorder_eta' => '2099-12-08' ) ) );
		$this->assertSame( 'Pre-order · ships Jan', FulfillmentProfile::promise_text( $base + array( 'preorder_eta' => '2100-01-03' ) ) );
		$this->assertSame( 'Pre-order', FulfillmentProfile::promise_text( $base + array( 'preorder_eta' => null ) ) );
		$this->assertSame( 'Pre-order', FulfillmentProfile::promise_text( $base ) );
	}

	public function test_a_past_or_malformed_eta_is_not_promised(): void {
		$base = array( 'mode' => 'stock', 'lead_days' => null, 'in_stock' => true, 'preorder' => true );
		$this->assertSame( 'Pre-order', FulfillmentProfile::promise_text( $base + array( 'preorder_eta' => '2001-12-08' ) ) );
		$this->assertSame( 'Pre-order', FulfillmentProfile::promise_text( $base + array( 'preorder_eta' => 'soon' ) ) );
	}

	public function test_preorder_replaces_the_lane_sentence_but_never_an_out_of_stock_page(): void {
		$direct = array( 'mode' => 'direct', 'lead_days' => array( 3, 7 ), 'preorder' => true, 'preorder_eta' => '2099-12-08' );
		$this->assertSame( 'Pre-order · ships Dec', FulfillmentProfile::promise_text( $direct + array( 'in_stock' => true ) ) );
		$this->assertSame( '', FulfillmentProfile::promise_text( $direct + array( 'in_stock' => false ) ) );
	}

	public function test_non_preorder_promise_is_unchanged(): void {
		$this->assertSame(
			'Ships direct from our distributor · 3–7 business days',
			FulfillmentProfile::promise_text( array( 'mode' => 'direct', 'lead_days' => array( 3, 7 ), 'in_stock' => true, 'preorder' => false, 'preorder_eta' => '2099-12-08' ) )
		);
		$this->assertSame( '', FulfillmentProfile::promise_text( array( 'mode' => 'stock', 'in_stock' => true, 'preorder' => false, 'preorder_eta' => '2099-12-08' ) ) );
	}

	public function test_restriction_spells_out_known_states_and_keeps_unknown_codes(): void {
		$this->assertSame(
			'Cannot ship to: California, New York, ZZ',
			FulfillmentProfile::restriction_text( array( 'restricted_states' => array( 'CA', 'NY', 'ZZ' ) ) )
		);
		$this->assertSame( '', FulfillmentProfile::restriction_text( array( 'restricted_states' => array() ) ) );
	}

	// ---------------------------------------------------------------- cart

	private function item( string $mode, string $lead = '', bool $firearm = false, bool $ammo = false ): array {
		return array( 'data' => new FulfillmentFakeProduct( array(
			'_osa_fulfillment_mode'     => $mode,
			'_osa_lead_days'            => $lead,
			ProductMeta::KEY_FIREARM    => $firearm ? 'yes' : 'no',
			ProductMeta::KEY_AMMUNITION => $ammo ? 'yes' : 'no',
		) ) );
	}

	public function test_a_single_lane_cart_is_one_parcel_and_says_nothing(): void {
		$s = FulfillmentProfile::summarize_cart( array( $this->item( '' ), $this->item( '' ) ) );
		$this->assertSame( 1, $s['parcels'] );
		$this->assertSame( '', $s['text'] );

		$only_direct = FulfillmentProfile::summarize_cart( array( $this->item( 'Direct', '3-7' ) ) );
		$this->assertSame( 1, $only_direct['parcels'] );
		$this->assertSame( '', $only_direct['text'] );
	}

	public function test_a_split_cart_counts_lines_per_lane_and_widens_the_lead_time(): void {
		$s = FulfillmentProfile::summarize_cart( array(
			$this->item( '' ),
			$this->item( 'Direct', '3-7' ),
			$this->item( 'Direct', '5-10' ),
			$this->item( 'To Store' ),
		) );
		$this->assertSame( array( 'store' => 1, 'direct' => 2, 'to_store' => 1 ), array_intersect_key( $s, array_flip( array( 'store', 'direct', 'to_store' ) ) ) );
		$this->assertSame( 3, $s['parcels'] );
		$this->assertSame( array( 3, 10 ), $s['lead_days'], 'one slow item holds the whole parcel' );
		$this->assertSame(
			// Two direct lines may come from two houses: the count is a floor.
			'Your order ships in at least 3 parcels: 1 item from our store; 2 items direct from our distributor (3–10 business days); 1 item shipped after it arrives at our store.',
			$s['text']
		);
	}

	public function test_a_lane_serving_the_dealer_and_the_shopper_is_two_parcels(): void {
		// Store gun → FFL, store accessory → shopper, direct accessory → shopper.
		$s = FulfillmentProfile::summarize_cart( array(
			$this->item( '', '', true ),
			$this->item( '' ),
			$this->item( 'Direct', '3-7' ),
		) );
		$this->assertSame( 3, $s['parcels'] );
		$this->assertSame(
			'Your order ships in 3 parcels: 2 items from our store — to your FFL dealer and to you; 1 item direct from our distributor (3–7 business days).',
			$s['text']
		);
	}

	public function test_destinations_follow_the_checkout_routing_for_the_state(): void {
		// CA sends ammunition to the FFL too: store rifle + store ammo is ONE
		// parcel to the dealer, not "to your FFL dealer and to you".
		$GLOBALS['__ffl_test_options']['ffl_core_compliance_states_v2'] = wp_json_encode( array( 'ammunition' => array( 'CA' ), 'all_non_firearms' => array() ) );
		$cart = array( $this->item( '', '', true ), $this->item( '', '', false, true ), $this->item( 'Direct' ) );
		$ca   = FulfillmentProfile::summarize_cart( $cart, 'CA' );
		$this->assertSame( 2, $ca['parcels'] );
		$this->assertSame( 'Your order ships in 2 parcels: 2 items from our store; 1 item direct from our distributor.', $ca['text'] );
		$this->assertSame( 3, FulfillmentProfile::summarize_cart( $cart, 'TX' )['parcels'] );
	}

	public function test_a_destination_split_inside_one_lane_is_left_to_the_widget_notice(): void {
		$s = FulfillmentProfile::summarize_cart( array( $this->item( 'Direct', '', true ), $this->item( 'Direct' ) ) );
		$this->assertSame( 2, $s['parcels'] );
		$this->assertSame( '', $s['text'] );
	}

	public function test_direct_firearm_is_flagged_only_when_a_firearm_ships_direct(): void {
		$this->assertTrue( FulfillmentProfile::summarize_cart( array( $this->item( 'Direct', '', true ) ) )['direct_firearm'] );
		$this->assertFalse( FulfillmentProfile::summarize_cart( array( $this->item( 'Direct', '', false ), $this->item( '', '', true ) ) )['direct_firearm'] );
	}

	public function test_non_products_in_the_cart_are_ignored(): void {
		$s = FulfillmentProfile::summarize_cart( array( array( 'data' => null ), 'junk', $this->item( 'Direct' ) ) );
		$this->assertSame( 1, $s['direct'] );
		$this->assertSame( 0, $s['store'] );
	}

	public function test_line_restriction_row_follows_the_product_meta(): void {
		$this->assertNull( FulfillmentNotice::line_restriction_row( new FulfillmentFakeProduct() ) );
		$this->assertNull( FulfillmentNotice::line_restriction_row( null ) );
		$row = FulfillmentNotice::line_restriction_row( new FulfillmentFakeProduct( array( '_osa_restricted_states' => 'TX' ) ) );
		$this->assertSame( array( 'key' => 'Shipping', 'value' => 'Cannot ship to: Texas' ), $row );
	}

	/** Item data is the one channel both carts render — classic under the name, Blocks via the Store API's item_data. */
	public function test_get_item_data_filter_appends_without_disturbing_existing_rows(): void {
		$notice   = new FulfillmentNotice();
		$existing = array( array( 'key' => 'Size', 'value' => 'L' ) );
		$rows     = $notice->add_line_restriction( $existing, array( 'data' => new FulfillmentFakeProduct( array( '_osa_restricted_states' => 'TX' ) ) ) );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'Size', $rows[0]['key'] );
		$this->assertSame( 'Cannot ship to: Texas', $rows[1]['value'] );
		$this->assertSame( $existing, $notice->add_line_restriction( $existing, array( 'data' => new FulfillmentFakeProduct() ) ) );
		$this->assertSame( array(), $notice->add_line_restriction( 'junk', null ) );
	}
	// ------------------------------------- pre-order in the cart / stock line

	public function test_preorder_line_row_is_the_product_page_sentence(): void {
		$row = FulfillmentNotice::line_preorder_row( new FulfillmentFakeProduct( array( '_osa_preorder' => '1', '_osa_preorder_eta' => '2099-12-08' ) ) );
		$this->assertSame( array( 'key' => 'Availability', 'value' => 'Pre-order · ships Dec' ), $row );
		$row = FulfillmentNotice::line_preorder_row( new FulfillmentFakeProduct( array( '_osa_preorder' => '1' ) ) );
		$this->assertSame( 'Pre-order', $row['value'] );
	}

	public function test_non_preorder_and_sold_out_lines_get_no_preorder_row(): void {
		$this->assertNull( FulfillmentNotice::line_preorder_row( new FulfillmentFakeProduct() ) );
		$this->assertNull( FulfillmentNotice::line_preorder_row( new FulfillmentFakeProduct( array( '_osa_fulfillment_mode' => 'Direct' ) ) ) );
		$this->assertNull( FulfillmentNotice::line_preorder_row( new FulfillmentFakeProduct( array( '_osa_preorder' => '1' ), false ) ) );
		$this->assertNull( FulfillmentNotice::line_preorder_row( null ) );
	}

	public function test_item_data_filter_adds_the_preorder_row_before_the_restriction_row(): void {
		$notice = new FulfillmentNotice();
		$rows   = $notice->add_line_restriction(
			array( array( 'key' => 'Size', 'value' => 'L' ) ),
			array( 'data' => new FulfillmentFakeProduct( array( '_osa_preorder' => '1', '_osa_restricted_states' => 'TX' ) ) )
		);
		$this->assertSame( array( 'Size', 'Availability', 'Shipping' ), array_column( $rows, 'key' ) );
	}

	public function test_a_preorder_has_no_stock_quantity_line_and_everything_else_keeps_it(): void {
		$notice = new FulfillmentNotice();
		$this->assertSame( '', $notice->hide_preorder_stock_line( '3 in stock', new FulfillmentFakeProduct( array( '_osa_preorder' => '1' ) ) ) );
		$this->assertSame( '3 in stock', $notice->hide_preorder_stock_line( '3 in stock', new FulfillmentFakeProduct() ) );
		$this->assertSame( '3 in stock', $notice->hide_preorder_stock_line( '3 in stock', new FulfillmentFakeProduct( array( '_osa_preorder' => '' ) ) ) );
		$this->assertSame( '3 in stock', $notice->hide_preorder_stock_line( '3 in stock', null ) );
		$this->assertSame( 'Out of stock', $notice->hide_preorder_stock_line( 'Out of stock', new FulfillmentFakeProduct( array( '_osa_preorder' => '1' ), false ) ) );
	}
}
