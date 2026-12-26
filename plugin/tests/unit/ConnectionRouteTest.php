<?php
/**
 * `ffl-core/v1/pos-connection`: what it accepts, who may call it, and that a
 * connection which cannot reach the POS is never stored.
 */
declare( strict_types=1 );

use FflCore\Pos\Connection;
use FflCore\Pos\ConnectionRoute;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_get_environment_type' ) ) {
	function wp_get_environment_type(): string { return $GLOBALS['__ffl_test_env'] ?? 'production'; }
}
if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl(): bool { return ! empty( $GLOBALS['__ffl_test_ssl'] ); }
}
if ( ! function_exists( 'rest_authorization_required_code' ) ) {
	function rest_authorization_required_code(): int { return 401; }
}
if ( ! function_exists( 'rest_get_url_prefix' ) ) {
	function rest_get_url_prefix(): string { return 'wp-json'; }
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id(): int { return 0; }
}

final class ConnectionRouteJsonRequest extends WP_REST_Request {
	public function __construct( private array $json, private array $headers = array(), array $params = array() ) { parent::__construct( $params ); }
	public function get_json_params(): array { return $this->json; }
	public function get_header( $key ) { return $this->headers[ strtolower( (string) $key ) ] ?? null; }
}

final class ConnectionRouteTest extends TestCase {

	private const GOOD = array(
		'base_url'       => 'https://pos.example.test/',
		'api_key'        => 'k',
		'api_secret'     => 's',
		'webhook_secret' => 'w',
	);

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array();
		$GLOBALS['__ffl_test_caps']    = array();
		$GLOBALS['__ffl_test_env']     = 'production';
		$GLOBALS['__ffl_test_ssl']     = true;
		HttpRecorder::reset();
	}

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $_POST['rest_route'] );
	}

	public function test_all_four_fields_are_required(): void {
		foreach ( array_keys( self::GOOD ) as $field ) {
			$body = self::GOOD;
			unset( $body[ $field ] );
			$result = ConnectionRoute::parse( $body );
			$this->assertInstanceOf( WP_Error::class, $result, $field );
			$this->assertSame( 400, $result->get_error_data()['status'] );
		}
	}

	public function test_the_pos_address_must_be_https_outside_local(): void {
		$result = ConnectionRoute::parse( array( 'base_url' => 'http://pos.example.test' ) + self::GOOD );
		$this->assertInstanceOf( WP_Error::class, $result );

		$GLOBALS['__ffl_test_env'] = 'local';
		$this->assertSame( 'http://pos.example.test', ConnectionRoute::parse( array( 'base_url' => 'http://pos.example.test' ) + self::GOOD )['base_url'] );
	}

	public function test_a_good_body_is_trimmed(): void {
		$this->assertSame(
			array( 'base_url' => 'https://pos.example.test' ) + self::GOOD,
			ConnectionRoute::parse( array_map( static fn( $v ) => " {$v} ", self::GOOD ) )
		);
	}

	public function test_only_a_woocommerce_manager_over_https_may_call_it(): void {
		$this->assertInstanceOf( WP_Error::class, ConnectionRoute::allowed() );

		$GLOBALS['__ffl_test_caps']['manage_woocommerce'] = true;
		$this->assertTrue( ConnectionRoute::allowed() );

		$GLOBALS['__ffl_test_ssl'] = false;
		$this->assertSame( 403, ConnectionRoute::allowed()->get_error_data()['status'] );

		$GLOBALS['__ffl_test_env'] = 'local';
		$this->assertTrue( ConnectionRoute::allowed() );
	}

	public function test_only_an_administrator_may_store_credentials(): void {
		$this->assertInstanceOf( WP_Error::class, ConnectionRoute::allowed_to_write() );

		// A shop manager can read the status but cannot repoint the store at another POS.
		$GLOBALS['__ffl_test_caps']['manage_woocommerce'] = true;
		$refused = ConnectionRoute::allowed_to_write();
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertSame( 'rest_forbidden', $refused->get_error_code() );

		$GLOBALS['__ffl_test_caps']['manage_options'] = true;
		$this->assertTrue( ConnectionRoute::allowed_to_write() );

		$GLOBALS['__ffl_test_ssl'] = false;
		$this->assertSame( 403, ConnectionRoute::allowed_to_write()->get_error_data()['status'], 'HTTPS is still required of an administrator.' );
	}

	public function test_woocommerce_authenticates_this_route_and_no_other(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/pos-connection';
		$this->assertTrue( ConnectionRoute::is_ours( false ) );
		$_SERVER['REQUEST_URI'] = '/?rest_route=%2Fffl-core%2Fv1%2Fpos-connection';
		$this->assertTrue( ConnectionRoute::is_ours( false ) );
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/dropship-status';
		$this->assertFalse( ConnectionRoute::is_ours( false ) );
		$this->assertTrue( ConnectionRoute::is_ours( true ), "WooCommerce's own routes stay its own." );
		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_the_route_named_in_a_query_string_authenticates_nothing_else(): void {
		foreach (
			array(
				'/wp-json/wp/v2/plugins?x=/wp-json/ffl-core/v1/pos-connection',
				'/wp-json/wp/v2/users?x=1&y=rest_route=/ffl-core/v1/pos-connection',
				'/wp-json/wp/v2/users?x=rest_route%3D%2Fffl-core%2Fv1%2Fpos-connection',
				'/wp-json/ffl-core/v1/pos-connection/../../../wp/v2/users',
			) as $uri
		) {
			$_SERVER['REQUEST_URI'] = $uri;
			$this->assertFalse( ConnectionRoute::is_ours( false ), $uri );
		}
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/pos-connection/';
		$this->assertTrue( ConnectionRoute::is_ours( false ), 'WordPress answers the trailing slash too.' );
	}

	/** WordPress serves rest_route from the form body, then the query string, and only then the path. */
	public function test_our_path_with_another_rest_route_is_not_ours(): void {
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/pos-connection?rest_route=/wp/v2/plugins';
		$this->assertFalse( ConnectionRoute::is_ours( false ), 'query string' );
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/pos-connection?rest_route[]=/ffl-core/v1/pos-connection';
		$this->assertFalse( ConnectionRoute::is_ours( false ), 'not a route' );
		$_SERVER['REQUEST_URI'] = '/wp-json/ffl-core/v1/pos-connection';
		$_POST['rest_route']    = '/wp/v2/plugins';
		$this->assertFalse( ConnectionRoute::is_ours( false ), 'form body' );
		$_POST['rest_route'] = '/ffl-core/v1/pos-connection';
		$this->assertTrue( ConnectionRoute::is_ours( false ) );
		unset( $_POST['rest_route'] );
	}

	public function test_credentials_that_cannot_reach_the_pos_are_not_stored(): void {
		$GLOBALS['__ffl_test_options'][ Connection::OPTION ] = array( 'base_url' => 'https://old.example.test', 'api_key' => 'old' );
		HttpRecorder::stub( 'https://pos.example.test/api/method/' . rawurlencode( ConnectionRoute::PROBE ), 401, '{"exc_type":"AuthenticationError"}' );

		$result = ( new ConnectionRoute() )->put( new ConnectionRouteJsonRequest( self::GOOD ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'pos_unreachable', $result->get_error_code() );
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertSame( 'old', $GLOBALS['__ffl_test_options'][ Connection::OPTION ]['api_key'] );
	}

	public function test_credentials_that_reach_the_pos_replace_the_old_ones_and_keep_the_rest(): void {
		$GLOBALS['__ffl_test_options'][ Connection::OPTION ] = array( 'api_key' => 'old', 'console_note' => 'kept' );
		HttpRecorder::stub( 'https://pos.example.test/api/method/' . rawurlencode( ConnectionRoute::PROBE ), 200, '{"message":"webshop@pos"}' );

		$result = ( new ConnectionRoute() )->put( new ConnectionRouteJsonRequest( self::GOOD ) );

		$this->assertSame( array( 'connected' => true ), $result->get_data() );
		$stored = $GLOBALS['__ffl_test_options'][ Connection::OPTION ];
		$this->assertSame( 'https://pos.example.test', $stored['base_url'] );
		$this->assertSame( 'k', $stored['api_key'] );
		$this->assertSame( 'w', $stored['webhook_secret'] );
		$this->assertSame( 'kept', $stored['console_note'] );
		$this->assertTrue( Connection::configured() );
		$this->assertSame( 'token k:s', HttpRecorder::$calls[0]['args']['headers']['Authorization'] );
	}

	public function test_get_reports_the_connection_without_its_secrets(): void {
		$GLOBALS['__ffl_test_options'][ Connection::OPTION ] = array( 'base_url' => 'https://pos.example.test' ) + self::GOOD;
		$data = ( new ConnectionRoute() )->get()->get_data();
		$this->assertSame( array( 'connected' => true, 'base_url' => 'https://pos.example.test' ), $data );
	}

	public function test_the_consumer_key_is_found_wherever_woocommerce_read_it(): void {
		$none = new ConnectionRouteJsonRequest( array() );
		$this->assertSame( 'ck_php', ConnectionRoute::consumer_key( $none, array( 'PHP_AUTH_USER' => 'ck_php' ) ) );
		$basic = new ConnectionRouteJsonRequest( array(), array( 'authorization' => 'Basic ' . base64_encode( 'ck_hdr:cs_secret' ) ) );
		$this->assertSame( 'ck_hdr', ConnectionRoute::consumer_key( $basic, array( 'X' => 1 ) ) );
		$query = new ConnectionRouteJsonRequest( array(), array(), array( 'consumer_key' => 'ck_q' ) );
		$this->assertSame( 'ck_q', ConnectionRoute::consumer_key( $query, array( 'X' => 1 ) ) );
		$oauth = new ConnectionRouteJsonRequest( array(), array(), array( 'oauth_consumer_key' => 'ck_o' ) );
		$this->assertSame( 'ck_o', ConnectionRoute::consumer_key( $oauth, array( 'X' => 1 ) ) );
		$this->assertSame( '', ConnectionRoute::consumer_key( $none, array( 'PHP_AUTH_USER' => 'admin' ) ), 'A username is not a consumer key.' );
	}
}
