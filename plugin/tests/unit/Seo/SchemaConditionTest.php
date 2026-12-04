<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Schema;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for the itemCondition mapping bug: a graded item was always
 * tagged UsedCondition, mislabeling NEW products (e.g. a new Glock) as used.
 */
final class SchemaConditionTest extends TestCase {

	public function test_new_maps_to_new_condition(): void {
		$this->assertSame( 'https://schema.org/NewCondition', Schema::item_condition_uri( 'New' ) );
		$this->assertSame( 'https://schema.org/NewCondition', Schema::item_condition_uri( '  new ' ) );
		$this->assertSame( 'https://schema.org/NewCondition', Schema::item_condition_uri( 'Brand New' ) );
	}

	public function test_graded_used_grades_map_to_used_condition(): void {
		foreach ( array( 'Excellent', 'Very Good', 'Good', 'Fair', 'Like New', 'Used' ) as $grade ) {
			$this->assertSame(
				'https://schema.org/UsedCondition',
				Schema::item_condition_uri( $grade ),
				$grade
			);
		}
	}

	public function test_refurbished_and_damaged(): void {
		$this->assertSame( 'https://schema.org/RefurbishedCondition', Schema::item_condition_uri( 'Refurbished' ) );
		$this->assertSame( 'https://schema.org/DamagedCondition', Schema::item_condition_uri( 'Damaged' ) );
	}

	public function test_ungraded_firearm_omits_item_condition(): void {
		$this->assertNull( Schema::resolve_item_condition( null, true ) );
		$this->assertNull( Schema::resolve_item_condition( '', true ) );
	}

	public function test_ungraded_non_firearm_keeps_new_condition(): void {
		$this->assertSame( 'https://schema.org/NewCondition', Schema::resolve_item_condition( null, false ) );
	}

	public function test_graded_maps_to_uri_regardless_of_firearm_flag(): void {
		$this->assertSame( 'https://schema.org/UsedCondition', Schema::resolve_item_condition( 'Excellent', true ) );
		$this->assertSame( 'https://schema.org/NewCondition', Schema::resolve_item_condition( 'New', true ) );
		$this->assertSame( 'https://schema.org/UsedCondition', Schema::resolve_item_condition( 'Good', false ) );
	}

	// -------------------------------------------------------------------------
	// Schema::product(): the call-site wiring (antiques are guns too)
	// -------------------------------------------------------------------------

	protected function tearDown(): void {
		unset( $GLOBALS['osa_bc'], $GLOBALS['ffl_test_post_meta'] );
	}

	/** @param array<string,string> $meta Product meta; post meta mirrors it. */
	private function product_offer_condition( array $meta ): ?string {
		$product = new SchemaConditionFakeProduct( 77, $meta );
		$GLOBALS['ffl_test_post_meta'][77] = $meta;

		$out = Schema::product(
			array( 'brand' => 'x', 'offers' => array( array( '@type' => 'Offer', 'price' => '10' ) ) ),
			$product
		);
		return $out['offers'][0]['itemCondition'] ?? null;
	}

	public function test_ungraded_firearm_gets_no_item_condition(): void {
		$this->assertNull( $this->product_offer_condition( array( '_firearm_product' => 'yes' ) ) );
	}

	public function test_ungraded_antique_with_serial_is_still_a_gun(): void {
		// The POS pushes _firearm_product=no for pre-1899 antiques but the
		// per-serial post still carries _osa_serial.
		$this->assertNull(
			$this->product_offer_condition( array( '_firearm_product' => 'no', '_osa_serial' => 'A123' ) )
		);
	}

	public function test_ungraded_non_gun_keeps_new_condition(): void {
		$this->assertSame(
			'https://schema.org/NewCondition',
			$this->product_offer_condition( array( '_firearm_product' => 'no' ) )
		);
	}
}

class SchemaConditionFakeProduct extends WC_Product {
	/** @param array<string,string> $meta */
	public function __construct( private int $pid, private array $meta ) {}
	public function get_id() { return $this->pid; }
	public function get_attribute( $name ) { return ''; }
	public function get_meta( $key = '', $single = true ) { return $this->meta[ $key ] ?? ''; }
	public function is_in_stock() { return true; }
}
