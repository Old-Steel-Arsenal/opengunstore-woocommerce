<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../opengunstore/public/class-cart-addon-services.php';

use FflCore\CartAddonServices;

final class CartAddonServicesTest extends TestCase {

	public function test_parse_ids_empty_is_off(): void {
		$this->assertSame( array(), CartAddonServices::parse_ids( '' ) );
		$this->assertSame( array(), CartAddonServices::parse_ids( ' , ,' ) );
	}

	public function test_parse_ids_drops_junk_duplicates_and_non_positive(): void {
		$this->assertSame( array( 12, 34 ), CartAddonServices::parse_ids( '12, 34,abc,12,-5,0,1.5, 3x' ) );
	}

	public function test_sanitize_ids_normalizes(): void {
		$this->assertSame( '12, 34', CartAddonServices::sanitize_ids( ' 12,34 ,12' ) );
		$this->assertSame( '', CartAddonServices::sanitize_ids( array( '12' ) ) );
	}
}
