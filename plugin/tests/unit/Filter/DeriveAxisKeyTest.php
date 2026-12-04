<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( '__' ) ) { function __( $t, $d = null ) { return $t; } }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class DeriveAxisKeyTest extends TestCase {

	public function test_strips_pa_prefix(): void {
		$this->assertSame( 'filter_finish', fcpf_derive_axis_key( 'pa_finish', [] ) );
	}

	public function test_product_cat_and_brand(): void {
		$this->assertSame( 'filter_cat',   fcpf_derive_axis_key( 'product_cat', [] ) );
		$this->assertSame( 'filter_brand', fcpf_derive_axis_key( 'product_brand', [] ) );
	}

	public function test_price_sentinel(): void {
		$this->assertSame( 'price', fcpf_derive_axis_key( 'price', [] ) );
	}

	public function test_collision_suffix(): void {
		$this->assertSame(
			'filter_finish-2',
			fcpf_derive_axis_key( 'pa_finish', [ 'filter_finish' ] )
		);
		$this->assertSame(
			'filter_finish-3',
			fcpf_derive_axis_key( 'pa_finish', [ 'filter_finish', 'filter_finish-2' ] )
		);
	}

	public function test_unknown_prefix_and_cleanup(): void {
		$this->assertSame( 'filter_my_tax', fcpf_derive_axis_key( 'my_tax', [] ) );
	}

	public function test_collapses_disallowed_chars(): void {
		// '!' is not in [a-z0-9_-] so it becomes '-'
		$this->assertSame( 'filter_my-tax', fcpf_derive_axis_key( 'pa_my!tax', [] ) );
	}

	public function test_trims_trailing_dash(): void {
		// trailing disallowed char -> '-' -> trimmed off
		$this->assertSame( 'filter_tax', fcpf_derive_axis_key( 'pa_tax!', [] ) );
	}

	public function test_pa_condition_keeps_legacy_nra_grade_key(): void {
		$this->assertSame( 'filter_nra-grade', fcpf_derive_axis_key( 'pa_condition', [] ) );
	}
}
