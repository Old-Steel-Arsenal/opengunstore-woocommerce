<?php
/**
 * Pure unit tests for FflCore\EmailStyles — no WP runtime.
 * WC/WP doubles come from tests/bootstrap.php.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-email-styles.php';

use FflCore\EmailStyles;

final class EmailStylesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_global_settings'] = array();
		ffl_test_reset_hooks();
	}

	private function palette( array $theme, array $custom = array() ): void {
		$shape = array(
			'default' => array(
				array( 'slug' => 'ink', 'color' => '#WRONG1' ),
				array( 'slug' => 'black', 'color' => '#000000' ),
			),
		);
		$shape['theme'] = $theme;
		if ( $custom ) {
			$shape['custom'] = $custom;
		}
		$GLOBALS['__ffl_test_global_settings'] = $shape;
	}

	public function test_falls_back_to_constants_when_no_palette(): void {
		$t = EmailStyles::tokens();
		$this->assertSame( '#0A0A0A', $t['ink'] );
		$this->assertSame( '#5A5A5A', $t['steel-1'] );
		$this->assertSame( '#8A8A8A', $t['steel-2'] );
		$this->assertSame( '#D9D9D9', $t['paper-edge'] );
		$this->assertSame( '#EFEFEF', $t['paper-tint'] );
		$this->assertSame( '#FFFFFF', $t['paper'] );
	}

	public function test_reads_theme_origin(): void {
		$this->palette( array( array( 'slug' => 'ink', 'color' => '#111111' ) ) );
		$this->assertSame( '#111111', EmailStyles::tokens()['ink'] );
	}

	public function test_custom_origin_overrides_theme(): void {
		$this->palette(
			array( array( 'slug' => 'ink', 'color' => '#111111' ) ),
			array( array( 'slug' => 'ink', 'color' => '#222222' ) )
		);
		$this->assertSame( '#222222', EmailStyles::tokens()['ink'] );
	}

	public function test_default_origin_is_ignored(): void {
		// 'default' carries WordPress's own slugs; letting it through would
		// shadow the brand palette.
		$this->palette( array() );
		$this->assertSame( '#0A0A0A', EmailStyles::tokens()['ink'] );
	}

	public function test_partial_palette_falls_back_per_slug(): void {
		$this->palette( array( array( 'slug' => 'ink', 'color' => '#111111' ) ) );
		$t = EmailStyles::tokens();
		$this->assertSame( '#111111', $t['ink'] );
		$this->assertSame( '#D9D9D9', $t['paper-edge'] );
	}

	public function test_unknown_slugs_are_not_admitted(): void {
		$this->palette( array( array( 'slug' => 'hot-pink', 'color' => '#FF69B4' ) ) );
		$this->assertSame( array( 'ink', 'steel-1', 'steel-2', 'paper-edge', 'paper-tint', 'paper' ), array_keys( EmailStyles::tokens() ) );
	}

	public function test_empty_color_does_not_overwrite(): void {
		$this->palette( array( array( 'slug' => 'ink', 'color' => '' ) ) );
		$this->assertSame( '#0A0A0A', EmailStyles::tokens()['ink'] );
	}

	// --- registration -------------------------------------------------------

	public function test_registers_on_email_styles_at_priority_20(): void {
		( new EmailStyles() )->register();
		$row = ffl_test_hook( 'woocommerce_email_styles', 'append' );
		$this->assertNotNull( $row );
		$this->assertSame( 20, $row['priority'] );
	}

	public function test_append_preserves_incoming_css(): void {
		$out = EmailStyles::append( '.wc-original { color: red; }' );
		$this->assertStringContainsString( '.wc-original { color: red; }', $out );
		$this->assertStringContainsString( '.email-logo-text', $out );
	}

	// --- stylesheet ---------------------------------------------------------

	public function test_armed_radius_overrides_carry_important(): void {
		// WooCommerce arms these two at email-styles.php:124 and :129; cascade
		// order alone cannot beat !important.
		$css = EmailStyles::css();
		$this->assertMatchesRegularExpression( '/#template_container\s*\{[^}]*border-radius:\s*0\s*!important/s', $css );
		$this->assertMatchesRegularExpression( '/#template_header\s*\{[^}]*border-radius:\s*0\s*!important/s', $css );
	}

	public function test_unarmed_rules_do_not_use_important(): void {
		$css = EmailStyles::css();
		$this->assertSame( 2, substr_count( $css, '!important' ) );
	}

	public function test_token_resolution_still_covers_all_six(): void {
		// The resolver's contract is all six brand slugs, whether or not the
		// stylesheet happens to use each one.
		$this->assertSame(
			array( 'ink', 'steel-1', 'steel-2', 'paper-edge', 'paper-tint', 'paper' ),
			array_keys( EmailStyles::tokens() )
		);
	}

	public function test_stylesheet_carries_the_tokens_it_uses(): void {
		$css = EmailStyles::css();
		foreach ( array( '#0A0A0A', '#5A5A5A', '#D9D9D9', '#FFFFFF' ) as $hex ) {
			$this->assertStringContainsString( $hex, $css );
		}
	}

	public function test_steel_2_is_never_used_on_paper(): void {
		// #8A8A8A on #FFFFFF is 3.45:1 and fails WCAG AA. Every surface in this
		// stylesheet sits on paper, so the token must not appear at all. It is a
		// dark-background colour. This guards a real regression: the footer once
		// shipped at 3.45:1, down from ink's 19.8:1.
		$this->assertStringNotContainsString( '#8A8A8A', EmailStyles::css() );
	}

	public function test_paper_tint_is_no_longer_used(): void {
		// The address block dropped its fill; the tint's border was invisible
		// against it. Kept as a token, unused in email.
		$this->assertStringNotContainsString( '#EFEFEF', EmailStyles::css() );
	}

	public function test_stylesheet_carries_both_font_stacks(): void {
		$css = EmailStyles::css();
		$this->assertStringContainsString( "'Archivo', 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif", $css );
		$this->assertStringContainsString( "'IBM Plex Mono', ui-monospace, Menlo, Consolas, monospace", $css );
	}

	public function test_stylesheet_follows_theme_tokens(): void {
		$this->palette( array( array( 'slug' => 'ink', 'color' => '#123456' ) ) );
		$this->assertStringContainsString( '#123456', EmailStyles::css() );
	}

	public function test_declares_light_color_scheme(): void {
		$this->assertStringContainsString( 'color-scheme: light', EmailStyles::css() );
	}

	public function test_covers_every_designed_surface(): void {
		$css = EmailStyles::css();
		foreach ( array(
			'#inner_wrapper',
			'#template_container',
			'#template_header',
			'.email-logo-text',
			'#header_wrapper h1',
			'#body_content p',
			'#template_header_image',
			'.email-order-details thead th',
			'.order-totals-total',
			'.address',
			'.address-title',
			'#template_footer',
		) as $selector ) {
			$this->assertStringContainsString( $selector, $css );
		}
	}

	public function test_stylesheet_defines_the_shipment_card(): void {
		$css = EmailStyles::css();
		foreach ( array(
			'.osa-ship',
			'.osa-ship__head',
			'.osa-ship__count',
			'.osa-ship__block',
			'.osa-ship__foot',
			'.osa-ship__k',
			'.osa-ship__v',
			'.osa-ship__sub',
			'.osa-ship__num',
			'.osa-ship__cta-cell',
			'.osa-ship__cta-a',
			'.osa-ship__link',
		) as $class ) {
			$this->assertStringContainsString( $class, $css );
		}
	}

	public function test_retired_card_classes_are_gone(): void {
		$css = EmailStyles::css();
		$this->assertStringNotContainsString( '.osa-ship__row', $css );
		$this->assertStringNotContainsString( '.osa-ship__v--mono', $css );
	}

	// --- regression guards for defects found by rendering ---------------------

	public function test_order_table_label_idiom_is_scoped_to_thead(): void {
		// The downloads table puts the product NAME in a <tbody> <th>. An
		// unscoped `th` rule rendered it as a 10px tracked mono label.
		$css = EmailStyles::css();
		$this->assertStringContainsString( 'table.email-order-details thead th', $css );
		$this->assertStringNotContainsString( "details th {", $css );
	}

	public function test_h3_rule_declares_no_dead_size_or_weight(): void {
		// email-order-items.php:73 emits <h3 style='font-size: inherit;
		// font-weight: inherit;'>. An inline style attribute beats any
		// stylesheet rule, so declaring these on the h3 would be dead code --
		// the size has to come from the cell the h3 inherits from.
		$css = EmailStyles::css();
		preg_match( '/table\.email-order-details h3 \{([^}]*)\}/s', $css, $m );
		$this->assertNotEmpty( $m );
		$this->assertStringNotContainsString( 'font-size', $m[1] );
		$this->assertStringNotContainsString( 'font-weight', $m[1] );
		$this->assertMatchesRegularExpression( '/tr\.order_item td \{[^}]*font-size: 15px/s', $css );
	}

	public function test_footer_credit_clears_its_own_border(): void {
		// WooCommerce's #template_footer #credit is (2,0,0) and outranks the
		// #template_footer td rule, so the border landed on the container edge.
		$this->assertMatchesRegularExpression(
			'/#template_footer #credit \{[^}]*border-top: 0/s',
			EmailStyles::css()
		);
	}

	public function test_last_card_block_has_no_bottom_hairline(): void {
		$this->assertMatchesRegularExpression(
			'/td\.osa-ship__block--last \{[^}]*border-bottom: 0/s',
			EmailStyles::css()
		);
	}

	public function test_product_names_get_a_family_but_never_uppercase(): void {
		// Dropping the blanket h3 rule fixed the uppercasing but gave up
		// font-family with it, leaving product names in Helvetica Neue while
		// everything around them was Archivo.
		$css = EmailStyles::css();
		$this->assertMatchesRegularExpression(
			'/table\.email-order-details h3 \{[^}]*font-family: \x27Archivo\x27/s',
			$css
		);
		$this->assertMatchesRegularExpression(
			'/table\.email-order-details h3 \{[^}]*text-transform: none/s',
			$css
		);
	}

	public function test_row_hairlines_are_scoped_to_item_rows(): void {
		// A blanket td rule also hit nested .order-item-data cells and every
		// totals row, leaving orphaned hairlines around the totals.
		$css = EmailStyles::css();
		$this->assertStringContainsString( 'tr.order_item td', $css );
		$this->assertStringContainsString( 'table.order-item-data td', $css );
	}
}
