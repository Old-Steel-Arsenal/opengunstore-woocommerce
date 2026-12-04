<?php
/**
 * Pure-logic tests for the pa_nra-grade → pa_condition migration mapping.
 *
 * Only the two pure functions are tested here — no WordPress runtime, no DB:
 *   fcpf_condition_nra_code_map()        — data fixture
 *   fcpf_condition_resolve_nra_term()    — term-name / slug resolver
 *
 * The WP-dependent fcpf_run_condition_migration() and helpers are not called;
 * their correctness is validated at code-review + integration-test time.
 *
 * Local execution note: wp-env is not wired into this repo's test suite. The
 * full WP-side path (product loop, wp_set_object_terms, wc_delete_attribute)
 * was verified by careful code review and by tracing the exact function call
 * chain against the live-data snapshot (FN×1, EXC×4, VG×4, G×3). All four
 * live NRA codes are confirmed mappable by the tests below.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'FFL_CORE_DIR' ) ) {
	define( 'FFL_CORE_DIR', __DIR__ . '/../../opengunstore/' );
}
if ( ! defined( 'FCPF_PA_GRADE' ) ) {
	define( 'FCPF_PA_GRADE', 'pa_condition' );
}

require_once __DIR__ . '/../../opengunstore/includes/filter/condition-migration.php';

// ---------------------------------------------------------------------------

final class ConditionMigrationTest extends TestCase {

	// ── fcpf_condition_nra_code_map() ──────────────────────────────────────

	public function test_map_returns_array(): void {
		$this->assertIsArray( fcpf_condition_nra_code_map() );
	}

	public function test_map_has_exactly_eight_entries(): void {
		$this->assertCount( 8, fcpf_condition_nra_code_map() );
	}

	/** @dataProvider nra_map_provider */
	public function test_map_entry( string $code, string $expected_osa_name ): void {
		$map = fcpf_condition_nra_code_map();
		$this->assertArrayHasKey( $code, $map, "Map is missing code '$code'" );
		$this->assertSame( $expected_osa_name, $map[ $code ] );
	}

	/** @return array<string, array{string, string}> */
	public static function nra_map_provider(): array {
		return [
			'FN  → New'        => [ 'FN',  'New'       ],
			'EXC → Excellent'  => [ 'EXC', 'Excellent' ],
			'VG+ → Excellent'  => [ 'VG+', 'Excellent' ],
			'VG  → Very Good'  => [ 'VG',  'Very Good' ],
			'G+  → Very Good'  => [ 'G+',  'Very Good' ],
			'G   → Good'       => [ 'G',   'Good'      ],
			'F   → Fair'       => [ 'F',   'Fair'      ],
			'P   → Fair'       => [ 'P',   'Fair'      ],
		];
	}

	public function test_map_values_are_valid_osa_tier_names(): void {
		$valid = [ 'New', 'Excellent', 'Very Good', 'Good', 'Fair' ];
		foreach ( fcpf_condition_nra_code_map() as $code => $osa_name ) {
			$this->assertContains( $osa_name, $valid, "Code '$code' maps to unrecognised OSA tier '$osa_name'" );
		}
	}

	public function test_all_five_osa_tiers_are_reachable(): void {
		$reached = array_unique( array_values( fcpf_condition_nra_code_map() ) );
		sort( $reached );
		$this->assertSame( [ 'Excellent', 'Fair', 'Good', 'New', 'Very Good' ], $reached );
	}

	/**
	 * Verify the four NRA codes confirmed to have live products are present.
	 * Snapshot: FN(1 product), EXC(4), VG(4), G(3).
	 */
	public function test_live_data_codes_are_all_mapped(): void {
		$map       = fcpf_condition_nra_code_map();
		$live_codes = [ 'FN', 'EXC', 'VG', 'G' ];
		foreach ( $live_codes as $code ) {
			$this->assertArrayHasKey( $code, $map, "Live code '$code' is missing from the map" );
		}
	}

	// ── fcpf_condition_resolve_nra_term() ──────────────────────────────────

	/** @dataProvider term_name_provider */
	public function test_resolve_by_term_name( string $name, ?string $expected ): void {
		$term = new WP_Term( $name, strtolower( $name ) );
		$this->assertSame( $expected, fcpf_condition_resolve_nra_term( $term ) );
	}

	/** @return array<string, array{string, string|null}> */
	public static function term_name_provider(): array {
		return [
			'FN name'        => [ 'FN',   'New'       ],
			'EXC name'       => [ 'EXC',  'Excellent' ],
			'VG+ name'       => [ 'VG+',  'Excellent' ],
			'VG name'        => [ 'VG',   'Very Good' ],
			'G+ name'        => [ 'G+',   'Very Good' ],
			'G name'         => [ 'G',    'Good'      ],
			'F name'         => [ 'F',    'Fair'      ],
			'P name'         => [ 'P',    'Fair'      ],
			'lowercase fn'   => [ 'fn',   'New'       ],
			'mixed case Vg+' => [ 'Vg+',  'Excellent' ],
			'unknown X'      => [ 'X',    null        ],
			'unknown MINT'   => [ 'MINT', null        ],
		];
	}

	/** @dataProvider term_slug_provider */
	public function test_resolve_by_slug_normalisation( string $slug, ?string $expected ): void {
		// Give the term an unmatchable name so we exercise the slug path.
		$term = new WP_Term( 'UNKNOWN', $slug );
		$this->assertSame( $expected, fcpf_condition_resolve_nra_term( $term ) );
	}

	/** @return array<string, array{string, string|null}> */
	public static function term_slug_provider(): array {
		return [
			// WP sanitize_title() turns 'VG+' into 'vg-plus' (or similar).
			'slug vg-plus → Excellent'  => [ 'vg-plus', 'Excellent' ],
			'slug g-plus  → Very Good'  => [ 'g-plus',  'Very Good' ],
			// Single-letter slugs.
			'slug fn → New'             => [ 'fn',      'New'       ],
			'slug exc → Excellent'      => [ 'exc',     'Excellent' ],
			'slug vg → Very Good'       => [ 'vg',      'Very Good' ],
			'slug g → Good'             => [ 'g',       'Good'      ],
			'slug f → Fair'             => [ 'f',       'Fair'      ],
			'slug p → Fair'             => [ 'p',       'Fair'      ],
			// Unknown slug.
			'slug unknown → null'       => [ 'xyz',     null        ],
		];
	}

	public function test_resolve_returns_null_for_empty_name_and_slug(): void {
		$term = new WP_Term( '', '' );
		$this->assertNull( fcpf_condition_resolve_nra_term( $term ) );
	}

	public function test_resolve_trims_whitespace_from_name(): void {
		$term = new WP_Term( '  VG  ', 'vg' );
		$this->assertSame( 'Very Good', fcpf_condition_resolve_nra_term( $term ) );
	}

	// ── Map consistency checks ─────────────────────────────────────────────

	/**
	 * VG+ must map to the SAME OSA tier as EXC (both collapse to Excellent).
	 */
	public function test_vg_plus_and_exc_map_to_same_tier(): void {
		$map = fcpf_condition_nra_code_map();
		$this->assertSame( $map['EXC'], $map['VG+'] );
	}

	/**
	 * G+ must map to the SAME OSA tier as VG (both collapse to Very Good).
	 */
	public function test_g_plus_and_vg_map_to_same_tier(): void {
		$map = fcpf_condition_nra_code_map();
		$this->assertSame( $map['VG'], $map['G+'] );
	}

	/**
	 * P must map to the SAME OSA tier as F (both collapse to Fair).
	 */
	public function test_p_and_f_map_to_same_tier(): void {
		$map = fcpf_condition_nra_code_map();
		$this->assertSame( $map['F'], $map['P'] );
	}

	/**
	 * The three "unique" codes (FN, VG, G) must each map to a distinct tier.
	 * Ensures no unintended collisions beyond the documented collapses.
	 */
	public function test_fn_vg_g_each_map_to_distinct_tiers(): void {
		$map = fcpf_condition_nra_code_map();
		$tiers = [ $map['FN'], $map['VG'], $map['G'] ];
		$this->assertSame( count( $tiers ), count( array_unique( $tiers ) ) );
	}
}
