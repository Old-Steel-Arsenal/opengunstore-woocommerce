<?php
/**
 * Related guides: which of a post's links are this site's, the add/drop diff,
 * and that a product with no guides never lists itself (meta '' is not id 0).
 */
declare( strict_types=1 );

use FflCore\Catalog\RelatedGuides;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/catalog/class-related-guides.php';

final class RelatedGuidesTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['ffl_test_post_meta'] );
	}

	public function test_keeps_this_sites_links_only(): void {
		$html = '<a href="https://example.com/product/a/">a</a>'
			. ' <a href="/product/b/?ref=x">b</a>'
			. " <a href='https://www.example.com/product/c/'>www</a>"
			. ' <a href="//example.com/product/d/">protocol-relative</a>'
			. ' <a href="https://example.com/product/a/">dup</a>'
			. ' <a href="https://www.holosun.com/product/e/">elsewhere</a>';
		$this->assertSame(
			array(
				'https://example.com/product/a/',
				'https://example.com/product/b/?ref=x',
				'https://www.example.com/product/c/',
				'https://example.com/product/d/',
			),
			RelatedGuides::internal_urls( $html, 'https://example.com/' )
		);
	}

	public function test_a_port_in_the_site_url_is_kept_for_relative_links(): void {
		$this->assertSame( array( 'http://localhost:8090/product/a/' ), RelatedGuides::internal_urls( '<a href="/product/a/">x</a>', 'http://localhost:8090/' ) );
	}

	public function test_missing_meta_is_no_ids_not_id_zero(): void {
		$this->assertSame( array(), RelatedGuides::read( 5, RelatedGuides::PRODUCT_META ) );
		$GLOBALS['ffl_test_post_meta'][5][ RelatedGuides::PRODUCT_META ] = array( 0, '3', '' );
		$this->assertSame( array( 3 ), RelatedGuides::read( 5, RelatedGuides::PRODUCT_META ) );
	}

	public function test_a_product_without_guides_renders_nothing(): void {
		// On a product page get_the_title(0) is the product itself: nothing may reach it.
		$this->assertSame( '', RelatedGuides::html( 5 ) );
		$GLOBALS['ffl_test_post_meta'][5][ RelatedGuides::PRODUCT_META ] = array( 5 );
		$this->assertSame( '', RelatedGuides::html( 5 ) );
	}

	public function test_diff_adds_new_links_and_drops_removed_ones(): void {
		$this->assertSame( array( array( 3 ), array( 1 ) ), RelatedGuides::diff( array( 1, 2 ), array( 2, 3 ) ) );
		$this->assertSame( array( array(), array( 1, 2 ) ), RelatedGuides::diff( array( 1, 2 ), array() ) );
	}

	public function test_a_guide_must_name_the_products_brand_or_model(): void {
		// Real titles that linked a Glock 17 in passing ("in our case now" lists).
		$this->assertFalse( RelatedGuides::about( 'Cybertruck Tires Slashed: Caught in 10 Min', array( 'Glock', '17' ) ) );
		$this->assertFalse( RelatedGuides::about( 'SilencerCo Maxim 9: The Pistol Named for Maxim&#8217;s Son', array( 'Glock', '17' ) ) );
		$this->assertTrue( RelatedGuides::about( 'Luger P08 Pistols for Sale: A Buyer’s Guide', array( 'P.08' ) ) );
		$this->assertTrue( RelatedGuides::about( 'Black Widow Luger: The byf 41 Mauser P.08', array( 'P08' ) ) );
		$this->assertTrue( RelatedGuides::about( 'Pistole 640(b): The Hi-Power Built for Germany', array( 'Hi Power' ) ) );
		$this->assertTrue( RelatedGuides::about( 'CZ 75 vs CZ 85: How to Tell the Czech 9mms Apart', array( '85' ) ) );
		$this->assertTrue( RelatedGuides::about( 'Smith &#038; Wesson Model 10: A Buyer’s Guide', array( 'Smith &amp; Wesson' ) ) );
	}

	public function test_names_match_whole_words_only(): void {
		$this->assertFalse( RelatedGuides::about( 'FK BRNO Field Pistol: The 7.5 FK Story', array( '75' ) ) );
		$this->assertFalse( RelatedGuides::about( 'Holosun 507COMP vs 407COMP', array( '507' ) ) );
		$this->assertFalse( RelatedGuides::about( 'SKS Rifles for Sale', array( 'S' ) ) );
		$this->assertFalse( RelatedGuides::about( 'SKS Rifles for Sale', array() ) );
	}
}
