<?php
/**
 * The bundled FFL list: reading ATF's listing, the license-number rules it
 * shares with the data service, and the distance maths behind ZIP search.
 */
declare( strict_types=1 );

use FflCore\FflDirectory;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'FFL_CORE_DIR' ) ) {
	define( 'FFL_CORE_DIR', __DIR__ . '/../../opengunstore/' );
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $number, $decimals = 0 ): string { return number_format( (float) $number, (int) $decimals ); }
}

if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) { return $GLOBALS['__ffl_test_scheduled'][ $hook ] ?? false; }
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $ts, $hook ): bool { $GLOBALS['__ffl_test_scheduled'][ $hook ] = $ts; return true; }
}

final class FflDirectoryTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options']   = array();
		$GLOBALS['__ffl_test_scheduled'] = array();
	}

	private const HEADER = 'LIC_REGN,LIC_DIST,LIC_CNTY,LIC_TYPE,LIC_XPRDTE,LIC_SEQN,LICENSE_NAME,BUSINESS_NAME,PREMISE_STREET,PREMISE_CITY,PREMISE_STATE,PREMISE_ZIP_CODE,MAIL_STREET,MAIL_CITY,MAIL_STATE,MAIL_ZIP_CODE,VOICE_PHONE';

	/** @return resource */
	private static function stream( string $csv ) {
		$h = fopen( 'php://memory', 'w+b' );
		fwrite( $h, $csv );
		rewind( $h );
		return $h;
	}

	/** A listing of $n well-formed rows plus $bad rows with no sequence number. */
	private static function listing( int $n, int $bad = 0, string $header = self::HEADER ): string {
		$lines = array( $header );
		for ( $i = 0; $i < $n; $i++ ) {
			$lines[] = sprintf( '5,75,%03d,01,8C,%05d,"DOE, JANE",JANE\'S GUNS,1 MAIN ST,DALLAS,tx,75201-1234,,,,,2145550100', $i % 999, $i );
		}
		for ( $i = 0; $i < $bad; $i++ ) {
			$lines[] = '5,75,113,01,8C,,"NO SEQUENCE",,,,TX,75201,,,,,';
		}
		return implode( "\n", $lines ) . "\n";
	}

	public function test_license_number_is_built_from_the_six_segments_and_padded(): void {
		$this->assertSame(
			'5-75-003-01-8C-00042',
			FflDirectory::license_number( array( 'LIC_REGN' => '5', 'LIC_DIST' => '75', 'LIC_CNTY' => '3', 'LIC_TYPE' => '1', 'LIC_XPRDTE' => '8c', 'LIC_SEQN' => '42' ) )
		);
		$this->assertSame( '', FflDirectory::license_number( array( 'LIC_REGN' => '5', 'LIC_DIST' => '75', 'LIC_CNTY' => '3', 'LIC_TYPE' => '1', 'LIC_XPRDTE' => '', 'LIC_SEQN' => '42' ) ) );
	}

	public function test_identity_ignores_the_expiration_code_so_a_renewal_still_matches(): void {
		$this->assertSame( FflDirectory::identity( '5-75-003-01-8C-00042' ), FflDirectory::identity( '5-75-003-01-9F-00042' ) );
		$this->assertSame( '5-75-003-01-00042', FflDirectory::identity( '5-75-003-01-8c-00042' ) );
		$this->assertSame( '', FflDirectory::identity( 'not a license' ) );
	}

	public function test_miles_and_the_search_box(): void {
		// Dallas to Houston is about 225 miles.
		$d = FflDirectory::miles( 32.7767, -96.7970, 29.7604, -95.3698 );
		$this->assertEqualsWithDelta( 225.0, $d, 5.0 );

		list( $la1, $la2, $lo1, $lo2 ) = FflDirectory::box( 32.7767, -96.7970, 250 );
		$this->assertTrue( 29.7604 > $la1 && 29.7604 < $la2 && -95.3698 > $lo1 && -95.3698 < $lo2, 'Houston is inside a 250-mile box around Dallas.' );
		list( $la1 ) = FflDirectory::box( 32.7767, -96.7970, 200 );
		$this->assertGreaterThan( 29.7604, $la1, 'and outside a 200-mile one.' );
	}

	public function test_the_month_comes_from_atfs_file_name(): void {
		$this->assertSame( '2026-10', FflDirectory::month_from_filename( '1026-ffl-list.csv' ) );
		$this->assertSame( '2027-01', FflDirectory::month_from_filename( '/tmp/0127-ffl-list (1).csv' ) );
		$this->assertSame( '', FflDirectory::month_from_filename( 'licensees.csv' ) );
		$this->assertSame( '', FflDirectory::month_from_filename( '1326-ffl-list.csv' ) );
	}

	public function test_a_full_listing_is_read_and_normalized(): void {
		$seen   = array();
		$count  = 0;
		$result = FflDirectory::read_listing(
			self::stream( self::listing( FflDirectory::MIN_ROWS + 10 ) ),
			static function ( array $r ) use ( &$seen, &$count ) {
				++$count;
				if ( 1 === $count ) {
					$seen[] = $r;
				}
			}
		);

		$this->assertSame( array( 'rows' => FflDirectory::MIN_ROWS + 10, 'bad' => 0 ), $result );
		$this->assertSame( FflDirectory::MIN_ROWS + 10, $count );
		$this->assertSame(
			array(
				'license_number'  => '5-75-000-01-8C-00000',
				'identity'        => '5-75-000-01-00000',
				'type_code'       => '01',
				'expiration_date' => '8C',
				'license_name'    => 'DOE, JANE',
				'trade_name'      => "JANE'S GUNS",
				'premise_street'  => '1 MAIN ST',
				'premise_city'    => 'DALLAS',
				'premise_state'   => 'TX',
				'premise_zip'     => '75201',
				'voice_phone'     => '2145550100',
			),
			$seen[0]
		);
	}

	public function test_a_file_that_is_not_an_atf_listing_is_refused(): void {
		$result = FflDirectory::read_listing( self::stream( "name,zip\nJane,75201\n" ), static function () {} );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffl_list_columns', $result->get_error_code() );

		// ATF once shipped LICENSE_NAME as a single space in the header.
		$broken = str_replace( 'LICENSE_NAME', ' ', self::HEADER );
		$result = FflDirectory::read_listing( self::stream( self::listing( 10, 0, $broken ) ), static function () {} );
		$this->assertSame( 'ffl_list_columns', $result->get_error_code() );
	}

	public function test_a_cut_off_download_is_refused(): void {
		$result = FflDirectory::read_listing( self::stream( self::listing( 1000 ) ), static function () {} );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffl_list_short', $result->get_error_code() );
	}

	public function test_a_changed_layout_is_refused(): void {
		$rows   = FflDirectory::MIN_ROWS + 1000;
		$result = FflDirectory::read_listing( self::stream( self::listing( $rows, (int) ( $rows * 0.02 ) ) ), static function () {} );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffl_list_layout', $result->get_error_code() );

		// A handful of bad rows is ATF's normal noise: they are skipped.
		$result = FflDirectory::read_listing( self::stream( self::listing( $rows, 3 ) ), static function () {} );
		$this->assertSame( array( 'rows' => $rows, 'bad' => 3 ), $result );
	}

	public function test_latin1_names_arrive_as_utf8(): void {
		$csv  = self::HEADER . "\n" . "5,75,113,01,8C,00001,\"MU\xD1OZ, JOSE\",,,,TX,75201,,,,,\n";
		$seen = array();
		FflDirectory::read_listing( self::stream( $csv ), static function ( array $r ) use ( &$seen ) { $seen[] = $r; } );
		$this->assertSame( 'MUÑOZ, JOSE', $seen[0]['license_name'] );
	}

	public function test_the_bundled_listing_passes_its_own_checks(): void {
		$h    = gzopen( FFL_CORE_DIR . FflDirectory::BUNDLED_FILE, 'rb' );
		$rows = 0;
		$types = array();
		$result = FflDirectory::read_listing(
			$h,
			static function ( array $r ) use ( &$rows, &$types ) {
				++$rows;
				$types[ $r['type_code'] ] = true;
			}
		);
		gzclose( $h );

		$this->assertIsArray( $result );
		$this->assertGreaterThan( 70000, $result['rows'] );
		$this->assertSame( 0, $result['bad'] );
		$this->assertArrayNotHasKey( '03', $types, 'ATF does not publish collectors.' );
		$this->assertSame( '2026-10', FflDirectory::BUNDLED_MONTH );
	}

	public function test_latin1_converts_without_mbstring(): void {
		$this->assertSame( 'MUÑOZ', FflDirectory::utf8( "MU\xD1OZ" ) );
		$this->assertSame( 'MUÑOZ', FflDirectory::utf8( 'MUÑOZ' ), 'Valid UTF-8 is left alone.' );
	}

	public function test_a_second_import_waits_for_the_first(): void {
		$GLOBALS['__ffl_test_options'][ FflDirectory::LOCK_OPTION ] = time();
		$result = FflDirectory::import( '/no/such/file.csv', '2026-11' );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'ffl_list_busy', $result->get_error_code() );
		$this->assertArrayHasKey( FflDirectory::LOCK_OPTION, $GLOBALS['__ffl_test_options'], "The running import keeps its lock." );
	}

	public function test_a_lock_left_by_a_dead_run_is_taken_over_and_released(): void {
		$GLOBALS['__ffl_test_options'][ FflDirectory::LOCK_OPTION ] = time() - HOUR_IN_SECONDS;
		$result = FflDirectory::import( '/no/such/file.csv', '2026-11' );
		$this->assertSame( 'ffl_list_unreadable', $result->get_error_code() );
		$this->assertArrayNotHasKey( FflDirectory::LOCK_OPTION, $GLOBALS['__ffl_test_options'] );
	}

	public function test_a_failed_bundled_import_is_not_retried_for_a_day(): void {
		FflDirectory::schedule_first_import();
		$this->assertArrayHasKey( FflDirectory::IMPORT_HOOK, $GLOBALS['__ffl_test_scheduled'], 'Nothing imported: queue it.' );

		$GLOBALS['__ffl_test_scheduled'] = array();
		$GLOBALS['__ffl_test_options'][ FflDirectory::FAILED_OPTION ] = array( 'at' => time() - 600, 'error' => 'x' );
		FflDirectory::schedule_first_import();
		$this->assertSame( array(), $GLOBALS['__ffl_test_scheduled'], 'Failed ten minutes ago: wait.' );

		$GLOBALS['__ffl_test_options'][ FflDirectory::FAILED_OPTION ]['at'] = time() - 2 * DAY_IN_SECONDS;
		FflDirectory::schedule_first_import();
		$this->assertArrayHasKey( FflDirectory::IMPORT_HOOK, $GLOBALS['__ffl_test_scheduled'], 'A day later: try again.' );

		$GLOBALS['__ffl_test_scheduled'] = array();
		$GLOBALS['__ffl_test_options'][ FflDirectory::OPTION ] = array( 'month' => '2026-10', 'rows' => 1, 'imported_at' => 1 );
		FflDirectory::schedule_first_import();
		$this->assertSame( array(), $GLOBALS['__ffl_test_scheduled'], 'Imported: never again by itself.' );
	}
}
