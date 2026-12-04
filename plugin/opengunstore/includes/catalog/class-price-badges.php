<?php
/**
 * Price-area badges on the single product page, injected into the
 * woocommerce/product-price block via its render_block filter (the classic
 * summary hook region cannot render below the price group in the
 * blockified template). Chips render in order, each on its own line:
 *
 *   1. "✓ Free Insured Shipping" — solid ink chip, only for in-stock
 *      products in the free-shipping class (FreeShippingBadge::ships_free).
 *   2. Fulfillment promise — "Ships direct from our distributor · 3–7
 *      business days" / "Ships after arriving at our store" — outlined chip
 *      for POS-listed drop-ship products in stock (FulfillmentProfile).
 *   3. "Cannot ship to: California, …" — outlined warning chip when the POS
 *      stamped restricted states on the product (informational; the checkout
 *      gate is RestrictedStatesGuard).
 *   4. The store's product page notice (NOTICE_OPTION) — outlined chip, every
 *      product page. Empty = no chip.
 *
 * "Buyer's guide: …" links (RelatedGuides) are NOT chips and do not render
 * here: they are exit links, so they go after the add-to-cart row, not before
 * it. See append_guides().
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class PriceBadges {

	/** The product page notice text (e.g. a sales-tax line). Empty = no chip. */
	public const NOTICE_OPTION = 'ffl_core_product_notice';

	public function register(): void {
		add_filter( 'render_block_woocommerce/product-price', array( $this, 'filter_price_block' ) );
		add_filter( 'render_block_core/group', array( $this, 'filter_buy_row' ), 10, 2 );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_style' ) );
	}

	/**
	 * `render_block_woocommerce/product-price` filter: runtime guard around
	 * inject_badges(). Only the single product template qualifies.
	 *
	 * @param mixed $content Rendered block HTML.
	 */
	public function filter_price_block( $content ) {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $content;
		}

		return $this->inject_badges( (string) $content, wc_get_product( get_queried_object_id() ) );
	}

	/**
	 * `render_block_core/group` filter: runtime guard around append_guides().
	 * Only the single product page qualifies.
	 *
	 * @param mixed $content Rendered block HTML.
	 * @param mixed $block   Parsed block array.
	 */
	public function filter_buy_row( $content, $block = array() ) {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $content;
		}

		return $this->append_guides( (string) $content, is_array( $block ) ? $block : array(), (int) get_queried_object_id() );
	}

	/**
	 * Put the "Buyer's guide" links right after the buy row — the group that
	 * holds both the price block and the add-to-cart form (identified by its
	 * direct children, so it needs no class from either theme). A SIBLING after
	 * the group, never inside it: the row is a nowrap flex row, and a third item
	 * there squeezes the price and the button. Any other group passes through.
	 *
	 * @param string              $content    Group block HTML.
	 * @param array<string,mixed> $block      Parsed block.
	 * @param int                 $product_id The product page being rendered.
	 */
	public function append_guides( string $content, array $block, int $product_id ): string {
		if ( $product_id < 1 || ! self::is_buy_row( $block ) ) {
			return $content;
		}

		return $content . RelatedGuides::html( $product_id );
	}

	/**
	 * Is this group block the buy row: the one holding both the price block and
	 * the add-to-cart form among its direct children?
	 *
	 * @param array<string,mixed> $block Parsed group block.
	 */
	public static function is_buy_row( array $block ): bool {
		$children = array();
		foreach ( (array) ( $block['innerBlocks'] ?? array() ) as $inner ) {
			$children[] = is_array( $inner ) ? ( $inner['blockName'] ?? '' ) : '';
		}
		return in_array( 'woocommerce/product-price', $children, true ) && in_array( 'woocommerce/add-to-cart-form', $children, true );
	}

	/**
	 * May this product still carry purchase-terms copy?
	 *
	 * False for SOLD ARCHIVES ONLY — a gun that is gone for good. An ordinary
	 * out-of-stock product is restockable and keeps the notice. Its own method
	 * so the rule is testable, and so any future purchase-time chip can reuse it.
	 *
	 * @param mixed $product WC_Product|null.
	 */
	public static function shows_purchase_terms( $product ): bool {
		if ( ! $product instanceof \WC_Product ) {
			// No product context (shortcode preview, editor) — keep today's
			// behavior rather than silently blanking the notice.
			return true;
		}

		// SOLD archives only. An ordinary out-of-stock product keeps the notice:
		// it states the STORE's tax policy and that product is coming back, so
		// suppressing it there would be a behavior change nobody asked for. A sold
		// archive is different — the gun is gone for good, and the page is a
		// record rather than an offer.
		//
		// Delegated to the canonical predicate rather than restated here. The
		// first cut DID restate it, minus the !is_in_stock() clause, and the two
		// then disagreed on the hand-restock edge: schema said InStock and
		// purchasable while this suppressed the terms, on the same request.
		// Agreement by construction is the only kind that survives editing.
		$sold_at = (string) get_post_meta( $product->get_id(), '_osa_sold_at', true );

		return ! \FflCore\ProductMeta::is_sold_archived( $sold_at, (bool) $product->is_in_stock() );
	}

	/** The store's product page notice, edited on the settings page. Empty = none. */
	public static function notice(): string {
		return trim( (string) get_option( self::NOTICE_OPTION, '' ) );
	}

	/**
	 * Insert the chips inside the price block markup (before its closing tag)
	 * so they stack directly below the price figure.
	 *
	 * @param string $content Price block HTML.
	 * @param mixed  $product WC_Product|null. Decides the free-shipping chip
	 *                        (in-stock + free-shipping class) and, via
	 *                        shows_purchase_terms(), the notice chip.
	 */
	public function inject_badges( string $content, $product ): string {
		$chips = '';
		if ( $product instanceof \WC_Product && $product->is_in_stock() && FreeShippingBadge::ships_free( $product ) ) {
			$chips .= '<div class="ffl-free-shipping-strip">✓ ' . esc_html__( 'Free Insured Shipping', 'opengunstore' ) . '</div>';
		}
		// Drop-ship promise and state restriction, both read from POS-owned meta.
		// Purchase-time copy, so a SOLD archive shows neither (same rule as tax).
		if ( self::shows_purchase_terms( $product ) ) {
			$profile = \FflCore\FulfillmentProfile::for_product( $product );
			$promise = \FflCore\FulfillmentProfile::promise_text( $profile );
			if ( '' !== $promise ) {
				$chips .= '<div class="ffl-fulfillment-strip">' . esc_html( $promise ) . '</div>';
			}
			$restriction = \FflCore\FulfillmentProfile::restriction_text( $profile );
			if ( '' !== $restriction ) {
				$chips .= '<div class="ffl-ship-restriction-strip">' . esc_html( $restriction ) . '</div>';
			}
		}
		// The notice promises something about a PURCHASE (typically a sales-tax
		// line), so it must not appear on a SOLD archive (spec §4.3), where it
		// would advertise terms for a gun that is gone. The theme also drops the whole
		// price group on sold pages; this keeps the plugin honest on its own,
		// under any theme. An ordinary out-of-stock product is NOT affected —
		// see shows_purchase_terms().
		$notice = self::notice();
		if ( '' !== $notice && self::shows_purchase_terms( $product ) ) {
			$chips .= '<div class="ffl-tax-notice-strip">' . esc_html( $notice ) . '</div>';
		}

		$pos = strrpos( $content, '</div>' );
		if ( false === $pos ) {
			return $content . $chips;
		}

		return substr_replace( $content, $chips, $pos, 0 );
	}

	/**
	 * Chip CSS on every single product page.
	 */
	public function enqueue_style(): void {
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return;
		}
		wp_enqueue_style(
			'ffl-price-badges',
			FFL_CORE_URL . 'public/assets/css/price-badges.css',
			array(),
			FFL_CORE_VERSION
		);
	}
}
