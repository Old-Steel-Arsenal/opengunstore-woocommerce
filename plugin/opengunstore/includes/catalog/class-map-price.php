<?php
/**
 * MAP (minimum advertised price) control on the public storefront.
 *
 * @package FflCore
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

/*
 * Ported from an earlier in-house MAP price plugin, but driven by meta the POS pushes
 * onto every product. The brand → mode table lives in the POS; MAP Pricing →
 * Rules (MapAdminPage) edits it there:
 *
 *   _osa_map_price  decimal string. Absent / '' / 0 = no MAP → nothing happens.
 *   _osa_map_mode   MAP is minimum price | Show in cart | Email for price |
 *                   Call for price | Always show in cart | Ignore (the POS
 *                   pricing.MAP_MODES strings). Absent or unknown with a MAP set =
 *                   "MAP is minimum price".
 *                   The mode's old name, "Floor", is read as it until the POS
 *                   re-pushes the product.
 *
 * A variation reads each key from itself first, then from its parent.
 *
 * Hidden ⇔ mode ≠ Ignore AND map > 0 AND the price the shopper would pay now
 * (get_price(): the sale price while on sale) < map, compared in cents. The POS
 * already lifts drop-ship web prices to MAP, so "MAP is minimum price" only bites
 * on hand-priced in-store products, and then behaves exactly like Show in cart.
 *
 * "Always show in cart" is the one mode that ignores the MAP rule above: a product
 * with a price is hidden whether or not it has a MAP, and whether its price is
 * below or above it. It behaves exactly like Show in cart everywhere (label, add
 * to cart, cart, checkout, Store API cart) and advertises (JSON-LD, Store API
 * masking) the MAP when that is above the price, else the product's own price.
 * A product with no price has nothing to hide, as in every mode.
 *
 *   Show in cart /        label instead of the price; add to cart works; the
 *   MAP is minimum price  cart, checkout and Store API cart show the real price.
 *   Email for price       label + an inquiry form in place of add to cart. The
 *                         form emails the shopper an add-to-cart link, so the
 *                         product stays purchasable (the price shows in cart).
 *   Call for price        label + a tel: button in place of add to cart. Also
 *                         still purchasable through that same add-to-cart link.
 *
 * Email/Call need a single buyable product, so a variable or grouped product
 * that has a hidden child is always shown as Show in cart, and so is a hidden
 * variation.
 *
 * WooCommerce's AI shopping catalog (UCP) advertises the same price in every
 * mode; its cart and checkout show the real one (class-map-catalog-api.php).
 *
 * Staff never get a hidden price: wp-admin screens (and admin-ajax called from
 * them) and the authenticated wc/v3 / wc-analytics REST APIs see the real one.
 *
 * Fixes over the old plugin: works under block themes (render_block, not the
 * classic summary hooks); the inquiry form carries no nonce, so page-cached HTML
 * cannot go stale; a failed inquiry is reported as a failure; the JSON-LD offer
 * keeps a price (the MAP); variations and variable ranges no longer leak.
 *
 * @package FflCore\Catalog
 */

require_once dirname( __DIR__ ) . '/class-store-api-response.php';
require_once __DIR__ . '/class-map-settings.php';
require_once __DIR__ . '/class-map-rules.php';
require_once __DIR__ . '/class-map-inquiry-log.php';
require_once __DIR__ . '/class-map-catalog-api.php';
require_once __DIR__ . '/class-map-price-query.php';
require_once dirname( __DIR__ ) . '/crm/class-pos-inquiry.php';

final class MapPrice {

	public const META_PRICE = '_osa_map_price';
	public const META_MODE  = '_osa_map_mode';

	public const MODE_MINIMUM = 'MAP is minimum price';
	/** That mode's name until POS osa_dropship 1.3.0 (and POS core's default before its next release). */
	public const LEGACY_MODE_MINIMUM = 'Floor';
	public const MODE_CART    = 'Show in cart';
	public const MODE_EMAIL   = 'Email for price';
	public const MODE_CALL    = 'Call for price';
	public const MODE_IGNORE  = 'Ignore';
	/** Hidden whenever the product has a price, MAP or not. Displays as MODE_CART. */
	public const MODE_ALWAYS  = 'Always show in cart';
	public const MODES        = array( self::MODE_MINIMUM, self::MODE_CART, self::MODE_EMAIL, self::MODE_CALL, self::MODE_ALWAYS, self::MODE_IGNORE );

	public const REST_NAMESPACE = 'ffl-core/v1';
	public const REST_ROUTE     = '/map-inquiry';
	public const LOG_SOURCE     = 'osa-map';
	/** Well-formed inquiries accepted per IP per hour (each one sends two emails). */
	public const RL_MAX = 10;
	/**
	 * Honeypot field. A nonsense name on purpose: autofill and password managers
	 * fill fields named like website/url/company, which silently dropped real
	 * shoppers' inquiries.
	 */
	public const HONEYPOT = 'osa_qx7';

	/** Not hidden. low/high (advertised cents) are only read when hidden. */
	private const VISIBLE = array( 'hidden' => false, 'mode' => '', 'low' => null, 'high' => null );

	/** @var callable():bool */
	private $is_staff;

	/**
	 * @param callable|null $is_staff Staff-context probe; injectable so the filters
	 *                                can be tested in both contexts.
	 */
	public function __construct( ?callable $is_staff = null ) {
		$this->is_staff = $is_staff ?? array( self::class, 'is_staff_request' );
	}

	public function register(): void {
		add_filter( 'woocommerce_get_price_html', array( $this, 'filter_price_html' ), 10, 2 );
		add_filter( 'woocommerce_available_variation', array( $this, 'filter_available_variation' ), 10, 3 );
		add_filter( 'woocommerce_loop_add_to_cart_link', array( $this, 'filter_loop_add_to_cart_link' ), 10, 2 );
		add_filter( 'woocommerce_grouped_product_list_column_quantity', array( $this, 'filter_grouped_checkbox' ), 10, 2 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options-grouped-product-item-selector', array( $this, 'filter_grouped_checkbox' ), 10, 3 );
		add_filter( 'render_block_woocommerce/add-to-cart-form', array( $this, 'filter_add_to_cart_block' ), 10, 3 );
		add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( $this, 'filter_add_to_cart_block' ), 10, 3 );
		add_filter( 'woocommerce_structured_data_product_offer', array( $this, 'filter_structured_data_offer' ), 10, 2 );
		// after_callbacks, not rest_post_dispatch: it also runs for rest_do_request()
		// and rest_preload_api_request() (block hydration) and for batch sub-requests.
		add_filter( 'rest_request_after_callbacks', array( $this, 'filter_store_api_response' ), 10, 3 );
		// Block themes: WooCommerce inlines Store API product data into the page's
		// interactivity state (woocommerce/products) by calling the controller
		// directly, bypassing REST dispatch. This is its twin of the filter above.
		add_filter( 'woocommerce_hydration_request_after_callbacks', array( $this, 'filter_store_api_response' ), 10, 3 );
		( new MapCatalogApi() )->register();
		( new MapPriceQuery( $this->is_staff ) )->register();
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
		if ( is_admin() ) {
			require_once FFL_CORE_DIR . 'admin/class-map-admin-page.php';
			( new \FflCore\MapAdminPage() )->register();
		}
	}

	/* ---------------------------------------------------------------------
	 * Decision
	 * ------------------------------------------------------------------- */

	/**
	 * The MAP verdict for one product.
	 *
	 * low/high: the lowest/highest price the storefront may ADVERTISE, in cents —
	 * a hidden product advertises its MAP, a visible one its own price (null when
	 * it has none). Variable and grouped products are hidden when any child is,
	 * because their price range would otherwise print that child's price.
	 *
	 * @param mixed $product WC_Product|false|null.
	 * @return array{hidden:bool,mode:string,low:?int,high:?int} mode is the display
	 *         mode: Show in cart (also for "MAP is minimum price" and "Always show in cart"), Email for price or Call for price.
	 */
	public static function state( $product ): array {
		if ( ! $product instanceof \WC_Product ) {
			return self::VISIBLE;
		}
		if ( $product->is_type( array( 'variable', 'grouped' ) ) ) {
			return self::aggregate_state( $product );
		}
		$price = self::price_cents( $product->get_price() );
		if ( ! \FflCore\Plugin::on( 'map' ) ) {
			// Module off: read as a product with no MAP, for themes that still ask.
			return array( 'hidden' => false, 'mode' => '', 'low' => $price, 'high' => $price );
		}
		$map   = self::to_cents( self::meta( $product, self::META_PRICE ) );
		$mode  = self::normalize_mode( self::meta( $product, self::META_MODE ) );   // '' reads as MAP is minimum price, so no MAP stays visible.
		if ( ( $map <= 0 && self::MODE_ALWAYS !== $mode ) || ! self::hides( $map, $mode, $price ) ) {
			return array( 'hidden' => false, 'mode' => '', 'low' => $price, 'high' => $price );
		}
		// "MAP is minimum price" and "Always show in cart" display as Show in cart.
		// So does Email/Call on a variation: its parent's form cannot host the
		// inquiry form or the call box.
		$as_cart = self::MODE_MINIMUM === $mode || self::MODE_ALWAYS === $mode || ( self::is_inquiry_mode( $mode ) && $product->is_type( 'variation' ) );
		// Advertised: the MAP when the price is under it (every MAP-rule hide), else
		// the product's own price (Always show in cart at/above MAP, or with no MAP).
		$shown = max( $map, $price );
		return array( 'hidden' => true, 'mode' => $as_cart ? self::MODE_CART : $mode, 'low' => $shown, 'high' => $shown );
	}

	/**
	 * The MAP state of a product whose price the storefront hides, or null: for
	 * the prices the marketing code prints or sends (GA4 view_item, the
	 * back-in-stock and new-arrivals emails), which read get_price() directly.
	 * state() plus 'label', the text the product page shows instead.
	 *
	 * Context-free on purpose: an email is read by a shopper even when staff send
	 * it from wp-admin, where get_price_html() would show the real price.
	 *
	 * Memoised per request by product id: the digest sorts, labels and renders
	 * each piece once per recipient, and every copy must agree.
	 *
	 * @param mixed $product WC_Product|null.
	 * @return array{hidden:bool,mode:string,low:?int,high:?int,label:string}|null
	 */
	public static function shopper_state( $product ): ?array {
		static $memo = array();
		if ( ! $product instanceof \WC_Product ) {
			return null;
		}
		$id = $product->get_id();
		if ( ! array_key_exists( $id, $memo ) ) {
			$state       = self::state( $product );
			$memo[ $id ] = empty( $state['hidden'] ) ? null : $state + array( 'label' => self::label( (string) $state['mode'] ) );
		}
		return $memo[ $id ];
	}

	/**
	 * Pure: does a MAP of $map_cents in $mode hide a current price of $price_cents?
	 * A product with no price has nothing to hide. Always show in cart hides any
	 * price, with or without a MAP.
	 */
	public static function hides( int $map_cents, string $mode, ?int $price_cents ): bool {
		if ( self::MODE_ALWAYS === $mode ) {
			return null !== $price_cents;
		}
		return self::MODE_IGNORE !== $mode && $map_cents > 0 && null !== $price_cents && $price_cents < $map_cents;
	}

	/** Pure: a decimal string → cents. Anything that is not a positive number is 0 (= no MAP). */
	public static function to_cents( $value ): int {
		$value = is_string( $value ) ? trim( $value ) : $value;
		if ( ! is_numeric( $value ) ) {
			return 0;
		}
		// round(), not a cast: '19.99' * 100 is 1998.9999999999998.
		return max( 0, (int) round( (float) $value * 100 ) );
	}

	/** Pure: one of MODES (trimmed, case-insensitive), the old "Floor" as "MAP is minimum price", else that mode. */
	public static function normalize_mode( $mode ): string {
		$mode = is_string( $mode ) ? strtolower( trim( $mode ) ) : '';
		if ( strtolower( self::LEGACY_MODE_MINIMUM ) === $mode ) {
			return self::MODE_MINIMUM;   // an alias, not the fallback: changing the fallback must not move these.
		}
		foreach ( self::MODES as $known ) {
			if ( strtolower( $known ) === $mode ) {
				return $known;
			}
		}
		return self::MODE_MINIMUM;
	}

	private static function price_cents( $raw ): ?int {
		$raw = is_string( $raw ) ? trim( $raw ) : $raw;
		return is_numeric( $raw ) ? (int) round( (float) $raw * 100 ) : null;
	}

	/** Own meta first; a variation falls back to its parent's, key by key. */
	private static function meta( \WC_Product $product, string $key ): string {
		$value = $product->get_meta( $key, true );
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value && $product->is_type( 'variation' ) ) {
			$parent = get_post_meta( $product->get_parent_id(), $key, true );
			$value  = is_scalar( $parent ) ? trim( (string) $parent ) : '';
		}
		return $value;
	}

	private static function aggregate_state( \WC_Product $product ): array {
		if ( $product->is_type( 'grouped' ) ) {
			// The children WooCommerce's own grouped form, range and JSON-LD use:
			// published, or editable by the viewer. A draft or private child must not
			// hide the product or set its range. (Catalog visibility is not part of
			// that filter: a published catalog-hidden child is still listed and priced
			// in the grouped form, so it still counts.) No meta fast path: a child may
			// be a variable product whose MAP is only on its variations, so each child
			// is judged by state(), which has its own fast path. A grouped child is
			// skipped: it cannot be bought through this form, and recursing into it
			// could loop (A holds B holds A).
			$children = array_filter(
				array_filter( array_map( 'wc_get_product', (array) $product->get_children() ), 'wc_products_array_filter_visible_grouped' ),
				static fn( $child ) => ! $child->is_type( 'grouped' )
			);
		} else {
			// Variable: the visible children, as WooCommerce's own range and variation
			// form use — a disabled variation must not hide the product or set its range.
			$ids = array_values( array_filter( array_map( 'intval', (array) $product->get_visible_children() ) ) );
			if ( ! $ids ) {
				return self::VISIBLE;
			}
			// Inert fast path: no MAP on the parent (which variations inherit) nor on
			// any variation, and no Always show in cart on the parent or a variation
			// (it hides without a MAP), means there is nothing to evaluate — no child
			// is loaded.
			if ( self::to_cents( $product->get_meta( self::META_PRICE, true ) ) <= 0 && ! self::is_always( $product->get_meta( self::META_MODE, true ) ) ) {
				if ( function_exists( 'update_meta_cache' ) ) {
					update_meta_cache( 'post', $ids );
				}
				$any = false;
				foreach ( $ids as $id ) {
					if ( self::to_cents( get_post_meta( $id, self::META_PRICE, true ) ) > 0 || self::is_always( get_post_meta( $id, self::META_MODE, true ) ) ) {
						$any = true;
						break;
					}
				}
				if ( ! $any ) {
					return self::VISIBLE;
				}
			}
			$children = array_map( 'wc_get_product', $ids );
		}

		// lazy: loads every child once per evaluation; fine for the few variable
		// and grouped products a gun store sells. If that grows, memoise per request or read
		// prices via get_variation_prices( true ) + one meta query.
		$hidden = false;
		$lows   = array();
		$highs  = array();
		foreach ( $children as $child ) {
			if ( ! $child instanceof \WC_Product ) {
				continue;
			}
			$state  = self::state( $child );
			$hidden = $hidden || $state['hidden'];
			// A visible variable child (of a grouped product) comes back from its fast
			// path without a range: count its current price, as WooCommerce's grouped
			// range does.
			$own     = self::price_cents( $child->get_price() );
			$lows[]  = $state['low'] ?? $own;
			$highs[] = $state['high'] ?? $own;
		}
		if ( ! $hidden ) {
			return self::VISIBLE;
		}
		$lows  = array_filter( $lows, 'is_int' );
		$highs = array_filter( $highs, 'is_int' );
		return array(
			'hidden' => true,
			'mode'   => self::MODE_CART,
			'low'    => $lows ? min( $lows ) : null,
			'high'   => $highs ? max( $highs ) : null,
		);
	}

	/**
	 * Can the shopper buy it now? Email/Call stand in for add to cart (the inquiry
	 * mail is an add-to-cart link; a Call product stays buyable through one), so
	 * where WooCommerce would not offer add to cart, neither box is offered.
	 */
	private static function sellable( \WC_Product $product ): bool {
		return $product->is_in_stock() && $product->is_purchasable();
	}

	/** Is this raw _osa_map_mode value Always show in cart? */
	private static function is_always( $raw ): bool {
		return self::MODE_ALWAYS === self::normalize_mode( $raw );
	}

	private static function is_inquiry_mode( string $mode ): bool {
		return self::MODE_EMAIL === $mode || self::MODE_CALL === $mode;
	}

	/* ---------------------------------------------------------------------
	 * Who is looking
	 * ------------------------------------------------------------------- */

	public static function is_staff_request(): bool {
		return self::is_staff_context(
			is_admin(),
			function_exists( 'wp_doing_ajax' ) && wp_doing_ajax(),
			(string) wp_get_referer(),
			admin_url(),
			\FflCore\RestrictedStatesGuard::current_rest_route() // The plugin's one REST route capture (rest_pre_dispatch).
		);
	}

	/**
	 * Pure: is this request staff tooling rather than the public storefront?
	 *
	 * wp-admin screens and the authenticated WooCommerce REST APIs (wc/vN — which
	 * the POS sync uses — wc-analytics, wc-admin) are staff. admin-ajax serves both
	 * sides (storefront load-more vs. products-list quick edit), so there the
	 * referring page decides. Not a security boundary: the real price is one
	 * add-to-cart away for anyone.
	 */
	public static function is_staff_context( bool $is_admin, bool $doing_ajax, string $referer, string $admin_url, string $rest_route ): bool {
		if ( 1 === preg_match( '#^/(?:wc/v\d+|wc-analytics|wc-admin)(?:/|$)#', $rest_route ) ) {
			return true;
		}
		if ( ! $is_admin ) {
			return false;
		}
		if ( ! $doing_ajax ) {
			return true;
		}
		return '' !== $referer && '' !== $admin_url && str_starts_with( $referer, $admin_url );
	}

	private function storefront(): bool {
		return ! ( $this->is_staff )();
	}

	/* ---------------------------------------------------------------------
	 * Copy (settings with built-in defaults)
	 * ------------------------------------------------------------------- */

	public static function label( string $mode ): string {
		if ( self::MODE_EMAIL === $mode ) {
			return MapSettings::text( MapSettings::OPT_EMAIL_CTA );
		}
		if ( self::MODE_CALL === $mode ) {
			return MapSettings::text( MapSettings::OPT_CALL_CTA );
		}
		return MapSettings::text( MapSettings::OPT_CART_LABEL );
	}

	private static function label_html( string $mode ): string {
		return '<span class="osa-map-label">' . esc_html( self::label( $mode ) ) . '</span>';
	}

	/* ---------------------------------------------------------------------
	 * Storefront filters
	 * ------------------------------------------------------------------- */

	/**
	 * `woocommerce_get_price_html`: every surface that prints get_price_html() —
	 * classic templates, shortcodes, loops, the product-price block, theme cards,
	 * variation price_html and the Store API's price_html.
	 *
	 * @param mixed $html
	 * @param mixed $product
	 */
	public function filter_price_html( $html, $product = null ) {
		$state = self::state( $product );
		if ( ! $state['hidden'] || ! $this->storefront() ) {
			return $html;
		}
		return self::label_html( $state['mode'] );
	}

	/**
	 * `woocommerce_available_variation`: the per-variation JSON embedded in the
	 * variable add-to-cart form (and returned by wc-ajax=get_variation).
	 *
	 * @param mixed $data
	 * @param mixed $product   Parent.
	 * @param mixed $variation
	 */
	public function filter_available_variation( $data, $product = null, $variation = null ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}
		$state = self::state( $variation );
		if ( ! $state['hidden'] || ! $this->storefront() ) {
			return $data;
		}
		// WooCommerce leaves price_html empty when all variations cost the same
		// (the parent's range is shown instead); keep that shape.
		if ( ! empty( $data['price_html'] ) ) {
			$data['price_html'] = '<span class="price">' . self::label_html( $state['mode'] ) . '</span>';
		}
		foreach ( array( 'display_price', 'display_regular_price' ) as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$data[ $key ] = $state['low'] / 100;
			}
		}
		return $data;
	}

	/**
	 * `woocommerce_loop_add_to_cart_link` (classic loops and the product-button
	 * block): Email/Call products send the shopper to the product page instead —
	 * unless out of stock or not purchasable, where the product page shows no
	 * inquiry form or call box either, so WooCommerce's own button stays.
	 *
	 * @param mixed $html
	 * @param mixed $product
	 */
	public function filter_loop_add_to_cart_link( $html, $product = null ) {
		$state = self::state( $product );
		if ( ! $state['hidden'] || ! self::is_inquiry_mode( $state['mode'] ) || ! self::sellable( $product ) || ! $this->storefront() ) {
			return $html;
		}
		return sprintf(
			'<a href="%s" class="button wp-element-button osa-map-cta">%s</a>',
			esc_url( $product->get_permalink() ),
			esc_html( self::label( $state['mode'] ) )
		);
	}

	/**
	 * `render_block_woocommerce/add-to-cart-form` and `…/add-to-cart-with-options`:
	 * under a block theme the add-to-cart form is a block, so the classic
	 * single-product hooks the old plugin used never fire (bug 1).
	 *
	 * @param mixed $content
	 * @param mixed $parsed_block
	 * @param mixed $instance WP_Block.
	 */
	public function filter_add_to_cart_block( $content, $parsed_block = null, $instance = null ) {
		$id = is_object( $instance ) && isset( $instance->context['postId'] ) ? (int) $instance->context['postId'] : 0;
		if ( ! $id ) {
			$id = (int) get_queried_object_id();
		}
		$product = $id ? wc_get_product( $id ) : null;
		$state   = self::state( $product );
		if ( ! $state['hidden'] || ! $this->storefront() ) {
			return $content;
		}
		if ( ! self::is_inquiry_mode( $state['mode'] ) ) {
			// Show in cart keeps the button; the Add to Cart for Price rule may add a
			// line above it — for that rule's own products (Show in cart, Always show in
			// cart), not for a "MAP is minimum price" item or an Email/Call variation
			// that merely displays as Show in cart.
			$desc = in_array( self::normalize_mode( self::meta( $product, self::META_MODE ) ), array( self::MODE_CART, self::MODE_ALWAYS ), true ) ? MapSettings::text( MapSettings::OPT_CART_DESC ) : '';
			return '' !== $desc ? '<p class="osa-map-box__lede">' . esc_html( $desc ) . '</p>' . $content : $content;
		}
		// Out of stock or not purchasable: keep WooCommerce's own output.
		if ( ! self::sellable( $product ) ) {
			return $content;
		}
		if ( self::MODE_CALL === $state['mode'] ) {
			return $this->call_box();
		}
		return $this->email_box( $product );
	}

	/**
	 * A sold-individually child of a grouped product is a checkbox whose accessible
	 * name WooCommerce builds from the real price ("Buy one of X for $449.99"):
	 *
	 *   `woocommerce_grouped_product_list_column_quantity` ($html, $child) — the
	 *     screen-reader <label> in classic single-product/add-to-cart/grouped.php;
	 *   `render_block_woocommerce/add-to-cart-with-options-grouped-product-item-selector`
	 *     ($html, $parsed_block, $instance) — the checkbox aria-label in the block
	 *     form (GroupedProductItemSelector::get_checkbox_markup); the child is the
	 *     block's postId context.
	 *
	 * A hidden child's name says the label instead of the price.
	 *
	 * @param mixed $html
	 * @param mixed $child    WC_Product (classic) or the parsed block (blocks).
	 * @param mixed $instance WP_Block (blocks only).
	 */
	public function filter_grouped_checkbox( $html, $child = null, $instance = null ) {
		if ( ! is_string( $html ) || false === strpos( $html, 'wc-grouped-product-add-to-cart-checkbox' ) ) {
			return $html;
		}
		if ( ! $child instanceof \WC_Product ) {
			$id    = is_object( $instance ) && isset( $instance->context['postId'] ) ? (int) $instance->context['postId'] : 0;
			$child = $id ? wc_get_product( $id ) : null;
		}
		$state = self::state( $child );
		if ( ! $state['hidden'] || ! $this->storefront() ) {
			return $html;
		}
		/* translators: 1 product name, 2 the price label, e.g. "Add to cart to see price" */
		$text = sprintf( __( 'Buy one of %1$s (%2$s)', 'opengunstore' ), $child->get_name(), self::label( $state['mode'] ) );
		$html = (string) preg_replace_callback(
			'#(<label\b[^>]*\bscreen-reader-text\b[^>]*>).*?(</label>)#s',
			static fn( array $m ): string => $m[1] . esc_html( $text ) . $m[2],
			$html
		);
		return (string) preg_replace_callback(
			'#<input\b[^>]*\bwc-grouped-product-add-to-cart-checkbox\b[^>]*>#',
			static fn( array $m ): string => (string) preg_replace_callback(
				'#\saria-label="[^"]*"#',
				static fn(): string => ' aria-label="' . esc_attr( $text ) . '"',
				$m[0]
			),
			$html
		);
	}

	private function call_box(): string {
		$this->enqueue_assets( false );
		$phone = MapSettings::phone();
		$tel   = '' !== $phone ? MapSettings::e164( $phone ) : '';
		$html  = '<div class="osa-map-box osa-map-box--call"><p class="osa-map-box__lede">'
			. esc_html( MapSettings::text( MapSettings::OPT_CALL_DESC ) )
			. '</p>';
		if ( '' !== $tel ) {
			$html .= sprintf(
				'<p><a class="button alt wp-element-button osa-map-box__cta" href="tel:%s">%s · %s</a></p>',
				esc_attr( $tel ),
				esc_html( self::label( self::MODE_CALL ) ),
				esc_html( $phone )
			);
		} else {
			// No number, or one e164() cannot normalise (an extension): print it as text.
			$html .= '<p class="osa-map-box__cta">' . esc_html( self::label( self::MODE_CALL ) . ( '' !== $phone ? ' · ' . $phone : '' ) ) . '</p>';
		}
		return $html . '</div>';
	}

	/**
	 * The inquiry form. It carries NO nonce (bug 2): the page is full-page
	 * cached, so anything per-session baked in here would be stale or shared.
	 * The endpoint is public and guarded by the honeypot + per-IP limit instead.
	 */
	private function email_box( \WC_Product $product ): string {
		$this->enqueue_assets( true );
		$uid   = 'osa-map-' . $product->get_id();
		$field = static function ( string $name, string $label, string $type, string $autocomplete ) use ( $uid ): string {
			return sprintf(
				'<p><label for="%1$s-%2$s">%3$s</label><input id="%1$s-%2$s" type="%4$s" name="%2$s" autocomplete="%5$s" required maxlength="100" /></p>',
				esc_attr( $uid ),
				esc_attr( $name ),
				esc_html( $label ),
				esc_attr( $type ),
				esc_attr( $autocomplete )
			);
		};
		return '<div class="osa-map-box osa-map-box--email"><p class="osa-map-box__lede">'
			. esc_html( MapSettings::text( MapSettings::OPT_EMAIL_DESC ) )
			. '</p>'
			// method=post: if the script is not running, a native submit must not put
			// the name and email into a GET URL (access logs, analytics, cache keys).
			. sprintf( '<form class="osa-map-inquiry" method="post" data-endpoint="%s">', esc_url( rest_url( self::REST_NAMESPACE . self::REST_ROUTE ) ) )
			. sprintf( '<input type="hidden" name="product_id" value="%d" />', $product->get_id() )
			// Honeypot: off-screen, not display:none (some bots skip hidden inputs);
			// a name no autofill heuristic recognises, and opted out of the password
			// managers that honour an attribute for it (1Password, LastPass).
			. '<p class="osa-map-hp" aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden;">'
			. sprintf( '<label>Leave this empty <input type="text" name="%s" value="" tabindex="-1" autocomplete="off" aria-hidden="true" data-1p-ignore data-lpignore="true" /></label></p>', esc_attr( self::HONEYPOT ) )
			. $field( 'first_name', __( 'First name', 'opengunstore' ), 'text', 'given-name' )
			. $field( 'last_name', __( 'Last name', 'opengunstore' ), 'text', 'family-name' )
			. $field( 'email', __( 'Email address', 'opengunstore' ), 'email', 'email' )
			. '<p><button type="submit" class="button alt wp-element-button">' . esc_html( MapSettings::submit_text() ) . '</button></p>'
			. '<p class="osa-map-inquiry__msg" role="status" aria-live="polite"></p>'
			. '</form></div>';
	}

	/** Called while the block template renders, i.e. before wp_head prints styles. */
	private function enqueue_assets( bool $with_script ): void {
		wp_enqueue_style( 'ffl-core-map-price', FFL_CORE_URL . 'public/assets/css/map-price.css', array(), FFL_CORE_VERSION );
		if ( $with_script ) {
			wp_enqueue_script( 'ffl-core-map-inquiry', FFL_CORE_URL . 'public/assets/js/map-inquiry.js', array(), FFL_CORE_VERSION, true );
		}
	}

	/**
	 * `woocommerce_structured_data_product_offer`: never emit the sub-MAP price,
	 * and never leave an offer without one (bug 4 — Google drops a priceless
	 * Offer). The offer advertises the MAP instead.
	 *
	 * @param mixed $offer
	 * @param mixed $product
	 */
	public function filter_structured_data_offer( $offer, $product = null ) {
		if ( ! is_array( $offer ) || ! $product instanceof \WC_Product ) {
			return $offer;
		}
		$state = self::offer_state( $offer, $product );
		if ( ! $state['hidden'] || null === $state['low'] || ! $this->storefront() ) {
			return $offer;
		}
		$low  = self::money( $state['low'] );
		$high = self::money( $state['high'] ?? $state['low'] );
		unset( $offer['priceSpecification'] ); // Carries the real (sale/list) prices.
		if ( 'AggregateOffer' === ( $offer['@type'] ?? '' ) || $low !== $high ) {
			$offer['@type']     = 'AggregateOffer';
			$offer['lowPrice']  = $low;
			$offer['highPrice'] = $high;
			unset( $offer['price'] );
		} else {
			$offer['price'] = $low;
		}
		return $offer;
	}

	/**
	 * A variation-specific landing URL makes WooCommerce describe just that
	 * variation: a single Offer whose url is the variation's permalink, i.e. the
	 * parent's plus that variation's attribute_* query args (an "Any" attribute is
	 * left out, and the lookup matches it as any). WooCommerce only picks a
	 * variation that exactly one matches, so the lookup resolves the same one.
	 */
	private static function offer_state( array $offer, \WC_Product $product ): array {
		$url = (string) ( $offer['url'] ?? '' );
		if ( $product->is_type( 'variable' ) && 'Offer' === ( $offer['@type'] ?? '' ) && '' !== $url && $url !== $product->get_permalink() ) {
			parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
			$attributes = array_filter( $query, static fn( $key ): bool => str_starts_with( (string) $key, 'attribute_' ), ARRAY_FILTER_USE_KEY );
			$id         = $attributes ? (int) \WC_Data_Store::load( 'product' )->find_matching_product_variation( $product, $attributes ) : 0;
			if ( $id ) {
				return self::state( wc_get_product( $id ) );
			}
		}
		return self::state( $product );
	}

	/** Pure: cents → a decimal string. */
	public static function money( int $cents ): string {
		return number_format( $cents / 100, 2, '.', '' );
	}

	/**
	 * `rest_request_after_callbacks` + `woocommerce_hydration_request_after_callbacks`:
	 * the Store API's public product endpoints (/wc/store/v1/products*, incl.
	 * variations fetched by id) — also when inlined into a block page's state —
	 * and the cart's cross-sells advertise the MAP; cart line items keep their
	 * real prices.
	 *
	 * @param mixed $response
	 * @param mixed $handler
	 * @param mixed $request WP_REST_Request.
	 */
	public function filter_store_api_response( $response, $handler = null, $request = null ) {
		// [/?]: WooCommerce hydration (and rest_do_request) builds the request from a
		// path that keeps its query string, e.g. products?parent[]=12&type=variation.
		return \FflCore\StoreApiResponse::filter(
			$response,
			$request,
			'#^/wc/store(?:/v\d+)?/(products|cart)(?:[/?]|$)#i', // WordPress matches routes case-insensitively.
			static function ( array $data, array $m ): array {
				if ( 'cart' === strtolower( $m[1] ) ) {
					if ( isset( $data['cross_sells'] ) && is_array( $data['cross_sells'] ) ) {
						$data['cross_sells'] = array_map( array( self::class, 'mask_store_product' ), $data['cross_sells'] );
					}
				} elseif ( isset( $data['prices'] ) ) {
					$data = self::mask_store_product( $data );
				} elseif ( array_is_list( $data ) ) {
					$data = array_map( array( self::class, 'mask_store_product' ), $data );
				}
				return $data;
			}
		);
	}

	/**
	 * One Store API product item: price fields → the advertised price, in the
	 * response's own minor units; price_html → the label.
	 *
	 * @param mixed $item
	 * @return mixed
	 */
	public static function mask_store_product( $item ) {
		if ( ! is_array( $item ) || ! isset( $item['id'], $item['prices'] ) ) {
			return $item;
		}
		$state = self::state( wc_get_product( (int) $item['id'] ) );
		if ( ! $state['hidden'] || null === $state['low'] ) {
			return $item;
		}
		$was_object = is_object( $item['prices'] );
		$prices     = (array) $item['prices'];
		$minor      = (int) ( $prices['currency_minor_unit'] ?? 2 );
		$low        = self::minor_units( $state['low'], $minor );
		$high       = self::minor_units( $state['high'] ?? $state['low'], $minor );
		foreach ( array( 'price', 'regular_price', 'sale_price' ) as $key ) {
			if ( array_key_exists( $key, $prices ) ) {
				$prices[ $key ] = $low;
			}
		}
		if ( array_key_exists( 'price_range', $prices ) ) {
			$prices['price_range'] = $low === $high ? null : array( 'min_amount' => $low, 'max_amount' => $high );
		}
		$item['prices'] = $was_object ? (object) $prices : $prices;
		if ( array_key_exists( 'price_html', $item ) ) {
			$item['price_html'] = self::label_html( $state['mode'] );
		}
		return $item;
	}

	private static function minor_units( int $cents, int $minor ): string {
		return (string) (int) round( $cents * ( 10 ** ( $minor - 2 ) ) );
	}

	/* ---------------------------------------------------------------------
	 * Email-for-price inquiry endpoint
	 * ------------------------------------------------------------------- */

	public function register_route(): void {
		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_inquiry' ),
				// Public on purpose: the form sits on a page-cached product page, so
				// there is no session to check a nonce against. The honeypot and the
				// per-IP limit below contain abuse; the only effect of a request is one
				// email to the address typed in plus a staff notice.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * @param mixed $request WP_REST_Request.
	 * @return array{success:bool,message:string}|\WP_Error
	 */
	public function handle_inquiry( $request ) {
		$ip         = \FflCore\RateLimit::ip();
		$product_id = absint( self::param( $request, 'product_id' ) );

		// Honeypot: answer like a success so a bot learns nothing, send nothing.
		if ( '' !== trim( self::param( $request, self::HONEYPOT ) ) ) {
			self::log( 'notice', sprintf( 'honeypot tripped: product=%d ip=%s — nothing sent', $product_id, $ip ) );
			return self::inquiry_ok();
		}

		$too_many = new \WP_Error( 'osa_map_rate_limited', __( 'Too many requests from your connection. Please try again in an hour, or call us.', 'opengunstore' ), array( 'status' => 429 ) );
		if ( \FflCore\RateLimit::count( 'map', $ip, HOUR_IN_SECONDS ) >= self::RL_MAX ) {
			return $too_many;
		}

		$first = mb_substr( sanitize_text_field( self::param( $request, 'first_name' ) ), 0, 100 );
		$last  = mb_substr( sanitize_text_field( self::param( $request, 'last_name' ) ), 0, 100 );
		$email = sanitize_email( self::param( $request, 'email' ) );
		if ( '' === $first || '' === $last || ! is_email( $email ) ) {
			return new \WP_Error( 'osa_map_invalid', __( 'Please enter your first name, last name and a valid email address.', 'opengunstore' ), array( 'status' => 422 ) );
		}

		$product = $product_id ? wc_get_product( $product_id ) : null;
		$state   = self::state( $product );
		// is_purchasable(): published (the request is anonymous) and priced, so a
		// draft or private product is neither named in a mail nor linked.
		if ( ! $state['hidden'] || self::MODE_EMAIL !== $state['mode'] || ! $product->is_purchasable() ) {
			return new \WP_Error( 'osa_map_not_available', __( 'Email for price is not available for this product.', 'opengunstore' ), array( 'status' => 400 ) );
		}
		if ( ! $product->is_in_stock() ) {
			return new \WP_Error( 'osa_map_out_of_stock', __( 'This item is out of stock.', 'opengunstore' ), array( 'status' => 409 ) );
		}

		// Counted before sending, so failed sends also spend the budget.
		if ( \FflCore\RateLimit::hit( 'map', $ip, HOUR_IN_SECONDS ) > self::RL_MAX ) {
			return $too_many;
		}

		$name     = wp_strip_all_tags( $product->get_name() );
		$link     = add_query_arg( array( 'add-to-cart' => $product->get_id(), 'quantity' => 1 ), wc_get_cart_url() );
		$customer = $this->send_customer_email( $first, $last, $email, $product->get_id(), $name, $link );
		// File the lead in the POS CRM. If the shopper's email failed, the CRM
		// record says so: that lead needs a person.
		$filed = \FflCore\Crm\PosInquiry::send(
			array(
				'kind'      => 'map_price',
				'full_name' => trim( $first . ' ' . $last ),
				'email'     => $email,
				'sku'       => (string) $product->get_sku(),
				'url'       => $product->get_permalink(),
				'message'   => $customer ? '' : 'The add-to-cart email to the customer failed. Follow up by hand.',
			)
		);
		// The staff notice is for a lead the CRM does not hold: a filed one would
		// come back from the team mailbox as a duplicate. Otherwise "Skip admin
		// notification" skips the routine notice only: when the shopper's email
		// failed, staff are told anyway — that lead needs a person.
		$staff = null;
		if ( ! $filed && ( ! MapSettings::skip_admin() || ! $customer ) ) {
			$staff = wp_mail(
				MapSettings::recipient(),
				/* translators: %s product name */
				sprintf( __( 'Email-for-price request: %s', 'opengunstore' ), $name ),
				sprintf(
					"Customer: %s %s <%s>\nProduct: %s (#%d)\nAdd-to-cart link sent: %s\nCustomer email sent: %s\nIP: %s",
					$first,
					$last,
					$email,
					$name,
					$product->get_id(),
					$link,
					$customer ? 'yes' : 'NO — follow up by hand',
					$ip
				),
				array( 'Reply-To: ' . $email )
			);
		}

		MapInquiryLog::add(
			array(
				'product_id'   => $product->get_id(),
				'product_name' => $name,
				'brand'        => self::brand_names( $product ),
				'first_name'   => $first,
				'last_name'    => $last,
				'email'        => $email,
				'atc_url'      => $link,
				'mail_sent'    => $customer,
			)
		);

		self::log(
			$customer ? 'info' : 'error',
			sprintf(
				'inquiry: product=%d "%s" customer="%s %s" <%s> customer_mail=%s staff_mail=%s crm=%s ip=%s',
				$product->get_id(),
				$name,
				$first,
				$last,
				$email,
				$customer ? 'sent' : 'FAILED',
				null === $staff ? 'skipped' : ( $staff ? 'sent' : 'FAILED' ),
				$filed ? 'filed' : 'no',
				$ip
			)
		);

		if ( ! $customer ) {
			return new \WP_Error( 'osa_map_mail_failed', __( 'We could not send the email right now. Please try again in a few minutes, or call us.', 'opengunstore' ), array( 'status' => 500 ) );
		}
		return self::inquiry_ok();
	}

	/** A request field as a string; arrays/objects (JSON bodies can carry them) read as ''. */
	private static function param( $request, string $key ): string {
		$value = $request->get_param( $key );
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function inquiry_ok(): array {
		return array(
			'success' => true,
			'message' => MapSettings::text( MapSettings::OPT_EMAIL_SUCCESS ),
		);
	}

	/**
	 * The shopper's add-to-cart email, from the Settings tab's template. Also the
	 * Logs tab's Resend. Greets the shopper by the (sanitised) first name they
	 * typed, with no per-address cap — owner ruling 2026-09-23; the per-IP limit
	 * stays.
	 * lazy: a rotating-IP sender can still relay a short name to any address;
	 * restore a per-address cap if the store ever sees abuse.
	 */
	public function send_customer_email( string $first, string $last, string $email, int $product_id, string $product_name, string $link ): bool {
		$product  = wc_get_product( $product_id );
		$image_id = $product instanceof \WC_Product ? (int) $product->get_image_id() : 0;
		$mail     = MapSettings::render_email(
			MapSettings::text( MapSettings::OPT_SUBJECT ),
			MapSettings::text( MapSettings::OPT_HEADING ),
			MapSettings::text( MapSettings::OPT_BODY ),
			MapSettings::text( MapSettings::OPT_QUICK_LINK ),
			array(
				'first_name'   => $first,
				'last_name'    => $last,
				'product_name' => $product_name,
				'link'         => $link,
				'store_name'   => wp_specialchars_decode( \FflCore\StoreIdentity::name(), ENT_QUOTES ),
				'image'        => $image_id ? \FflCore\ImageWeight::compatible_url( $image_id, 'woocommerce_thumbnail' ) : '',
				'phone'        => MapSettings::display_phone( MapSettings::phone() ),
			)
		);
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );
		$from     = MapSettings::from_header();
		$reply_to = trim( explode( ',', MapSettings::recipient() )[0] );
		if ( null !== $from ) {
			$headers[] = $from;
		}
		if ( '' !== $reply_to ) {
			$headers[] = 'Reply-To: ' . $reply_to;
		}
		return wp_mail( $email, $mail['subject'], self::store_email( $mail['heading'], $mail['body'] ), $headers );
	}

	/**
	 * The content in the store's own email frame — WooCommerce's header and
	 * footer templates with the plugin's email styles inlined (EmailStyles), so this
	 * email looks like every other one the store sends. Sent with wp_mail, not
	 * WC_Email::send, which would replace the From set on the Settings tab.
	 */
	private static function store_email( string $heading, string $content ): string {
		if ( ! function_exists( 'WC' ) || ! method_exists( '\WC_Email', 'style_inline' ) || ! method_exists( '\WC_Emails', 'wrap_message' ) ) {
			return '<h1>' . esc_html( $heading ) . '</h1>' . $content;
		}
		return ( new \WC_Email() )->style_inline( WC()->mailer()->wrap_message( $heading, $content ) );
	}

	/** The product's brand terms (a variation's are its parent's), for the log. */
	private static function brand_names( \WC_Product $product ): string {
		$id    = $product->get_parent_id() ?: $product->get_id();
		$terms = function_exists( 'get_the_terms' ) ? get_the_terms( $id, 'product_brand' ) : false;
		return is_array( $terms ) ? implode( ', ', array_map( static fn( $t ): string => (string) $t->name, $terms ) ) : '';
	}

	private static function log( string $level, string $message ): void {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->log( $level, $message, array( 'source' => self::LOG_SOURCE ) );
		}
	}
}
