<?php
/**
 * product-filter-sidebar render.php — category-scope wiring (review r1 #4).
 *
 * The pure helpers (fcpf_cat_scope / fcpf_term_tree_items) have their own
 * tests; this renders the real block file to pin what they feed into:
 *   - branch category → form posts to its own page, nothing pre-checked
 *   - nested leaf     → form posts to the parent page and carries
 *                       filter_cat[]=<current> checked (data-fcpf-implied)
 *   - top-level leaf  → form posts to its own page (never /shop/)
 *   - Category axis disabled → no sibling mode: own page, no pin needed
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) )        { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'ARRAY_A' ) )        { define( 'ARRAY_A', 'ARRAY_A' ); }
if ( ! defined( 'FCPF_PA_GRADE' ) )  { define( 'FCPF_PA_GRADE', 'pa_condition' ); }
if ( ! defined( 'FCPF_PA_ERA' ) )    { define( 'FCPF_PA_ERA', 'pa_era' ); }
if ( ! defined( 'FCPF_PA_ACTION' ) ) { define( 'FCPF_PA_ACTION', 'pa_action' ); }
if ( ! defined( 'FCPF_PA_CALIBER' ) ){ define( 'FCPF_PA_CALIBER', 'pa_caliber' ); }
if ( ! function_exists( '__' ) ) { function __( $t, $d = null ) { return $t; } }
if ( ! function_exists( 'taxonomy_exists' ) ) { function taxonomy_exists( $t ) { return true; } }
if ( ! function_exists( 'get_terms' ) ) {
	function get_terms( $args ) { return osa_bc_state()['get_terms'][ $args['taxonomy'] ?? '' ] ?? []; }
}

// The price slider's range asks for grouped products; there are none here.
if ( ! function_exists( 'get_objects_in_term' ) ) { function get_objects_in_term( $ids, $taxonomies ) { return []; } }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class SidebarCategoryWiringTest extends TestCase {

	private $saved_wpdb;

	protected function setUp(): void {
		$this->saved_wpdb  = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']   = new class() {
			public $postmeta = 'wp_postmeta';
			public $posts    = 'wp_posts';
			public $wc_product_meta_lookup = 'wp_wc_product_meta_lookup';
			public $terms              = 'wp_terms';
			public $term_taxonomy      = 'wp_term_taxonomy';
			public $term_relationships = 'wp_term_relationships';
			public function get_row( $q, $o = null ) { return [ 'min_p' => 0, 'max_p' => 1000, 'min_price' => '0', 'max_price' => '1000' ]; }
		};
		// Category + Brand axes only; In Stock unusable (Woo hides OOS) so the
		// render needs no stock-count stubs.
		$GLOBALS['__ffl_test_options']['woocommerce_hide_out_of_stock_items'] = 'yes';
		$GLOBALS['__ffl_test_options']['fcpf_axes'] = [
			[ 'key' => 'filter_cat',   'taxonomy' => 'product_cat',   'label' => 'Category', 'enabled' => true ],
			[ 'key' => 'filter_brand', 'taxonomy' => 'product_brand', 'label' => 'Brand',    'enabled' => true ],
		];
		$_GET = [];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->saved_wpdb;
		unset( $GLOBALS['osa_bc'], $GLOBALS['__ffl_test_options']['fcpf_axes'], $GLOBALS['__ffl_test_options']['woocommerce_hide_out_of_stock_items'] );
		$_GET = [];
	}

	private function t( int $id, int $parent, string $slug, int $count ): object {
		return (object) [ 'term_id' => $id, 'parent' => $parent, 'slug' => $slug, 'name' => $slug, 'count' => $count ];
	}

	private function render( int $queried_id ): string {
		$GLOBALS['osa_bc'] = [
			'is_tax'                 => true,
			'queried_id'             => $queried_id,
			'post_type_archive_link' => 'https://example.test/shop',
			'term_links'             => [
				2  => 'https://example.test/product-category/parts',
				7  => 'https://example.test/product-category/rifle',
				10 => 'https://example.test/product-category/parts/muzzle-devices',
				20 => 'https://example.test/product-category/parts/muzzle-devices/flash-hiders',
			],
			'get_terms'              => [
				'product_cat'   => [
					$this->t( 2, 0, 'parts', 5 ),
					$this->t( 7, 0, 'rifle', 20 ),
					$this->t( 10, 2, 'muzzle-devices', 3 ),
					$this->t( 20, 10, 'flash-hiders', 2 ),
					$this->t( 21, 10, 'compensators', 1 ),
				],
				'product_brand' => [ $this->t( 90, 0, 'magpul', 4 ) ],
			],
		];
		ob_start();
		include __DIR__ . '/../../../opengunstore/includes/filter/blocks/product-filter-sidebar/render.php';
		return (string) ob_get_clean();
	}

	private function action( string $html ): string {
		$this->assertSame( 1, preg_match( '/<form[^>]*action="([^"]*)"/', $html, $m ) );
		return $m[1];
	}

	public function test_branch_category_posts_to_itself_with_nothing_prechecked(): void {
		$html = $this->render( 10 );
		$this->assertSame( 'https://example.test/product-category/parts/muzzle-devices/', $this->action( $html ) );
		$this->assertStringContainsString( 'value="flash-hiders">', $html, 'subtree row unchecked' );
		$this->assertStringNotContainsString( 'data-fcpf-implied', $html );
	}

	public function test_nested_leaf_posts_to_parent_carrying_current_slug(): void {
		$html = $this->render( 20 );
		$this->assertSame( 'https://example.test/product-category/parts/muzzle-devices/', $this->action( $html ) );
		$this->assertStringContainsString( 'name="filter_cat[]" value="flash-hiders" checked data-fcpf-implied>', $html );
		$this->assertStringContainsString( 'name="filter_cat[]" value="compensators">', $html, 'sibling listed, unchecked' );
	}

	public function test_top_level_leaf_stays_on_its_own_page(): void {
		$html = $this->render( 7 );
		$this->assertSame( 'https://example.test/product-category/rifle/', $this->action( $html ) );
		$this->assertStringNotContainsString( 'name="filter_cat[]"', $html, 'no CATEGORY rows: no top-level list' );
		$this->assertStringNotContainsString( 'data-fcpf-implied', $html );
	}

	public function test_leaf_with_category_axis_disabled_keeps_own_page(): void {
		$GLOBALS['__ffl_test_options']['fcpf_axes'][0]['enabled'] = false;
		$html = $this->render( 20 );
		$this->assertSame( 'https://example.test/product-category/parts/muzzle-devices/flash-hiders/', $this->action( $html ), 'without the rendered pin the form must not post to the parent' );
		$this->assertStringNotContainsString( 'filter_cat', $html );
		$this->assertStringContainsString( 'name="filter_brand[]" value="magpul"', $html, 'other axes still render' );
	}

	public function test_leaf_with_category_axis_deleted_keeps_own_page(): void {
		array_shift( $GLOBALS['__ffl_test_options']['fcpf_axes'] );
		$html = $this->render( 20 );
		$this->assertSame( 'https://example.test/product-category/parts/muzzle-devices/flash-hiders/', $this->action( $html ) );
	}
}
