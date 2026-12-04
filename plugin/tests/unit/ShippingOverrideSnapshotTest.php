<?php
/**
 * ShippingOverride: capturing and restoring the customer's own address.
 *
 * Before this, overwriting the shipping address with a dealer premise was a
 * one-way door. Removing the FFL from an order — or switching it to a C&R
 * transfer, which ships to the customer personally — then left the order
 * carrying a DEALER's address with no FFL to explain it. That is a firearm
 * going to the wrong place, so the cases below are about the failure modes, not
 * the happy path: re-capture on a second override, restoring the wrong dealer,
 * and orders that predate the snapshot entirely.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\ShippingOverride;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';

final class ShippingOverrideSnapshotTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array();
	}

	private function customer_order(): \WC_Order {
		$order                     = new \WC_Order();
		$order->id                 = 77;
		$order->shipping_company   = '';
		$order->shipping_address_1 = '9 Collector Way';
		$order->shipping_address_2 = 'Unit 3';
		$order->shipping_city      = 'Austin';
		$order->shipping_state     = 'TX';
		$order->shipping_postcode  = '78701';
		$order->shipping_phone     = '5125550000';
		return $order;
	}

	/** @return array<string,string> */
	private function dealer( string $street = '123 Main St', string $city = 'Dallas', string $zip = '75201' ): array {
		return array(
			'license_name'   => 'ACME GUNS LLC',
			'trade_name'     => 'Acme Storefront',
			'premise_street' => $street,
			'premise_city'   => $city,
			'premise_state'  => 'TX',
			'premise_zip'    => $zip,
			'phone'          => '5125551234',
		);
	}

	/** @return array<string,string> */
	private function address_of( \WC_Order $order ): array {
		return array(
			'company'   => $order->get_shipping_company(),
			'address_1' => $order->get_shipping_address_1(),
			'address_2' => $order->get_shipping_address_2(),
			'city'      => $order->get_shipping_city(),
			'state'     => $order->get_shipping_state(),
			'postcode'  => $order->get_shipping_postcode(),
			'phone'     => $order->get_shipping_phone(),
		);
	}

	// ------------------------------------------------------------- capture

	public function test_the_customer_address_is_captured_before_the_override(): void {
		$order  = $this->customer_order();
		$before = $this->address_of( $order );

		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );

		$this->assertSame( $before, $order->get_meta( ShippingOverride::SNAPSHOT_META ) );
		$this->assertSame( '123 Main St', $order->get_shipping_address_1(), 'the override still has to happen' );
	}

	/**
	 * The failure this guard exists for: changing dealer A → dealer B calls
	 * apply_to_order() again, and by then the address on the order is already
	 * dealer A's. Re-capturing would file a DEALER address as "the customer's
	 * original" — and a later Remove FFL would then "restore" the firearm's
	 * destination to dealer A while telling staff it went back to the customer.
	 */
	public function test_a_second_override_does_not_overwrite_the_snapshot(): void {
		$order  = $this->customer_order();
		$before = $this->address_of( $order );

		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );
		ShippingOverride::apply_to_order( $order, $this->dealer( '500 Second Dealer Rd', 'Houston', '77002' ), 'ffl_only' );

		$this->assertSame( $before, $order->get_meta( ShippingOverride::SNAPSHOT_META ) );
		$this->assertSame( '500 Second Dealer Rd', $order->get_shipping_address_1() );

		ShippingOverride::restore_customer_address( $order );
		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
		$this->assertSame( 'Austin', $order->get_shipping_city() );
	}

	public function test_nothing_is_captured_when_no_override_happens(): void {
		// C&R: no premise at all → plan() returns null.
		$cr = $this->customer_order();
		$this->assertFalse( ShippingOverride::apply_to_order( $cr, array( 'premise_street' => '' ), 'ffl_only' ) );
		$this->assertFalse( $cr->meta_exists( ShippingOverride::SNAPSHOT_META ) );

		// Accessories only.
		$regular = $this->customer_order();
		$this->assertFalse( ShippingOverride::apply_to_order( $regular, $this->dealer(), 'regular_only' ) );
		$this->assertFalse( $regular->meta_exists( ShippingOverride::SNAPSHOT_META ) );

		// Mixed cart in the conservative default mode.
		$mixed = $this->customer_order();
		$this->assertFalse( ShippingOverride::apply_to_order( $mixed, $this->dealer(), 'mixed' ) );
		$this->assertFalse( $mixed->meta_exists( ShippingOverride::SNAPSHOT_META ) );
	}

	/**
	 * An order whose current address cannot be vouched for (admin Change FFL on
	 * an order created before this feature) must NOT invent a snapshot. A
	 * missing snapshot degrades to a loud "verify this manually" note; a wrong
	 * one degrades to a silent mis-ship.
	 */
	public function test_capture_can_be_declined_without_blocking_the_override(): void {
		$order = $this->customer_order();

		$changed = ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only', false );

		$this->assertTrue( $changed );
		$this->assertSame( '123 Main St', $order->get_shipping_address_1() );
		$this->assertFalse( $order->meta_exists( ShippingOverride::SNAPSHOT_META ) );
	}

	/** A declined capture must not erase a snapshot taken earlier at checkout. */
	public function test_a_declined_capture_leaves_an_existing_snapshot_intact(): void {
		$order  = $this->customer_order();
		$before = $this->address_of( $order );

		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );
		ShippingOverride::apply_to_order( $order, $this->dealer( '500 Second Dealer Rd' ), 'ffl_only', false );

		$this->assertSame( $before, $order->get_meta( ShippingOverride::SNAPSHOT_META ) );
	}

	// ------------------------------------------------------------- restore

	public function test_restore_puts_every_field_back_and_reports_success(): void {
		$order  = $this->customer_order();
		$before = $this->address_of( $order );

		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );
		$this->assertNotSame( $before, $this->address_of( $order ) );

		$this->assertTrue( ShippingOverride::restore_customer_address( $order ) );
		$this->assertSame( $before, $this->address_of( $order ) );
	}

	/**
	 * The snapshot is consumed on restore: the address on the order IS the
	 * customer's again, so a leftover copy would only give the NEXT override
	 * something stale to restore. The next override takes a fresh one.
	 */
	public function test_restore_consumes_the_snapshot(): void {
		$order = $this->customer_order();
		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );
		ShippingOverride::restore_customer_address( $order );

		$this->assertFalse( $order->meta_exists( ShippingOverride::SNAPSHOT_META ) );
		$this->assertFalse( ShippingOverride::restore_customer_address( $order ), 'a second restore is a no-op' );
	}

	public function test_a_fresh_snapshot_is_taken_after_a_restore(): void {
		$order = $this->customer_order();
		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );
		ShippingOverride::restore_customer_address( $order );
		ShippingOverride::apply_to_order( $order, $this->dealer( '500 Second Dealer Rd' ), 'ffl_only' );

		$this->assertSame( '9 Collector Way', $order->get_meta( ShippingOverride::SNAPSHOT_META )['address_1'] );
	}

	/** Legacy order: no snapshot, so nothing is touched and the caller is told. */
	public function test_restore_on_a_legacy_order_changes_nothing(): void {
		$order = $this->customer_order();
		$order->set_shipping_address_1( '123 Main St' ); // already a dealer premise
		$order->set_shipping_city( 'Dallas' );
		$snapshotless = $this->address_of( $order );

		$this->assertFalse( ShippingOverride::restore_customer_address( $order ) );
		$this->assertSame( $snapshotless, $this->address_of( $order ) );
	}

	public function test_restore_ignores_a_corrupt_snapshot(): void {
		foreach ( array( '', 'not-an-array', array(), 0 ) as $junk ) {
			$order = $this->customer_order();
			$order->update_meta_data( ShippingOverride::SNAPSHOT_META, $junk );
			$this->assertFalse( ShippingOverride::restore_customer_address( $order ) );
			$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
		}
	}

	/**
	 * A snapshot missing a key restores that field to '' rather than leaving the
	 * dealer's value behind. Leaving it would mean a package addressed to the
	 * customer's street with the dealer's company name still on the label.
	 */
	// ------------------------------------------- "whose address is this?"
	//
	// The snapshot cannot answer this on its own, because restore consumes it —
	// so "no snapshot" collapses three different states into one. The marker
	// keeps them apart.

	public function test_an_untouched_order_is_unknown_until_marked(): void {
		$order = $this->customer_order();
		$this->assertNull(
			ShippingOverride::shipping_is_customer_address( $order ),
			'an order predating the marker must read as unknown, never as a convenient false'
		);

		ShippingOverride::mark_customer_address( $order );
		$this->assertTrue( ShippingOverride::shipping_is_customer_address( $order ) );
	}

	public function test_an_override_records_that_the_address_is_no_longer_the_customers(): void {
		$order = $this->customer_order();
		ShippingOverride::mark_customer_address( $order );

		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );

		$this->assertFalse( ShippingOverride::shipping_is_customer_address( $order ) );
	}

	/** A mixed cart in the default mode is never overridden, so nothing changes. */
	public function test_a_declined_override_leaves_the_marker_alone(): void {
		$order = $this->customer_order();
		ShippingOverride::mark_customer_address( $order );

		ShippingOverride::apply_to_order( $order, $this->dealer(), 'mixed' );

		$this->assertTrue( ShippingOverride::shipping_is_customer_address( $order ) );
	}

	/**
	 * The restore is what makes a later Change FFL able to snapshot again — and
	 * with the snapshot consumed, this marker is the only record of it.
	 */
	public function test_a_restore_records_the_address_as_the_customers_again(): void {
		$order = $this->customer_order();
		ShippingOverride::mark_customer_address( $order );
		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );
		$this->assertFalse( ShippingOverride::shipping_is_customer_address( $order ) );

		ShippingOverride::restore_customer_address( $order );

		$this->assertTrue( ShippingOverride::shipping_is_customer_address( $order ) );
	}

	/**
	 * A failed restore (legacy order, no snapshot) must NOT claim the address is
	 * the customer's — it is still the previous dealer's premise. This is the
	 * trap a naive "it is C&R now, so it must be theirs" would fall into.
	 */
	public function test_a_failed_restore_does_not_claim_the_address(): void {
		$order = $this->customer_order();
		$order->set_shipping_address_1( '123 Main St' ); // a dealer premise, no snapshot

		$this->assertFalse( ShippingOverride::restore_customer_address( $order ) );
		$this->assertNull( ShippingOverride::shipping_is_customer_address( $order ) );
	}

	// ------------------------------------------ rendering an address for humans
	//
	// Used by the order screen when it has refused to snapshot but still has to
	// leave the value somewhere — the note is then the only copy that exists.

	public function test_a_full_address_renders_on_one_line(): void {
		$order = $this->customer_order();
		$this->assertSame(
			'9 Collector Way, Unit 3, Austin, TX 78701 (phone 5125550000)',
			ShippingOverride::format_shipping_fields( ShippingOverride::read_shipping_fields( $order ) )
		);
	}

	/** Missing parts drop out instead of rendering as a row of commas. */
	public function test_a_sparse_address_does_not_render_empty_separators(): void {
		$order                     = new \WC_Order();
		$order->shipping_address_1 = '9 Collector Way';
		$order->shipping_city      = 'Austin';

		$line = ShippingOverride::format_shipping_fields( ShippingOverride::read_shipping_fields( $order ) );

		$this->assertSame( '9 Collector Way, Austin', $line );
		$this->assertStringNotContainsString( ', ,', $line );
		$this->assertStringNotContainsString( 'phone', $line );
	}

	public function test_an_empty_address_renders_as_nothing_at_all(): void {
		// The order screen branches on this rather than printing a heading with
		// nothing after it.
		$this->assertSame( '', ShippingOverride::format_shipping_fields( ShippingOverride::read_shipping_fields( new \WC_Order() ) ) );
	}

	/** The renderer must not editorialise — the caller cannot vouch for it. */
	public function test_the_rendering_makes_no_claim_about_ownership(): void {
		$line = ShippingOverride::format_shipping_fields( ShippingOverride::read_shipping_fields( $this->customer_order() ) );
		foreach ( array( 'customer', 'dealer', 'original' ) as $word ) {
			$this->assertStringNotContainsStringIgnoringCase( $word, $line );
		}
	}

	/** read_shipping_fields() and the snapshot must agree on what an address is. */
	public function test_the_reader_returns_exactly_the_snapshot_shape(): void {
		$order = $this->customer_order();
		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );

		$this->assertSame(
			array_keys( $order->get_meta( ShippingOverride::SNAPSHOT_META ) ),
			array_keys( ShippingOverride::read_shipping_fields( $order ) )
		);
	}

	public function test_a_partial_snapshot_blanks_the_fields_it_omits(): void {
		$order = $this->customer_order();
		ShippingOverride::apply_to_order( $order, $this->dealer(), 'ffl_only' );
		$this->assertSame( 'Acme Storefront', $order->get_shipping_company() );

		$order->update_meta_data( ShippingOverride::SNAPSHOT_META, array( 'address_1' => '9 Collector Way' ) );
		$this->assertTrue( ShippingOverride::restore_customer_address( $order ) );

		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
		$this->assertSame( '', $order->get_shipping_company(), 'a stale dealer company must not survive' );
		$this->assertSame( '', $order->get_shipping_city() );
	}
}
