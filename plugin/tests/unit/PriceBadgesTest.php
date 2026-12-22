<?php
/**
 * Pure unit tests for FflCore\Catalog\PriceBadges — no WP runtime.
 * Stubs follow the FreeShippingBadgeTest / ProductAddonTest precedent.
 */
declare( strict_types=1 );

use FflCore\Catalog\PriceBadges;
use FflCore\Catalog\RelatedGuides;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/catalog/class-related-guides.php';

// Stub WC_Product when running outside WooCommerce so the double can extend it.
if ( ! class_exists( '\WC_Product' ) ) {
	class WC_Product {}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value ) { return $value; }
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = null ) { return $text; }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = null ) { return $text; }
}

// Sold-archive meta, keyed by product id. Real WP returns '' for a missing key,
// and — critically — ffl_woo_sync's relist path writes an EMPTY STRING rather
// than deleting it (mapping.py:378-379), so '' must read as "not sold".
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key = '', $single = false ) {
		return $GLOBALS['ffl_test_post_meta'][ $post_id ][ $key ] ?? '';
	}
}

// RelatedGuides::html() reads its posts through get_posts(); the stub hands back
// whatever the test staged in $GLOBALS['ffl_test_guide_posts'].
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args = array() ) { return $GLOBALS['ffl_test_guide_posts'] ?? array(); }
}

final class PriceBadgesFakeProduct extends \WC_Product {
	public function __construct(
		private string $shipping_class = '',
		private bool $in_stock = true,
		private int $id = 0
	) {}
	public function get_shipping_class(): string { return $this->shipping_class; }
	public function is_in_stock(): bool { return $this->in_stock; }
	public function get_id(): int { return $this->id; }
	public function get_parent_id(): int { return 0; }
}

/** Same double plus POS-owned meta, for the fulfillment chips. */
final class PriceBadgesListedProduct extends \WC_Product {
	/** @param array<string,string> $meta */
	public function __construct( private array $meta = array(), private bool $in_stock = true ) {}
	public function get_shipping_class(): string { return ''; }
	public function is_in_stock(): bool { return $this->in_stock; }
	public function get_id(): int { return 0; }
	public function get_parent_id(): int { return 0; }
	public function get_meta( $key = '', $single = true, $context = 'view' ) { return $this->meta[ $key ] ?? ''; }
}

final class PriceBadgesTest extends TestCase {

	private const PRICE_BLOCK = '<div class="wp-block-woocommerce-product-price"><span class="price">$889.00</span></div>';
	private const FS_CHIP     = '<div class="ffl-free-shipping-strip">✓ Free Insured Shipping</div>';
	private const TAX_CHIP    = '<div class="ffl-tax-notice-strip">No Sales Tax Outside Texas</div>';

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_product_notice'] = 'No Sales Tax Outside Texas';
	}

	public function test_tax_chip_alone_for_normal_product(): void {
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'pistol' ) );
		$this->assertSame(
			'<div class="wp-block-woocommerce-product-price"><span class="price">$889.00</span>' . self::TAX_CHIP . '</div>',
			$html
		);
	}

	public function test_both_chips_for_free_shipping_product_ordered(): void {
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'freeshipping' ) );
		$this->assertSame(
			'<div class="wp-block-woocommerce-product-price"><span class="price">$889.00</span>' . self::FS_CHIP . self::TAX_CHIP . '</div>',
			$html
		);
	}

	/**
	 * UNCHANGED on purpose. A plain out-of-stock product is restockable, and the
	 * tax notice states the STORE's policy rather than promising anything about
	 * this order — so it stays. Only SOLD archives lose it (next test); scoping
	 * the new guard any wider would be a behavior change nobody asked for.
	 */
	public function test_tax_only_when_free_shipping_product_out_of_stock(): void {
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'freeshipping', false ) );
		$this->assertStringNotContainsString( 'ffl-free-shipping-strip', $html );
		$this->assertStringContainsString( 'ffl-tax-notice-strip', $html );
	}

	/**
	 * UNFREEZE RECORD #1, step 1 — the red test (review-ffl-core.md MAJOR-1).
	 *
	 * A sold archive is meta AND out-of-stock. This guard originally tested the
	 * meta alone, so a product whose sold meta lingers while it is back IN STOCK
	 * had its tax notice suppressed — while Schema::is_sold_archived() correctly
	 * judged it NOT archived and emitted InStock. The same request then claimed
	 * "buyable" in its structured data and "no purchase terms" in its chips.
	 *
	 * Reachable by the exact hand-restock path Addendum 5 already reasoned
	 * about: restocking without clearing _osa_sold_at.
	 */
	public function test_tax_chip_shows_when_sold_meta_lingers_but_product_is_back_in_stock(): void {
		$GLOBALS['ffl_test_post_meta'][ 412 ] = array( '_osa_sold_at' => '2026-07-09' );

		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'pistol', true, 412 ) );

		$this->assertStringContainsString(
			'ffl-tax-notice-strip',
			$html,
			'a purchasable product keeps its purchase terms, whatever stale meta says'
		);

		unset( $GLOBALS['ffl_test_post_meta'][ 412 ] );
	}

	/**
	 * The two layers must agree on what "sold archive" means BY CONSTRUCTION,
	 * not by two hand-written predicates that happen to look alike — which is
	 * how MAJOR-1 happened in the first place.
	 */
	public function test_guard_is_the_exact_inverse_of_the_canonical_predicate(): void {
		$cases = array(
			array( '2026-07-09', false, false ), // sold + out of stock  → no chip
			array( '2026-07-09', true, true ),   // stale meta, in stock → chip (MAJOR-1)
			array( '', false, true ),            // plain out of stock   → chip
			array( '', true, true ),             // ordinary product     → chip
		);

		foreach ( $cases as list( $sold_at, $in_stock, $expect_chip ) ) {
			$GLOBALS['ffl_test_post_meta'][ 413 ] = array( '_osa_sold_at' => $sold_at );

			$shows    = PriceBadges::shows_purchase_terms( new PriceBadgesFakeProduct( 'pistol', $in_stock, 413 ) );
			$archived = \FflCore\SEO\Frontend\Schema::is_sold_archived( $sold_at, $in_stock );
			$label    = sprintf( 'meta=%s in_stock=%s', var_export( $sold_at, true ), var_export( $in_stock, true ) );

			$this->assertSame( $expect_chip, $shows, "chip visibility wrong for {$label}" );
			$this->assertSame( ! $archived, $shows, "guard must be the exact inverse of Schema::is_sold_archived for {$label}" );

			unset( $GLOBALS['ffl_test_post_meta'][ 413 ] );
		}
	}

	public function test_no_notice_chip_when_the_notice_is_empty(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_product_notice'] = '  ';
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'freeshipping' ) );

		$this->assertStringNotContainsString( 'ffl-tax-notice-strip', $html );
		$this->assertStringContainsString( self::FS_CHIP, $html, 'an empty notice removes that chip only' );
	}

	public function test_the_notice_text_is_whatever_the_store_saved_and_is_escaped(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_product_notice'] = 'Tax <b>free</b> in OR';
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'pistol' ) );

		$this->assertStringContainsString( '<div class="ffl-tax-notice-strip">Tax &lt;b&gt;free&lt;/b&gt; in OR</div>', $html );
	}

	public function test_no_tax_chip_on_a_sold_archive(): void {
		$GLOBALS['ffl_test_post_meta'][ 381 ] = array( '_osa_sold_at' => '2026-06-27' );
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'pistol', false, 381 ) );
		$this->assertStringNotContainsString( 'ffl-tax-notice-strip', $html );
		unset( $GLOBALS['ffl_test_post_meta'][ 381 ] );
	}

	/**
	 * The empty-string relist case. A returned gun goes back in stock and
	 * ffl_woo_sync blanks _osa_sold_at rather than deleting it; the chip must
	 * come back. An isset()/metadata_exists() check here would suppress the
	 * notice forever on every gun that was ever sold once.
	 */
	public function test_tax_chip_returns_after_relist_clears_the_meta_to_empty_string(): void {
		$GLOBALS['ffl_test_post_meta'][ 381 ] = array( '_osa_sold_at' => '' );
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'pistol', true, 381 ) );
		$this->assertStringContainsString( 'ffl-tax-notice-strip', $html );
		unset( $GLOBALS['ffl_test_post_meta'][ 381 ] );
	}

	public function test_tax_chip_even_for_null_product(): void {
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, null );
		$this->assertStringNotContainsString( 'ffl-free-shipping-strip', $html );
		$this->assertStringContainsString( 'ffl-tax-notice-strip', $html );
	}

	public function test_chips_appended_when_no_closing_div(): void {
		$html = ( new PriceBadges() )->inject_badges( '<span>$889.00</span>', new PriceBadgesFakeProduct( 'freeshipping' ) );
		$this->assertSame( '<span>$889.00</span>' . self::FS_CHIP . self::TAX_CHIP, $html );
	}

	// ------------------------------------------------ fulfillment chips (POS meta)

	public function test_drop_ship_product_gets_promise_and_restriction_chips_before_tax(): void {
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesListedProduct( array(
			'_osa_fulfillment_mode'  => 'Direct',
			'_osa_lead_days'         => '3-7',
			'_osa_restricted_states' => 'CA',
		) ) );
		$this->assertSame(
			'<div class="wp-block-woocommerce-product-price"><span class="price">$889.00</span>'
			. '<div class="ffl-fulfillment-strip">Ships direct from our distributor · 3–7 business days</div>'
			. '<div class="ffl-ship-restriction-strip">Cannot ship to: CA</div>'
			. self::TAX_CHIP . '</div>',
			$html
		);
	}

	/** Out of stock: WooCommerce says so already; a lead time beside it would lie. The restriction still applies. */
	public function test_out_of_stock_drop_ship_product_keeps_restriction_but_not_the_promise(): void {
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesListedProduct( array(
			'_osa_fulfillment_mode'  => 'Direct',
			'_osa_restricted_states' => 'CA',
		), false ) );
		$this->assertStringNotContainsString( 'ffl-fulfillment-strip', $html );
		$this->assertStringContainsString( 'Cannot ship to: CA', $html );
	}

	public function test_store_stock_product_gets_no_fulfillment_chip(): void {
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesListedProduct( array() ) );
		$this->assertStringNotContainsString( 'ffl-fulfillment-strip', $html );
		$this->assertStringNotContainsString( 'ffl-ship-restriction-strip', $html );
	}

	// ------------------------------------------------ "Buyer's guide" links: after the buy row

	private const ATC_FORM = '<div class="wp-block-woocommerce-add-to-cart-form"><button>Add to cart</button></div>';

	/** The single-product template's buy row: a nowrap flex group of price block + add-to-cart form. */
	private function buyRow( PriceBadges $badges, $product ): array {
		$group = '<div class="wp-block-group">'
			. $badges->inject_badges( self::PRICE_BLOCK, $product )
			. self::ATC_FORM
			. '</div>';
		$block = array(
			'blockName'   => 'core/group',
			'innerBlocks' => array(
				array( 'blockName' => 'woocommerce/product-price' ),
				array( 'blockName' => 'woocommerce/add-to-cart-form' ),
			),
		);
		return array( $group, $block );
	}

	private function stageGuide( int $product_id ): void {
		$GLOBALS['ffl_test_post_meta'][ $product_id ][ RelatedGuides::PRODUCT_META ] = array( 900 );
		$GLOBALS['ffl_test_guide_posts']                                              = array( 900 );
		$GLOBALS['osa_bc']                                                            = array(
			'title'      => 'Garand Buyer Guide',
			'permalinks' => array( 900 => 'https://example.test/garand-guide/' ),
			// The product's model: a guide is shown only when its title names it.
			'terms'      => array( (object) array( 'name' => 'Garand' ) ),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['ffl_test_post_meta'], $GLOBALS['ffl_test_guide_posts'], $GLOBALS['osa_bc'], $GLOBALS['__ffl_test_options']['ffl_core_product_notice'] );
	}

	public function test_guide_links_render_after_the_add_to_cart_form_and_outside_the_flex_row(): void {
		$this->stageGuide( 7 );
		$badges           = new PriceBadges();
		list( $group, $block ) = $this->buyRow( $badges, new PriceBadgesFakeProduct( 'freeshipping', true, 7 ) );

		$html  = $badges->append_guides( $group, $block, 7 );
		$guide = '<a class="ffl-guide-link" href="https://example.test/garand-guide/">Buyer\'s guide: Garand Buyer Guide →</a>';

		// Same markup as before the move, just somewhere else...
		$this->assertStringContainsString( $guide, $html );
		// ...after the form, and after the group closed (a sibling, not a third flex item).
		$this->assertGreaterThan( strpos( $html, 'Add to cart' ), strpos( $html, 'ffl-guide-link' ) );
		$this->assertSame( $group . $guide, $html );
	}

	public function test_price_chips_stay_in_the_price_block_before_the_form(): void {
		$this->stageGuide( 7 );
		$badges           = new PriceBadges();
		list( $group, $block ) = $this->buyRow( $badges, new PriceBadgesFakeProduct( 'freeshipping', true, 7 ) );

		$html = $badges->append_guides( $group, $block, 7 );

		$this->assertStringContainsString( 'ffl-free-shipping-strip', $html );
		$this->assertStringContainsString( 'ffl-tax-notice-strip', $html );
		$this->assertLessThan( strpos( $html, 'Add to cart' ), strpos( $html, 'ffl-tax-notice-strip' ) );
		$this->assertLessThan( strpos( $html, 'ffl-guide-link' ), strpos( $html, 'ffl-tax-notice-strip' ) );
	}

	public function test_price_block_no_longer_carries_guide_links(): void {
		$this->stageGuide( 7 );
		$html = ( new PriceBadges() )->inject_badges( self::PRICE_BLOCK, new PriceBadgesFakeProduct( 'pistol', true, 7 ) );
		$this->assertStringNotContainsString( 'ffl-guide-link', $html );
	}

	public function test_only_the_buy_row_group_gets_guides(): void {
		$this->stageGuide( 7 );
		$badges = new PriceBadges();
		$other  = array( 'blockName' => 'core/group', 'innerBlocks' => array( array( 'blockName' => 'core/paragraph' ) ) );
		$price_only = array( 'blockName' => 'core/group', 'innerBlocks' => array( array( 'blockName' => 'woocommerce/product-price' ) ) );

		$this->assertSame( '<div>x</div>', $badges->append_guides( '<div>x</div>', $other, 7 ) );
		$this->assertSame( '<div>x</div>', $badges->append_guides( '<div>x</div>', $price_only, 7 ) );
		$this->assertSame( '<div>x</div>', $badges->append_guides( '<div>x</div>', array(), 7 ) );
	}

	public function test_buy_row_without_guides_is_untouched(): void {
		$badges           = new PriceBadges();
		list( $group, $block ) = $this->buyRow( $badges, new PriceBadgesFakeProduct( 'pistol', true, 8 ) );
		$this->assertSame( $group, $badges->append_guides( $group, $block, 8 ) );
		$this->assertSame( $group, $badges->append_guides( $group, $block, 0 ) );
	}

	public function test_register_hooks_the_group_block_filter(): void {
		require_once __DIR__ . '/../HookStubs.php';
		ffl_test_reset_hooks();
		( new PriceBadges() )->register();
		$row = ffl_test_hook( 'render_block_core/group', 'filter_buy_row' );
		$this->assertNotNull( $row );
		$this->assertSame( 2, $row['accepted_args'] );
		ffl_test_reset_hooks();
	}
}
