<?php
/**
 * Pos\Connection — the stored POS credentials, a call through them, and the
 * inbound signature check using the stored webhook secret. Also the old names
 * that must keep resolving (PosClient alias, ConsoleProxy).
 */

declare( strict_types=1 );

use FflCore\Dropship\ConsoleProxy;
use FflCore\Pos\Client;
use FflCore\Pos\Connection;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/pos/class-connection.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-pos-client.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-proxy.php';

final class ConnectionTest extends TestCase {

	private const CONNECTED = array( 'base_url' => 'https://pos.test/', 'api_key' => 'k', 'api_secret' => 's', 'webhook_secret' => 'wh' );

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_options'] = array( Connection::OPTION => self::CONNECTED );
	}

	public function test_the_option_key_is_the_historic_one(): void {
		$this->assertSame( 'ffl_core_dropship_pos', Connection::OPTION );
		$this->assertSame( Connection::OPTION, ConsoleProxy::OPTION_SETTINGS );
	}

	public function test_settings_reads_the_option_and_tolerates_a_missing_or_junk_one(): void {
		$this->assertSame( self::CONNECTED, Connection::settings() );
		$GLOBALS['__ffl_test_options'] = array();
		$this->assertSame( array(), Connection::settings() );
		$GLOBALS['__ffl_test_options'] = array( Connection::OPTION => 'junk' );
		$this->assertSame( array( 'junk' ), Connection::settings() );
		$this->assertFalse( Connection::configured() );
	}

	public function test_configured_needs_url_key_and_secret(): void {
		$this->assertTrue( Connection::configured() );
		foreach ( array( 'base_url', 'api_key', 'api_secret' ) as $missing ) {
			$settings = self::CONNECTED;
			unset( $settings[ $missing ] );
			$GLOBALS['__ffl_test_options'][ Connection::OPTION ] = $settings;
			$this->assertFalse( Connection::configured(), "without $missing" );
			$settings[ $missing ] = '';
			$GLOBALS['__ffl_test_options'][ Connection::OPTION ] = $settings;
			$this->assertFalse( Connection::configured(), "blank $missing" );
		}
	}


	public function test_call_goes_out_with_the_stored_token_and_returns_the_message(): void {
		HttpRecorder::stub( 'https://pos.test/api/method/some.method', 200, '{"message":{"ok":true}}' );

		$this->assertSame( array( 'ok' => true ), Connection::call( 'some.method', array( 'a' => 1 ), 9 ) );

		$this->assertCount( 1, HttpRecorder::$calls );
		$call = HttpRecorder::$calls[0];
		$this->assertSame( 'POST', $call['method'] );
		$this->assertSame( 'token k:s', $call['args']['headers']['Authorization'] );
		$this->assertSame( 9, $call['args']['timeout'] );
		$this->assertSame( array( 'a' => 1 ), json_decode( $call['args']['body'], true ) );
	}

	public function test_call_without_a_connection_is_an_error_and_sends_nothing(): void {
		$GLOBALS['__ffl_test_options'] = array();
		$result = Connection::call( 'some.method', array() );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'not_configured', $result->get_error_code() );
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	public function test_verify_inbound_uses_the_stored_webhook_secret(): void {
		$now  = 1_800_000_000;
		$body = '{"x":1}';
		$sig  = static fn( string $secret ) => hash_hmac( 'sha256', $now . '.' . $body, $secret );

		$this->assertTrue( Connection::verify_inbound( (string) $now, $sig( 'wh' ), $body, $now ) );
		$this->assertFalse( Connection::verify_inbound( (string) $now, $sig( 'k' ), $body, $now ), 'api key is not the webhook secret' );
		$this->assertFalse( Connection::verify_inbound( (string) ( $now - 600 ), $sig( 'wh' ), $body, $now ), 'outside the window' );

		unset( $GLOBALS['__ffl_test_options'][ Connection::OPTION ]['webhook_secret'] );
		$this->assertFalse( Connection::verify_inbound( (string) $now, $sig( '' ), $body, $now ), 'blank secret = inbound off' );
	}

	public function test_verify_inbound_defaults_now_to_the_clock(): void {
		$ts = time();
		$this->assertTrue( Connection::verify_inbound( (string) $ts, hash_hmac( 'sha256', $ts . '.b', 'wh' ), 'b' ) );
	}

	public function test_the_old_client_name_is_an_alias_of_the_new_one(): void {
		$this->assertSame( Client::class, ( new ReflectionClass( '\FflCore\Dropship\PosClient' ) )->getName() );
		$this->assertTrue( is_a( '\FflCore\Dropship\PosClient', Client::class, true ) );

		// Through the old name, the pure helpers behave as before.
		$this->assertSame( 'not_found', \FflCore\Dropship\PosClient::classify( 404, array() ) );
		$this->assertSame( 'forbidden', \FflCore\Dropship\PosClient::classify( 403, array() ) );
		$this->assertTrue( \FflCore\Dropship\PosClient::retryable( 'unreachable' ) );
		$this->assertFalse( \FflCore\Dropship\PosClient::retryable( 'forbidden' ) );
		$scrubbed = \FflCore\Dropship\PosClient::scrub( 'bad Authorization: token abc:def here' );
		$this->assertStringNotContainsString( 'abc:def', $scrubbed );
		$this->assertSame( 'boom', \FflCore\Dropship\PosClient::error_message( array( 'message' => 'boom' ), 500 ) );
		$this->assertSame( \FflCore\Dropship\PosClient::scrub( 'x' ), Client::scrub( 'x' ) );
	}
}
