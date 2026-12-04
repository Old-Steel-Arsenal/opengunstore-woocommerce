<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( '__' ) ) { function __( $t, $d = null ) { return $t; } }
if ( ! defined( 'FCPF_PA_GRADE' ) ) { define( 'FCPF_PA_GRADE', 'pa_condition' ); }
if ( ! defined( 'FCPF_PA_ERA' ) )   { define( 'FCPF_PA_ERA', 'pa_era' ); }
if ( ! defined( 'FCPF_PA_ACTION' ) ){ define( 'FCPF_PA_ACTION', 'pa_action' ); }
if ( ! defined( 'FCPF_PA_CALIBER' ) ){ define( 'FCPF_PA_CALIBER', 'pa_caliber' ); }

require_once __DIR__ . '/../../../opengunstore/includes/filter/helpers.php';

final class SeedAxesTest extends TestCase {

	public function test_null_legacy_keeps_all_enabled(): void {
		$list = fcpf_build_seed_axes( fcpf_default_axes(), null );
		$this->assertCount( 8, $list );
		foreach ( $list as $a ) {
			$this->assertTrue( $a['enabled'], "{$a['key']} should stay enabled" );
		}
	}

	public function test_legacy_visibility_applied(): void {
		$visible = [ 'filter_cat', 'price' ]; // only these were shown
		$list    = fcpf_build_seed_axes( fcpf_default_axes(), $visible );
		$enabled = [];
		foreach ( $list as $a ) { $enabled[ $a['key'] ] = $a['enabled']; }
		$this->assertTrue( $enabled['filter_cat'] );
		$this->assertTrue( $enabled['price'] );
		$this->assertFalse( $enabled['filter_caliber'] );
		$this->assertFalse( $enabled['filter_nra-grade'] );
	}

	public function test_empty_legacy_array_disables_all(): void {
		$list = fcpf_build_seed_axes( fcpf_default_axes(), [] );
		foreach ( $list as $a ) {
			$this->assertFalse( $a['enabled'], "{$a['key']} should be disabled when legacy list is empty" );
		}
	}

	public function test_preserves_keys_and_taxonomies(): void {
		$list   = fcpf_build_seed_axes( fcpf_default_axes(), null );
		$by_key = [];
		foreach ( $list as $a ) { $by_key[ $a['key'] ] = $a; }
		$this->assertSame( 'pa_condition', $by_key['filter_nra-grade']['taxonomy'] );
		$this->assertNull( $by_key['price']['taxonomy'] );
	}
}
