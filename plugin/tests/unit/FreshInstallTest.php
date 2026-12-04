<?php
/**
 * What the module switches start as. A new install starts from Plugin::FRESH
 * (hardening, SEO, drop-ship and MAP off); a store that already has the
 * plugin's settings keeps every module on; a saved module option is never
 * touched again.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests\Unit;

use FflCore\Plugin;
use PHPUnit\Framework\TestCase;

final class FreshInstallTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['__ffl_test_options'][ Plugin::OPTION ], $GLOBALS['__ffl_test_options']['ffl_core_api_endpoint'] );
	}

	protected function tearDown(): void {
		$this->setUp();
	}

	public function test_a_new_install_starts_with_the_store_specific_modules_off(): void {
		Plugin::seed_modules();

		$this->assertSame( array( 'hardening' => 0, 'seo' => 0, 'dropship' => 0, 'map' => 0 ), get_option( Plugin::OPTION ) );
		$off = array_values( array_filter( array_keys( Plugin::MODULES ), static fn( string $id ) => ! Plugin::on( $id ) ) );
		$this->assertSame( array( 'hardening', 'seo', 'dropship', 'map' ), $off );
		// The marketing modules are switched on and wait for what they need: this
		// process has no FluentCRM, so the CRM ones do not run.
		$this->assertTrue( Plugin::on( 'reviews' ) );
		$this->assertFalse( Plugin::runs( 'reviews' ) );
	}

	public function test_a_store_with_settings_keeps_every_module_on(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_api_endpoint'] = '';
		Plugin::seed_modules();

		$this->assertSame( array(), get_option( Plugin::OPTION ) );
		foreach ( array_keys( Plugin::MODULES ) as $id ) {
			$this->assertTrue( Plugin::on( $id ), $id );
		}
	}

	public function test_a_saved_module_option_is_never_reseeded(): void {
		$GLOBALS['__ffl_test_options'][ Plugin::OPTION ] = array( 'sell' => 0 );
		Plugin::seed_modules();
		$this->assertSame( array( 'sell' => 0 ), get_option( Plugin::OPTION ) );

		$GLOBALS['__ffl_test_options'][ Plugin::OPTION ] = array();
		Plugin::seed_modules();
		$this->assertSame( array(), get_option( Plugin::OPTION ), 'a store that switched nothing stays all on' );
	}

	public function test_fresh_names_only_modules(): void {
		$this->assertSame( array(), array_diff( array_keys( Plugin::FRESH ), array_keys( Plugin::MODULES ) ) );
	}
}
