<?php
declare( strict_types=1 );

use FflCore\StoreIdentity;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../opengunstore/includes/class-store-identity.php';

final class StoreIdentityTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ] );
	}

	public function test_reads_the_profile_from_the_seo_settings_option(): void {
		$GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ] = array(
			'profile' => array( 'name' => ' Acme Arms ', 'alternate_name' => 'AA', 'phone' => '+15550100', 'email' => 'hi@acme.test' ),
		);
		$this->assertSame( 'Acme Arms', StoreIdentity::name() );
		$this->assertSame( 'AA', StoreIdentity::short_name() );
		$this->assertSame( '+15550100', StoreIdentity::phone() );
		$this->assertSame( 'hi@acme.test', StoreIdentity::email() );
	}

	public function test_unset_values_are_empty_and_never_guessed(): void {
		$this->assertSame( '', StoreIdentity::phone() );
		$this->assertSame( '', StoreIdentity::email() );
		$this->assertSame( '', StoreIdentity::short_name() );
		$GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ] = 'not an array';
		$this->assertSame( '', StoreIdentity::phone() );
	}

	public function test_saving_the_store_fields_keeps_everything_else(): void {
		$current = array(
			'separator' => '|',
			'profile'   => array( 'name' => 'Old', 'hours' => 'Mo-Fr 09:00-17:00', 'alternate_name' => 'AA' ),
		);
		$next = StoreIdentity::merge( array( 'name' => ' New <b>Name</b> ', 'phone' => '555 0100', 'hours' => 'hacked' ), $current );
		$this->assertSame( '|', $next['separator'] );
		$this->assertSame( 'New Name', $next['profile']['name'] );
		$this->assertSame( '555 0100', $next['profile']['phone'] );
		$this->assertSame( 'Mo-Fr 09:00-17:00', $next['profile']['hours'], 'only the Store fields are accepted' );
		$this->assertSame( 'AA', $next['profile']['alternate_name'] );
		$this->assertSame( $current, StoreIdentity::merge( null, $current ), 'a missing value never wipes the option' );
	}
}
