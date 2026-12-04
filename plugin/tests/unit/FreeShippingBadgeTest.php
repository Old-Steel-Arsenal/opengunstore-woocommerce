<?php
/**
 * Pure unit tests for FflCore\Catalog\FreeShippingBadge — no WP runtime.
 * WC_Product / i18n / filter stubs follow the ProductAddonTest precedent.
 */
declare( strict_types=1 );

use FflCore\Catalog\FreeShippingBadge;
use PHPUnit\Framework\TestCase;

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

require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';
require_once __DIR__ . '/../../opengunstore/includes/class-mixed-shipping.php';

final class ShipsFreeFakeProduct extends \WC_Product {
	public int $class_id = 0;
	public function __construct(
		private string $shipping_class = '',
		private bool $in_stock = true,
		private int $id = 0,
		private array $meta = array()
	) {}
	public function get_id(): int { return $this->id; }
	public function get_parent_id(): int { return 0; }
	public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
	public function needs_shipping(): bool { return true; }
	public function set_shipping_class_id( $id ): void { $this->class_id = (int) $id; }
	public function get_shipping_class(): string { return $this->shipping_class; }
	public function is_in_stock(): bool { return $this->in_stock; }
}

final class FreeShippingBadgeTest extends TestCase {

	// --- ships_free() -------------------------------------------------------

	public function test_ships_free_true_for_freeshipping_class(): void {
		$this->assertTrue( FreeShippingBadge::ships_free( new ShipsFreeFakeProduct( 'freeshipping' ) ) );
	}

	public function test_ships_free_false_for_other_class(): void {
		$this->assertFalse( FreeShippingBadge::ships_free( new ShipsFreeFakeProduct( 'pistol' ) ) );
	}

	public function test_ships_free_false_for_empty_class(): void {
		$this->assertFalse( FreeShippingBadge::ships_free( new ShipsFreeFakeProduct( '' ) ) );
	}

	public function test_ships_free_false_for_non_product(): void {
		$this->assertFalse( FreeShippingBadge::ships_free( null ) );
		$this->assertFalse( FreeShippingBadge::ships_free( 42 ) );
	}

	// --- add_card_tag() -----------------------------------------------------

	public function test_card_tag_added_for_free_shipping_product(): void {
		$tags = ( new FreeShippingBadge() )->add_card_tag( [], 1, new ShipsFreeFakeProduct( 'freeshipping' ) );
		$this->assertSame( [ 'Free Shipping' ], $tags );
	}

	public function test_card_tag_not_added_when_out_of_stock(): void {
		$tags = ( new FreeShippingBadge() )->add_card_tag( [], 1, new ShipsFreeFakeProduct( 'freeshipping', false ) );
		$this->assertSame( [], $tags );
	}

	public function test_card_tag_preserves_existing_tags(): void {
		$tags = ( new FreeShippingBadge() )->add_card_tag( [ 'July 4 Sale' ], 1, new ShipsFreeFakeProduct( 'freeshipping' ) );
		$this->assertSame( [ 'July 4 Sale', 'Free Shipping' ], $tags );
	}

	public function test_card_tag_untouched_for_normal_product(): void {
		$tags = ( new FreeShippingBadge() )->add_card_tag( [ 'X' ], 1, new ShipsFreeFakeProduct( 'pistol' ) );
		$this->assertSame( [ 'X' ], $tags );
	}

	public function test_card_tag_tolerates_non_array_input(): void {
		$tags = ( new FreeShippingBadge() )->add_card_tag( null, 1, new ShipsFreeFakeProduct( 'freeshipping' ) );
		$this->assertSame( [ 'Free Shipping' ], $tags );
	}

	// --- Holosun red dot / laser promotion ----------------------------------

	private const DOT = 11, LIGHT = 12, GUN = 13, AMMO = 14, MAG = 15;

	private static function reset_class_cache(): void {
		( new \ReflectionProperty( FreeShippingBadge::class, 'class_ids' ) )->setValue( null, array() );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ffl_test_shipping_classes'] );
		self::reset_class_cache();
	}

	protected function setUp(): void {
		self::reset_class_cache();
		$GLOBALS['__ffl_test_terms'] = array(
			self::DOT   => array( 'product_brand' => array( 'holosun' ), 'product_cat' => array( 'red-dots-reflex' ) ),
			self::LIGHT => array( 'product_brand' => array( 'holosun' ), 'product_cat' => array( 'lights' ) ),
			self::MAG   => array( 'product_brand' => array( 'magpul' ), 'product_cat' => array( 'magazines' ) ),
		);
	}

	private function product( int $id, array $meta = array() ): ShipsFreeFakeProduct {
		return new ShipsFreeFakeProduct( 'dropship-accessory', true, $id, $meta );
	}

	/** @return array<int,int> item id => shipping class id each ends up rated in */
	private function rated( array $products, string $state = 'TX' ): array {
		$contents = array();
		foreach ( $products as $p ) {
			$contents[ 'k' . $p->get_id() ] = array( 'data' => $p );
		}
		$out = FreeShippingBadge::free_ride_packages( array( array( 'contents' => $contents, 'destination' => array( 'state' => $state ) ) ) );
		$ids = array();
		foreach ( $out[0]['contents'] as $row ) {
			$ids[ $row['data']->get_id() ] = $row['data']->class_id;
		}
		return $ids;
	}

	public function test_holosun_red_dot_is_promo_but_holosun_light_is_not(): void {
		$this->assertTrue( FreeShippingBadge::ships_free( $this->product( self::DOT ) ) );
		$this->assertFalse( FreeShippingBadge::ships_free( $this->product( self::LIGHT ) ) );
	}

	public function test_red_dot_carries_other_non_ffl_items_but_not_gun_or_ammo(): void {
		$gun  = $this->product( self::GUN, array( '_firearm_product' => 'yes' ) );
		$ammo = $this->product( self::AMMO, array( '_ammunition_product' => 'yes' ) );
		$this->assertSame(
			array( self::DOT => 138, self::LIGHT => 138, self::MAG => 138, self::GUN => 0, self::AMMO => 0 ),
			$this->rated( array( $this->product( self::DOT ), $this->product( self::LIGHT ), $this->product( self::MAG ), $gun, $ammo ) )
		);
	}

	public function test_antique_is_a_gun_not_a_free_rider(): void {
		// Pre-1899 antique: no FFL flag, but a per-serial listing — charged as the gun.
		$antique = new ShipsFreeFakeProduct( '', true, self::GUN, array( '_firearm_product' => 'no', '_osa_serial' => 'S87836' ) );
		$this->assertSame(
			array( self::DOT => 138, self::GUN => 0 ),
			$this->rated( array( $this->product( self::DOT ), $antique ) )
		);
	}

	public function test_without_a_gun_riders_use_the_promo_class(): void {
		// $0 Standard, flat Expedited: the promo class, not the fully free one.
		$this->assertSame(
			array( self::DOT => 160, self::MAG => 160 ),
			$this->rated( array( $this->product( self::DOT ), $this->product( self::MAG ) ) )
		);
	}

	public function test_no_promo_without_its_shipping_class(): void {
		// A store that never configured the promotion (CGA, or OSA before the config
		// script): no badge and no re-class — never advertised yet charged.
		$GLOBALS['__ffl_test_shipping_classes'] = array( 'freeshipping' => 138 );
		$this->assertFalse( FreeShippingBadge::ships_free( $this->product( self::DOT ) ) );
		$this->assertSame( array( self::DOT => 0, self::MAG => 0 ), $this->rated( array( $this->product( self::DOT ), $this->product( self::MAG ) ) ) );
	}

	public function test_no_promo_product_leaves_the_cart_alone(): void {
		$this->assertSame( array( self::LIGHT => 0, self::MAG => 0 ), $this->rated( array( $this->product( self::LIGHT ), $this->product( self::MAG ) ) ) );
	}

	public function test_package_copy_is_reclassed_not_the_product(): void {
		$dot = $this->product( self::DOT );
		$this->rated( array( $dot ) );
		$this->assertSame( 0, $dot->class_id );
	}

	// Price-area chip injection now lives in PriceBadges (see PriceBadgesTest);
	// this class keeps detection + the catalog-card tag only.
}
