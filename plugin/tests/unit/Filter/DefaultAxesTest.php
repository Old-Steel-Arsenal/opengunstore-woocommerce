<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) )       { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'FCPF_PA_GRADE' ) ) { define( 'FCPF_PA_GRADE', 'pa_condition' ); }
if ( ! defined( 'FCPF_PA_ERA' ) )   { define( 'FCPF_PA_ERA', 'pa_era' ); }
if ( ! defined( 'FCPF_PA_ACTION' ) ){ define( 'FCPF_PA_ACTION', 'pa_action' ); }
if ( ! defined( 'FCPF_PA_CALIBER' ) ){ define( 'FCPF_PA_CALIBER', 'pa_caliber' ); }
if ( ! function_exists( '__' ) ) { function __( $t, $d = null ) { return $t; } }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class DefaultAxesTest extends TestCase {

	public function test_returns_eight_entries(): void {
		$this->assertCount( 8, fcpf_default_axes() );
	}

	public function test_keys_in_order(): void {
		$keys = array_map( static fn( $a ) => $a['key'], fcpf_default_axes() );
		$this->assertSame(
			[ 'filter_cat', 'filter_brand', 'filter_caliber', 'filter_action', 'filter_era', 'filter_nra-grade', 'filter_instock', 'price' ],
			$keys
		);
	}

	public function test_condition_keeps_legacy_key_and_pa_condition(): void {
		$by_key = [];
		foreach ( fcpf_default_axes() as $a ) { $by_key[ $a['key'] ] = $a; }
		$this->assertArrayHasKey( 'filter_nra-grade', $by_key );
		$this->assertSame( 'pa_condition', $by_key['filter_nra-grade']['taxonomy'] );
	}

	public function test_price_is_null_taxonomy(): void {
		$by_key = [];
		foreach ( fcpf_default_axes() as $a ) { $by_key[ $a['key'] ] = $a; }
		$this->assertNull( $by_key['price']['taxonomy'] );
	}

	public function test_instock_is_null_taxonomy(): void {
		$by_key = [];
		foreach ( fcpf_default_axes() as $a ) { $by_key[ $a['key'] ] = $a; }
		$this->assertArrayHasKey( 'filter_instock', $by_key );
		$this->assertNull( $by_key['filter_instock']['taxonomy'] );
	}

	public function test_all_default_enabled(): void {
		foreach ( fcpf_default_axes() as $a ) {
			$this->assertTrue( $a['enabled'], "{$a['key']} should default enabled" );
		}
	}
}
