<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( '__' ) ) { function __( $t, $d = null ) { return $t; } }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class NormalizeAxesTest extends TestCase {

	/** Taxonomies that "exist" for these tests. */
	private function exists(): callable {
		$known = [ 'product_cat' => 1, 'pa_caliber' => 1, 'pa_era' => 1 ];
		return static fn( string $t ): bool => isset( $known[ $t ] );
	}

	public function test_keeps_valid_taxonomy_axis(): void {
		$out = fcpf_normalize_axes(
			[ [ 'key' => 'filter_caliber', 'taxonomy' => 'pa_caliber', 'label' => 'Caliber', 'enabled' => true ] ],
			$this->exists()
		);
		$this->assertCount( 1, $out );
		$this->assertSame( 'pa_caliber', $out[0]['taxonomy'] );
	}

	public function test_drops_unknown_taxonomy(): void {
		$out = fcpf_normalize_axes(
			[ [ 'key' => 'filter_gone', 'taxonomy' => 'pa_deleted', 'label' => 'Gone', 'enabled' => true ] ],
			$this->exists()
		);
		$this->assertSame( [], $out );
	}

	public function test_keeps_price_null_taxonomy(): void {
		$out = fcpf_normalize_axes(
			[ [ 'key' => 'price', 'taxonomy' => null, 'label' => 'Price', 'enabled' => true ] ],
			$this->exists()
		);
		$this->assertCount( 1, $out );
		$this->assertNull( $out[0]['taxonomy'] );
	}

	public function test_drops_empty_and_duplicate_keys(): void {
		$out = fcpf_normalize_axes(
			[
				[ 'key' => '',             'taxonomy' => 'pa_caliber', 'label' => 'x' ],
				[ 'key' => 'filter_era',   'taxonomy' => 'pa_era',     'label' => 'Era' ],
				[ 'key' => 'filter_era',   'taxonomy' => 'pa_era',     'label' => 'Dup' ],
			],
			$this->exists()
		);
		$this->assertCount( 1, $out );
		$this->assertSame( 'filter_era', $out[0]['key'] );
		$this->assertSame( 'Era', $out[0]['label'] );
	}

	public function test_label_falls_back_to_key(): void {
		$out = fcpf_normalize_axes(
			[ [ 'key' => 'filter_caliber', 'taxonomy' => 'pa_caliber', 'label' => '  ' ] ],
			$this->exists()
		);
		$this->assertSame( 'filter_caliber', $out[0]['label'] );
	}

	public function test_enabled_coerced_to_bool(): void {
		$out = fcpf_normalize_axes(
			[ [ 'key' => 'filter_cat', 'taxonomy' => 'product_cat', 'label' => 'Cat' ] ], // no enabled
			$this->exists()
		);
		$this->assertFalse( $out[0]['enabled'] );
	}

	public function test_drops_non_array_entries(): void {
		$out = fcpf_normalize_axes(
			[ null, 'a-string', 42, [ 'key' => 'filter_era', 'taxonomy' => 'pa_era', 'label' => 'Era', 'enabled' => true ] ],
			$this->exists()
		);
		$this->assertCount( 1, $out );
		$this->assertSame( 'filter_era', $out[0]['key'] );
	}

	public function test_preserves_order(): void {
		$out = fcpf_normalize_axes(
			[
				[ 'key' => 'price',        'taxonomy' => null,         'label' => 'Price', 'enabled' => true ],
				[ 'key' => 'filter_cat',   'taxonomy' => 'product_cat','label' => 'Cat',   'enabled' => true ],
			],
			$this->exists()
		);
		$this->assertSame( [ 'price', 'filter_cat' ], array_column( $out, 'key' ) );
	}
}
