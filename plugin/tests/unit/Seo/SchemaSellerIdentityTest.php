<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Schema;
use PHPUnit\Framework\TestCase;

/**
 * The seller on a product page IS the store (schema audit §D, MAJOR-4).
 *
 * WooCommerce writes an inline Organization there with its own copy of the
 * store name, and that copy read "OSA · Old Steel Arsenal" — a THIRD spelling
 * of the business alongside the two GunStore nodes §B found. It is REPLACED by
 * the canonical reference, not annotated with one: merging `@id` into
 * WooCommerce's node would have kept the very copy that drifted.
 *
 * The reference carries BOTH `@id` and `name`, and they fix different things.
 * `@id` ties this to the one business node — which org() now emits on this same
 * page, so the reference actually resolves (it did not while that node was
 * front-page only, and every product page simply lost its seller). `name` keeps
 * the block self-describing for a consumer reading it alone. The name comes
 * from org_profile_fields(), the same call org() makes, so there is no second
 * source for a fourth spelling to come from.
 *
 * Also here: `@context`. WooCommerce emits `https://schema.org/` WITH a
 * trailing slash. It is UNTRAILINGSLASHED rather than replaced wholesale, so a
 * filter callback at an earlier priority is not silently discarded (MINOR-6).
 * It goes through `woocommerce_structured_data_context` because the product
 * markup filter never sees `@context` — WC adds it afterwards, in
 * WC_Structured_Data::get_structured_data().
 */
final class SchemaSellerIdentityTest extends TestCase {

	private const ORG_ID = 'https://example.test/#gunstore';

	/** @return array<string,string> */
	private function reference(): array {
		return array(
			'@type' => 'SportingGoodsStore',
			'@id'   => self::ORG_ID,
			'name'  => 'Old Steel Arsenal',
			'url'   => 'https://example.test/',
		);
	}

	public function test_seller_is_replaced_by_the_canonical_reference(): void {
		$markup = array(
			'@type'  => 'Product',
			'offers' => array(
				array(
					'@type'  => 'Offer',
					'price'  => '1299.00',
					'seller' => array(
						'@type' => 'Organization',
						'name'  => 'OSA · Old Steel Arsenal',
						'url'   => 'https://example.test',
					),
				),
			),
		);

		$out = Schema::apply_seller_identity( $markup, $this->reference() );

		$this->assertSame( $this->reference(), $out['offers'][0]['seller'] );
		$this->assertSame( '1299.00', $out['offers'][0]['price'], 'nothing else in the offer moves' );
	}

	/**
	 * The reference resolves AND stands on its own — a consumer that merges the
	 * graph gets one entity, a consumer reading this block alone still gets a
	 * named seller.
	 */
	public function test_the_reference_both_identifies_and_names_the_business(): void {
		$seller = Schema::apply_seller_identity(
			array( 'offers' => array( array( 'seller' => array( 'name' => 'x' ) ) ) ),
			$this->reference()
		)['offers'][0]['seller'];

		$this->assertSame( self::ORG_ID, $seller['@id'] );
		$this->assertSame( 'SportingGoodsStore', $seller['@type'] );
		$this->assertSame( 'Old Steel Arsenal', $seller['name'] );
		$this->assertSame( 'https://example.test/', $seller['url'] );
	}

	/**
	 * The name is whatever org_profile_fields() resolves — the SAME call the
	 * front-page node makes. This is the structural guarantee against a fourth
	 * spelling: there is no second source to drift from.
	 */
	public function test_reference_name_is_the_one_the_org_node_uses(): void {
		$profile = array( 'name' => 'Old Steel Arsenal' );

		$this->assertSame(
			Schema::org_profile_fields( $profile, 'OSA · Old Steel Arsenal', '' )['name'],
			Schema::seller_reference( $profile, 'OSA · Old Steel Arsenal', self::ORG_ID, 'https://example.test/' )['name']
		);
	}

	public function test_reference_falls_back_to_the_site_title(): void {
		$ref = Schema::seller_reference( array(), 'OSA · Old Steel Arsenal', self::ORG_ID, 'https://example.test/' );
		$this->assertSame( 'OSA · Old Steel Arsenal', $ref['name'] );
	}

	/** No name to state is no reason to emit an empty one. */
	public function test_reference_omits_an_empty_name(): void {
		$ref = Schema::seller_reference( array(), '', self::ORG_ID, 'https://example.test/' );
		$this->assertArrayNotHasKey( 'name', $ref );
		$this->assertSame( self::ORG_ID, $ref['@id'] );
	}

	public function test_every_offer_in_a_list_is_referenced(): void {
		$markup = array(
			'offers' => array(
				array( 'seller' => array( '@type' => 'Organization', 'name' => 'A' ) ),
				array( 'seller' => array( '@type' => 'Organization', 'name' => 'B' ) ),
			),
		);

		$out = Schema::apply_seller_identity( $markup, $this->reference() );

		$this->assertSame( $this->reference(), $out['offers'][0]['seller'] );
		$this->assertSame( $this->reference(), $out['offers'][1]['seller'] );
	}

	/** WooCommerce also produces a single associative offer; both shapes are handled. */
	public function test_single_associative_offer(): void {
		$markup = array( 'offers' => array( 'seller' => array( '@type' => 'Organization', 'name' => 'A' ) ) );

		$out = Schema::apply_seller_identity( $markup, $this->reference() );

		$this->assertSame( $this->reference(), $out['offers']['seller'] );
	}

	/**
	 * No seller means no seller. A reference is only ever written where
	 * WooCommerce already put one — this never invents a seller for an offer
	 * that had none.
	 */
	public function test_markup_without_a_seller_is_untouched(): void {
		$noOffers = array( '@type' => 'Product', 'name' => 'SKS' );
		$this->assertSame( $noOffers, Schema::apply_seller_identity( $noOffers, $this->reference() ) );

		$noSeller = array( 'offers' => array( array( 'price' => '10.00' ) ) );
		$this->assertSame( $noSeller, Schema::apply_seller_identity( $noSeller, $this->reference() ) );
	}

	/** A reference with no @id is a bug upstream, not a reason to write one. */
	public function test_reference_without_an_id_writes_nothing(): void {
		$markup = array( 'offers' => array( array( 'seller' => array( 'name' => 'A' ) ) ) );
		$this->assertSame( $markup, Schema::apply_seller_identity( $markup, array( 'name' => 'A' ) ) );
		$this->assertSame( $markup, Schema::apply_seller_identity( $markup, array() ) );
	}

	// ─── @context ───────────────────────────────────────────────────────────

	public function test_context_loses_its_trailing_slash(): void {
		$this->assertSame(
			array( '@context' => 'https://schema.org' ),
			Schema::normalize_context( array( '@context' => 'https://schema.org/' ) )
		);
	}

	public function test_an_already_clean_context_is_unchanged(): void {
		$this->assertSame(
			array( '@context' => 'https://schema.org' ),
			Schema::normalize_context( array( '@context' => 'https://schema.org' ) )
		);
	}

	/**
	 * MINOR-6: this is a FILTER, so it must stay chainable. Returning a constant
	 * array discarded whatever a callback at an earlier priority had produced —
	 * and this filter runs for every WooCommerce structured-data type, not just
	 * Product, so the discarded value could have been anyone's.
	 */
	public function test_other_keys_on_the_filter_value_survive(): void {
		$this->assertSame(
			array( '@context' => 'https://schema.org', 'set-by-another-plugin' => 'value' ),
			Schema::normalize_context( array( '@context' => 'https://schema.org/', 'set-by-another-plugin' => 'value' ) )
		);
	}

	public function test_a_value_with_no_context_key_passes_through(): void {
		$this->assertSame( array( 'other' => 1 ), Schema::normalize_context( array( 'other' => 1 ) ) );
		$this->assertSame( array(), Schema::normalize_context( 'not an array' ) );
	}

	public function test_woocommerce_store_node_becomes_the_canonical_business(): void {
		// WooCommerce 11.3's return-policy node, as it rendered on a product page.
		$woo = array(
			'@type'                   => 'OnlineStore',
			'name'                    => 'Example · Example Store',
			'url'                     => 'https://example.test',
			'hasMerchantReturnPolicy' => array(
				'@type'              => 'MerchantReturnPolicy',
				'merchantReturnLink' => 'https://example.test/store-policy/',
			),
		);
		$this->assertSame(
			array( '@type' => array( 'OnlineStore', 'SportingGoodsStore' ) ) + $this->reference() + array( 'hasMerchantReturnPolicy' => $woo['hasMerchantReturnPolicy'] ),
			Schema::apply_store_identity( $woo, $this->reference() )
		);
	}

	public function test_store_node_is_left_alone_without_a_canonical_id(): void {
		$woo = array( '@type' => 'OnlineStore', 'name' => 'x' );
		$this->assertSame( $woo, Schema::apply_store_identity( $woo, array() ) );
	}
}
