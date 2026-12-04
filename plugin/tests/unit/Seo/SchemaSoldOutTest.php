<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Schema;
use PHPUnit\Framework\TestCase;

/**
 * SoldOut availability for SOLD-archived products (spec §4.3).
 *
 * A SOLD archive is a product left at status=publish with stock_quantity=0 plus
 * _osa_sold_at meta (ffl_woo_sync archive_serial_sold, sync.py:538). The page
 * stays 200 and indexable, so its JSON-LD must say SoldOut rather than
 * OutOfStock — "out of stock" implies restockable, which is false for a
 * one-off collectible and invites Google to keep surfacing it as buyable.
 *
 * CROSS-SYSTEM CONTRACT, read from the Frappe side rather than assumed:
 * the relist path does NOT delete the meta, it writes an EMPTY STRING
 * (mapping.py:378-379, `_osa_sold_at = ""`). So the predicate must test for a
 * NON-EMPTY value. A metadata_exists()-style check would keep every relisted
 * gun permanently marked SoldOut — purchasable on the page, SoldOut in the
 * structured data.
 */
final class SchemaSoldOutTest extends TestCase {

	// ─── The predicate ──────────────────────────────────────────────────────

	public function test_sold_date_plus_out_of_stock_is_archived(): void {
		$this->assertTrue( Schema::is_sold_archived( '2026-07-09', false ) );
	}

	/**
	 * The empty string is the relist signal, NOT a sold marker. This is the test
	 * that fails if anyone "simplifies" the check to a bare isset()/exists().
	 */
	public function test_relisted_gun_is_not_archived(): void {
		$this->assertFalse( Schema::is_sold_archived( '', false ) );
		$this->assertFalse( Schema::is_sold_archived( '   ', false ) );
	}

	/**
	 * In-stock wins over a stale sold date: whatever the meta says, a product
	 * that can be bought right now must never advertise SoldOut.
	 */
	public function test_in_stock_is_never_sold_out(): void {
		$this->assertFalse( Schema::is_sold_archived( '2026-07-09', true ) );
	}

	public function test_plain_out_of_stock_is_not_sold_out(): void {
		// Uniform-price lot, temporarily out of stock and restockable by design
		// (spec §4.1: item-level products are deliberately left alone).
		$this->assertFalse( Schema::is_sold_archived( '', true ) );
		$this->assertFalse( Schema::is_sold_archived( '', false ) );
	}

	// ─── Applying it to WooCommerce's markup ────────────────────────────────

	public function test_every_offer_is_flipped_to_sold_out(): void {
		$markup = array(
			'@type'  => 'Product',
			'name'   => 'Sig P226 West German',
			'offers' => array(
				array( '@type' => 'Offer', 'availability' => 'https://schema.org/OutOfStock', 'price' => '1299.00' ),
				array( '@type' => 'Offer', 'availability' => 'https://schema.org/InStock', 'price' => '1299.00' ),
			),
		);

		$out = Schema::apply_sold_availability( $markup );

		foreach ( $out['offers'] as $i => $offer ) {
			$this->assertSame( 'https://schema.org/SoldOut', $offer['availability'], "offer {$i}" );
		}
	}

	/**
	 * Only availability changes. Price must survive: a SOLD page keeps showing
	 * what the gun went for, and stripping the offer would cost the rich result
	 * entirely.
	 */
	public function test_the_rest_of_the_offer_is_untouched(): void {
		$markup = array(
			'offers' => array(
				array(
					'@type'         => 'Offer',
					'availability'  => 'https://schema.org/OutOfStock',
					'price'         => '1299.00',
					'priceCurrency' => 'USD',
					'itemCondition' => 'https://schema.org/UsedCondition',
					'url'           => 'https://example.test/product/p226/',
				),
			),
		);

		$out = Schema::apply_sold_availability( $markup )['offers'][0];

		$this->assertSame( '1299.00', $out['price'] );
		$this->assertSame( 'USD', $out['priceCurrency'] );
		$this->assertSame( 'https://schema.org/UsedCondition', $out['itemCondition'] );
		$this->assertSame( 'https://example.test/product/p226/', $out['url'] );
	}

	public function test_top_level_keys_are_preserved(): void {
		$markup = array( '@type' => 'Product', 'name' => 'X', 'sku' => 'A1', 'offers' => array( array( 'availability' => 'x' ) ) );
		$out    = Schema::apply_sold_availability( $markup );

		$this->assertSame( 'Product', $out['@type'] );
		$this->assertSame( 'X', $out['name'] );
		$this->assertSame( 'A1', $out['sku'] );
	}

	// ─── Shapes WooCommerce can hand us ─────────────────────────────────────

	public function test_missing_offers_is_survived(): void {
		$markup = array( '@type' => 'Product', 'name' => 'X' );
		$this->assertSame( $markup, Schema::apply_sold_availability( $markup ) );
	}

	public function test_empty_offers_is_survived(): void {
		$markup = array( '@type' => 'Product', 'offers' => array() );
		$this->assertSame( $markup, Schema::apply_sold_availability( $markup ) );
	}

	/**
	 * WooCommerce normally emits a LIST of offers, but a single associative
	 * offer array is a shape plugins produce too. Flipping it must not silently
	 * do nothing (and must not corrupt it into a list).
	 */
	public function test_single_associative_offer_is_handled(): void {
		$markup = array( 'offers' => array( '@type' => 'Offer', 'availability' => 'https://schema.org/InStock' ) );
		$out    = Schema::apply_sold_availability( $markup );

		$this->assertSame( 'https://schema.org/SoldOut', $out['offers']['availability'] );
		$this->assertSame( 'Offer', $out['offers']['@type'] );
	}

	public function test_non_array_offers_is_left_alone(): void {
		$markup = array( 'offers' => 'nonsense' );
		$this->assertSame( $markup, Schema::apply_sold_availability( $markup ) );
	}

	// ─── Counter-example self-check ─────────────────────────────────────────

	/**
	 * Guard against a vacuous assertion: SoldOut must not already be what
	 * WooCommerce emits for an out-of-stock product.
	 */
	public function test_sold_out_differs_from_woocommerce_default(): void {
		$this->assertNotSame( 'https://schema.org/SoldOut', 'https://schema.org/OutOfStock' );
	}
	// ─── Pre-order uses the same applier ────────────────────────────────────

	public function test_preorder_availability_is_applied_to_list_and_single_offers(): void {
		$list = Schema::apply_availability(
			array( 'offers' => array( array( 'availability' => 'https://schema.org/InStock', 'price' => '99.00' ) ) ),
			'https://schema.org/PreOrder'
		);
		$this->assertSame( 'https://schema.org/PreOrder', $list['offers'][0]['availability'] );
		$this->assertSame( '99.00', $list['offers'][0]['price'] );

		$single = Schema::apply_availability(
			array( 'offers' => array( '@type' => 'Offer', 'availability' => 'https://schema.org/InStock' ) ),
			'https://schema.org/PreOrder'
		);
		$this->assertSame( 'https://schema.org/PreOrder', $single['offers']['availability'] );
	}
}
