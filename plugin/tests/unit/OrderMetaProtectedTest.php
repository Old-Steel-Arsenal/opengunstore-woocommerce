<?php
declare( strict_types=1 );

use FflCore\OrderMeta;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-order-meta.php';

final class OrderMetaProtectedTest extends TestCase {

	public function test_our_internal_order_keys_are_hidden_from_custom_fields_on_both_storages(): void {
		foreach ( array( 'order', 'post', '', null ) as $type ) {
			foreach ( array( OrderMeta::KEY_FFL_REV, OrderMeta::KEY_FFL_STATE, 'ffl_core_uploaded_documents' ) as $key ) {
				$this->assertTrue( OrderMeta::hide_from_custom_fields( false, $key, $type ), var_export( $type, true ) . "/{$key}" );
			}
		}
	}

	public function test_other_keys_and_other_meta_types_are_left_alone(): void {
		$this->assertFalse( OrderMeta::hide_from_custom_fields( false, 'firearm_serials', 'order' ) );
		$this->assertFalse( OrderMeta::hide_from_custom_fields( false, OrderMeta::KEY_FFL_REV, 'user' ) );
		$this->assertTrue( OrderMeta::hide_from_custom_fields( true, 'anything', 'order' ), 'never un-protects' );
	}
}
