<?php
/**
 * PosSyncMetabox::route() — the (direction, sku) → POS method contract.
 *
 * The split rule must mirror the POS side exactly: pull.py does
 * `sku.split("::", 1)`, so the FIRST `::` separates item from serial and any
 * further `::` belongs to the serial number. A drift here would push one
 * record and pull another.
 */

declare( strict_types=1 );

use FflCore\PosSyncMetabox;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../opengunstore/admin/class-pos-sync-metabox.php';

final class PosSyncRouteTest extends TestCase {

	public function test_pos_to_woo_item_sku_routes_to_push_item_now(): void {
		[ $method, $args ] = PosSyncMetabox::route( 'pos_to_woo', 'AMMO-9MM' );
		$this->assertSame( 'ffl_woo_sync.woocommerce.client_api.push_item_now', $method );
		$this->assertSame( array( 'item_code' => 'AMMO-9MM', 'site' => 'retail' ), $args );
	}

	public function test_pos_to_woo_serial_sku_routes_to_push_serial_now(): void {
		[ $method, $args ] = PosSyncMetabox::route( 'pos_to_woo', 'SG551::410054' );
		$this->assertSame( 'ffl_woo_sync.woocommerce.client_api.push_serial_now', $method );
		$this->assertSame( array( 'serial_no' => '410054', 'site' => 'retail' ), $args );
	}

	public function test_serial_split_happens_at_the_first_separator(): void {
		[ , $args ] = PosSyncMetabox::route( 'pos_to_woo', 'ITEM::SN::WITH::COLONS' );
		$this->assertSame( 'SN::WITH::COLONS', $args['serial_no'] );
	}

	public function test_blank_serial_half_falls_back_to_the_item_route(): void {
		// Mirrors Serials::serial_from_sku ('AR15::' → null) AND the POS's
		// _map_sku_to_pos (item half, not the raw SKU).
		[ $method, $args ] = PosSyncMetabox::route( 'pos_to_woo', 'AR15::' );
		$this->assertSame( 'ffl_woo_sync.woocommerce.client_api.push_item_now', $method );
		$this->assertSame( 'AR15', $args['item_code'] );
	}

	public function test_item_half_comes_from_the_canonical_splitter(): void {
		// Single-pointing (r2 reuse MINOR-2): both halves of the contract now
		// live in Serials; whitespace handling must match the POS's strip().
		$this->assertSame( 'AR15', \FflCore\Serials::item_code_from_sku( '  AR15  ::  ' ) );
		$this->assertSame( 'PLAIN', \FflCore\Serials::item_code_from_sku( ' PLAIN ' ) );
	}

	public function test_woo_to_pos_routes_to_pull_with_the_full_sku(): void {
		[ $method, $args ] = PosSyncMetabox::route( 'woo_to_pos', 'SG551::410054' );
		$this->assertSame( 'ffl_woo_sync.woocommerce.client_api.pull_product_from_woo', $method );
		$this->assertSame( array( 'sku' => 'SG551::410054', 'site' => 'retail' ), $args );
	}
}
