<?php
/**
 * MAP module (includes/catalog/class-map-price.php): the hide decision, every
 * storefront filter, the staff bypass, and the inquiry endpoint. Pure PHP — the
 * WP/WC functions it touches are stubbed below with the same semantics other
 * suites already use for them (function_exists-guarded, so load order is moot).
 */
declare( strict_types=1 );

use FflCore\Catalog\MapPrice;
use FflCore\Catalog\MapCatalogApi;
use FflCore\Catalog\MapPriceQuery;
use FflCore\Dropship\ConsoleProxy;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
if ( ! defined( 'DAY_IN_SECONDS' ) ) { define( 'DAY_IN_SECONDS', 86400 ); }
if ( ! defined( 'FFL_CORE_URL' ) ) { define( 'FFL_CORE_URL', 'https://example.test/wp-content/plugins/opengunstore/' ); }
if ( ! defined( 'FFL_CORE_VERSION' ) ) { define( 'FFL_CORE_VERSION', 'test' ); }
if ( ! defined( 'FFL_CORE_DIR' ) ) { define( 'FFL_CORE_DIR', dirname( __DIR__, 2 ) . '/opengunstore/' ); }

// Same bodies as the existing guarded copies elsewhere in the suite.
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool { return true; }
}
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) { return $GLOBALS['__ffl_test_products'][ (int) $id ] ?? false; }
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) { return $GLOBALS['__ffl_test_transients'][ $key ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ): bool { $GLOBALS['__ffl_test_transients'][ $key ] = $value; return true; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $v ): int { return abs( (int) $v ); }
}
if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $ns, $route, $args ) { $GLOBALS['__ffl_test_routes'][] = array( $ns, $route, $args ); return true; }
}
// New to the suite.
if ( ! function_exists( 'update_meta_cache' ) ) {
	function update_meta_cache( $type, $ids ) { return true; }
}
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$GLOBALS['__ffl_test_mail'][] = compact( 'to', 'subject', 'message', 'headers' );
		return $GLOBALS['__ffl_test_mail_result'] ?? true;
	}
}
if ( ! function_exists( 'wc_get_logger' ) ) {
	function wc_get_logger() {
		return new class() {
			public function log( $level, $message, $context = array() ) {
				$GLOBALS['__ffl_test_logs'][] = array( 'level' => $level, 'message' => $message, 'source' => $context['source'] ?? '' );
			}
		};
	}
}
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type ) { return '2026-10-15 12:00:00'; }
}
if ( ! function_exists( 'wc_get_cart_url' ) ) {
	function wc_get_cart_url() { return 'https://example.test/cart/'; }
}
if ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' ); }
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, ...$args ) { $GLOBALS['__ffl_test_enqueued'][] = $handle; }
}
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle, ...$args ) { $GLOBALS['__ffl_test_enqueued'][] = $handle; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $s, $q = ENT_NOQUOTES ) { return htmlspecialchars_decode( (string) $s, $q ); }
}
// WooCommerce's own grouped-children filter (wc-product-functions.php), same body.
if ( ! function_exists( 'wc_products_array_filter_visible_grouped' ) ) {
	function wc_products_array_filter_visible_grouped( $product ) {
		return $product instanceof \WC_Product && ( 'publish' === $product->get_status() || current_user_can( 'edit_product', $product->get_id() ) );
	}
}
// Product data store: find_matching_product_variation() answers from a fixture
// map keyed by the JSON of the attributes it was asked for, and logs each call.
if ( ! class_exists( 'WC_Data_Store' ) ) {
	class WC_Data_Store {
		public static function load( $type ) {
			return new class() {
				public function find_matching_product_variation( $product, $attributes = array() ) {
					$GLOBALS['__ffl_test_variation_lookups'][] = $attributes;
					return $GLOBALS['__ffl_test_variation_match'][ json_encode( $attributes ) ] ?? 0;
				}
			};
		}
	}
}

require_once __DIR__ . '/../../opengunstore/includes/catalog/class-map-price.php';

/** Product double: the getters MapPrice reads, nothing else. */
final class MapFakeProduct extends \WC_Product {
	public bool $purchasable = true;
	public string $status    = 'publish';
	public string $sku       = 'SKU-MAP';
	/** @var int[] Children a variable product does not show (disabled variations). */
	public array $invisible = array();
	public function __construct(
		private int $id,
		private string $price = '',
		private array $meta = array(),
		private string $type = 'simple',
		private int $parent = 0,
		private array $children = array(),
		private bool $in_stock = true,
		private string $permalink = ''
	) {}
	public function get_id(): int { return $this->id; }
	public function is_type( $type ): bool { return in_array( $this->type, (array) $type, true ); }
	public function get_price( $context = 'view' ) { return $this->price; }
	public function get_meta( $key = '', $single = true, $context = 'view' ) { return $this->meta[ $key ] ?? ''; }
	public function get_parent_id(): int { return $this->parent; }
	public function get_children(): array { return $this->children; }
	public function get_visible_children(): array { return array_values( array_diff( $this->children, $this->invisible ) ); }
	public function is_purchasable(): bool { return $this->purchasable; }
	public function is_in_stock(): bool { return $this->in_stock; }
	public function get_status( $context = 'view' ): string { return $this->status; }
	public function get_permalink(): string { return '' !== $this->permalink ? $this->permalink : 'https://example.test/product/p' . $this->id . '/'; }
	public function get_name(): string { return 'Gun ' . $this->id; }
	public function get_sku( $context = 'view' ): string { return $this->sku; }
	public function get_image_id(): int { return 900 + $this->id; }
}

final class MapFakeRoute {
	public function __construct( private string $route ) {}
	public function get_route(): string { return $this->route; }
}

final class MapPriceTest extends TestCase {

	private const MAP = array( '_osa_map_price' => '499.99' );

	protected function setUp(): void {
		$GLOBALS['__ffl_test_products']   = array();
		$GLOBALS['ffl_test_post_meta']    = array();
		$GLOBALS['__ffl_test_options']    = array( 'admin_email' => 'owner@example.test' );
		$GLOBALS['__ffl_test_transients'] = array();
		$GLOBALS['__ffl_test_mail']       = array();
		$GLOBALS['__ffl_test_logs']       = array();
		$GLOBALS['__ffl_test_enqueued']   = array();
		$GLOBALS['osa_bc']                = array();
		$GLOBALS['__ffl_test_caps']       = array();
		$GLOBALS['__ffl_test_variation_match']   = array();
		$GLOBALS['__ffl_test_variation_lookups'] = array();
		unset( $GLOBALS['__ffl_test_mail_result'] );
		HttpRecorder::reset();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		// The inquiry log: table already installed, rows captured.
		$GLOBALS['__ffl_test_options']['ffl_core_map_db_version'] = 1;
		$GLOBALS['__ffl_test_options']['ffl_core_map_phone']      = '+12545550100';
		$GLOBALS['osa_bc']['attachments'][950] = array( 'url' => 'https://example.test/img/950.jpg' );
		$GLOBALS['wpdb'] = new class() extends \FflCore\Tests\RateLimitDb {
			public array $inserted = array();
			public function insert( $table, $row, $format = null ) { $this->inserted[] = array( $table, $row ); return 1; }
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	private static function shop(): MapPrice { return new MapPrice( static fn() => false ); }
	private static function staff(): MapPrice { return new MapPrice( static fn() => true ); }

	private static function p( int $id, string $price, array $meta = array(), bool $in_stock = true ): MapFakeProduct {
		$product = new MapFakeProduct( $id, $price, $meta, 'simple', 0, array(), $in_stock );
		$GLOBALS['__ffl_test_products'][ $id ] = $product;
		return $product;
	}

	private static function mode( string $mode ): array {
		return self::MAP + array( '_osa_map_mode' => $mode );
	}

	// ─── Decision ──────────────────────────────────────────────────────────

	public function test_to_cents_parses_decimal_strings_and_rejects_the_rest(): void {
		$this->assertSame( 49999, MapPrice::to_cents( '499.99' ) );
		$this->assertSame( 1999, MapPrice::to_cents( '19.99' ), 'float error must round, not truncate' );
		$this->assertSame( 10000, MapPrice::to_cents( ' 100 ' ) );
		foreach ( array( '', '0', '0.00', 'abc', '-5', null, array() ) as $none ) {
			$this->assertSame( 0, MapPrice::to_cents( $none ), var_export( $none, true ) . ' must mean no MAP' );
		}
	}

	public function test_no_map_meta_is_inert(): void {
		foreach ( array( array(), array( '_osa_map_price' => '' ), array( '_osa_map_price' => '0' ), array( '_osa_map_price' => 'n/a' ) ) as $meta ) {
			$this->assertFalse( MapPrice::state( self::p( 1, '10.00', $meta + array( '_osa_map_mode' => 'Email for price' ) ) )['hidden'] );
		}
		$this->assertFalse( MapPrice::state( null )['hidden'] );
		$this->assertFalse( MapPrice::state( false )['hidden'] );
	}

	public function test_each_mode_below_map(): void {
		$expect = array(
			'MAP is minimum price' => 'Show in cart', // bites like Show in cart.
			'Floor'                => 'Show in cart', // the mode's old name, until re-pushed.
			'Show in cart'         => 'Show in cart',
			'Email for price'      => 'Email for price',
			'Call for price'       => 'Call for price',
		);
		foreach ( $expect as $mode => $display ) {
			$state = MapPrice::state( self::p( 2, '449.99', self::mode( $mode ) ) );
			$this->assertTrue( $state['hidden'], $mode );
			$this->assertSame( $display, $state['mode'], $mode );
			$this->assertSame( 49999, $state['low'], 'a hidden product advertises its MAP' );
		}
		$this->assertFalse( MapPrice::state( self::p( 2, '449.99', self::mode( 'Ignore' ) ) )['hidden'] );
	}

	public function test_absent_or_unknown_mode_is_map_is_minimum_price(): void {
		$this->assertSame( 'Show in cart', MapPrice::state( self::p( 3, '400', self::MAP ) )['mode'] );
		$this->assertSame( 'Show in cart', MapPrice::state( self::p( 3, '400', self::mode( 'Hide it' ) ) )['mode'] );
		$this->assertSame( 'MAP is minimum price', MapPrice::normalize_mode( 'bogus' ) );
		$this->assertSame( 'MAP is minimum price', MapPrice::normalize_mode( ' floor ' ), 'the old name of the mode is an alias of the new one' );
		$this->assertSame( 'MAP is minimum price', MapPrice::normalize_mode( ' map is MINIMUM price ' ) );
		$this->assertSame( 'Ignore', MapPrice::normalize_mode( ' ignore ' ), 'case/space noise must not turn Ignore into a hide' );
	}

	public function test_cents_edge(): void {
		$this->assertFalse( MapPrice::state( self::p( 4, '499.99', self::MAP ) )['hidden'], 'at MAP is allowed' );
		$this->assertFalse( MapPrice::state( self::p( 4, '500', self::MAP ) )['hidden'] );
		$this->assertTrue( MapPrice::state( self::p( 4, '499.98', self::MAP ) )['hidden'], 'one cent under hides' );
		$this->assertFalse( MapPrice::state( self::p( 4, '19.99', array( '_osa_map_price' => '19.99' ) ) )['hidden'], 'float noise must not hide an equal price' );
		$this->assertFalse( MapPrice::state( self::p( 4, '', self::MAP ) )['hidden'], 'no price, nothing to hide' );
	}

	/** get_price() is the price the shopper pays now: the sale price while on sale. */
	public function test_sale_price_below_map_hides(): void {
		$this->assertTrue( MapPrice::hides( 49999, 'MAP is minimum price', 45000 ) );
		$this->assertTrue( MapPrice::state( self::p( 5, '450.00', self::MAP ) )['hidden'] );
	}

	public function test_variation_reads_own_meta_then_parent_key_by_key(): void {
		$GLOBALS['ffl_test_post_meta'][50] = array( '_osa_map_price' => '499.99', '_osa_map_mode' => 'Call for price' );

		$inherits = new MapFakeProduct( 51, '400', array(), 'variation', 50 );
		$this->assertSame( array( 'hidden' => true, 'mode' => 'Show in cart', 'low' => 49999, 'high' => 49999 ), MapPrice::state( $inherits ), 'inherits the MAP; Call shows as Show in cart on a variation (no call box in a variation form)' );
		$this->assertSame( 'Call for price', MapPrice::state( self::p( 55, '400', self::mode( 'Call for price' ) ) )['mode'], 'a simple product keeps Call' );

		$own_price = new MapFakeProduct( 52, '400', array( '_osa_map_price' => '399.00' ), 'variation', 50 );
		$this->assertFalse( MapPrice::state( $own_price )['hidden'], 'own MAP 399 < price 400' );

		$own_mode = new MapFakeProduct( 53, '400', array( '_osa_map_mode' => 'Ignore' ), 'variation', 50 );
		$this->assertFalse( MapPrice::state( $own_mode )['hidden'], 'own mode wins, parent MAP still inherited' );

		$explicit_zero = new MapFakeProduct( 54, '400', array( '_osa_map_price' => '0' ), 'variation', 50 );
		$this->assertFalse( MapPrice::state( $explicit_zero )['hidden'], 'an explicit 0 on the variation means no MAP' );
	}

	public function test_variable_parent_hidden_when_any_child_is_and_advertises_the_range(): void {
		$GLOBALS['ffl_test_post_meta'][60] = array( '_osa_map_price' => '499.99', '_osa_map_mode' => 'Email for price' );
		$GLOBALS['__ffl_test_products'][61] = new MapFakeProduct( 61, '450.00', array(), 'variation', 60 );                               // hidden → 499.99
		$GLOBALS['__ffl_test_products'][62] = new MapFakeProduct( 62, '600.00', array(), 'variation', 60 );                               // visible
		$GLOBALS['__ffl_test_products'][63] = new MapFakeProduct( 63, '100.00', array( '_osa_map_mode' => 'Ignore' ), 'variation', 60 ); // exempt
		$parent = new MapFakeProduct( 60, '100.00', $GLOBALS['ffl_test_post_meta'][60], 'variable', 0, array( 61, 62, 63 ) );

		$state = MapPrice::state( $parent );
		$this->assertTrue( $state['hidden'] );
		$this->assertSame( 'Show in cart', $state['mode'], 'a variable product cannot be Email/Call — it is shown as Show in cart' );
		$this->assertSame( 10000, $state['low'] );
		$this->assertSame( 60000, $state['high'] );
	}

	public function test_nothing_is_hidden_when_the_map_module_is_off(): void {
		$product = new MapFakeProduct( 80, '450.00', array( '_osa_map_price' => '499.99', '_osa_map_mode' => 'Email for price' ) );
		$this->assertTrue( MapPrice::state( $product )['hidden'] );

		$GLOBALS['__ffl_test_options']['ffl_core_modules'] = array( 'map' => 0 );
		$this->assertSame(
			array( 'hidden' => false, 'mode' => '', 'low' => 45000, 'high' => 45000 ),
			MapPrice::state( $product ),
			'off reads exactly like a product with no MAP'
		);
	}

	public function test_variable_without_any_map_skips_children(): void {
		$parent = new MapFakeProduct( 70, '10', array(), 'variable', 0, array( 71, 72 ) );
		// Children deliberately NOT registered: the fast path must not load them.
		$this->assertFalse( MapPrice::state( $parent )['hidden'] );

		$GLOBALS['ffl_test_post_meta'][72] = array( '_osa_map_price' => '50' );
		$GLOBALS['__ffl_test_products'][71] = new MapFakeProduct( 71, '10', array(), 'variation', 70 );
		$GLOBALS['__ffl_test_products'][72] = new MapFakeProduct( 72, '10', array( '_osa_map_price' => '50' ), 'variation', 70 );
		$this->assertTrue( MapPrice::state( $parent )['hidden'], 'a MAP on one variation only still counts' );
	}

	/** r1: a disabled variation neither hides the product nor sets its advertised range. */
	public function test_variable_ignores_invisible_variations(): void {
		$GLOBALS['ffl_test_post_meta'][75] = self::MAP;
		$GLOBALS['__ffl_test_products'][76] = new MapFakeProduct( 76, '550', array(), 'variation', 75 );
		$GLOBALS['__ffl_test_products'][77] = new MapFakeProduct( 77, '300', array(), 'variation', 75 ); // disabled, sub-MAP
		$parent            = new MapFakeProduct( 75, '300', self::MAP, 'variable', 0, array( 76, 77 ) );
		$parent->invisible = array( 77 );
		$this->assertFalse( MapPrice::state( $parent )['hidden'] );

		$parent->invisible = array();
		$this->assertTrue( MapPrice::state( $parent )['hidden'], 'enabled again, it hides' );
	}

	// ─── Always show in cart ──────────────────────────────────────────────────

	private const ALWAYS = array( '_osa_map_mode' => 'Always show in cart' );

	public function test_always_hides_a_priced_product_with_no_map_and_advertises_its_price(): void {
		foreach ( array( array(), array( '_osa_map_price' => '' ), array( '_osa_map_price' => '0' ), array( '_osa_map_price' => 'n/a' ) ) as $map ) {
			$state = MapPrice::state( self::p( 100, '449.99', $map + self::ALWAYS ) );
			$this->assertSame( array( 'hidden' => true, 'mode' => 'Show in cart', 'low' => 44999, 'high' => 44999 ), $state, var_export( $map, true ) );
		}
	}

	public function test_always_below_map_hides_and_advertises_the_map(): void {
		$state = MapPrice::state( self::p( 101, '449.99', self::MAP + self::ALWAYS ) );
		$this->assertSame( array( 'hidden' => true, 'mode' => 'Show in cart', 'low' => 49999, 'high' => 49999 ), $state );
	}

	public function test_always_above_or_at_map_hides_and_advertises_the_actual_price(): void {
		$above = MapPrice::state( self::p( 102, '600.00', self::MAP + self::ALWAYS ) );
		$this->assertSame( array( 'hidden' => true, 'mode' => 'Show in cart', 'low' => 60000, 'high' => 60000 ), $above );
		$at = MapPrice::state( self::p( 103, '499.99', self::MAP + self::ALWAYS ) );
		$this->assertTrue( $at['hidden'], 'at MAP is hidden too' );
		$this->assertSame( 49999, $at['low'] );
		// Mode text noise is normalised like every other mode.
		$this->assertTrue( MapPrice::state( self::p( 104, '10', array( '_osa_map_mode' => ' ALWAYS show IN cart ' ) ) )['hidden'] );
	}

	public function test_always_with_no_price_is_not_hidden(): void {
		foreach ( array( array(), self::MAP ) as $map ) {
			$state = MapPrice::state( self::p( 105, '', $map + self::ALWAYS ) );
			$this->assertFalse( $state['hidden'] );
			$this->assertNull( $state['low'] );
		}
	}

	public function test_always_variation_reads_own_mode_then_parent(): void {
		$GLOBALS['ffl_test_post_meta'][110] = self::ALWAYS;

		$inherits = new MapFakeProduct( 111, '400', array(), 'variation', 110 );
		$this->assertSame( array( 'hidden' => true, 'mode' => 'Show in cart', 'low' => 40000, 'high' => 40000 ), MapPrice::state( $inherits ), 'no MAP anywhere, the parent\'s mode hides it' );

		$GLOBALS['ffl_test_post_meta'][110] = self::ALWAYS + array( '_osa_map_price' => '499.99' );
		$inherits_map = new MapFakeProduct( 112, '400', array(), 'variation', 110 );
		$this->assertSame( 49999, MapPrice::state( $inherits_map )['low'], 'MAP inherited too: price under it advertises the MAP' );

		$own_mode = new MapFakeProduct( 113, '400', array( '_osa_map_mode' => 'Ignore' ), 'variation', 110 );
		$this->assertFalse( MapPrice::state( $own_mode )['hidden'], 'the variation\'s own mode wins over the parent\'s Always' );

		$own_always = new MapFakeProduct( 114, '400', self::ALWAYS, 'variation', 115 );
		$GLOBALS['ffl_test_post_meta'][115] = array( '_osa_map_mode' => 'Ignore' );
		$this->assertTrue( MapPrice::state( $own_always )['hidden'], 'own Always wins over the parent\'s Ignore' );
	}

	/** The inert fast path must not skip Always (it needs no MAP), anywhere in the family. */
	public function test_always_variable_is_not_skipped_by_the_fast_path(): void {
		// Parent carries the mode, no MAP anywhere.
		$GLOBALS['ffl_test_post_meta'][120] = self::ALWAYS;
		$GLOBALS['__ffl_test_products'][121] = new MapFakeProduct( 121, '300', array(), 'variation', 120 );
		$GLOBALS['__ffl_test_products'][122] = new MapFakeProduct( 122, '450', array(), 'variation', 120 );
		$parent = new MapFakeProduct( 120, '300', self::ALWAYS, 'variable', 0, array( 121, 122 ) );
		$state  = MapPrice::state( $parent );
		$this->assertSame( array( 'hidden' => true, 'mode' => 'Show in cart', 'low' => 30000, 'high' => 45000 ), $state, 'range of the real prices' );

		// Mode only on one variation; parent has nothing.
		$GLOBALS['ffl_test_post_meta'][130] = array();
		$GLOBALS['ffl_test_post_meta'][132] = self::ALWAYS;
		$GLOBALS['__ffl_test_products'][131] = new MapFakeProduct( 131, '300', array(), 'variation', 130 );
		$GLOBALS['__ffl_test_products'][132] = new MapFakeProduct( 132, '450', self::ALWAYS, 'variation', 130 );
		$only_one = new MapFakeProduct( 130, '300', array(), 'variable', 0, array( 131, 132 ) );
		$state    = MapPrice::state( $only_one );
		$this->assertTrue( $state['hidden'] );
		$this->assertSame( array( 30000, 45000 ), array( $state['low'], $state['high'] ), 'the other variation still advertises its own price' );

		// Other modes with no MAP anywhere stay visible.
		foreach ( array( 'Email for price', 'Show in cart', 'MAP is minimum price', 'Ignore' ) as $mode ) {
			$GLOBALS['ffl_test_post_meta'][140] = array( '_osa_map_mode' => $mode );
			$GLOBALS['__ffl_test_products'][141] = new MapFakeProduct( 141, '300', array(), 'variation', 140 );
			$inert = new MapFakeProduct( 140, '300', array( '_osa_map_mode' => $mode ), 'variable', 0, array( 141 ) );
			$this->assertFalse( MapPrice::state( $inert )['hidden'], $mode );
		}
	}

	public function test_always_hides_in_every_storefront_surface_and_staff_still_sees_the_price(): void {
		$product = self::p( 150, '600.00', self::MAP + self::ALWAYS );
		$shop    = self::shop();
		$this->assertSame( '<span class="osa-map-label">Add to cart to see price</span>', $shop->filter_price_html( '$600.00', $product ) );
		$this->assertSame( 'ATC', $shop->filter_loop_add_to_cart_link( 'ATC', $product ), 'add to cart stays, as Show in cart' );
		$this->assertSame( 'ATC', $shop->filter_add_to_cart_block( 'ATC', array(), (object) array( 'context' => array( 'postId' => 150 ) ) ) );

		$offer = array( '@type' => 'Offer', 'price' => '600.00', 'priceSpecification' => array( array( 'price' => '600.00' ) ) );
		$out   = $shop->filter_structured_data_offer( $offer, $product );
		$this->assertSame( '600.00', $out['price'], 'the offer keeps a price: the actual one at/above MAP' );
		$this->assertArrayNotHasKey( 'priceSpecification', $out );
		$below = $shop->filter_structured_data_offer( array( '@type' => 'Offer', 'price' => '449.99' ), self::p( 151, '449.99', self::MAP + self::ALWAYS ) );
		$this->assertSame( '499.99', $below['price'] );

		$res = new WP_REST_Response( self::store_item( 152, '12345' ) );
		self::p( 152, '123.45', self::ALWAYS );
		$shop->filter_store_api_response( $res, null, new MapFakeRoute( '/wc/store/v1/products/152' ) );
		$this->assertSame( '<span class="osa-map-label">Add to cart to see price</span>', $res->get_data()['price_html'] );
		$this->assertSame( '12345', $res->get_data()['prices']->price );

		$cart = array(
			'items'       => array( array( 'key' => 'abc', 'id' => 150, 'prices' => (object) array( 'price' => '60000', 'currency_minor_unit' => 2 ) ) ),
			'cross_sells' => array(),
		);
		$out = $shop->filter_store_api_response( new WP_REST_Response( $cart ), null, new MapFakeRoute( '/wc/store/v1/cart' ) )->get_data();
		$this->assertSame( '60000', $out['items'][0]['prices']->price, 'the cart shows the real price' );

		$staff = self::staff();
		$this->assertSame( '$600.00', $staff->filter_price_html( '$600.00', $product ) );
		$this->assertSame( $offer, $staff->filter_structured_data_offer( $offer, $product ) );
	}

	public function test_always_variation_json_and_grouped_checkbox_do_not_print_the_price(): void {
		$GLOBALS['ffl_test_post_meta'][160] = self::ALWAYS;
		$variation = new MapFakeProduct( 161, '450.00', array(), 'variation', 160 );
		$data      = array( 'price_html' => '<span class="price">$450.00</span>', 'display_price' => 450.0, 'display_regular_price' => 450.0, 'variation_id' => 161 );
		$out       = self::shop()->filter_available_variation( $data, null, $variation );
		$this->assertSame( '<span class="price"><span class="osa-map-label">Add to cart to see price</span></span>', $out['price_html'] );
		$this->assertStringNotContainsString( '$450', json_encode( $out ), 'no price text left in the variation JSON' );

		$child = self::p( 162, '450.00', self::ALWAYS );
		$html  = '<label class="screen-reader-text">Buy one of Gun 162 for $450.00</label><input type="checkbox" class="wc-grouped-product-add-to-cart-checkbox" aria-label="Buy one of Gun 162 for $450.00" />';
		$this->assertStringNotContainsString( '450', self::shop()->filter_grouped_checkbox( $html, $child ) );
	}

	public function test_always_cart_description_is_shown_like_show_in_cart(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_map_cart_desc'] = 'Price shows in cart';
		self::p( 170, '449.99', self::ALWAYS );
		$html = self::shop()->filter_add_to_cart_block( 'ATC', array(), (object) array( 'context' => array( 'postId' => 170 ) ) );
		$this->assertSame( '<p class="osa-map-box__lede">Price shows in cart</p>ATC', $html );
	}

	/** Every other mode with no MAP stays visible, empty or unknown mode included. */
	public function test_other_modes_with_no_map_stay_visible(): void {
		foreach ( array( 'MAP is minimum price', 'Floor', 'Show in cart', 'Email for price', 'Call for price', 'Ignore', '', 'Hide it', 'Always' ) as $mode ) {
			$meta  = '' === $mode ? array() : array( '_osa_map_mode' => $mode );
			$state = MapPrice::state( self::p( 180, '449.99', $meta ) );
			$this->assertSame( array( 'hidden' => false, 'mode' => '', 'low' => 44999, 'high' => 44999 ), $state, "'$mode'" );
		}
		$this->assertContains( 'Always show in cart', MapPrice::MODES );
		$this->assertSame( 'Always show in cart', MapPrice::normalize_mode( ' Always Show In Cart ' ) );
		$this->assertSame( 'MAP is minimum price', MapPrice::normalize_mode( '' ), 'unchanged: empty is still the default' );
		$this->assertTrue( MapPrice::hides( 0, 'Always show in cart', 100 ) );
		$this->assertFalse( MapPrice::hides( 0, 'Always show in cart', null ) );
	}

	// ─── Staff bypass (owner addendum) ───────────────────────────────────────

	public function test_staff_context(): void {
		$admin = 'https://example.test/wp-admin/';
		$this->assertTrue( MapPrice::is_staff_context( true, false, '', $admin, '' ), 'wp-admin screen' );
		$this->assertTrue( MapPrice::is_staff_context( true, true, $admin . 'edit.php?post_type=product', $admin, '' ), 'quick edit from the products list' );
		$this->assertFalse( MapPrice::is_staff_context( true, true, 'https://example.test/shop/', $admin, '' ), 'storefront admin-ajax' );
		$this->assertFalse( MapPrice::is_staff_context( true, true, '', $admin, '' ), 'admin-ajax without a referer' );
		$this->assertFalse( MapPrice::is_staff_context( false, false, '', $admin, '' ), 'front end' );
		$this->assertTrue( MapPrice::is_staff_context( false, false, '', $admin, '/wc/v3/products/12' ), 'wc/v3 (POS sync)' );
		$this->assertTrue( MapPrice::is_staff_context( false, false, '', $admin, '/wc-analytics/reports/products' ) );
		$this->assertFalse( MapPrice::is_staff_context( false, false, '', $admin, '/wc/store/v1/products/12' ), 'Store API is storefront' );
	}

	public function test_admin_context_sees_real_price_everywhere(): void {
		$product = self::p( 8, '449.99', self::mode( 'Email for price' ) );
		$staff   = self::staff();
		$this->assertSame( '$449.99', $staff->filter_price_html( '$449.99', $product ) );
		$this->assertSame( '<a>ATC</a>', $staff->filter_loop_add_to_cart_link( '<a>ATC</a>', $product ) );
		$this->assertSame( '<form>ATC</form>', $staff->filter_add_to_cart_block( '<form>ATC</form>', null, (object) array( 'context' => array( 'postId' => 8 ) ) ) );
		$offer = array( '@type' => 'Offer', 'price' => '449.99' );
		$this->assertSame( $offer, $staff->filter_structured_data_offer( $offer, $product ) );
		$data = array( 'price_html' => 'x', 'display_price' => 449.99 );
		$this->assertSame( $data, $staff->filter_available_variation( $data, null, $product ) );
	}

	// ─── Filters ───────────────────────────────────────────────────────────────

	public function test_price_html_label_per_mode_and_custom_copy(): void {
		$shop = self::shop();
		$this->assertSame( '<span class="osa-map-label">Add to cart to see price</span>', $shop->filter_price_html( '$449.99', self::p( 9, '449.99', self::MAP ) ) );
		$this->assertSame( '<span class="osa-map-label">Email for price</span>', $shop->filter_price_html( '$449.99', self::p( 9, '449.99', self::mode( 'Email for price' ) ) ) );

		$GLOBALS['__ffl_test_options']['ffl_core_map_call_cta'] = 'Call <b>us</b>';
		$this->assertSame( '<span class="osa-map-label">Call &lt;b&gt;us&lt;/b&gt;</span>', $shop->filter_price_html( '$1', self::p( 9, '449.99', self::mode( 'Call for price' ) ) ), 'copy is escaped' );

		$this->assertSame( '$600.00', $shop->filter_price_html( '$600.00', self::p( 9, '600', self::MAP ) ), 'at/above MAP untouched' );
		$this->assertSame( '$1.00', $shop->filter_price_html( '$1.00', self::p( 9, '1', array() ) ), 'no meta untouched' );
	}

	public function test_available_variation_masks_price_html_and_numbers(): void {
		$GLOBALS['ffl_test_post_meta'][90] = self::MAP;
		$variation = new MapFakeProduct( 91, '450.00', array(), 'variation', 90 );
		$data      = array( 'price_html' => '<span class="price">$450.00</span>', 'display_price' => 450.0, 'display_regular_price' => 520.0, 'variation_id' => 91 );

		$out = self::shop()->filter_available_variation( $data, null, $variation );
		$this->assertSame( '<span class="price"><span class="osa-map-label">Add to cart to see price</span></span>', $out['price_html'] );
		$this->assertSame( 499.99, $out['display_price'] );
		$this->assertSame( 499.99, $out['display_regular_price'] );
		$this->assertStringNotContainsString( '450', json_encode( $out ), 'no trace of the real price in the variation JSON' );

		$same_price = self::shop()->filter_available_variation( array( 'price_html' => '' ) + $data, null, $variation );
		$this->assertSame( '', $same_price['price_html'], 'empty price_html (all variations same price) stays empty' );

		$visible = new MapFakeProduct( 92, '600.00', array(), 'variation', 90 );
		$this->assertSame( $data, self::shop()->filter_available_variation( $data, null, $visible ) );
	}

	public function test_loop_button_links_to_product_for_email_and_call_only(): void {
		$shop = self::shop();
		$this->assertSame(
			'<a href="https://example.test/product/p10/" class="button wp-element-button osa-map-cta">Email for price</a>',
			$shop->filter_loop_add_to_cart_link( '<a class="add_to_cart_button">Add</a>', self::p( 10, '1', self::mode( 'Email for price' ) ) )
		);
		$this->assertStringContainsString( 'Call for price', $shop->filter_loop_add_to_cart_link( 'ATC', self::p( 10, '1', self::mode( 'Call for price' ) ) ) );
		$this->assertSame( 'ATC', $shop->filter_loop_add_to_cart_link( 'ATC', self::p( 10, '1', self::mode( 'Show in cart' ) ) ), 'Show in cart keeps add to cart' );
		$this->assertSame( 'ATC', $shop->filter_loop_add_to_cart_link( 'ATC', self::p( 10, '1', self::MAP ) ), 'MAP is minimum price keeps add to cart' );
	}

	public function test_block_theme_add_to_cart_becomes_the_inquiry_form_without_a_nonce(): void {
		self::p( 11, '449.99', self::mode( 'Email for price' ) );
		$html = self::shop()->filter_add_to_cart_block( '<form class="cart">ATC</form>', array(), (object) array( 'context' => array( 'postId' => 11 ) ) );

		$this->assertStringNotContainsString( 'class="cart"', $html, 'add to cart is gone' );
		$this->assertStringContainsString( 'data-endpoint="https://example.test/wp-json/ffl-core/v1/map-inquiry"', $html );
		$this->assertStringContainsString( 'name="product_id" value="11"', $html );
		$this->assertStringContainsString( 'name="osa_qx7"', $html, 'honeypot present' );
		$this->assertDoesNotMatchRegularExpression( '/nonce/i', $html, 'nothing session-bound baked into cacheable HTML' );
		$this->assertStringContainsString( '<form class="osa-map-inquiry" method="post"', $html, 'r1: a script-less submit must not GET the email into the URL' );
		$this->assertContains( 'ffl-core-map-inquiry', $GLOBALS['__ffl_test_enqueued'] );

		$GLOBALS['osa_bc'] = array( 'queried_id' => 11 );
		$this->assertStringContainsString( 'osa-map-inquiry', self::shop()->filter_add_to_cart_block( 'ATC', array(), null ), 'falls back to the queried product' );
	}

	public function test_block_call_box_uses_e164_tel_link(): void {
		self::p( 12, '449.99', self::mode( 'Call for price' ) );
		$GLOBALS['__ffl_test_options']['ffl_core_map_phone'] = '(972) 555-0142';
		$html = self::shop()->filter_add_to_cart_block( 'ATC', array(), (object) array( 'context' => array( 'postId' => 12 ) ) );
		$this->assertStringContainsString( 'href="tel:+19725550142"', $html );
		$this->assertStringContainsString( 'Call for price · (972) 555-0142', $html );
		$this->assertNotContains( 'ffl-core-map-inquiry', $GLOBALS['__ffl_test_enqueued'], 'no script for the call box' );

		$GLOBALS['__ffl_test_options']['ffl_core_map_phone'] = '(972) 555-0142 ext. 3';
		$html = self::shop()->filter_add_to_cart_block( 'ATC', array(), (object) array( 'context' => array( 'postId' => 12 ) ) );
		$this->assertStringNotContainsString( 'tel:', $html, 'no E.164 form for an extension' );
		$this->assertStringContainsString( 'Call for price · (972) 555-0142 ext. 3', $html, 'r1: the number is still printed' );
	}

	public function test_block_untouched_for_show_in_cart_out_of_stock_and_visible(): void {
		$shop = self::shop();
		$ctx  = static fn( int $id ) => (object) array( 'context' => array( 'postId' => $id ) );
		self::p( 13, '449.99', self::mode( 'Show in cart' ) );
		self::p( 14, '449.99', self::mode( 'Email for price' ), false );
		self::p( 15, '600.00', self::mode( 'Email for price' ) );
		$this->assertSame( 'ATC', $shop->filter_add_to_cart_block( 'ATC', array(), $ctx( 13 ) ) );
		$this->assertSame( 'OOS', $shop->filter_add_to_cart_block( 'OOS', array(), $ctx( 14 ) ), 'out of stock keeps WooCommerce\'s own output' );
		$this->assertSame( 'ATC', $shop->filter_add_to_cart_block( 'ATC', array(), $ctx( 15 ) ) );
		self::p( 18, '449.99', self::mode( 'Email for price' ) )->purchasable = false;
		$this->assertSame( '', $shop->filter_add_to_cart_block( '', array(), $ctx( 18 ) ), 'r1: not purchasable keeps WooCommerce\'s own (empty) output' );
	}

	// ─── Structured data (bug 4) ─────────────────────────────────────────────

	public function test_offer_advertises_map_instead_of_losing_its_price(): void {
		$offer = array(
			'@type'              => 'Offer',
			'price'              => '449.99',
			'priceSpecification' => array( array( '@type' => 'UnitPriceSpecification', 'price' => '449.99' ), array( 'price' => '520.00', 'priceType' => 'https://schema.org/ListPrice' ) ),
			'priceCurrency'      => 'USD',
			'availability'       => 'https://schema.org/InStock',
		);
		$out = self::shop()->filter_structured_data_offer( $offer, self::p( 16, '449.99', self::MAP ) );
		$this->assertSame( '499.99', $out['price'] );
		$this->assertSame( 'USD', $out['priceCurrency'] );
		$this->assertArrayNotHasKey( 'priceSpecification', $out );
		$this->assertStringNotContainsString( '449.99', json_encode( $out ) );

		$this->assertSame( $offer, self::shop()->filter_structured_data_offer( $offer, self::p( 17, '600', self::MAP ) ), 'visible untouched' );
	}

	public function test_variable_offers_never_carry_a_sub_map_price(): void {
		$GLOBALS['ffl_test_post_meta'][80] = self::MAP;
		$GLOBALS['__ffl_test_products'][81] = new MapFakeProduct( 81, '450', array(), 'variation', 80 );
		$GLOBALS['__ffl_test_products'][82] = new MapFakeProduct( 82, '650', array(), 'variation', 80 );
		$parent = new MapFakeProduct( 80, '450', self::MAP, 'variable', 0, array( 81, 82 ) );

		$aggregate = self::shop()->filter_structured_data_offer( array( '@type' => 'AggregateOffer', 'lowPrice' => '450.00', 'highPrice' => '650.00', 'offerCount' => 2 ), $parent );
		$this->assertSame( array( '499.99', '650.00' ), array( $aggregate['lowPrice'], $aggregate['highPrice'] ) );

		// r2 #7: the one variation is resolved from the offer url's attribute_*
		// args by the data store, not by building every child's permalink.
		$GLOBALS['__ffl_test_variation_match'] = array( '{"attribute_finish":"blued steel"}' => 81 );
		$selected = self::shop()->filter_structured_data_offer( array( '@type' => 'Offer', 'price' => '450.00', 'url' => 'https://example.test/product/p80/?attribute_finish=blued+steel&utm_source=feed' ), $parent );
		$this->assertSame( '499.99', $selected['price'], 'the variation landing page gets that variation\'s MAP' );
		$this->assertSame( array( array( 'attribute_finish' => 'blued steel' ) ), $GLOBALS['__ffl_test_variation_lookups'], 'one lookup, decoded attribute args only' );

		// All variations the same real price, different advertised prices: one
		// Offer price cannot say that honestly — it becomes an AggregateOffer.
		$GLOBALS['__ffl_test_products'][82] = new MapFakeProduct( 82, '450', array( '_osa_map_mode' => 'Ignore' ), 'variation', 80 );
		$same = self::shop()->filter_structured_data_offer( array( '@type' => 'Offer', 'price' => '450.00', 'url' => 'https://example.test/product/p80/' ), $parent );
		$this->assertSame( 'AggregateOffer', $same['@type'] );
		$this->assertSame( array( '450.00', '499.99' ), array( $same['lowPrice'], $same['highPrice'] ) );
		$this->assertArrayNotHasKey( 'price', $same );
	}

	// ─── Store API ─────────────────────────────────────────────────────────────

	private static function store_item( int $id, string $minor_price ): array {
		return array(
			'id'         => $id,
			'price_html' => '<span class="osa-map-label">Add to cart to see price</span>',
			'prices'     => (object) array(
				'price'               => $minor_price,
				'regular_price'       => '52000',
				'sale_price'          => $minor_price,
				'price_range'         => null,
				'currency_code'       => 'USD',
				'currency_minor_unit' => 2,
			),
		);
	}

	public function test_store_api_product_endpoint_advertises_map(): void {
		self::p( 20, '449.99', self::MAP );
		$res = new WP_REST_Response( self::store_item( 20, '44999' ) );
		self::shop()->filter_store_api_response( $res, null, new MapFakeRoute( '/wc/store/v1/products/20' ) );

		$prices = $res->get_data()['prices'];
		$this->assertIsObject( $prices, 'shape preserved' );
		$this->assertSame( array( '49999', '49999', '49999' ), array( $prices->price, $prices->regular_price, $prices->sale_price ) );
		$this->assertNull( $prices->price_range );
		$this->assertStringNotContainsString( '44999', json_encode( $res->get_data() ) );
	}

	public function test_store_api_list_masks_only_hidden_items(): void {
		self::p( 21, '449.99', self::MAP );
		self::p( 22, '100.00', array() );
		$res = new WP_REST_Response( array( self::store_item( 21, '44999' ), self::store_item( 22, '10000' ) ) );
		self::shop()->filter_store_api_response( $res, null, new MapFakeRoute( '/wc/store/v1/products' ) );
		$this->assertSame( '49999', $res->get_data()[0]['prices']->price );
		$this->assertSame( '10000', $res->get_data()[1]['prices']->price );
	}

	/** r1: WooCommerce hydration keeps the query string in the route (ProductsStore::load_variations). */
	public function test_store_api_route_with_query_string_is_masked(): void {
		$GLOBALS['ffl_test_post_meta'][33] = self::MAP;
		$GLOBALS['__ffl_test_products'][34] = new MapFakeProduct( 34, '450', array(), 'variation', 33 );
		self::p( 35, '449.99', self::MAP );
		$res = new WP_REST_Response( array( self::store_item( 34, '45000' ) ) );
		self::shop()->filter_store_api_response( $res, null, new MapFakeRoute( '/wc/store/v1/products?parent[]=33&type=variation' ) );
		$this->assertSame( '49999', $res->get_data()[0]['prices']->price );

		$res = new WP_REST_Response( array( self::store_item( 35, '44999' ) ) );
		self::shop()->filter_store_api_response( $res, null, new MapFakeRoute( '/wc/store/v1/products?include[]=35' ) );
		$this->assertSame( '49999', $res->get_data()[0]['prices']->price, 'grouped children (load_purchasable_child_products)' );

		$res = new WP_REST_Response( array( self::store_item( 35, '44999' ) ) );
		self::shop()->filter_store_api_response( $res, null, new MapFakeRoute( '/wc/store/v1/productsfoo' ) );
		$this->assertSame( '44999', $res->get_data()[0]['prices']->price, 'a different route that only starts with "products" is left alone' );
	}

	public function test_store_api_route_in_capitals_is_masked(): void {
		self::p( 36, '449.99', self::MAP );
		foreach ( array( '/wc/store/v1/Products/36', '/WC/STORE/V1/PRODUCTS/36' ) as $route ) {
			$res = new WP_REST_Response( self::store_item( 36, '44999' ) );
			self::shop()->filter_store_api_response( $res, null, new MapFakeRoute( $route ) );
			$this->assertSame( '49999', $res->get_data()['prices']->price, $route );
		}
		$cart = array( 'cross_sells' => array( self::store_item( 36, '44999' ) ) );
		$out  = self::shop()->filter_store_api_response( new WP_REST_Response( $cart ), null, new MapFakeRoute( '/wc/store/v1/CART' ) )->get_data();
		$this->assertSame( '49999', $out['cross_sells'][0]['prices']->price );
	}

	public function test_store_api_variable_price_range(): void {
		$GLOBALS['ffl_test_post_meta'][30] = self::MAP;
		$GLOBALS['__ffl_test_products'][31] = new MapFakeProduct( 31, '450', array(), 'variation', 30 );
		$GLOBALS['__ffl_test_products'][32] = new MapFakeProduct( 32, '650', array(), 'variation', 30 );
		$GLOBALS['__ffl_test_products'][30] = new MapFakeProduct( 30, '450', self::MAP, 'variable', 0, array( 31, 32 ) );
		$item = self::store_item( 30, '45000' );
		$item['prices']->price_range = array( 'min_amount' => '45000', 'max_amount' => '65000' );

		$out = MapPrice::mask_store_product( $item );
		$this->assertSame( array( 'min_amount' => '49999', 'max_amount' => '65000' ), $out['prices']->price_range );
		$this->assertSame( '49999', $out['prices']->price );
	}

	public function test_store_api_cart_keeps_real_prices_but_masks_cross_sells(): void {
		self::p( 40, '449.99', self::MAP );
		$cart = array(
			'items'       => array( array( 'key' => 'abc', 'id' => 40, 'prices' => (object) array( 'price' => '44999', 'currency_minor_unit' => 2 ) ) ),
			'cross_sells' => array( self::store_item( 40, '44999' ) ),
		);
		$out = self::shop()->filter_store_api_response( new WP_REST_Response( $cart ), null, new MapFakeRoute( '/wc/store/v1/cart' ) )->get_data();
		$this->assertSame( '44999', $out['items'][0]['prices']->price, 'the cart shows the real price' );
		$this->assertSame( '49999', $out['cross_sells'][0]['prices']->price );
	}

	public function test_store_api_leaves_other_routes_and_errors_alone(): void {
		self::p( 41, '449.99', self::MAP );
		$res = new WP_REST_Response( self::store_item( 41, '44999' ) );
		self::shop()->filter_store_api_response( $res, null, new MapFakeRoute( '/wc/v3/products/41' ) );
		$this->assertSame( '44999', $res->get_data()['prices']->price, 'wc/v3 is staff tooling' );

		$error = new WP_Error( 'x', 'y' );
		$this->assertSame( $error, self::shop()->filter_store_api_response( $error, null, new MapFakeRoute( '/wc/store/v1/products/41' ) ) );
	}

	// ─── Inquiry endpoint (bugs 2 + 3) ─────────────────────────────────────────

	private static function inquiry( array $over = array() ): WP_REST_Request {
		return new WP_REST_Request( $over + array( 'product_id' => 50, 'first_name' => 'Ann', 'last_name' => 'Lee', 'email' => 'ann@example.com', 'osa_qx7' => '' ) );
	}

	public function test_inquiry_success_mails_both_logs_and_counts(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		$GLOBALS['__ffl_test_options']['ffl_core_map_recipient'] = 'sales@example.test';

		$out = self::shop()->handle_inquiry( self::inquiry() );
		$this->assertTrue( $out['success'] );
		$this->assertCount( 2, $GLOBALS['__ffl_test_mail'] );
		[ $customer, $staff ] = $GLOBALS['__ffl_test_mail'];
		$this->assertSame( 'ann@example.com', $customer['to'] );
		$this->assertSame( 'Your price for Gun 50', $customer['subject'] );
		$this->assertStringStartsWith( '<h1>Your price is in your cart</h1>', $customer['message'], 'the heading (the store frame wraps it in WordPress)' );
		$this->assertStringContainsString( 'href="https://example.test/cart/?add-to-cart=50&quantity=1"', $customer['message'], 'the link is the button' );
		$this->assertStringContainsString( '>See my price in cart →</a>', $customer['message'] );
		$this->assertStringContainsString( '<img src="https://example.test/img/950.jpg" width="120" alt="Gun 50"', $customer['message'], 'the product photo' );
		$this->assertStringContainsString( 'Or call us at (254) 555-0100.', $customer['message'], 'the store phone, written for people' );
		$this->assertStringNotContainsString( '449', $customer['message'] . $staff['message'], 'the email carries the link, not a price' );
		$this->assertStringContainsString( '<p style="margin:0 0 16px;">Hi Ann,</p>', $customer['message'], 'owner ruling 2026-09-23: greet by first name' );
		$this->assertStringContainsString( 'Ann Lee <ann@example.com>', $staff['message'], 'staff still get the name' );
		$this->assertSame( array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: sales@example.test' ), $customer['headers'] );
		$this->assertSame( 'sales@example.test', $staff['to'] );
		$this->assertSame( array( 'Reply-To: ann@example.com' ), $staff['headers'] );
		$this->assertSame( 'info', $GLOBALS['__ffl_test_logs'][0]['level'] );
		$this->assertSame( 'osa-map', $GLOBALS['__ffl_test_logs'][0]['source'] );
		$this->assertStringContainsString( 'customer_mail=sent', $GLOBALS['__ffl_test_logs'][0]['message'] );
		$this->assertSame( 1, \FflCore\RateLimit::count( 'map', '203.0.113.9', HOUR_IN_SECONDS ) );
		[ $table, $row ] = $GLOBALS['wpdb']->inserted[0];
		$this->assertSame( 'wp_ffl_core_map_inquiries', $table );
		$this->assertSame( array( 50, 'Gun 50', 'Ann', 'Lee', 'ann@example.com', 1 ), array( $row['product_id'], $row['product_name'], $row['first_name'], $row['last_name'], $row['email'], $row['mail_sent'] ) );
	}

	/** Settings tab: the template, its placeholders, the button text and the From header. */
	public function test_inquiry_email_follows_the_settings(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		$GLOBALS['__ffl_test_options'] += array(
			'ffl_core_map_email_heading'   => 'Hello {first_name}',
			'ffl_core_map_email_subject'   => 'Quote: {product_name} for {first_name}',
			'ffl_core_map_email_body'      => "Dear {first_name} {last_name} <b>,\n{quick_link}",
			'ffl_core_map_quick_link_text' => 'Buy now',
			'ffl_core_map_from_address'    => 'quotes@example.test',
			'ffl_core_map_from_name'       => 'OSA "Quotes"',
			'ffl_core_map_email_success'   => 'Sent!',
		);
		$out = self::shop()->handle_inquiry( self::inquiry( array( 'first_name' => 'Ann' ) ) );
		$this->assertSame( 'Sent!', $out['message'] );
		$customer = $GLOBALS['__ffl_test_mail'][0];
		$this->assertSame( 'Quote: Gun 50 for Ann', $customer['subject'] );
		$this->assertStringStartsWith( '<h1>Hello Ann</h1><p style="margin:0 0 16px;">Dear Ann Lee &lt;b&gt;,<br />', $customer['message'], 'the template is text, escaped' );
		$this->assertStringContainsString( '>Buy now</a>', $customer['message'] );
		$this->assertContains( 'From: "OSA Quotes" <quotes@example.test>', $customer['headers'] );
	}

	public function test_skip_admin_notification_unless_the_shopper_mail_failed(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		$GLOBALS['__ffl_test_options']['ffl_core_map_skip_admin'] = '1';
		self::shop()->handle_inquiry( self::inquiry() );
		$this->assertCount( 1, $GLOBALS['__ffl_test_mail'], 'only the shopper' );
		$this->assertStringContainsString( 'staff_mail=skipped', $GLOBALS['__ffl_test_logs'][0]['message'] );

		$GLOBALS['__ffl_test_mail']        = array();
		$GLOBALS['__ffl_test_mail_result'] = false;
		self::shop()->handle_inquiry( self::inquiry() );
		$this->assertCount( 2, $GLOBALS['__ffl_test_mail'], 'a failed shopper email still reaches staff' );
		$this->assertSame( 0, $GLOBALS['wpdb']->inserted[1][1]['mail_sent'], 'logged as not sent' );
	}

	// ─── POS CRM hand-off ───────────────────────────────────────────────────────

	private const POS_URL = 'https://pos.test/api/method/ffl_woo_sync.woocommerce.client_api.web_inquiry';

	private static function pos_connected( string $answer ): void {
		$GLOBALS['__ffl_test_options'][ ConsoleProxy::OPTION_SETTINGS ] = array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's' );
		HttpRecorder::stub( self::POS_URL, 200, $answer );
	}

	public function test_inquiry_filed_in_the_crm_sends_no_staff_notice(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) )->sku = 'ITEM-50';
		self::pos_connected( '{"message":{"filed":true,"doctype":"CRM Lead","name":"L-1","created":true}}' );

		$out = self::shop()->handle_inquiry( self::inquiry() );

		$this->assertTrue( $out['success'] );
		$this->assertCount( 1, $GLOBALS['__ffl_test_mail'], 'only the shopper: a staff mail would come back from the mailbox as a duplicate' );
		$this->assertSame( 'ann@example.com', $GLOBALS['__ffl_test_mail'][0]['to'] );
		$this->assertCount( 1, HttpRecorder::$calls );
		$this->assertSame(
			array(
				'kind'      => 'map_price',
				'full_name' => 'Ann Lee',
				'email'     => 'ann@example.com',
				'sku'       => 'ITEM-50',
				'url'       => 'https://example.test/product/p50/',
				'message'   => '',
			),
			array_diff_key( json_decode( HttpRecorder::$calls[0]['args']['body'], true ), array( 'event_id' => 1 ) )
		);
		$this->assertStringContainsString( 'staff_mail=skipped crm=filed', $GLOBALS['__ffl_test_logs'][0]['message'] );
		$this->assertSame( 1, $GLOBALS['wpdb']->inserted[0][1]['mail_sent'], 'the log and the rate limit are untouched' );
		$this->assertSame( 1, \FflCore\RateLimit::count( 'map', '203.0.113.9', HOUR_IN_SECONDS ) );
	}

	public function test_inquiry_the_pos_did_not_file_behaves_as_before(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		self::pos_connected( '{"message":{"filed":false,"reason":"x"}}' );
		$this->assertTrue( self::shop()->handle_inquiry( self::inquiry() )['success'] );
		$this->assertCount( 2, $GLOBALS['__ffl_test_mail'], 'shopper + staff' );
		$this->assertStringContainsString( 'Ann Lee <ann@example.com>', $GLOBALS['__ffl_test_mail'][1]['message'] );
		// Unreachable POS and no POS at all: same.
		HttpRecorder::$responses[ self::POS_URL ] = new WP_Error( 'http_request_failed', 'timed out' );
		$GLOBALS['__ffl_test_mail'] = array();
		$this->assertTrue( self::shop()->handle_inquiry( self::inquiry() )['success'] );
		$this->assertCount( 2, $GLOBALS['__ffl_test_mail'] );
		$GLOBALS['__ffl_test_options'][ ConsoleProxy::OPTION_SETTINGS ] = array();
		$GLOBALS['__ffl_test_mail'] = array();
		$this->assertTrue( self::shop()->handle_inquiry( self::inquiry() )['success'] );
		$this->assertCount( 2, $GLOBALS['__ffl_test_mail'] );
		$this->assertStringContainsString( 'staff_mail=sent crm=no', $GLOBALS['__ffl_test_logs'][0]['message'] );
	}

	public function test_skip_admin_still_skips_the_staff_notice_when_the_pos_did_not_file(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		$GLOBALS['__ffl_test_options']['ffl_core_map_skip_admin'] = '1';
		self::pos_connected( '{"message":{"filed":false}}' );
		self::shop()->handle_inquiry( self::inquiry() );
		$this->assertCount( 1, $GLOBALS['__ffl_test_mail'], 'routine notice skipped' );

		$GLOBALS['__ffl_test_mail']        = array();
		$GLOBALS['__ffl_test_mail_result'] = false;
		self::shop()->handle_inquiry( self::inquiry() );
		$this->assertCount( 2, $GLOBALS['__ffl_test_mail'], 'shopper mail failed and the CRM has nothing: staff are told' );
	}

	public function test_a_filed_lead_whose_shopper_mail_failed_says_so_in_the_crm_not_by_email(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		self::pos_connected( '{"message":{"filed":true}}' );
		$GLOBALS['__ffl_test_mail_result'] = false;

		$out = self::shop()->handle_inquiry( self::inquiry() );

		$this->assertInstanceOf( WP_Error::class, $out, 'the visitor still hears that their email did not go' );
		$this->assertCount( 1, $GLOBALS['__ffl_test_mail'], 'no staff mail: the CRM holds the lead' );
		$body = json_decode( HttpRecorder::$calls[0]['args']['body'], true );
		$this->assertStringContainsString( 'Follow up by hand', $body['message'] );
		$this->assertSame( 0, $GLOBALS['wpdb']->inserted[0][1]['mail_sent'] );
	}

	public function test_a_rejected_inquiry_never_reaches_the_pos(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		self::pos_connected( '{"message":{"filed":true}}' );
		self::shop()->handle_inquiry( self::inquiry( array( 'email' => 'nope' ) ) );
		self::shop()->handle_inquiry( self::inquiry( array( 'osa_qx7' => 'bot' ) ) );
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	/** Owner ruling 2026-09-23: no per-address cap — only the per-IP limit. */
	public function test_inquiry_has_no_per_address_cap(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		for ( $i = 1; $i <= 7; $i++ ) {
			$_SERVER['REMOTE_ADDR'] = '198.51.100.' . $i;
			$this->assertTrue( self::shop()->handle_inquiry( self::inquiry() )['success'] );
		}
	}

	public function test_inquiry_mail_failure_is_reported_as_failure(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		$GLOBALS['__ffl_test_mail_result'] = false;

		$out = self::shop()->handle_inquiry( self::inquiry() );
		$this->assertInstanceOf( WP_Error::class, $out );
		$this->assertSame( 500, $out->get_error_data()['status'] );
		$this->assertSame( 'error', $GLOBALS['__ffl_test_logs'][0]['level'] );
		$this->assertStringContainsString( 'customer_mail=FAILED', $GLOBALS['__ffl_test_logs'][0]['message'] );
		$this->assertStringContainsString( 'NO — follow up by hand', $GLOBALS['__ffl_test_mail'][1]['message'], 'staff still hear about it' );
	}

	public function test_inquiry_honeypot_pretends_success_and_sends_nothing(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		$out = self::shop()->handle_inquiry( self::inquiry( array( 'osa_qx7' => 'http://spam.example' ) ) );
		$this->assertTrue( $out['success'] );
		$this->assertSame( array(), $GLOBALS['__ffl_test_mail'] );
		$this->assertSame( 'notice', $GLOBALS['__ffl_test_logs'][0]['level'] );
	}

	public function test_inquiry_rate_limit(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		for ( $i = 0; $i < MapPrice::RL_MAX; $i++ ) {
			\FflCore\RateLimit::hit( 'map', '203.0.113.9', HOUR_IN_SECONDS );
		}
		$out = self::shop()->handle_inquiry( self::inquiry() );
		$this->assertSame( 429, $out->get_error_data()['status'] );
		$this->assertSame( array(), $GLOBALS['__ffl_test_mail'] );
	}

	public function test_inquiry_validation(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		self::p( 51, '449.99', self::mode( 'Call for price' ) );
		self::p( 52, '449.99', self::mode( 'Email for price' ), false );
		self::p( 53, '600.00', self::mode( 'Email for price' ) );
		$cases = array(
			422 => array( 'email' => 'not-an-email' ),
			400 => array( 'product_id' => 51 ),
		);
		foreach ( $cases as $status => $over ) {
			$this->assertSame( $status, self::shop()->handle_inquiry( self::inquiry( $over ) )->get_error_data()['status'] );
		}
		$this->assertSame( 422, self::shop()->handle_inquiry( self::inquiry( array( 'first_name' => '<script>x</script>' ) ) )->get_error_data()['status'], 'a name that sanitises to nothing' );
		$this->assertSame( 422, self::shop()->handle_inquiry( self::inquiry( array( 'email' => array( 'ann@example.com' ) ) ) )->get_error_data()['status'], 'a non-scalar field is empty, not "Array"' );
		$this->assertSame( 400, self::shop()->handle_inquiry( self::inquiry( array( 'product_id' => 53 ) ) )->get_error_data()['status'], 'price not hidden' );
		$this->assertSame( 400, self::shop()->handle_inquiry( self::inquiry( array( 'product_id' => 999 ) ) )->get_error_data()['status'], 'no such product' );
		$this->assertSame( 409, self::shop()->handle_inquiry( self::inquiry( array( 'product_id' => 52 ) ) )->get_error_data()['status'] );
		self::p( 54, '449.99', self::mode( 'Email for price' ) )->purchasable = false;
		$this->assertSame( 400, self::shop()->handle_inquiry( self::inquiry( array( 'product_id' => 54 ) ) )->get_error_data()['status'], 'r1: draft/private (not purchasable) is never named in a mail' );
		$GLOBALS['ffl_test_post_meta'][56] = self::mode( 'Email for price' );
		$GLOBALS['__ffl_test_products'][57] = new MapFakeProduct( 57, '449.99', array(), 'variation', 56 );
		$this->assertSame( 400, self::shop()->handle_inquiry( self::inquiry( array( 'product_id' => 57 ) ) )->get_error_data()['status'], 'r1: a variation is Show in cart, never Email' );
		$this->assertSame( array(), $GLOBALS['__ffl_test_mail'] );
		$this->assertSame( 0, \FflCore\RateLimit::count( 'map', '203.0.113.9', HOUR_IN_SECONDS ), 'rejected requests do not spend the budget' );
	}

	// ─── Review r2 ─────────────────────────────────────────────────────────────

	/** r2 #1: a sold-individually grouped child is a checkbox named after its real price. */
	public function test_grouped_checkbox_names_the_label_not_the_price(): void {
		$hidden  = self::p( 110, '449.99', self::MAP );
		$visible = self::p( 111, '600.00', self::MAP );
		$ctx     = static fn( int $id ) => (object) array( 'context' => array( 'postId' => $id ) );

		// Classic single-product/add-to-cart/grouped.php (WC 11.0), quantity column.
		$classic = static fn( int $id ) => '<input type="checkbox" name="quantity[' . $id . ']" value="1" class="wc-grouped-product-add-to-cart-checkbox" id="quantity-' . $id . '" /><label for="quantity-' . $id . '" class="screen-reader-text">Buy one of Gun ' . $id . ' for &#36;449.99</label>';
		$out     = self::shop()->filter_grouped_checkbox( $classic( 110 ), $hidden );
		$this->assertStringNotContainsString( '449', $out );
		$this->assertStringContainsString( '<label for="quantity-110" class="screen-reader-text">Buy one of Gun 110 (Add to cart to see price)</label>', $out );
		$this->assertStringContainsString( 'id="quantity-110" />', $out, 'the checkbox itself is untouched' );

		// WC 11 block form: GroupedProductItemSelector::get_checkbox_markup(), child = postId context.
		$block = static fn( int $id ) => '<div class="wp-block-add-to-cart-with-options-grouped-product-item-selector wc-block-add-to-cart-with-options-grouped-product-item-selector"><input type="checkbox" name="quantity[' . $id . ']" value="1" class="wc-grouped-product-add-to-cart-checkbox" id="quantity_' . $id . '" data-wp-interactive="woocommerce/add-to-cart-with-options-quantity-selector" data-wp-on--change="actions.handleQuantityCheckboxChange" data-wp-context=\'woocommerce/products::{"productId":' . $id . ',"variationId":null}\' aria-label="Buy one of Gun ' . $id . ' on sale for &#36;449.99, original price was &#36;520.00"/></div>';
		$out   = self::shop()->filter_grouped_checkbox( $block( 110 ), array( 'blockName' => 'woocommerce/add-to-cart-with-options-grouped-product-item-selector' ), $ctx( 110 ) );
		$this->assertStringNotContainsString( '449', $out );
		$this->assertStringNotContainsString( '520', $out );
		$this->assertStringContainsString( 'aria-label="Buy one of Gun 110 (Add to cart to see price)"/>', $out );
		$this->assertStringContainsString( '"productId":110', $out, 'the rest of the tag is kept' );

		$this->assertSame( $classic( 111 ), self::shop()->filter_grouped_checkbox( $classic( 111 ), $visible ), 'at/above MAP untouched' );
		$this->assertSame( $block( 110 ), self::staff()->filter_grouped_checkbox( $block( 110 ), array(), $ctx( 110 ) ), 'staff see the price' );
		$qty = '<div class="quantity"><input type="number" name="quantity[110]" aria-label="Product quantity" /></div>';
		$this->assertSame( $qty, self::shop()->filter_grouped_checkbox( $qty, $hidden ), 'a quantity input carries no price' );
	}

	/** r2 #2: a grouped product counts only the children WooCommerce's grouped form shows. */
	public function test_grouped_ignores_draft_and_private_children(): void {
		foreach ( array( 121, 122 ) as $id ) {
			$GLOBALS['ffl_test_post_meta'][ $id ] = self::MAP; // Past the old meta fast path.
		}
		self::p( 121, '600.00', self::MAP );
		$sub_map         = self::p( 122, '449.99', self::MAP );
		$sub_map->status = 'draft';
		$cheap           = self::p( 123, '100.00' );
		$cheap->status   = 'private';
		$parent          = new MapFakeProduct( 120, '', array(), 'grouped', 0, array( 121, 122, 123 ) );
		$this->assertFalse( MapPrice::state( $parent )['hidden'], 'a draft sub-MAP child does not hide the product' );

		$sub_map->status = 'publish';
		$state           = MapPrice::state( $parent );
		$this->assertTrue( $state['hidden'] );
		$this->assertSame( array( 49999, 60000 ), array( $state['low'], $state['high'] ), 'the private $100 child does not set the advertised range' );

		$sub_map->status = 'draft';
		$GLOBALS['__ffl_test_caps']['edit_product'] = true;
		$this->assertTrue( MapPrice::state( $parent )['hidden'], 'a viewer who can edit the draft sees it in the form, as in WooCommerce' );
	}

	/** r2 #3: where the product page offers no inquiry form or call box, the loop keeps WooCommerce's button. */
	public function test_loop_button_kept_when_out_of_stock_or_not_purchasable(): void {
		$shop = self::shop();
		$this->assertSame( 'Read more', $shop->filter_loop_add_to_cart_link( 'Read more', self::p( 130, '1', self::mode( 'Email for price' ), false ) ) );
		$this->assertSame( 'Read more', $shop->filter_loop_add_to_cart_link( 'Read more', self::p( 131, '1', self::mode( 'Call for price' ), false ) ) );
		$draft              = self::p( 132, '1', self::mode( 'Call for price' ) );
		$draft->purchasable = false;
		$this->assertSame( 'Read more', $shop->filter_loop_add_to_cart_link( 'Read more', $draft ) );
	}

	/** r2 #4: an out-of-stock or unpurchasable Call product keeps WooCommerce's output, not the call box. */
	public function test_block_call_box_not_offered_when_out_of_stock_or_not_purchasable(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_map_phone'] = '(972) 555-0142';
		$ctx = static fn( int $id ) => (object) array( 'context' => array( 'postId' => $id ) );
		$oos = '<p class="stock out-of-stock">Out of stock</p>';
		self::p( 140, '449.99', self::mode( 'Call for price' ), false );
		$this->assertSame( $oos, self::shop()->filter_add_to_cart_block( $oos, array(), $ctx( 140 ) ) );
		self::p( 141, '449.99', self::mode( 'Call for price' ) )->purchasable = false;
		$this->assertSame( '', self::shop()->filter_add_to_cart_block( '', array(), $ctx( 141 ) ) );
		$this->assertSame( array(), $GLOBALS['__ffl_test_enqueued'], 'no call-box assets either' );
	}

	/** r2 #5: a grouped child that is a variable product with its MAP only on a variation. */
	public function test_grouped_with_a_variable_child_mapped_on_its_variation(): void {
		$GLOBALS['ffl_test_post_meta'][152]  = self::MAP; // The variation only.
		$GLOBALS['__ffl_test_products'][152] = new MapFakeProduct( 152, '450', self::MAP, 'variation', 151 );
		$GLOBALS['__ffl_test_products'][151] = new MapFakeProduct( 151, '450', array(), 'variable', 0, array( 152 ) );
		self::p( 153, '100.00' );
		$state = MapPrice::state( new MapFakeProduct( 150, '', array(), 'grouped', 0, array( 151, 153 ) ) );
		$this->assertTrue( $state['hidden'], 'the inert fast path must not skip it' );
		$this->assertSame( array( 10000, 49999 ), array( $state['low'], $state['high'] ) );

		// A visible variable child counts its current price, as WooCommerce's grouped range does.
		$GLOBALS['ffl_test_post_meta'][157]  = self::MAP;
		self::p( 157, '450.00', self::MAP );
		$GLOBALS['__ffl_test_products'][159] = new MapFakeProduct( 159, '80', array(), 'variation', 158 );
		$GLOBALS['__ffl_test_products'][158] = new MapFakeProduct( 158, '80', array(), 'variable', 0, array( 159 ) );
		$state = MapPrice::state( new MapFakeProduct( 156, '', array(), 'grouped', 0, array( 157, 158 ) ) );
		$this->assertSame( array( 8000, 49999 ), array( $state['low'], $state['high'] ) );

		// Grouped in grouped is not recursed into, so a cycle ends.
		$GLOBALS['__ffl_test_products'][161] = new MapFakeProduct( 161, '', array(), 'grouped', 0, array( 160 ) );
		$GLOBALS['__ffl_test_products'][160] = new MapFakeProduct( 160, '', array(), 'grouped', 0, array( 161 ) );
		$this->assertFalse( MapPrice::state( $GLOBALS['__ffl_test_products'][160] )['hidden'] );
	}

	/** Rules tab texts reach the product page; blank keeps the built-in copy. */
	public function test_rule_descriptions_and_submit_text_on_the_product_page(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		self::p( 51, '449.99', self::mode( 'Call for price' ) );
		self::p( 52, '449.99', self::mode( 'Show in cart' ) );
		$block = static fn( int $id ): string => self::shop()->filter_add_to_cart_block( 'ATC', array(), (object) array( 'context' => array( 'postId' => $id ) ) );

		$this->assertStringContainsString( 'The manufacturer does not allow us to publish our price for this item. Enter your email', $block( 50 ) );
		$this->assertSame( 'ATC', $block( 52 ), 'Show in cart adds nothing by default' );

		$GLOBALS['__ffl_test_options'] += array(
			'ffl_core_map_email_desc'   => 'Ask us <now>',
			'ffl_core_map_call_desc'    => 'Phone us',
			'ffl_core_map_cart_desc'    => 'Price shows in cart',
			'ffl_core_map_email_submit' => 'Request Price',
		);
		$this->assertStringContainsString( '<p class="osa-map-box__lede">Ask us &lt;now&gt;</p>', $block( 50 ) );
		$this->assertStringContainsString( '>Request Price</button>', $block( 50 ) );
		$this->assertStringContainsString( '<p class="osa-map-box__lede">Phone us</p>', $block( 51 ) );
		$this->assertSame( '<p class="osa-map-box__lede">Price shows in cart</p>ATC', $block( 52 ) );

		// A MAP-is-minimum-price item hand-priced below MAP shows as Show in cart,
		// but it is not in the Add to Cart for Price rule: no rule text.
		self::p( 53, '449.99', self::mode( 'MAP is minimum price' ) );
		$this->assertTrue( MapPrice::state( $GLOBALS['__ffl_test_products'][53] )['hidden'] );
		$this->assertSame( 'ATC', $block( 53 ) );
	}

	/** r2 #6: autofill that fills a "website" field must not silently drop a real shopper. */
	public function test_honeypot_has_a_name_autofill_leaves_alone(): void {
		self::p( 50, '449.99', self::mode( 'Email for price' ) );
		$html = self::shop()->filter_add_to_cart_block( 'ATC', array(), (object) array( 'context' => array( 'postId' => 50 ) ) );
		$this->assertStringNotContainsString( 'name="website"', $html );
		$this->assertStringContainsString( '<input type="text" name="osa_qx7" value="" tabindex="-1" autocomplete="off" aria-hidden="true" data-1p-ignore data-lpignore="true" />', $html );

		$out = self::shop()->handle_inquiry( self::inquiry( array( 'website' => 'https://ann.example' ) ) );
		$this->assertTrue( $out['success'] );
		$this->assertCount( 2, $GLOBALS['__ffl_test_mail'], 'an autofilled website field is ignored, the mail goes out' );
	}

	// ─── AI shopping catalog (UCP). Its SQL and WooCommerce's own output: tests/live/map-catalog-api.php ───

	public function test_ucp_price_filters_hold_only_while_a_catalog_request_runs(): void {
		ffl_test_reset_hooks();
		$ucp     = new MapCatalogApi();
		$hooked  = static fn(): array => array_keys( array_filter( $GLOBALS['__ffl_test_hooks'] ) );
		$getters = array();
		foreach ( array( 'product', 'product_variation' ) as $type ) {
			foreach ( array( 'price', 'regular_price', 'sale_price' ) as $prop ) {
				$getters[] = "woocommerce_{$type}_get_$prop";
			}
		}
		foreach ( array( '/wc/ucp/v1/catalog/search', '/wc/ucp/v1/catalog/lookup', '/wc/ucp/v1/CATALOG/product', '/wc/ucp/v2/catalog/search', '/wc/ucp/v1/feed' ) as $route ) {
			$this->assertSame( 'r', $ucp->open( 'r', null, new MapFakeRoute( $route ) ) );
			foreach ( $getters as $hook ) {
				$this->assertSame( 2, ffl_test_hook( $hook, 'filter_price' )['accepted_args'] ?? 0, "$route $hook" );
			}
			$this->assertSame( 3, ffl_test_hook( 'woocommerce_variation_prices', 'filter_variation_prices' )['accepted_args'] );
			$this->assertNotNull( ffl_test_hook( 'woocommerce_get_variation_prices_hash', 'filter_variation_prices_hash' ) );
			$this->assertSame( 'r', $ucp->close( 'r', null, new MapFakeRoute( $route ) ) );
			$this->assertSame( array(), $hooked(), "$route: nothing left behind" );
		}
		foreach ( array( '/wc/store/v1/products', '/wc/ucp/v1/carts', '/wc/ucp/v1/carts/abc/cancel', '/wc/ucp/v1/checkout-sessions/abc', '/wc/store/v1/cart', '/wc/v3/products' ) as $route ) {
			$ucp->open( null, null, new MapFakeRoute( $route ) );
			$this->assertSame( array(), $hooked(), "$route keeps the real price" );
		}
	}

	public function test_ucp_price_getter_advertises_hidden_prices_only(): void {
		$ucp = new MapCatalogApi();
		foreach ( MapPrice::MODES as $i => $mode ) {
			$product = self::p( 70 + $i, '449.99', self::mode( $mode ) );
			$this->assertSame( MapPrice::MODE_IGNORE === $mode ? '449.99' : '499.99', $ucp->filter_price( '449.99', $product ), $mode );
		}
		$this->assertSame( '499.99', $ucp->filter_price( '', self::p( 80, '449.99', self::MAP ) ), 'an empty sale price shows no discount' );
		$this->assertSame( '550.00', $ucp->filter_price( '550.00', self::p( 81, '550.00', self::MAP ) ) );
		$this->assertSame( '', $ucp->filter_price( '', self::p( 82, '', self::MAP ) ), 'no price' );
	}

	public function test_ucp_variation_price_list_advertises_hidden_variations_only(): void {
		$GLOBALS['ffl_test_post_meta'][62]  = self::MAP;
		$GLOBALS['__ffl_test_products'][63] = new MapFakeProduct( 63, '450', array(), 'variation', 62 );
		$GLOBALS['__ffl_test_products'][64] = new MapFakeProduct( 64, '650', array(), 'variation', 62 );
		$parent = new MapFakeProduct( 62, '450', self::MAP, 'variable', 0, array( 63, 64 ) );
		$prices = array( 'price' => array( 63 => '450.00', 64 => '650.00' ), 'regular_price' => array( 63 => '480.00', 64 => '700.00' ), 'sale_price' => array( 63 => '450.00', 64 => '650.00' ) );
		$ucp    = new MapCatalogApi();
		$this->assertSame(
			array( 'price' => array( 63 => '499.99', 64 => '650.00' ), 'regular_price' => array( 63 => '499.99', 64 => '700.00' ), 'sale_price' => array( 63 => '499.99', 64 => '650.00' ) ),
			$ucp->filter_variation_prices( $prices, $parent )
		);
	}

	/** The SQL itself runs in tests/live/map-catalog-api.php. */
	public function test_price_query_leaves_staff_and_queries_without_prices_alone(): void {
		$priced = array( 'where' => ' AND wc_product_meta_lookup.`max_price` >= 5', 'orderby' => '', 'join' => '' );
		$this->assertSame( $priced, ( new MapPriceQuery( static fn() => true ) )->filter_clauses( $priced ) );
		$shop = new MapPriceQuery( static fn() => false );
		foreach ( array( ' AND wc_product_meta_lookup.stock_status = 1', ' AND wp_wc_product_meta_lookup.min_price > 1', ' AND wc_product_meta_lookup.min_prices > 1', '' ) as $where ) {
			$clauses = array( 'where' => $where, 'orderby' => 'post_date DESC', 'join' => 'j' );
			$this->assertSame( $clauses, $shop->filter_clauses( $clauses ), $where );
		}
		$this->assertSame( array( 1 ), $shop->filter_block_range( array( 1 ), 'price', array() ), 'another plugin answered' );
		$this->assertNull( $shop->filter_block_range( null, 'stock', array() ) );
		$this->assertSame( array( 'a' => 1 ), $shop->filter_shortcode_query( array( 'a' => 1 ) ) );
		$this->assertNotSame( array( 'a' => 1 ), ( new MapPriceQuery( static fn() => true ) )->filter_shortcode_query( array( 'a' => 1 ) ), 'staff lists are cached apart' );
	}

	// ─── Wiring ────────────────────────────────────────────────────────────────

	public function test_register_wires_every_surface(): void {
		ffl_test_reset_hooks();
		( new MapPrice() )->register();
		$this->assertNotNull( ffl_test_hook( 'woocommerce_get_price_html', 'filter_price_html' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_available_variation', 'filter_available_variation' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_loop_add_to_cart_link', 'filter_loop_add_to_cart_link' ) );
		$this->assertSame( 2, ffl_test_hook( 'woocommerce_grouped_product_list_column_quantity', 'filter_grouped_checkbox' )['accepted_args'], 'r2 #1: classic grouped.php' );
		$this->assertSame( 3, ffl_test_hook( 'render_block_woocommerce/add-to-cart-with-options-grouped-product-item-selector', 'filter_grouped_checkbox' )['accepted_args'], 'r2 #1: block grouped form' );
		$this->assertNotNull( ffl_test_hook( 'render_block_woocommerce/add-to-cart-form', 'filter_add_to_cart_block' ) );
		$this->assertNotNull( ffl_test_hook( 'render_block_woocommerce/add-to-cart-with-options', 'filter_add_to_cart_block' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_structured_data_product_offer', 'filter_structured_data_offer' ) );
		$this->assertSame( 3, ffl_test_hook( 'rest_request_after_callbacks', 'filter_store_api_response' )['accepted_args'] );
		$this->assertSame( 3, ffl_test_hook( 'woocommerce_hydration_request_after_callbacks', 'filter_store_api_response' )['accepted_args'], 'block-theme hydration bypasses REST dispatch' );
		$this->assertSame( 3, ffl_test_hook( 'rest_request_before_callbacks', 'open' )['accepted_args'] );
		$this->assertSame( 3, ffl_test_hook( 'rest_request_after_callbacks', 'close' )['accepted_args'] );
		$this->assertSame( array( PHP_INT_MAX, 2 ), array_values( array_intersect_key( ffl_test_hook( 'posts_clauses', 'filter_clauses' ), array( 'priority' => 0, 'accepted_args' => 0 ) ) ), 'after every clause of WooCommerce' );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_price_filter_sql', 'filter_widget_sql' ) );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_shortcode_products_query', 'filter_shortcode_query' ) );
		$this->assertSame( 3, ffl_test_hook( 'woocommerce_pre_product_filter_data', 'filter_block_range' )['accepted_args'] );
		$this->assertNotNull( ffl_test_hook( 'rest_api_init', 'register_route' ) );

		$GLOBALS['__ffl_test_routes'] = array();
		( new MapPrice() )->register_route();
		[ $ns, $route, $args ] = $GLOBALS['__ffl_test_routes'][0];
		$this->assertSame( array( 'ffl-core/v1', '/map-inquiry', 'POST' ), array( $ns, $route, $args['methods'] ) );
		ffl_test_reset_hooks();
	}
}
