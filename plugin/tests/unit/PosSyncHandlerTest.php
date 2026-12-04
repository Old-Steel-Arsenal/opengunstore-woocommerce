<?php
/**
 * PosSyncMetabox::handle() — the AJAX boundary (r1 audit: this handler had
 * zero tests while spec AC7 promised them; the bootstrap's terminating
 * wp_send_json_* stubs exist precisely for these rejection branches).
 *
 * Covered: authorize() gating (capability / nonce), invalid direction & SKU,
 * the canonical ConsoleProxy error mapping for a client-level failure
 * (not_configured), a POS guard refusal (ok:false via a stubbed HTTP round
 * trip) surfacing as an error, and the success passthrough.
 */

declare( strict_types=1 );

use FflCore\Dropship\ConsoleProxy;
use FflCore\PosSyncMetabox;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

if ( ! function_exists( 'absint' ) ) {
	function absint( $v ): int { return abs( (int) $v ); }
}
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) {
		return $GLOBALS['__ffl_test_products'][ (int) $id ] ?? false;
	}
}

require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../opengunstore/includes/dropship/class-console-proxy.php';
require_once __DIR__ . '/../../opengunstore/admin/class-pos-sync-metabox.php';

final class PosSyncHandlerTest extends TestCase {

	private const POS_BASE = 'https://pos.test';

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_caps']     = array( ConsoleProxy::CAPABILITY => true );
		$GLOBALS['__ffl_test_options']  = array();
		$GLOBALS['__ffl_test_products'] = array();
		$_POST = array(
			'nonce'      => 'nonce:' . PosSyncMetabox::NONCE_ACTION,
			'product_id' => '7',
			'direction'  => 'woo_to_pos',
		);
		$this->product( 7, 'AMMO-9MM' );
	}

	private function product( int $id, string $sku ): void {
		$GLOBALS['__ffl_test_products'][ $id ] = new class( $sku ) {
			public function __construct( private string $sku ) {}
			public function get_sku(): string { return $this->sku; }
		};
	}

	private function configure_pos(): void {
		$GLOBALS['__ffl_test_options'][ ConsoleProxy::OPTION_SETTINGS ] = array(
			'base_url'   => self::POS_BASE,
			'api_key'    => 'k',
			'api_secret' => 's',
		);
	}

	private function stub_pos( string $method, array $message, int $code = 200 ): void {
		HttpRecorder::stub(
			self::POS_BASE . '/api/method/' . rawurlencode( $method ),
			$code,
			(string) wp_json_encode( array( 'message' => $message ) )
		);
	}

	private function invoke(): FflCoreTestJsonResponse {
		try {
			( new PosSyncMetabox() )->handle();
		} catch ( FflCoreTestJsonResponse $response ) {
			return $response;
		}
		$this->fail( 'handler returned without sending a JSON response' );
	}

	public function test_missing_capability_is_rejected_with_the_console_403(): void {
		$GLOBALS['__ffl_test_caps'] = array();
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertSame( 403, $res->status );
		$this->assertSame( 'ffl_dropship_forbidden', $res->data['code'] );
	}

	public function test_bad_nonce_is_rejected_with_the_console_403(): void {
		$_POST['nonce'] = 'nonce:stale-or-forged';
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertSame( 403, $res->status );
	}

	public function test_unknown_direction_is_a_400(): void {
		$_POST['direction'] = 'sideways';
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertSame( 400, $res->status );
	}

	public function test_missing_product_or_sku_is_a_400(): void {
		$_POST['product_id'] = '9999'; // no such product
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertSame( 400, $res->status );
	}

	public function test_unconfigured_pos_maps_through_the_console_error_payload(): void {
		// No stored settings → PosClient answers WP_Error('not_configured');
		// the handler must translate via ConsoleProxy::error_payload/status,
		// not a hand-rolled message (r1 reuse audit).
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertSame( 'not_configured', $res->data['code'] );
		$this->assertSame( ConsoleProxy::error_status( 'not_configured' ), $res->status );
		$this->assertArrayHasKey( 'retryable', $res->data );
	}

	public function test_pos_guard_refusal_surfaces_as_an_error_not_a_green_toast(): void {
		$this->configure_pos();
		$_POST['direction'] = 'pos_to_woo';
		$this->stub_pos(
			'ffl_woo_sync.woocommerce.client_api.push_item_now',
			array( 'ok' => false, 'message' => 'no sell price token k:s' )
		);
		$res = $this->invoke();
		$this->assertFalse( $res->success );
		$this->assertStringContainsString( 'no sell price', $res->data['message'] );
		// The scrubber ran: the credential-shaped tail must not survive.
		$this->assertStringNotContainsString( 'k:s', $res->data['message'] );
	}

	public function test_pos_call_carries_the_90s_budget(): void {
		// The 4th PosClient::call argument IS ruling #9's WP half — losing it
		// silently reverts the r1 timeout major (r2 code audit pin).
		$this->configure_pos();
		$this->stub_pos(
			'ffl_woo_sync.woocommerce.client_api.pull_product_from_woo',
			array( 'ok' => true )
		);
		$this->invoke();
		$this->assertSame(
			PosSyncMetabox::TIMEOUT_SECONDS,
			HttpRecorder::$calls[0]['args']['timeout']
		);
	}

	public function test_request_supplied_sku_is_ignored(): void {
		// The SKU must come from the server-side product — a forged
		// $_POST['sku'] must never reach the POS (r2 code audit pin).
		$this->configure_pos();
		$_POST['sku'] = 'EVIL::INJECTED';
		$this->stub_pos(
			'ffl_woo_sync.woocommerce.client_api.pull_product_from_woo',
			array( 'ok' => true )
		);
		$this->invoke();
		$body = json_decode( (string) HttpRecorder::$calls[0]['args']['body'], true );
		$this->assertSame( 'AMMO-9MM', $body['sku'] );
	}

	public function test_successful_pull_passes_the_pos_result_through(): void {
		$this->configure_pos();
		$this->stub_pos(
			'ffl_woo_sync.woocommerce.client_api.pull_product_from_woo',
			array(
				'ok'              => true,
				'doctype'         => 'Item',
				'name'            => 'AMMO-9MM',
				'updated'         => array( 'item_name' => 'Edited In Woo' ),
				'images_imported' => 2,
				'image_errors'    => array(),
			)
		);
		$res = $this->invoke();
		$this->assertTrue( $res->success );
		$this->assertSame( 2, $res->data['images_imported'] );
		$this->assertSame( 'Edited In Woo', $res->data['updated']['item_name'] );
	}
}
