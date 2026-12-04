<?php
/**
 * The selector's stylesheet loads only where the selector mounts.
 */
declare( strict_types=1 );

use FflCore\BlockIntegration;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../stubs/wc-blocks-integration.php';

final class BlockIntegrationStyleTest extends TestCase {

	public function test_only_front_end_checkout_with_a_firearm(): void {
		$this->assertTrue( BlockIntegration::style_wanted( true, true, true ) );
		$this->assertFalse( BlockIntegration::style_wanted( false, true, true ), 'wp-admin' );
		$this->assertFalse( BlockIntegration::style_wanted( true, false, true ), 'shop / product / cart' );
		$this->assertFalse( BlockIntegration::style_wanted( true, true, false ), 'checkout without a firearm' );
	}
}
