<?php
/**
 * The marketing text settings: the store's words or the neutral default, only
 * bold/italic/line breaks kept, placeholders filled after the markup is cut.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests\Unit\Growth;

use FflCore\Growth\Copy;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/growth/class-copy.php';

final class CopyTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['__ffl_test_options'][ Copy::OPTION ] );
	}

	protected function tearDown(): void {
		$this->setUp();
	}

	public function test_unset_fields_read_their_default_and_defaults_name_no_merchandise(): void {
		foreach ( Copy::DEFAULTS as $key => $default ) {
			$this->assertSame( $default, Copy::raw( $key ), $key );
			$this->assertDoesNotMatchRegularExpression( '/surplus|collectib|one.of.one|arsenal|racks|steel/i', $default, $key );
		}
		$this->assertSame( '', Copy::raw( 'not_a_field' ) );
	}

	public function test_the_stores_text_replaces_the_default_and_blank_means_default(): void {
		$GLOBALS['__ffl_test_options'][ Copy::OPTION ] = array( 'na_head' => 'Fresh stock.', 'shop_button' => '  ', 'oos_label' => array( 'x' ) );
		$this->assertSame( 'Fresh stock.', Copy::raw( 'na_head' ) );
		$this->assertSame( Copy::DEFAULTS['shop_button'], Copy::raw( 'shop_button' ) );
		$this->assertSame( Copy::DEFAULTS['oos_label'], Copy::raw( 'oos_label' ) );
	}

	public function test_html_keeps_emphasis_drops_other_markup_and_fills_placeholders_last(): void {
		$GLOBALS['__ffl_test_options'][ Copy::OPTION ] = array(
			'welcome_intro' => '{store} sells <strong>one</strong> <em>thing</em><br><a href="https://x.test">link</a><script>alert(1)</script> {store}',
		);
		$this->assertSame(
			'Shop &amp; Co sells <strong>one</strong> <em>thing</em><br>linkalert(1) Shop &amp; Co',
			Copy::html( 'welcome_intro', array( '{store}' => 'Shop &amp; Co' ) )
		);
		// A placeholder's value is the caller's escaped HTML; the stored text cannot smuggle markup through one.
		$GLOBALS['__ffl_test_options'][ Copy::OPTION ] = array( 'review_text' => '<b{tagline}>x' );
		$this->assertStringNotContainsString( '<b', Copy::html( 'review_text', array( '{tagline}' => ' to <em>T</em>' ) ) );
	}

	public function test_sanitize_keeps_known_fields_cuts_markup_and_stores_defaults_empty(): void {
		$out = Copy::sanitize(
			array(
				'signup_head' => "Line one\r\nline <strong>two</strong> <img src=x onerror=1>",
				'na_head'     => Copy::DEFAULTS['na_head'],
				'unknown'     => 'x',
				'oos_text'    => array( 'not text' ),
			)
		);
		$this->assertSame( array_keys( Copy::DEFAULTS ), array_keys( $out ) );
		$this->assertSame( 'Line one line <strong>two</strong>', $out['signup_head'] );
		$this->assertSame( '', $out['na_head'], 'left at the default' );
		$this->assertSame( '', $out['oos_text'] );
		$this->assertSame( array_fill_keys( array_keys( Copy::DEFAULTS ), '' ), Copy::sanitize( 'junk' ) );
	}
}
