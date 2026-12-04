<?php
/**
 * MAP Pricing → Rules (MapRules) and the email template (MapSettings).
 */
declare( strict_types=1 );

use FflCore\Catalog\MapRules;
use FflCore\Catalog\MapSettings;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/catalog/class-map-price.php';

final class MapRulesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array( 'admin_email' => 'owner@example.test' );
	}

	/** The same folding as osa_dropship pricing.brand_key (its docstring cases). */
	public function test_brand_key_folds_like_the_pos(): void {
		$this->assertSame( 'smith and wesson', MapRules::brand_key( '  Smith & Wesson ' ) );
		$this->assertSame( 'smith and wesson', MapRules::brand_key( 'SMITH AND  WESSON' ) );
		$this->assertSame( 's and w', MapRules::brand_key( 'S&W' ), 'spelling is never merged' );
		$this->assertSame( 'b and t', MapRules::brand_key( 'B&T' ) );
		$this->assertSame( 'sig sauer', MapRules::brand_key( 'Sig-Sauer' ) );
		$this->assertSame( 'and', MapRules::brand_key( ' & ' ) );
	}

	public function test_view_lists_the_given_brands_plus_pos_only_brands_and_drops_floor(): void {
		$view = MapRules::view(
			array(
				array( 'brand' => 'SUREFIRE', 'map_mode' => 'Email for price' ),
				array( 'brand' => 'Holosun', 'map_mode' => 'MAP is minimum price' ),
				array( 'brand' => 'Zev Technologies', 'map_mode' => 'Ignore' ),
				array( 'brand' => '', 'map_mode' => 'Call for price' ),
			),
			array( 'Magpul', 'Surefire', 'Holosun', 'surefire', 'SMITH & WESSON', 'Smith and Wesson' )
		);
		$this->assertSame( array( 'Holosun', 'Magpul', 'SMITH & WESSON', 'Surefire', 'Zev Technologies' ), array_column( $view['brands'], 'name' ), 'sorted; one entry per folded brand, the first spelling wins' );
		$this->assertSame( array( 'surefire' => 'email', 'zev technologies' => 'ignore' ), $view['assigned'], 'MAP-is-minimum-price and blank rows are no rule' );
	}

	/** A saved Always show in cart row must come back as a ticked box, or saving the page would drop it. */
	public function test_always_show_in_cart_rows_round_trip_through_the_page(): void {
		$rows = array( array( 'brand' => 'Walther', 'map_mode' => 'Always show in cart' ) );
		$view = MapRules::view( $rows, array() );
		$this->assertSame( array( 'walther' => 'always' ), $view['assigned'] );
		$this->assertSame( $rows, MapRules::rows_from_form( array( 'always' => array( 'Walther' ) ) )['rows'] );
		$this->assertNotSame( MapRules::fingerprint( array() ), MapRules::fingerprint( $rows ), 'a table with the rule differs from one without' );
	}

	public function test_rows_from_form_maps_panels_to_pos_modes(): void {
		$out = MapRules::rows_from_form(
			array(
				'email'  => array( 'Surefire', 'Surefire' ),
				'call'   => array( ' Magpul ' ),
				'cart'   => array(),
				'always' => array( 'Walther' ),
				'ignore' => array( 'Zev' ),
				'bogus'  => array( 'Glock' ),
			)
		);
		$this->assertSame( '', $out['error'] );
		$this->assertSame(
			array(
				array( 'brand' => 'Surefire', 'map_mode' => 'Email for price' ),
				array( 'brand' => 'Magpul', 'map_mode' => 'Call for price' ),
				array( 'brand' => 'Walther', 'map_mode' => 'Always show in cart' ),
				array( 'brand' => 'Zev', 'map_mode' => 'Ignore' ),
			),
			$out['rows']
		);
	}

	public function test_one_brand_in_two_rules_is_refused(): void {
		$out = MapRules::rows_from_form( array( 'email' => array( 'Smith & Wesson' ), 'call' => array( 'smith and wesson' ) ) );
		$this->assertSame( 'duplicate', $out['error'] );
		$this->assertSame( array(), $out['rows'] );
	}

	public function test_fingerprint_is_about_meaning_not_spelling(): void {
		$a = MapRules::fingerprint( array( array( 'brand' => 'Surefire', 'map_mode' => 'Email for price' ), array( 'brand' => 'Holosun', 'map_mode' => 'MAP is minimum price' ) ) );
		$b = MapRules::fingerprint( array( array( 'brand' => 'SUREFIRE ', 'map_mode' => 'Email for price' ) ) );
		$c = MapRules::fingerprint( array( array( 'brand' => 'Surefire', 'map_mode' => 'Call for price' ) ) );
		$this->assertSame( $a, $b, 'a MAP-is-minimum-price row and a respelled brand change nothing' );
		$this->assertNotSame( $a, $c );
		$this->assertSame( MapRules::fingerprint( array() ), MapRules::fingerprint( array( array( 'brand' => 'X', 'map_mode' => 'Floor' ) ) ), 'a row still carrying the old name is no rule either' );
	}

	// ─── MapSettings ──────────────────────────────────────────────────────────

	public function test_blank_text_options_fall_back_to_the_default(): void {
		$this->assertSame( 'Email for price', MapSettings::text( MapSettings::OPT_EMAIL_CTA ) );
		$GLOBALS['__ffl_test_options'][ MapSettings::OPT_EMAIL_CTA ] = '  ';
		$this->assertSame( 'Email for price', MapSettings::text( MapSettings::OPT_EMAIL_CTA ) );
		$this->assertSame( 'Email for price', MapSettings::submit_text(), 'the form button follows the label until set' );
		$GLOBALS['__ffl_test_options'][ MapSettings::OPT_EMAIL_SUBMIT ] = 'Request Price';
		$this->assertSame( 'Request Price', MapSettings::submit_text() );
	}

	private static function values( array $over = array() ): array {
		return $over + array( 'first_name' => 'Ann', 'last_name' => 'Lee', 'product_name' => 'Glock 19 "Gen5"', 'link' => 'https://example.test/cart/?add-to-cart=7', 'store_name' => 'OSA', 'image' => 'https://example.test/g19.jpg', 'phone' => '(254) 555-0100' );
	}

	public function test_render_email_escapes_everything_but_the_button(): void {
		$mail = MapSettings::render_email(
			"Price for {product_name}\r\nBcc: x@evil.test",
			'Hi {first_name}',
			"Hi {first_name} & co,\n{quick_link}\n{store_name}",
			'Add <now>',
			self::values( array( 'first_name' => '<script>' ) )
		);
		$this->assertSame( 'Price for Glock 19 "Gen5"  Bcc: x@evil.test', $mail['subject'], 'one line: no header injection' );
		$this->assertSame( 'Hi <script>', $mail['heading'], 'plain text; the frame escapes it' );
		$this->assertStringStartsWith( '<p style="margin:0 0 16px;">Hi &lt;script&gt; &amp; co,<br />', $mail['body'] );
		$this->assertStringContainsString( '<a href="https://example.test/cart/?add-to-cart=7"', $mail['body'] );
		$this->assertStringContainsString( '>Add &lt;now&gt;</a>', $mail['body'] );
		$this->assertStringEndsWith( 'OSA</p>', $mail['body'] );
	}

	/** The approved layout: paragraphs, the item row, the button, then the grey fine print. */
	public function test_default_template_lays_out_like_the_design(): void {
		$defaults = MapSettings::defaults();
		$mail     = MapSettings::render_email( $defaults[ MapSettings::OPT_SUBJECT ], $defaults[ MapSettings::OPT_HEADING ], $defaults[ MapSettings::OPT_BODY ], 'See my price in cart →', self::values() );
		$this->assertSame( 'Your price is in your cart', $mail['heading'] );
		$parts = explode( "\n", $mail['body'] );
		$this->assertCount( 8, $parts );
		$this->assertSame( '<p style="margin:0 0 16px;">Hi Ann,</p>', $parts[0] );
		$this->assertStringStartsWith( '<table role="presentation"', $parts[2], 'the item row is a table (mail clients)' );
		$this->assertStringContainsString( '<img src="https://example.test/g19.jpg" width="120" alt="Glock 19 &quot;Gen5&quot;" style="display:block;width:120px;height:auto;', $parts[2], 'width only: a non-square thumbnail keeps its shape' );
		$this->assertStringContainsString( '>Glock 19 &quot;Gen5&quot;</span>', $parts[2] );
		$this->assertStringStartsWith( '<p style="margin:4px 0 20px;"><a href="https://example.test/cart/?add-to-cart=7"', $parts[3] );
		$this->assertStringContainsString( 'font-size:0.87em;line-height:1.6;color:#5A5A5A;', $parts[4], 'the block after the button is fine print' );
		$this->assertSame( '<p style="margin:0 0 16px;">Questions? Just reply to this email.</p>', $parts[5], 'only the block right after the button is grey' );
		$this->assertSame( '<p style="margin:0 0 16px;">Or call us at (254) 555-0100.</p>', $parts[6] );
	}

	public function test_no_photo_and_no_phone_degrade_cleanly(): void {
		$defaults = MapSettings::defaults();
		$body     = MapSettings::render_email( '', '', $defaults[ MapSettings::OPT_BODY ], 'Go', self::values( array( 'image' => '', 'phone' => '' ) ) )['body'];
		$this->assertStringNotContainsString( '<img', $body );
		$this->assertStringNotContainsString( 'call us', $body, 'no "call us at ." line' );
		$this->assertStringContainsString( 'Just reply to this email.', $body, 'the reply line stays' );
		$this->assertStringContainsString( '>Glock 19 &quot;Gen5&quot;</span>', $body, 'the name still shows' );
	}

	/** Fine print is the block RIGHT after the button — not one after an item row or a dropped block. */
	public function test_fine_print_is_only_the_block_right_after_the_button(): void {
		$body = MapSettings::render_email( '', '', "{quick_link}\n\n{product}\n\nThanks!\n\n{quick_link}\n\nCall {phone}\n\nBye", 'Go', self::values( array( 'phone' => '' ) ) )['body'];
		$this->assertStringContainsString( '<p style="margin:0 0 16px;">Thanks!</p>', $body );
		$this->assertStringContainsString( '<p style="margin:0 0 16px;">Bye</p>', $body, 'the block after the button was dropped; the next one is not fine print' );
	}

	public function test_display_phone(): void {
		$this->assertSame( '(254) 555-0100', MapSettings::display_phone( '+12545550100' ) );
		$this->assertSame( '254-555-0100 ext 2', MapSettings::display_phone( '254-555-0100 ext 2' ), 'anything else as typed' );
	}

	public function test_from_header_only_for_a_valid_address(): void {
		$this->assertNull( MapSettings::from_header(), 'blank = the site sender' );
		$GLOBALS['__ffl_test_options'][ MapSettings::OPT_FROM_ADDRESS ] = 'not-an-email';
		$this->assertNull( MapSettings::from_header() );
		$GLOBALS['__ffl_test_options'][ MapSettings::OPT_FROM_ADDRESS ] = 'quotes@example.test';
		$this->assertSame( 'From: <quotes@example.test>', MapSettings::from_header() );
		$GLOBALS['__ffl_test_options'][ MapSettings::OPT_FROM_NAME ] = "Old Steel\r\nBcc: x";
		$this->assertSame( 'From: "Old SteelBcc: x" <quotes@example.test>', MapSettings::from_header(), 'no newline reaches the header' );
	}

	public function test_recipient_keeps_valid_addresses_or_falls_back_to_admin(): void {
		$this->assertSame( 'owner@example.test', MapSettings::recipient() );
		$GLOBALS['__ffl_test_options'][ MapSettings::OPT_RECIPIENT ] = 'a@example.test, nope, b@example.test';
		$this->assertSame( 'a@example.test,b@example.test', MapSettings::recipient() );
	}
}
