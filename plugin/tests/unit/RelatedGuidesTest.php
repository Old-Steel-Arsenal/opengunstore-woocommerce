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
}
