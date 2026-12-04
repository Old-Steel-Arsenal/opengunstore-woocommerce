<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) )        { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'FCPF_PA_GRADE' ) )  { define( 'FCPF_PA_GRADE', 'pa_condition' ); }
if ( ! defined( 'FCPF_PA_ERA' ) )    { define( 'FCPF_PA_ERA', 'pa_era' ); }
if ( ! defined( 'FCPF_PA_ACTION' ) ) { define( 'FCPF_PA_ACTION', 'pa_action' ); }
if ( ! defined( 'FCPF_PA_CALIBER' ) ){ define( 'FCPF_PA_CALIBER', 'pa_caliber' ); }
if ( ! function_exists( '__' ) ) { function __( $t, $d = null ) { return $t; } }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

/** Pure parts of the In Stock axis: the flag parser and the option backfill. */
final class InStockAxisTest extends TestCase {

	public function test_flag_on_accepts_checkbox_array_and_scalar(): void {
		$this->assertTrue( fcpf_is_flag_on( [ '1' ] ) );
		$this->assertTrue( fcpf_is_flag_on( '1' ) );
		$this->assertTrue( fcpf_is_flag_on( 'yes' ) );
	}

	public function test_flag_off_for_empty_and_falsy(): void {
		$this->assertFalse( fcpf_is_flag_on( '' ) );
		$this->assertFalse( fcpf_is_flag_on( [] ) );
		$this->assertFalse( fcpf_is_flag_on( '0' ) );
		$this->assertFalse( fcpf_is_flag_on( 'false' ) );
	}

	public function test_on_by_default_and_off_only_when_asked(): void {
		$this->assertTrue( fcpf_instock_on( false, '' ), 'no param: the catalog opens on what can be bought' );
		$this->assertTrue( fcpf_instock_on( true, [ '1' ] ) );
		$this->assertFalse( fcpf_instock_on( true, '0' ), 'the unticked box posts 0' );
	}

	public function test_backfill_inserts_above_price(): void {
		$stored = [
			[ 'key' => 'filter_cat', 'taxonomy' => 'product_cat', 'label' => 'Category', 'enabled' => true ],
			[ 'key' => 'price',      'taxonomy' => null,          'label' => 'Price',    'enabled' => true ],
		];
		$out = fcpf_insert_instock_axis( $stored, fcpf_instock_axis_entry() );
		$this->assertSame( [ 'filter_cat', 'filter_instock', 'price' ], array_column( $out, 'key' ) );
		$this->assertNull( $out[1]['taxonomy'] );
	}

	public function test_backfill_appends_when_no_price_row(): void {
		$stored = [ [ 'key' => 'filter_cat', 'taxonomy' => 'product_cat', 'label' => 'Category', 'enabled' => true ] ];
		$out    = fcpf_insert_instock_axis( $stored, fcpf_instock_axis_entry() );
		$this->assertSame( [ 'filter_cat', 'filter_instock' ], array_column( $out, 'key' ) );
	}

	public function test_backfill_is_idempotent(): void {
		$once  = fcpf_insert_instock_axis( fcpf_default_axes(), fcpf_instock_axis_entry() );
		$twice = fcpf_insert_instock_axis( $once, fcpf_instock_axis_entry() );
		$this->assertSame( $once, $twice );
		$this->assertSame( 1, count( array_filter( array_column( $once, 'key' ), static fn( $k ) => 'filter_instock' === $k ) ) );
	}

	public function test_admin_add_row_maps_in_stock_sentinel(): void {
		$rows = [ [ 'key' => '__new', 'taxonomy' => 'in_stock', 'label' => 'Availability', 'enabled' => '1', 'position' => '1' ] ];
		$out  = fcpf_sanitize_axes_rows( $rows, static fn( string $t ): bool => false );
		$this->assertSame( 'filter_instock', $out[0]['key'] );
		$this->assertNull( $out[0]['taxonomy'] );
	}

	public function test_existing_row_round_trips_without_taxonomy(): void {
		$rows = [ [ 'key' => 'filter_instock', 'taxonomy' => 'in_stock', 'label' => 'Availability', 'enabled' => '1', 'position' => '1' ] ];
		$out  = fcpf_sanitize_axes_rows( $rows, static fn( string $t ): bool => false );
		$this->assertNull( $out[0]['taxonomy'] );
		$this->assertSame( [ 'filter_instock' ], array_column( fcpf_normalize_axes( $out, static fn( string $t ): bool => false ), 'key' ) );
	}

	public function test_derive_key_from_sentinel(): void {
		$this->assertSame( 'filter_instock', fcpf_derive_axis_key( 'in_stock', [] ) );
	}
}
