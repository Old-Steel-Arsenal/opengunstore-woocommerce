<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( '__' ) ) { function __( $t, $d = null ) { return $t; } }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class SanitizeAxesRowsTest extends TestCase {

	private function exists(): callable {
		$known = [ 'pa_caliber' => 1, 'pa_era' => 1, 'product_cat' => 1 ];
		return static fn( string $t ): bool => isset( $known[ $t ] );
	}

	public function test_orders_by_position(): void {
		$rows = [
			[ 'key' => 'filter_era', 'taxonomy' => 'pa_era',     'label' => 'Era', 'enabled' => '1', 'position' => '2' ],
			[ 'key' => 'price',      'taxonomy' => '',           'label' => 'Price', 'enabled' => '1', 'position' => '1' ],
		];
		$out = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertSame( [ 'price', 'filter_era' ], array_column( $out, 'key' ) );
	}

	public function test_drops_deleted_rows(): void {
		$rows = [
			[ 'key' => 'filter_era', 'taxonomy' => 'pa_era', 'label' => 'Era', 'enabled' => '1', 'position' => '1', 'delete' => '1' ],
			[ 'key' => 'filter_caliber', 'taxonomy' => 'pa_caliber', 'label' => 'Cal', 'enabled' => '1', 'position' => '2' ],
		];
		$out = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertSame( [ 'filter_caliber' ], array_column( $out, 'key' ) );
	}

	public function test_new_row_gets_derived_key(): void {
		$rows = [
			[ 'key' => '__new', 'taxonomy' => 'pa_caliber', 'label' => 'Caliber', 'enabled' => '1', 'position' => '5' ],
		];
		$out = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertCount( 1, $out );
		$this->assertSame( 'filter_caliber', $out[0]['key'] );
		$this->assertSame( 'pa_caliber', $out[0]['taxonomy'] );
	}

	public function test_new_row_with_unknown_taxonomy_ignored(): void {
		$rows = [
			[ 'key' => '__new', 'taxonomy' => 'pa_ghost', 'label' => 'Ghost', 'enabled' => '1', 'position' => '1' ],
			[ 'key' => '__new', 'taxonomy' => '',         'label' => '',       'enabled' => '1', 'position' => '2' ],
		];
		$out = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertSame( [], $out );
	}

	public function test_price_re_add_via_sentinel(): void {
		$rows = [ [ 'key' => '__new', 'taxonomy' => 'price', 'label' => 'Price', 'enabled' => '1', 'position' => '1' ] ];
		$out  = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertSame( 'price', $out[0]['key'] );
		$this->assertNull( $out[0]['taxonomy'] );
	}

	public function test_existing_row_with_missing_taxonomy_preserved(): void {
		$rows = [ [ 'key' => 'filter_old', 'taxonomy' => 'pa_gone', 'label' => 'Old', 'enabled' => '', 'position' => '1' ] ];
		$out  = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertCount( 1, $out );
		$this->assertSame( 'filter_old', $out[0]['key'] );
		$this->assertFalse( $out[0]['enabled'] );
	}

	public function test_dedupes_keys(): void {
		$rows = [
			[ 'key' => 'filter_era', 'taxonomy' => 'pa_era', 'label' => 'Era',  'enabled' => '1', 'position' => '1' ],
			[ 'key' => 'filter_era', 'taxonomy' => 'pa_era', 'label' => 'Era2', 'enabled' => '1', 'position' => '2' ],
		];
		$out = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertCount( 1, $out );
		$this->assertSame( 'Era', $out[0]['label'] );
	}

	public function test_label_falls_back_to_key(): void {
		$rows = [ [ 'key' => 'filter_era', 'taxonomy' => 'pa_era', 'label' => '   ', 'enabled' => '1', 'position' => '1' ] ];
		$out  = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertSame( 'filter_era', $out[0]['label'] );
	}

	public function test_empty_string_key_treated_as_new(): void {
		$rows = [ [ 'key' => '', 'taxonomy' => 'pa_era', 'label' => 'Era', 'enabled' => '1', 'position' => '1' ] ];
		$out  = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertCount( 1, $out );
		$this->assertSame( 'filter_era', $out[0]['key'] );
	}

	public function test_missing_position_sorts_last(): void {
		$rows = [
			[ 'key' => 'filter_era',     'taxonomy' => 'pa_era',     'label' => 'Era', 'enabled' => '1' ], // no position
			[ 'key' => 'filter_caliber', 'taxonomy' => 'pa_caliber', 'label' => 'Cal', 'enabled' => '1', 'position' => '1' ],
		];
		$out = fcpf_sanitize_axes_rows( $rows, $this->exists() );
		$this->assertSame( [ 'filter_caliber', 'filter_era' ], array_column( $out, 'key' ) );
	}
}
