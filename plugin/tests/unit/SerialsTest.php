<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';

use FflCore\Serials;

final class SerialsTest extends TestCase {

	public function test_meta_key_is_public(): void {
		$this->assertSame( 'firearm_serials', Serials::META_KEY );
		$this->assertStringStartsNotWith( '_', Serials::META_KEY );
	}

	public function test_serial_from_sku_extracts_after_double_colon(): void {
		$this->assertSame( 'SN-XYZ', Serials::serial_from_sku( 'AR15::SN-XYZ' ) );
	}

	public function test_serial_from_sku_null_when_no_separator(): void {
		$this->assertNull( Serials::serial_from_sku( 'GLOCK-19' ) );
	}

	public function test_serial_from_sku_null_when_serial_blank(): void {
		$this->assertNull( Serials::serial_from_sku( 'AR15::' ) );
	}

	public function test_normalize_array_trims_and_drops_blanks(): void {
		$this->assertSame( array( 'SN-1' ), Serials::normalize( array( 'SN-1', '', '  ' ) ) );
	}

	public function test_normalize_json_string(): void {
		$this->assertSame( array( 'SN-1', 'SN-2' ), Serials::normalize( '["SN-1","SN-2"]' ) );
	}

	public function test_normalize_bare_string(): void {
		$this->assertSame( array( 'SN-1' ), Serials::normalize( 'SN-1' ) );
	}

	public function test_normalize_drops_over_50_chars(): void {
		$long = str_repeat( 'X', 51 );
		$this->assertSame( array(), Serials::normalize( array( $long ) ) );
	}

	public function test_format_display_joins_with_comma_space(): void {
		$this->assertSame( 'SN-1, SN-2', Serials::format_display( array( 'SN-1', '', 'SN-2' ) ) );
	}
}
