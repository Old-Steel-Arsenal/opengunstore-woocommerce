<?php
/**
 * Free Shipping badge — auto-detects products in the free-shipping
 * shipping class (Product data → Shipping → Shipping class) and labels
 * them on the storefront:
 *
 *   - catalog cards: a corner tag through the osa-arsenal theme's
 *     `osa_card_tags` filter (single top-right slot, same style as the
 *     "Sold" / seasonal-promo tags; theme owns markup + CSS);
 *   - single product page: the ink-chip strip below the price is rendered
 *     by PriceBadges (price-block injection), which calls ships_free()
 *     from here for the condition.
 *
 * Detection is a read of the product's shipping class, plus one standing
 * promotion (owner ruling 2026-09-29): Holosun red dots and lasers ship free,
 * and so does every other item in the same cart that is not a gun (antiques
 * included), not ammunition and not FFL-bound. The cart side re-classes those
 * items into the free class (`free_ride_packages`); a gun keeps its own shipping cost.
 * Out-of-stock products are skipped: the card corner slot is
 * single-occupancy ("Sold" lives there), and advertising shipping on a
 * sold item is pointless.
 *
 * @package FflCore\Catalog
 */

declare( strict_types=1 );

namespace FflCore\Catalog;

defined( 'ABSPATH' ) || exit;

final class FreeShippingBadge {

	/**
	 * Shipping-class slugs that mean "ships free". The store's class is
	 * "Free Shipping" (slug freeshipping); extend via the
	 * `ffl_core_free_shipping_class_slugs` filter.
	 */
	public const DEFAULT_CLASS_SLUGS = [ 'freeshipping' ];

	/** The free-shipping promotion: this brand, in these categories (term slugs). */
	public const PROMO_BRAND      = 'holosun';
	public const PROMO_CATEGORIES = [ 'red-dots-reflex', 'lasers' ];

	/**
	 * Class the free riders are rated in when no gun is in the cart: $0
	 * Standard, a flat Expedited charge (set per method in WooCommerce). With a
	 * gun they ride in the $0 free class and only the gun's cost is charged.
	 */
	public const PROMO_CLASS = 'holosun-free-shipping';

	/** @var array<string,int> Shipping class ids by slug, per request (0 = absent). */
	private static array $class_ids = array();

	public function register(): void {
		add_filter( 'osa_card_tags', array( $this, 'add_card_tag' ), 10, 3 );
		// Must run after MixedShipping::tag_packages (10): it re-classes store items
		// first, and a free rider's class here overrides that.
		add_filter( 'woocommerce_cart_shipping_packages', array( self::class, 'free_ride_packages' ), 20 );
	}

	/** Term id of a shipping class by slug, 0 when the store has none. */
	public static function class_id( string $slug ): int {
		if ( ! isset( self::$class_ids[ $slug ] ) ) {
			$term                     = get_term_by( 'slug', $slug, 'product_shipping_class' );
			self::$class_ids[ $slug ] = $term ? (int) $term->term_id : 0;
		}
		return self::$class_ids[ $slug ];
	}

	/**
	 * A product the promotion covers (Holosun red dot or laser). The promotion
	 * exists only while the store has the PROMO_CLASS shipping class: that class
	 * carries its prices, so a store without it (or before it is configured)
	 * neither advertises nor applies it, and deleting the class ends it.
	 */
	public static function is_promo( \WC_Product $product ): bool {
		if ( ! self::class_id( self::PROMO_CLASS ) ) {
			return false;
		}
		$id = $product->get_parent_id() ?: $product->get_id();
		return has_term( self::PROMO_BRAND, 'product_brand', $id )
			&& has_term( self::PROMO_CATEGORIES, 'product_cat', $id );
	}

	/**
	 * Ships free in a cart holding a promo product: the promo product itself, or
	 * any shipped item that is not a gun (antiques included), not ammunition and not FFL-bound
	 * for this destination state.
	 *
	 * @param mixed $product
	 */
	public static function rides_free( $product, string $state, \FflCore\CartClassifier $classifier ): bool {
		if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() ) {
			return false;
		}
		if ( self::is_promo( $product ) ) {
			return true;
		}
		return ! \FflCore\ProductMeta::is_gun( $product )
			&& ! \FflCore\ProductMeta::is_ammunition( $product )
			&& ! $classifier->item_requires_ffl( $product, $state );
	}

	/**
	 * `woocommerce_cart_shipping_packages`: once any package holds a promo
	 * product, every item that rides free is re-classed: into PROMO_CLASS ($0
	 * Standard, flat Expedited) without a firearm in the cart, into the $0 free
	 * class with one (only the firearm's cost is charged). Only the package's
	 * copy is re-classed (the product keeps its real class, which the POS owns).
	 *
	 * @param mixed $packages
	 * @return mixed
	 */
	public static function free_ride_packages( $packages ) {
		if ( ! is_array( $packages ) ) {
			return $packages;
		}
		$has_promo = false;
		$has_gun   = false;
		foreach ( $packages as $package ) {
			foreach ( (array) ( $package['contents'] ?? array() ) as $row ) {
				$product = $row['data'] ?? null;
				if ( $product instanceof \WC_Product ) {
					$has_promo = $has_promo || self::is_promo( $product );
					$has_gun   = $has_gun || \FflCore\ProductMeta::is_gun( $product );
				}
			}
		}
		if ( ! $has_promo ) {
			return $packages;
		}
		$slugs = (array) apply_filters( 'ffl_core_free_shipping_class_slugs', self::DEFAULT_CLASS_SLUGS );
		$class = ( $has_gun ? self::class_id( (string) reset( $slugs ) ) : 0 ) ?: self::class_id( self::PROMO_CLASS );
		$classifier = new \FflCore\CartClassifier();
		foreach ( $packages as $i => $package ) {
			$state = \FflCore\MixedShipping::package_state( (array) $package );
			foreach ( (array) ( $package['contents'] ?? array() ) as $key => $row ) {
				$product = $row['data'] ?? null;
				if ( self::rides_free( $product, $state, $classifier ) ) {
					$copy = clone $product;
					$copy->set_shipping_class_id( $class );
					$packages[ $i ]['contents'][ $key ]['data'] = $copy;
				}
			}
		}
		return $packages;
	}

	/**
	 * Whether the product's shipping class marks it as free-shipping.
	 *
	 * @param mixed $product Anything; only a WC_Product can ship free.
	 */
	public static function ships_free( $product ): bool {
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		$slugs = apply_filters( 'ffl_core_free_shipping_class_slugs', self::DEFAULT_CLASS_SLUGS );

		return in_array( $product->get_shipping_class(), (array) $slugs, true ) || self::is_promo( $product );
	}

	/**
	 * `osa_card_tags` filter: corner tag on the catalog product card.
	 *
	 * @param mixed $tags    Tag strings accumulated so far (loose: theme passes []).
	 * @param mixed $post_id Product post ID (unused; the product object decides).
	 * @param mixed $product WC_Product|null from the card renderer.
	 */
	public function add_card_tag( $tags, $post_id, $product ): array {
		$tags = is_array( $tags ) ? $tags : [];
		if ( $product instanceof \WC_Product && $product->is_in_stock() && self::ships_free( $product ) ) {
			$tags[] = __( 'Free Shipping', 'opengunstore' );
		}

		return $tags;
	}

}
