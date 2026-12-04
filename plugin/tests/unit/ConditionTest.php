<?php
/**
 * Pure data-structure tests for FflCore\Catalog\Condition.
 *
 * No WordPress runtime — no wp_insert_term, no DB, no hooks are invoked.
 * Tests assert only against the TAXONOMY constant and the TERMS array so
 * any accidental edit to the OSA grade definitions is caught immediately.
 */
declare( strict_types=1 );

use FflCore\Catalog\Condition;
use PHPUnit\Framework\TestCase;

final class ConditionTest extends TestCase {

	// -------------------------------------------------------------------------
	// Taxonomy constant
	// -------------------------------------------------------------------------

	public function test_taxonomy_constant_is_pa_condition(): void {
		$this->assertSame( 'pa_condition', Condition::TAXONOMY );
	}

	// -------------------------------------------------------------------------
	// TERMS shape
	// -------------------------------------------------------------------------

	public function test_terms_has_exactly_five_entries(): void {
		$this->assertCount( 5, Condition::TERMS );
	}

	public function test_each_term_has_name_and_meta_keys(): void {
		foreach ( Condition::TERMS as $i => $term ) {
			$this->assertArrayHasKey( 'name', $term, "Term index {$i} is missing 'name'" );
			$this->assertArrayHasKey( 'meta', $term, "Term index {$i} is missing 'meta'" );
			$this->assertIsString( $term['name'], "Term index {$i} 'name' must be a string" );
			$this->assertIsArray( $term['meta'],  "Term index {$i} 'meta' must be an array" );
		}
	}

	public function test_each_term_meta_has_all_required_keys(): void {
		$required = [
			'osa_grade_full_label',
			'osa_grade_pct',
			'osa_grade_pct_min',
			'osa_grade_pct_max',
			'osa_grade_order',
		];

		foreach ( Condition::TERMS as $i => $term ) {
			foreach ( $required as $key ) {
				$this->assertArrayHasKey(
					$key,
					$term['meta'],
					"Term '{$term['name']}' (index {$i}) meta is missing '{$key}'"
				);
			}
		}
	}

	// -------------------------------------------------------------------------
	// Ordering — osa_grade_order must be exactly 0, 1, 2, 3, 4
	// -------------------------------------------------------------------------

	public function test_osa_grade_order_values_are_zero_through_four(): void {
		$orders = array_map(
			static fn( $t ) => $t['meta']['osa_grade_order'],
			Condition::TERMS
		);
		sort( $orders );
		$this->assertSame( [ 0, 1, 2, 3, 4 ], $orders, 'osa_grade_order values must be 0–4 with no duplicates or gaps' );
	}

	// -------------------------------------------------------------------------
	// Per-term data — exact values from the OSA standard table
	// -------------------------------------------------------------------------

	/**
	 * @dataProvider terms_data_provider
	 */
	public function test_term_data_matches_osa_spec(
		string $name,
		string $full_label,
		int $pct,
		int $pct_min,
		int $pct_max,
		int $order
	): void {
		$found = null;
		foreach ( Condition::TERMS as $term ) {
			if ( $term['name'] === $name ) {
				$found = $term;
				break;
			}
		}

		$this->assertNotNull( $found, "Term '{$name}' not found in Condition::TERMS" );
		$meta = $found['meta'];

		$this->assertSame( $full_label, $meta['osa_grade_full_label'], "{$name}: osa_grade_full_label mismatch" );
		$this->assertSame( $pct,        $meta['osa_grade_pct'],        "{$name}: osa_grade_pct mismatch" );
		$this->assertSame( $pct_min,    $meta['osa_grade_pct_min'],    "{$name}: osa_grade_pct_min mismatch" );
		$this->assertSame( $pct_max,    $meta['osa_grade_pct_max'],    "{$name}: osa_grade_pct_max mismatch" );
		$this->assertSame( $order,      $meta['osa_grade_order'],      "{$name}: osa_grade_order mismatch" );
	}

	/** @return array<string, array{string, string, int, int, int, int}> */
	public static function terms_data_provider(): array {
		return [
			//  name          full_label    pct  min   max  order
			'New'       => [ 'New',       'New',       95,  90, 100, 0 ],
			'Excellent' => [ 'Excellent', 'Excellent', 82,  75,  89, 1 ],
			'Very Good' => [ 'Very Good', 'Very Good', 67,  60,  74, 2 ],
			'Good'      => [ 'Good',      'Good',      50,  40,  60, 3 ],
			'Fair'      => [ 'Fair',      'Fair',      30,   0,  39, 4 ],
		];
	}

	// -------------------------------------------------------------------------
	// Band coverage — union must span 0–100 with no uncovered integers
	// -------------------------------------------------------------------------

	public function test_bands_cover_zero_to_one_hundred(): void {
		$mins = array_column( array_column( Condition::TERMS, 'meta' ), 'osa_grade_pct_min' );
		$maxs = array_column( array_column( Condition::TERMS, 'meta' ), 'osa_grade_pct_max' );

		$this->assertSame( 0,   min( $mins ), 'Lowest band must start at 0%' );
		$this->assertSame( 100, max( $maxs ), 'Highest band must reach 100%' );
	}

	public function test_bands_are_contiguous_with_no_gaps(): void {
		// Sort a copy of TERMS from highest grade (order=0) to lowest (order=4).
		$terms = Condition::TERMS;
		usort( $terms, static fn( $a, $b ) => $a['meta']['osa_grade_order'] <=> $b['meta']['osa_grade_order'] );

		/*
		 * For each adjacent pair (higher, lower), assert there is no uncovered
		 * integer between them: lower.max + 1 must be >= higher.min.
		 *
		 * Overlap at the boundary is intentional per the OSA spec
		 * (Good max=60 and Very Good min=60 share that boundary) and is
		 * explicitly allowed here.
		 */
		for ( $i = 0; $i < count( $terms ) - 1; $i++ ) {
			$higher = $terms[ $i ]['meta'];
			$lower  = $terms[ $i + 1 ]['meta'];

			$this->assertGreaterThanOrEqual(
				$higher['osa_grade_pct_min'],
				$lower['osa_grade_pct_max'] + 1,
				sprintf(
					'Gap detected: grade-order %d (min=%d) is not adjacent to grade-order %d (max=%d)',
					$higher['osa_grade_order'],
					$higher['osa_grade_pct_min'],
					$lower['osa_grade_order'],
					$lower['osa_grade_pct_max']
				)
			);
		}
	}

	public function test_pct_midpoints_are_within_their_bands(): void {
		foreach ( Condition::TERMS as $term ) {
			$meta = $term['meta'];
			$this->assertGreaterThanOrEqual(
				$meta['osa_grade_pct_min'],
				$meta['osa_grade_pct'],
				"{$term['name']}: osa_grade_pct is below osa_grade_pct_min"
			);
			$this->assertLessThanOrEqual(
				$meta['osa_grade_pct_max'],
				$meta['osa_grade_pct'],
				"{$term['name']}: osa_grade_pct exceeds osa_grade_pct_max"
			);
		}
	}

	// -------------------------------------------------------------------------
	// condition-scale block: ungraded product renders nothing
	// -------------------------------------------------------------------------

	public function test_resolve_active_grade_is_empty_when_ungraded(): void {
		$this->assertSame( '', Condition::resolve_active_grade( '', null ) );
		$this->assertSame( '', Condition::resolve_active_grade( '  ', '' ) );
	}

	public function test_resolve_active_grade_rejects_non_tier_names(): void {
		$this->assertSame( '', Condition::resolve_active_grade( '', 'Refurbished' ) );
		$this->assertSame( '', Condition::resolve_active_grade( 'mint', 'Excellent' ), 'a bad attribute wins, then fails' );
	}

	public function test_resolve_active_grade_prefers_attribute_then_term(): void {
		$this->assertSame( 'VERY GOOD', Condition::resolve_active_grade( 'very good', 'Fair' ) );
		$this->assertSame( 'EXCELLENT', Condition::resolve_active_grade( '', 'Excellent' ) );
	}
}
