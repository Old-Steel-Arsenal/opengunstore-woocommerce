<?php
/**
 * Unit tests for fcpf_term_filter_items(): the pure term → sidebar-item
 * builder that drops count == 0 terms (empty caliber shells / 0-count
 * categories such as Handgun / Uncategorized / Other Firearm).
 *
 * Pure PHP: no WP runtime. Term-like objects are plain stdClass so the
 * `count` property can be set without the WP_Term stub's dynamic-property
 * deprecation, and so any object exposing slug/name/count is accepted.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class TermFilterItemsTest extends TestCase {

	/** Build a minimal term-like object (slug/name/count) for the builder. */
	private function term( string $slug, string $name, $count ): object {
		$t        = new stdClass();
		$t->slug  = $slug;
		$t->name  = $name;
		$t->count = $count;
		return $t;
	}

	public function test_drops_zero_count_terms(): void {
		$items = fcpf_term_filter_items( [
			$this->term( 'handgun', 'Handgun', 0 ),
			$this->term( 'pistol', 'Pistol', 35 ),
		] );
		$this->assertSame( [ 'pistol' ], array_column( $items, 'value' ) );
	}

	public function test_keeps_positive_count_term_shape(): void {
		$items = fcpf_term_filter_items( [ $this->term( '9mm-luger', '9mm Luger', 12 ) ] );
		$this->assertSame(
			[ [ 'value' => '9mm-luger', 'label' => '9mm Luger', 'count' => 12 ] ],
			$items
		);
	}

	public function test_empty_caliber_shell_is_hidden(): void {
		// Post-resync, a stale caliber shell drops to count 0; only the
		// canonical term (with products) should surface in the filter.
		$items = fcpf_term_filter_items( [
			$this->term( '9mm', '9mm', 0 ),          // stale shell
			$this->term( '9mm-luger', '9mm Luger', 8 ), // canonical
		] );
		$this->assertSame( [ '9mm-luger' ], array_column( $items, 'value' ) );
	}

	public function test_all_empty_yields_empty_list(): void {
		$items = fcpf_term_filter_items( [
			$this->term( 'handgun', 'Handgun', 0 ),
			$this->term( 'uncategorized', 'Uncategorized', 0 ),
			$this->term( 'other-firearm', 'Other Firearm', 0 ),
		] );
		$this->assertSame( [], $items );
	}

	public function test_non_array_and_wp_error_yield_empty(): void {
		$this->assertSame( [], fcpf_term_filter_items( new WP_Error( 'x', 'y' ) ) );
		$this->assertSame( [], fcpf_term_filter_items( 'not-an-array' ) );
		$this->assertSame( [], fcpf_term_filter_items( null ) );
	}

	public function test_count_is_cast_to_int(): void {
		// WP may hand back a numeric-string count; guard the > 0 test + item shape.
		$items = fcpf_term_filter_items( [ $this->term( 'rifle', 'Rifle', '62' ) ] );
		$this->assertSame( 62, $items[0]['count'] );
	}

	public function test_negative_count_treated_as_empty(): void {
		$items = fcpf_term_filter_items( [ $this->term( 'weird', 'Weird', -1 ) ] );
		$this->assertSame( [], $items );
	}

	public function test_preserves_input_order_of_kept_terms(): void {
		$items = fcpf_term_filter_items( [
			$this->term( 'a', 'A', 3 ),
			$this->term( 'b', 'B', 0 ),
			$this->term( 'c', 'C', 1 ),
		] );
		$this->assertSame( [ 'a', 'c' ], array_column( $items, 'value' ) );
	}
}
