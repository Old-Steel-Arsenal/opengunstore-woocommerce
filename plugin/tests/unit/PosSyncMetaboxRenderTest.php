<?php
/**
 * The product-page POS box: two labelled directions, each confirmed in the page
 * (never window.confirm), the SKU read from the server-side product.
 *
 * The AJAX boundary is PosSyncHandlerTest; this is only what the box shows.
 */

declare( strict_types=1 );

use FflCore\PosSyncMetabox;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) {
		return $GLOBALS['__ffl_test_products'][ (int) $id ] ?? false;
	}
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $v ): int { return abs( (int) $v ); }
}

require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../opengunstore/includes/dropship/class-console-proxy.php';
require_once __DIR__ . '/../../opengunstore/admin/class-pos-sync-metabox.php';

final class PosSyncMetaboxRenderTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_products'] = array();
	}

	private function render( string $sku ): string {
		$GLOBALS['__ffl_test_products'][7] = new class( $sku ) {
			public function __construct( private string $sku ) {}
			public function get_sku(): string { return $this->sku; }
		};
		ob_start();
		( new PosSyncMetabox() )->render( new \WP_Post( 7, 'product' ) );
		return (string) ob_get_clean();
	}

	public function test_a_product_without_a_sku_gets_no_buttons(): void {
		$html = $this->render( '' );

		$this->assertStringContainsString( 'no SKU', $html );
		$this->assertStringNotContainsString( 'data-direction', $html );
	}

	public function test_both_directions_are_labelled_and_carry_their_own_confirmation(): void {
		$html = $this->render( 'AR15::SN-1' );

		$this->assertSame( 2, substr_count( $html, 'data-direction=' ) );
		$this->assertStringContainsString( 'data-direction="pos_to_woo"', $html );
		$this->assertStringContainsString( 'data-direction="woo_to_pos"', $html );
		$this->assertStringContainsString( 'Overwrite this product with POS data', $html );
		$this->assertStringContainsString( 'Overwrite POS with this product', $html );

		// Direction and consequence in each dialog; "cannot be undone" in both.
		$this->assertStringContainsString( 'data-title="Overwrite this product with the POS record?"', $html );
		$this->assertStringContainsString( 'data-title="Overwrite the POS record with this product?"', $html );
		$this->assertSame( 2, substr_count( $html, 'This cannot be undone.' ) );
		$this->assertStringContainsString( 'Edits made in wp-admin will be lost.', $html );
		$this->assertStringContainsString( 'Photo captions are not carried over.', $html );
	}

	public function test_confirmation_is_an_in_page_dialog_not_a_browser_prompt(): void {
		$html = $this->render( 'AR15::SN-1' );

		$this->assertStringContainsString( '<dialog id="ffl-pos-sync-dialog"', $html );
		$this->assertStringContainsString( 'showModal()', $html );
		$this->assertStringNotContainsString( 'confirm(', $html );
	}

	public function test_the_full_width_button_rule_does_not_reach_the_dialog_buttons(): void {
		$html = $this->render( 'AR15::SN-1' );

		$this->assertStringContainsString( '#ffl-pos-sync-box > .button {', $html );
		$this->assertStringNotContainsString( '#ffl-pos-sync-box .button', $html );
	}

	public function test_the_sku_shown_is_the_server_side_one_and_the_old_help_line_is_gone(): void {
		$html = $this->render( 'AR15::SN-1' );

		$this->assertStringContainsString( '<code>AR15::SN-1</code>', $html );
		$this->assertStringNotContainsString( 'Both actions overwrite data', $html );
	}
}
