<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';

final class OrderScreenSerialDisplayTest extends TestCase {

	private function meta( $key, $value ) {
		return (object) array( 'key' => $key, 'value' => $value );
	}

	public function test_value_filter_formats_array_for_our_key(): void {
		require_once __DIR__ . '/../../opengunstore/admin/class-order-screen.php';
		$screen = new \FflCore\OrderScreen();
		$out = $screen->serial_meta_value( 'RAW', $this->meta( \FflCore\Serials::META_KEY, array( 'SN-1', 'SN-2' ) ), null );
		$this->assertSame( 'SN-1, SN-2', $out );
	}

	public function test_value_filter_passes_through_other_keys(): void {
		require_once __DIR__ . '/../../opengunstore/admin/class-order-screen.php';
		$screen = new \FflCore\OrderScreen();
		$out = $screen->serial_meta_value( 'RAW', $this->meta( 'something_else', array( 'X' ) ), null );
		$this->assertSame( 'RAW', $out );
	}

	public function test_label_filter_relabels_our_key(): void {
		require_once __DIR__ . '/../../opengunstore/admin/class-order-screen.php';
		$screen = new \FflCore\OrderScreen();
		$out = $screen->serial_meta_label( 'firearm_serials', $this->meta( \FflCore\Serials::META_KEY, array() ), null );
		$this->assertSame( 'Serial Number(s)', $out );
	}
}
