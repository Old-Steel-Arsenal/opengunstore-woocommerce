<?php
/**
 * Which source answers an FFL lookup: the data service when it answers at
 * all (a "not found" included), the bundled list only when it does not.
 */
declare( strict_types=1 );

use FflCore\FflLookup;
use PHPUnit\Framework\TestCase;

final class FflLookupTest extends TestCase {

	private string $log = '';

	protected function setUp(): void {
		$GLOBALS['__ffl_test_transients'] = array();
		$this->log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->log );
	}

	public function test_a_data_service_answer_is_used_and_the_list_is_not_read(): void {
		$read   = false;
		$answer = FflLookup::either( array( 'results' => array( 'remote' ) ), static function () use ( &$read ) { $read = true; return array( 'results' => array( 'local' ) ); } );
		$this->assertSame( array( 'results' => array( 'remote' ) ), $answer );
		$this->assertFalse( $read );
	}

	public function test_a_data_service_not_found_is_not_second_guessed(): void {
		// ApiClient answers a 404 with an empty record.
		$answer = FflLookup::either( array(), static fn() => array( 'license_number' => '5-75-003-01-8C-00042' ) );
		$this->assertSame( array(), $answer );
	}

	public function test_no_data_service_falls_through_to_the_list(): void {
		$answer = FflLookup::either( new WP_Error( 'ffl_core_not_configured', 'x' ), static fn() => array( 'results' => array( 'local' ) ) );
		$this->assertSame( array( 'results' => array( 'local' ) ), $answer );
	}

	public function test_a_data_service_that_does_not_answer_falls_through_too(): void {
		foreach ( array( 'http_request_failed', 'ffl_core_upstream_error', 'ffl_core_bad_response' ) as $code ) {
			$answer = FflLookup::either( new WP_Error( $code, 'x' ), static fn() => array( 'license_number' => 'L' ) );
			$this->assertSame( array( 'license_number' => 'L' ), $answer, $code );
		}
	}

	public function test_after_a_fallback_the_data_service_is_left_alone_for_a_minute(): void {
		FflLookup::either( new WP_Error( 'http_request_failed', 'timeout' ), static fn() => array( 'results' => array() ) );
		$this->assertArrayHasKey( FflLookup::PAUSED_KEY, $GLOBALS['__ffl_test_transients'] );

	}

	public function test_a_paused_lookup_is_not_recorded_as_a_second_outage(): void {
		$answer = FflLookup::either( new WP_Error( 'ffl_core_lookup_paused', 'x' ), static fn() => array( 'results' => array( 'local' ) ) );
		$this->assertSame( array( 'results' => array( 'local' ) ), $answer );
		$this->assertSame( array(), $GLOBALS['__ffl_test_transients'] );
	}

	public function test_a_request_the_service_rejected_does_not_pause_it_for_everyone(): void {
		$answer = FflLookup::either( new WP_Error( 'ffl_core_upstream_error', 'Backend returned 422', array( 'status' => 422 ) ), static fn() => array( 'results' => array( 'local' ) ) );
		$this->assertSame( array( 'results' => array( 'local' ) ), $answer );
		$this->assertArrayNotHasKey( FflLookup::PAUSED_KEY, $GLOBALS['__ffl_test_transients'] );

		FflLookup::either( new WP_Error( 'ffl_core_upstream_error', 'Backend returned 503', array( 'status' => 503 ) ), static fn() => array( 'results' => array() ) );
		$this->assertArrayHasKey( FflLookup::PAUSED_KEY, $GLOBALS['__ffl_test_transients'] );
	}

	public function test_an_unconfigured_service_does_not_start_a_pause(): void {
		FflLookup::either( new WP_Error( 'ffl_core_not_configured', 'x' ), static fn() => array( 'results' => array() ) );
		$this->assertArrayNotHasKey( FflLookup::PAUSED_KEY, $GLOBALS['__ffl_test_transients'] );
	}

	public function test_with_no_list_either_the_data_service_error_stands(): void {
		$remote = new WP_Error( 'ffl_core_upstream_error', 'Backend returned 503' );
		$answer = FflLookup::either( $remote, static fn() => new WP_Error( 'ffl_core_directory_empty', 'none' ) );
		$this->assertSame( $remote, $answer );
	}

	public function test_a_real_fallback_is_recorded_for_staff_and_an_unconfigured_service_is_not(): void {
		FflLookup::either( new WP_Error( 'ffl_core_not_configured', 'x' ), static fn() => array( 'results' => array() ) );
		$this->assertArrayNotHasKey( FflLookup::FALLBACK_KEY, $GLOBALS['__ffl_test_transients'], 'No data service is the normal case, not an outage.' );

		FflLookup::either( new WP_Error( 'http_request_failed', 'timeout' ), static fn() => array( 'results' => array() ) );
		$this->assertSame( 'http_request_failed', $GLOBALS['__ffl_test_transients'][ FflLookup::FALLBACK_KEY ]['code'] );
	}
}
