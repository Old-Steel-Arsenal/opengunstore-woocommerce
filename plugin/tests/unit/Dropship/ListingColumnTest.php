<?php
/**
 * Products-list Fulfilment column (spec §34).
 *
 * The column renders the `_osa_fulfillment_mode` meta the POS listing push
 * stamps. Three honest states plus one:
 *
 *   - "" (no meta)  → dash — NOT a dropship listing. "Not a listing" and
 *     "ships from the store" must never look alike;
 *   - "Direct"      → the drop-ship badge;
 *   - "To Store"    → the store badge;
 *   - anything else → rendered VERBATIM (escaped) — an unknown mode is
 *     contract drift and should be seen, not normalised away.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-listing-column.php';

use FflCore\Dropship\ListingColumn;

final class ListingColumnTest extends TestCase {

	// ------------------------------------------------------------ markup_for

	public function test_direct_renders_the_dropship_badge(): void {
		$html = ListingColumn::markup_for( 'Direct' );
		$this->assertStringContainsString( 'Drop-ship', $html );
		$this->assertStringContainsString( 'Drop-shipped by the distributor', $html );
	}

	public function test_to_store_renders_the_store_badge(): void {
		$html = ListingColumn::markup_for( 'To Store' );
		$this->assertStringContainsString( 'To Store', $html );
		$this->assertStringContainsString( 'ships from the store', $html );
	}

	public function test_no_meta_is_a_dash_not_a_badge(): void {
		$html = ListingColumn::markup_for( '' );
		$this->assertStringContainsString( '—', $html );
		$this->assertStringNotContainsString( 'Drop-ship', $html );
	}

	public function test_whitespace_only_meta_is_a_dash_too(): void {
		$this->assertStringContainsString( '—', ListingColumn::markup_for( '   ' ) );
	}

	public function test_an_unknown_mode_is_shown_verbatim_not_hidden(): void {
		$html = ListingColumn::markup_for( 'FDS Hold?' );
		$this->assertStringContainsString( 'FDS Hold?', $html );
	}

	public function test_an_unknown_mode_is_escaped(): void {
		$html = ListingColumn::markup_for( '<script>alert(1)</script>' );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_the_two_badges_are_visually_distinct(): void {
		// Colour is the fast read; the title text is the accessible one. Both
		// must differ between the two states.
		$direct = ListingColumn::markup_for( 'Direct' );
		$store  = ListingColumn::markup_for( 'To Store' );
		$this->assertNotSame( $direct, $store );
		$this->assertStringNotContainsString( 'ships from the store', $direct );
	}

	// ------------------------------------------------------------ add_column

	public function test_column_lands_after_ffl_cores_own_flags_column(): void {
		$in  = array( 'cb' => '<input/>', 'name' => 'Name',
			'ffl_core_flags' => 'FFL/Ammo', 'price' => 'Price' );
		$out = ( new ListingColumn() )->add_column( $in );
		$this->assertSame(
			array( 'cb', 'name', 'ffl_core_flags', ListingColumn::COLUMN, 'price' ),
			array_keys( $out ) );
	}

	public function test_column_falls_back_to_after_name(): void {
		$in  = array( 'cb' => '<input/>', 'name' => 'Name', 'price' => 'Price' );
		$out = ( new ListingColumn() )->add_column( $in );
		$this->assertSame(
			array( 'cb', 'name', ListingColumn::COLUMN, 'price' ),
			array_keys( $out ) );
	}

	public function test_column_is_appended_when_no_anchor_exists(): void {
		// A filtered-down column set must still get the badge, not lose it.
		$out = ( new ListingColumn() )->add_column( array( 'sku' => 'SKU' ) );
		$this->assertArrayHasKey( ListingColumn::COLUMN, $out );
	}

	public function test_existing_columns_survive_untouched(): void {
		$in  = array( 'cb' => 'x', 'name' => 'Name', 'price' => 'Price' );
		$out = ( new ListingColumn() )->add_column( $in );
		foreach ( $in as $key => $label ) {
			$this->assertSame( $label, $out[ $key ] );
		}
	}
}
