<?php
/**
 * SellAjax::resolve_photo — who may read a stored sell-your-gun photo: logged-in
 * staff, or the store's POS with a fresh signature over this exact photo; and the
 * link's filename HMAC is required either way.
 *
 * handle_photo() itself only turns the answer into wp_die()/stream() (both end the
 * request), so the decision is exercised here against a real file on disk.
 */

declare( strict_types=1 );

use FflCore\DocumentStorage;
use FflCore\Pos\Connection;
use FflCore\SellAjax;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $name ) { return (string) preg_replace( '/[^A-Za-z0-9._-]/', '', basename( (string) $name ) ); }
}

require_once __DIR__ . '/../../opengunstore/includes/class-document-storage.php';
require_once __DIR__ . '/../../opengunstore/includes/class-sell-submission.php';
require_once __DIR__ . '/../../opengunstore/public/class-sell-ajax.php';

final class SellPhotoAccessTest extends TestCase {

	private const NOW    = 1_800_000_000;
	private const SECRET = 'pos-outbound-secret';
	private const FILE   = 'photo_3f1c2b9e-0d7a-4c1e-9a55-1b2c3d4e5f60.png';
	private const OTHER  = 'photo_aaaaaaaa-0d7a-4c1e-9a55-1b2c3d4e5f60.png';

	private string $base = '';
	private bool $made_base = false;

	protected function setUp(): void {
		$GLOBALS['__ffl_test_caps']    = array();
		$GLOBALS['__ffl_test_options'] = array(
			Connection::OPTION => array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's', 'webhook_secret' => self::SECRET ),
		);
		$this->base      = wp_upload_dir()['basedir'];
		$this->made_base = ! file_exists( $this->base );
		$dir             = ( new DocumentStorage() )->sell_dir();
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		// A 1x1 PNG, as store_sell_photo() would have kept it.
		file_put_contents( $dir . '/' . self::FILE, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ) );
		file_put_contents( $dir . '/' . self::OTHER, 'other photo' );
	}

	protected function tearDown(): void {
		$dir = ( new DocumentStorage() )->sell_dir();
		@unlink( $dir . '/' . self::FILE );
		@unlink( $dir . '/' . self::OTHER );
		if ( $this->made_base ) {
			// The bootstrap's upload dir is meant not to exist; leave it that way.
			@rmdir( $dir );
			@rmdir( dirname( $dir ) );
			@rmdir( $this->base );
		}
		unset( $GLOBALS['__ffl_test_caps'] );
	}

	/** The query string of a link SellAjax::photo_url() made for $filename. */
	private static function link( string $filename ): array {
		parse_str( (string) parse_url( SellAjax::photo_url( $filename ), PHP_URL_QUERY ), $get );
		$get['filename'] = rawurldecode( (string) $get['filename'] );
		return $get;
	}

	/** $_SERVER for a POS fetch of $filename, signed the way the POS does it. */
	private static function pos_server( string $filename, string $secret = self::SECRET, int $ts = self::NOW, string $method = 'GET' ): array {
		$message = $ts . '.' . $method . "\n" . 'ffl_core_sell_photo' . "\n" . $filename;
		return array(
			'REQUEST_METHOD'        => $method,
			'HTTP_X_OSA_TIMESTAMP'  => (string) $ts,
			'HTTP_X_OSA_SIGNATURE'  => hash_hmac( 'sha256', $message, $secret ),
		);
	}

	private static function resolve( array $get, array $server ): array {
		return SellAjax::resolve_photo( $get, $server, new DocumentStorage(), self::NOW );
	}

	public function test_a_pos_signed_request_gets_the_same_file_staff_get(): void {
		$pos = self::resolve( self::link( self::FILE ), self::pos_server( self::FILE ) );
		$this->assertArrayNotHasKey( 'status', $pos );
		$this->assertSame( self::FILE, basename( $pos['path'] ) );
		$this->assertSame( 'image/png', $pos['mime'] );

		$GLOBALS['__ffl_test_caps'] = array( 'edit_shop_orders' => true );
		$this->assertSame( $pos, self::resolve( self::link( self::FILE ), array( 'REQUEST_METHOD' => 'GET' ) ) );
	}

	public function test_the_signature_contract_is_spelled_out(): void {
		$this->assertSame( "GET\nffl_core_sell_photo\n" . self::FILE, SellAjax::pos_photo_message( 'GET', self::FILE ) );
		$this->assertTrue( SellAjax::pos_signed( self::FILE, self::pos_server( self::FILE ), self::NOW ) );
		// Upper-case hex and surrounding whitespace are fine, like every POS signature.
		$server                         = self::pos_server( self::FILE );
		$server['HTTP_X_OSA_SIGNATURE'] = ' ' . strtoupper( $server['HTTP_X_OSA_SIGNATURE'] ) . ' ';
		$this->assertTrue( SellAjax::pos_signed( self::FILE, $server, self::NOW ) );
	}

	public function test_staff_still_get_in_with_either_capability(): void {
		foreach ( array( 'edit_shop_orders', 'manage_woocommerce' ) as $cap ) {
			$GLOBALS['__ffl_test_caps'] = array( $cap => true );
			$got                        = self::resolve( self::link( self::FILE ), array( 'REQUEST_METHOD' => 'GET' ) );
			$this->assertArrayNotHasKey( 'status', $got, $cap );
			$this->assertSame( self::FILE, basename( $got['path'] ), $cap );
		}
	}

	public function test_anonymous_without_a_signature_is_refused(): void {
		$got = self::resolve( self::link( self::FILE ), array( 'REQUEST_METHOD' => 'GET' ) );
		$this->assertSame( array( 403, 'Forbidden' ), array( $got['status'], $got['message'] ) );
	}

	public function test_a_logged_in_customer_without_the_capability_is_refused(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'read' => true );
		$this->assertSame( 403, self::resolve( self::link( self::FILE ), array( 'REQUEST_METHOD' => 'GET' ) )['status'] );
	}

	public function test_a_wrong_signature_is_refused(): void {
		$this->assertSame( 403, self::resolve( self::link( self::FILE ), self::pos_server( self::FILE, 'not-the-secret' ) )['status'] );
		$server                         = self::pos_server( self::FILE );
		$server['HTTP_X_OSA_SIGNATURE'] = str_repeat( '0', 64 );
		$this->assertSame( 403, self::resolve( self::link( self::FILE ), $server )['status'] );
		unset( $server['HTTP_X_OSA_SIGNATURE'] );
		$this->assertSame( 403, self::resolve( self::link( self::FILE ), $server )['status'], 'no signature header' );
	}

	public function test_a_stale_or_future_timestamp_is_refused(): void {
		foreach ( array( self::NOW - 301, self::NOW + 301 ) as $ts ) {
			$this->assertSame( 403, self::resolve( self::link( self::FILE ), self::pos_server( self::FILE, self::SECRET, $ts ) )['status'], (string) $ts );
		}
		// Inside the five-minute window is fine.
		$this->assertArrayNotHasKey( 'status', self::resolve( self::link( self::FILE ), self::pos_server( self::FILE, self::SECRET, self::NOW - 299 ) ) );
	}

	public function test_no_secret_configured_refuses_even_a_signature_made_with_a_blank_secret(): void {
		$GLOBALS['__ffl_test_options'][ Connection::OPTION ]['webhook_secret'] = '';
		$this->assertSame( 403, self::resolve( self::link( self::FILE ), self::pos_server( self::FILE, '' ) )['status'] );
		unset( $GLOBALS['__ffl_test_options'][ Connection::OPTION ] );
		$this->assertSame( 403, self::resolve( self::link( self::FILE ), self::pos_server( self::FILE, '' ) )['status'] );
	}

	public function test_a_signature_for_another_photo_does_not_open_this_one(): void {
		$got = self::resolve( self::link( self::FILE ), self::pos_server( self::OTHER ) );
		$this->assertSame( array( 403, 'Forbidden' ), array( $got['status'], $got['message'] ) );
	}

	public function test_a_signature_for_another_method_is_refused(): void {
		$server                   = self::pos_server( self::FILE, self::SECRET, self::NOW, 'POST' );
		$server['REQUEST_METHOD'] = 'GET';
		$this->assertSame( 403, self::resolve( self::link( self::FILE ), $server )['status'] );
	}

	public function test_the_link_hmac_is_still_required_for_the_pos(): void {
		// Valid POS signature for OTHER, but the link's sig belongs to FILE.
		$get             = self::link( self::FILE );
		$get['filename'] = self::OTHER;
		$got             = self::resolve( $get, self::pos_server( self::OTHER ) );
		$this->assertSame( array( 403, 'Bad link' ), array( $got['status'], $got['message'] ) );

		$get = self::link( self::FILE );
		unset( $get['sig'] );
		$this->assertSame( 403, self::resolve( $get, self::pos_server( self::FILE ) )['status'], 'no sig' );
	}

	public function test_the_link_hmac_is_still_required_for_staff(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'edit_shop_orders' => true );
		$get                        = self::link( self::FILE );
		$get['sig']                 = str_repeat( 'a', 64 );
		$got                        = self::resolve( $get, array() );
		$this->assertSame( array( 403, 'Bad link' ), array( $got['status'], $got['message'] ) );
	}

	public function test_path_tricks_resolve_only_inside_the_sell_dir(): void {
		// A traversal filename is flattened by sanitize_file_name() before both the
		// link HMAC and the POS signature, so it can only name a sell-dir file.
		$evil = '../../wp-config.php';
		$get  = array( 'filename' => $evil, 'sig' => hash_hmac( 'sha256', $evil, wp_salt( 'auth' ) ) );
		$this->assertSame( 403, self::resolve( $get, self::pos_server( $evil ) )['status'] );
		$this->assertSame( 403, self::resolve( $get, self::pos_server( 'wp-config.php' ) )['status'] );
		// Even with a link HMAC over the flattened name, the file is looked up in the sell dir only.
		$get = self::link( 'wp-config.php' );
		$this->assertSame( 404, self::resolve( $get, self::pos_server( 'wp-config.php' ) )['status'] );
	}

	public function test_a_missing_photo_is_404_after_a_valid_signature(): void {
		$name = 'photo_deleted.png';
		$this->assertSame( 404, self::resolve( self::link( $name ), self::pos_server( $name ) )['status'] );
	}
}
