<?php
/**
 * CenterAjax — the Drop-ship Center's proxy to the POS (Drop-ship v2 R4).
 *
 * The proxy is deliberately thin (decoupling item 8): nonce + capability, a verb
 * whitelist, the JSON passed through. What these tests pin is that each of those
 * holds, and that nothing else crept back in — the POS validates the arguments,
 * so the proxy must forward them untouched rather than re-shape them.
 */

declare( strict_types=1 );

use FflCore\Dropship\CenterAjax;
use FflCore\Dropship\ConsoleProxy;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'FFL_CORE_DIR' ) ) { define( 'FFL_CORE_DIR', __DIR__ . '/../../../opengunstore/' ); }
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}

require_once __DIR__ . '/../../../opengunstore/admin/class-center-ajax.php';

final class CenterAjaxTest extends TestCase {

	private const POS_BASE = 'https://pos.test';

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_caps']    = array( CenterAjax::CAPABILITY => true );
		$GLOBALS['__ffl_test_options'] = array(
			ConsoleProxy::OPTION_SETTINGS => array( 'base_url' => self::POS_BASE, 'api_key' => 'k', 'api_secret' => 's' ),
		);
		$_POST = array( 'nonce' => 'nonce:' . CenterAjax::NONCE_ACTION, 'verb' => 'overview', 'payload' => '{}' );
	}

	private function invoke(): FflCoreTestJsonResponse {
		try {
			( new CenterAjax() )->handle();
		} catch ( FflCoreTestJsonResponse $response ) {
			return $response;
		}
		$this->fail( 'handler returned without sending a JSON response' );
	}

	private function stub( string $method, int $code, array $body ): void {
		HttpRecorder::stub( self::POS_BASE . '/api/method/' . rawurlencode( $method ), $code, (string) wp_json_encode( $body ) );
	}

	// ------------------------------------------------------------ the near half

	public function test_no_capability_never_reaches_the_pos(): void {
		$GLOBALS['__ffl_test_caps'] = array();
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	public function test_a_bad_nonce_never_reaches_the_pos(): void {
		$_POST['nonce'] = 'nonce:ffl_dropship_console'; // the metabox's nonce is not this page's
		$res = $this->invoke();
		$this->assertSame( 403, $res->status );
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	public function test_a_verb_off_the_whitelist_never_reaches_the_pos(): void {
		foreach ( array( 'confirm', 'create', 'frappe.client.get_list', 'listing_bulk', 'catalog_browse', '' ) as $verb ) {
			$_POST['verb'] = $verb;
			$res = $this->invoke();
			$this->assertSame( 400, $res->status, $verb );
		}
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	public function test_every_verb_is_a_drop_ship_center_method(): void {
		foreach ( CenterAjax::pos_methods() as $method ) {
			$this->assertMatchesRegularExpression( '/^osa_dropship\.(center|console)\.[a-z_]+$/', $method );
		}
		// The per-distributor listing surface is gone (R5 deletes it on the POS).
		foreach ( array( 'catalog_browse', 'listing_update', 'listing_bulk', 'price_explain', 'pricing_get', 'pricing_save', 'console_status', 'distributors' ) as $gone ) {
			$this->assertNotContains( 'osa_dropship.console.' . $gone, CenterAjax::pos_methods() );
		}
		$this->assertSame( 'osa_dropship.center.product_update', CenterAjax::pos_method( 'product_update' ) );
		$this->assertSame( 'osa_dropship.console.rules_apply_status', CenterAjax::pos_method( 'rules_apply_status' ) );
	}

	// -------------------------------------------------------- JSON passthrough

	public function test_the_payload_reaches_the_pos_exactly_as_sent(): void {
		$payload = array(
			'item_code' => 'GLOCK-19',
			'changes'   => array( 'listing_status' => 'Active', 'distributor' => 'SS', 'exclude_sources' => array( 'RSR', 'Store' ), 'future_option' => 7 ),
		);
		$_POST['verb']    = 'product_update';
		$_POST['payload'] = (string) wp_json_encode( $payload );
		$this->stub( 'osa_dropship.center.product_update', 200, array( 'message' => array( 'item_code' => 'GLOCK-19', 'price' => 499.99 ) ) );

		$res = $this->invoke();

		$this->assertTrue( $res->success );
		$this->assertSame( 499.99, $res->data['price'] );
		$this->assertCount( 1, HttpRecorder::$calls );
		$call = HttpRecorder::$calls[0];
		$this->assertSame( self::POS_BASE . '/api/method/osa_dropship.center.product_update', $call['url'] );
		// An option the POS adds later passes through with no PHP change.
		$this->assertSame( $payload, json_decode( $call['args']['body'], true ) );
		$this->assertSame( 'token k:s', $call['args']['headers']['Authorization'] );
	}

	public function test_only_a_json_object_is_forwarded_as_arguments(): void {
		foreach ( array( '', 'not json', '[1,2]', '"text"', '{}' ) as $raw ) {
			$this->assertSame( '{}', wp_json_encode( CenterAjax::args( $raw ) ), $raw );
		}
		$this->assertSame( '{"filters":{"q":"glock"},"start":50}', wp_json_encode( CenterAjax::args( '{"filters":{"q":"glock"},"start":50}' ) ) );
	}

	/** r2#12: decoded as arrays, `{}` came back out as `[]` and a "0","1" object as a list. */
	public function test_empty_and_numeric_key_objects_reach_the_pos_as_objects(): void {
		$_POST['verb'] = 'products_listed';
		foreach ( array( '{"filters":{}}', '{}', '{"changes":{"0":"a","1":"b"},"keys":[]}' ) as $raw ) {
			HttpRecorder::reset();
			$_POST['payload'] = $raw;
			$this->invoke();
			$this->assertSame( $raw, HttpRecorder::$calls[0]['args']['body'] );
		}
	}

	public function test_catalog_wide_verbs_wait_longer(): void {
		$this->assertSame( 60, CenterAjax::timeout( 'rules_preview' ) );
		$this->assertSame( 60, CenterAjax::timeout( 'product_bulk' ) );
		$this->assertSame( 60, CenterAjax::timeout( 'catalog_vocab' ), 'r2#9: a cold vocabulary reads the whole catalog' );
		$this->assertSame( 20, CenterAjax::timeout( 'product_detail' ) );
	}

	// ----------------------------------------------------------------- errors

	public function test_a_pos_refusal_is_relayed_as_a_409_and_not_retryable(): void {
		$_POST['verb'] = 'product_update';
		$this->stub( 'osa_dropship.center.product_update', 417, array(
			'exception'        => 'frappe.exceptions.ValidationError: RSR is an excluded source for this product.',
			'_server_messages' => (string) wp_json_encode( array( (string) wp_json_encode( array( 'message' => 'RSR is an excluded source for this product. Make it a source again first.' ) ) ) ),
		) );
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertSame( 409, $res->status );
		$this->assertSame( 'RSR is an excluded source for this product. Make it a source again first.', $res->data['message'] );
		$this->assertFalse( $res->data['retryable'] );
	}

	public function test_a_pos_without_the_extension_says_to_install_it(): void {
		$this->stub( 'osa_dropship.center.overview', 417, array(
			'exception' => "frappe.exceptions.ValidationError: Failed to get method for command osa_dropship.center.overview with No module named 'osa_dropship'",
		) );
		$res = $this->invoke();
		$this->assertSame( 'not_deployed', $res->data['code'] );
		$this->assertStringContainsString( 'install the Drop-ship extension', $res->data['message'] );
	}

	public function test_a_switched_off_extension_says_so_not_the_api_key(): void {
		$this->stub( 'osa_dropship.center.overview', 403, array(
			'exception'        => 'frappe.exceptions.PermissionError',
			'_server_messages' => json_encode( array( json_encode( array( 'message' => 'OSA Dropship is turned off for this store. A manager can turn it on under Settings → Extensions.' ) ) ) ),
		) );
		$res = $this->invoke();
		$this->assertSame( 'switched_off', $res->data['code'] );
		$this->assertStringContainsString( 'turned off on the POS', $res->data['message'] );
		$this->assertFalse( $res->data['retryable'] );
	}

	/** r2#6: a bug inside a deployed method is shown, not read as "update the POS". */
	public function test_an_error_inside_a_deployed_method_is_not_not_deployed(): void {
		$_POST['verb'] = 'product_detail';
		$this->stub( 'osa_dropship.center.product_detail', 500, array(
			'exception' => "AttributeError: 'NoneType' object has no attribute 'get'",
		) );
		$res = $this->invoke();
		$this->assertSame( 'http_error', $res->data['code'] );
		$this->assertStringContainsString( "has no attribute 'get'", $res->data['message'] );

		// …while the POS saying this very method is missing still is.
		$method = 'osa_dropship.center.product_detail';
		$this->assertSame( 'not_deployed', \FflCore\Dropship\PosClient::classify( 417, array( 'exception' => "frappe.exceptions.ValidationError: Failed to get method for command $method with module 'osa_dropship.center' has no attribute 'product_detail'" ), $method ) );
		$this->assertSame( 'not_deployed', \FflCore\Dropship\PosClient::classify( 417, array( 'exception' => "Failed to get method for command $method with No module named 'osa_dropship'" ), $method ) );
		$this->assertSame( 'not_deployed', \FflCore\Dropship\PosClient::classify( 403, array( 'exception' => "frappe.exceptions.PermissionError: Function $method is not whitelisted." ), $method ) );
		// Installed but switched off: the extension's gate, not a missing role on the key.
		$this->assertSame( 'switched_off', \FflCore\Dropship\PosClient::classify( 403, array( 'exception' => 'frappe.exceptions.PermissionError', '_server_messages' => json_encode( array( json_encode( array( 'message' => 'OSA Dropship is turned off for this store. A manager can turn it on under Settings → Extensions.' ) ) ) ) ), $method ) );
		$this->assertSame( 'forbidden', \FflCore\Dropship\PosClient::classify( 403, array( 'exception' => 'frappe.exceptions.PermissionError' ), $method ) );
		// A deployed module failing to import something else is a fault, not a missing method.
		$this->assertSame( 'http_error', \FflCore\Dropship\PosClient::classify( 500, array( 'exception' => "Failed to get method for command $method with No module named 'requests'" ), $method ) );
		$this->assertFalse( \FflCore\Dropship\PosClient::retryable( 'timeout' ), 'PosClient never produces timeout' );
		$this->assertTrue( \FflCore\Dropship\PosClient::retryable( 'unreachable' ) );
	}

	public function test_no_connection_points_at_the_settings(): void {
		$GLOBALS['__ffl_test_options'] = array();
		$res = $this->invoke();
		$this->assertSame( 'not_configured', $res->data['code'] );
		$this->assertStringContainsString( 'Dropship → Settings', $res->data['message'] );
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	public function test_a_relayed_message_never_carries_the_key(): void {
		// "Authorization: token <key>:<secret>" used to lose the keyword and keep the pair.
		$payload = CenterAjax::error_payload( 'http_error', 'Bad header Authorization: token abc:def' );
		$this->assertStringNotContainsString( 'abc:def', $payload['message'] );
		$this->assertStringNotContainsString( 'def', CenterAjax::error_payload( 'http_error', 'api_secret=def' )['message'] );
		$this->assertTrue( $payload['retryable'] );
	}
}
