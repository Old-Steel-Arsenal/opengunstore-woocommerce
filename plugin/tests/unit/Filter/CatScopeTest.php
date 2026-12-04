<?php
/**
 * fcpf_cat_scope(): subtree on a branch category, siblings (+ current
 * pre-checked) on a leaf. fcpf_archive_base_url(): filter links stay on the
 * category being viewed; everywhere else they go to the shop.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

// WP query context comes from the shared tests/stubs/wp-query-context.php
// (loaded by tests/bootstrap.php), staged through $GLOBALS['osa_bc'].

final class CatScopeTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['osa_bc'] );
	}

	private function t( int $id, int $parent, string $slug, int $count ): object {
		return (object) [ 'term_id' => $id, 'parent' => $parent, 'slug' => $slug, 'name' => $slug, 'count' => $count ];
	}

	private function terms(): array {
		return [
			$this->t( 2, 0, 'parts', 5 ),
			$this->t( 7, 0, 'rifle', 20 ),
			$this->t( 70, 7, 'bolt-rifle', 0 ),
			$this->t( 10, 2, 'muzzle-devices', 3 ),
			$this->t( 11, 2, 'triggers', 2 ),
			$this->t( 20, 10, 'flash-hiders', 2 ),
			$this->t( 21, 10, 'compensators', 1 ),
		];
	}

	public function test_branch_category_scopes_to_its_own_subtree(): void {
		$this->assertSame( [ 'root' => 2, 'implied' => '' ], fcpf_cat_scope( $this->terms(), 2 ) );
	}

	public function test_leaf_scopes_to_parent_with_itself_implied(): void {
		$this->assertSame( [ 'root' => 10, 'implied' => 'flash-hiders' ], fcpf_cat_scope( $this->terms(), 20 ) );
		$items = fcpf_term_tree_items( $this->terms(), 10, [ 'flash-hiders' ] );
		$this->assertSame( [ 'flash-hiders', 'compensators' ], array_column( $items, 'value' ) );
	}

	public function test_top_level_leaf_keeps_its_own_scope(): void {
		// Rifle's only child is empty → Rifle is a leaf, but it has no parent
		// page: it must not fall back to the whole top level on /shop/.
		$this->assertSame( [ 'root' => 7, 'implied' => '' ], fcpf_cat_scope( $this->terms(), 7 ) );
		$this->assertSame( [], fcpf_term_tree_items( $this->terms(), 7 ), 'CATEGORY lists nothing on a top-level leaf' );
	}

	public function test_not_on_a_category(): void {
		$this->assertSame( [ 'root' => 0, 'implied' => '' ], fcpf_cat_scope( $this->terms(), 0 ) );
	}

	public function test_base_url_stays_on_current_category(): void {
		$GLOBALS['osa_bc'] = [ 'is_tax' => true, 'queried_id' => 20, 'term_link' => 'https://example.test/product-category/parts/muzzle-devices/flash-hiders', 'post_type_archive_link' => 'https://example.test/shop' ];
		$this->assertSame( 'https://example.test/product-category/parts/muzzle-devices/flash-hiders/', fcpf_archive_base_url() );
		$this->assertSame( 'https://example.test/shop/', fcpf_archive_base_url( 0 ) );
	}

	public function test_base_url_is_shop_off_category(): void {
		$GLOBALS['osa_bc'] = [ 'post_type_archive_link' => 'https://example.test/shop' ];
		$this->assertSame( 'https://example.test/shop/', fcpf_archive_base_url() );
	}
}
