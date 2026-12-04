<?php
/**
 * PosInquiry — the one-call hand-off of a website form submission to the POS CRM.
 * What matters: true ONLY when the POS says it filed the submission, and every
 * other outcome is a quiet false that the callers turn into their email fallback.
 */

declare( strict_types=1 );

use FflCore\Crm\PosInquiry;
use FflCore\Dropship\ConsoleProxy;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/crm/class-pos-inquiry.php';

final class PosInquiryTest extends TestCase {

	private const URL = 'https://pos.test/api/method/ffl_woo_sync.woocommerce.client_api.web_inquiry';

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_options'] = array(
			ConsoleProxy::OPTION_SETTINGS => array( 'base_url' => 'https://pos.test/', 'api_key' => 'k', 'api_secret' => 's' ),
		);
	}

	private static function payload(): array {
		return array( 'kind' => 'ask', 'email' => 'ann@example.com', 'full_name' => 'Ann Lee', 'sku' => 'ITEM::SN1' );
	}

	public function test_filed_true_is_true_and_the_request_has_the_expected_shape(): void {
		HttpRecorder::stub( self::URL, 200, '{"message":{"filed":true,"doctype":"CRM Lead","name":"L-1","created":true}}' );

		$this->assertTrue( PosInquiry::send( self::payload() + array( 'event_id' => 'evt-1' ) ) );

		$this->assertCount( 1, HttpRecorder::$calls );
		$call = HttpRecorder::$calls[0];
		$this->assertSame( 'POST', $call['method'] );
		$this->assertSame( self::URL, $call['url'] );
		$this->assertSame( 'token k:s', $call['args']['headers']['Authorization'] );
		$this->assertSame( 8, $call['args']['timeout'], 'the visitor is waiting' );
		$this->assertSame(
			array( 'kind' => 'ask', 'email' => 'ann@example.com', 'full_name' => 'Ann Lee', 'sku' => 'ITEM::SN1', 'event_id' => 'evt-1' ),
			json_decode( $call['args']['body'], true )
		);
	}

	public function test_a_missing_event_id_is_generated_and_kept_when_given(): void {
		HttpRecorder::stub( self::URL, 200, '{"message":{"filed":true}}' );
		PosInquiry::send( self::payload() );
		PosInquiry::send( self::payload() );
		$first  = json_decode( HttpRecorder::$calls[0]['args']['body'], true )['event_id'];
		$second = json_decode( HttpRecorder::$calls[1]['args']['body'], true )['event_id'];
		$this->assertNotSame( '', $first );
		$this->assertLessThanOrEqual( 80, strlen( $first ) );
		$this->assertNotSame( $first, $second, 'each submission is its own event' );
	}

	public function test_not_configured_never_calls_the_pos(): void {
		foreach ( array( array(), array( 'base_url' => 'https://pos.test', 'api_key' => 'k' ) ) as $settings ) {
			$GLOBALS['__ffl_test_options'] = array( ConsoleProxy::OPTION_SETTINGS => $settings );
			$this->assertFalse( PosInquiry::send( self::payload() ) );
		}
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	public function test_every_other_outcome_is_false(): void {
		$cases = array(
			'unreachable'      => new WP_Error( 'http_request_failed', 'cURL error 28: timed out' ),
			'POS error'        => array( 'response' => array( 'code' => 500 ), 'body' => '{"exception":"boom"}' ),
			'not deployed'     => array( 'response' => array( 'code' => 417 ), 'body' => '{"exception":"Failed to get method for command ffl_woo_sync.woocommerce.client_api.web_inquiry with module has no attribute \'client_api\'"}' ),
			'filed false'      => array( 'response' => array( 'code' => 200 ), 'body' => '{"message":{"filed":false,"reason":"no email"}}' ),
			'filed not a bool' => array( 'response' => array( 'code' => 200 ), 'body' => '{"message":{"filed":"yes"}}' ),
			'not JSON'         => array( 'response' => array( 'code' => 200 ), 'body' => '<html>' ),
		);
		foreach ( $cases as $label => $response ) {
			HttpRecorder::reset();
			HttpRecorder::$responses[ self::URL ] = $response;
			$this->assertFalse( PosInquiry::send( self::payload() ), $label );
		}
	}

	public function test_configured_reflects_the_stored_connection(): void {
		$this->assertTrue( PosInquiry::configured() );
		$GLOBALS['__ffl_test_options'] = array();
		$this->assertFalse( PosInquiry::configured() );
	}
}
