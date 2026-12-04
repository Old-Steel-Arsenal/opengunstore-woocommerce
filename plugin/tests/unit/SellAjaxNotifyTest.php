<?php
/**
 * SellAjax::notify_staff — who hears about a sell-your-gun submission: the POS CRM
 * when it files it (and then no email), the staff email when it does not.
 *
 * handle_submit itself needs real uploaded files and is not exercised here; this
 * is the step it ends with.
 */

declare( strict_types=1 );

use FflCore\Dropship\ConsoleProxy;
use FflCore\SellAjax;
use FflCore\SellSubmission;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$GLOBALS['__ffl_test_mail'][] = compact( 'to', 'subject', 'message', 'headers' );
		return $GLOBALS['__ffl_test_mail_result'] ?? true;
	}
}
if ( ! function_exists( 'wp_get_referer' ) ) {
	function wp_get_referer() { return 'https://example.test/we-buy-guns/'; }
}

require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-sell-submission.php';
require_once __DIR__ . '/../../opengunstore/public/class-sell-ajax.php';

final class SellAjaxNotifyTest extends TestCase {

	private const POS_URL = 'https://pos.test/api/method/ffl_woo_sync.woocommerce.client_api.web_inquiry';

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_mail'] = array();
		unset( $GLOBALS['__ffl_test_mail_result'] );
		$GLOBALS['__ffl_test_options'] = array(
			'admin_email'                 => 'owner@example.test',
			'ffl_core_sell_notify_email'  => 'buying@example.test',
			ConsoleProxy::OPTION_SETTINGS => array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's' ),
		);
		FflCoreTestWc::install( array( 'US' => array( 'TX' => 'Texas' ) ) );
	}

	protected function tearDown(): void {
		FflCoreTestWc::uninstall();
	}

	private static function data(): array {
		return SellSubmission::from_post(
			array(
				'firearm_type' => 'rifle', 'manufacturer' => 'Colt', 'model' => 'M1911', 'caliber' => '.45 ACP',
				'condition' => 'good', 'original_box' => 'no', 'name' => 'Dana Reyes', 'email' => 'seller@example.com',
				'phone' => '972 555 0101', 'preferred_contact' => 'phone', 'address_1' => '1 Main St', 'city' => 'Dallas',
				'state' => 'TX', 'zip' => '75201', 'acknowledge' => '1',
			)
		)['data'];
	}

	public function test_filed_in_the_crm_sends_no_email(): void {
		HttpRecorder::stub( self::POS_URL, 200, '{"message":{"filed":true}}' );

		$this->assertTrue( ( new SellAjax() )->notify_staff( self::data(), array( 'https://example.test/photo/1' ), 'REF-AB12CD', '203.0.113.9' ) );

		$this->assertSame( array(), $GLOBALS['__ffl_test_mail'] );
		$sent = json_decode( HttpRecorder::$calls[0]['args']['body'], true );
		$this->assertSame( 'sell_gun', $sent['kind'] );
		$this->assertSame( 'REF-AB12CD', $sent['details']['Reference'] );
		$this->assertSame( array( 'https://example.test/photo/1' ), $sent['photos'] );
		$this->assertSame( 'Colt', $sent['details']['Manufacturer'] );
	}

	public function test_not_filed_emails_staff_as_before(): void {
		$GLOBALS['__ffl_test_options']['ffl_seo_settings'] = array( 'profile' => array( 'name' => 'Acme Arms' ) );
		foreach ( array( '{"message":{"filed":false}}', '{"exception":"boom"}' ) as $answer ) {
			$GLOBALS['__ffl_test_mail'] = array();
			HttpRecorder::stub( self::POS_URL, str_contains( $answer, 'boom' ) ? 500 : 200, $answer );

			$this->assertTrue( ( new SellAjax() )->notify_staff( self::data(), array( 'https://example.test/photo/1' ), 'REF-AB12CD', '203.0.113.9' ) );

			$this->assertCount( 1, $GLOBALS['__ffl_test_mail'] );
			$mail = $GLOBALS['__ffl_test_mail'][0];
			$this->assertSame( 'buying@example.test', $mail['to'] );
			$this->assertSame( '[Acme Arms] We Buy Guns: Colt M1911 · REF-AB12CD', $mail['subject'] );
			$this->assertStringContainsString( '1. https://example.test/photo/1', $mail['message'] );
		}
	}

	public function test_no_pos_connection_emails_staff(): void {
		$GLOBALS['__ffl_test_options'][ ConsoleProxy::OPTION_SETTINGS ] = array();
		$this->assertTrue( ( new SellAjax() )->notify_staff( self::data(), array(), 'REF-AB12CD', '203.0.113.9' ) );
		$this->assertCount( 1, $GLOBALS['__ffl_test_mail'] );
		$this->assertSame( array(), HttpRecorder::$calls );
	}

	public function test_neither_took_it_is_false_so_the_photos_are_removed(): void {
		$GLOBALS['__ffl_test_mail_result'] = false;
		HttpRecorder::stub( self::POS_URL, 200, '{"message":{"filed":false}}' );
		$log = tempnam( sys_get_temp_dir(), 'sell' );
		$old = ini_set( 'error_log', $log ); // notify_staff logs the failed email.

		$took = ( new SellAjax() )->notify_staff( self::data(), array(), 'REF-AB12CD', '203.0.113.9' );

		ini_set( 'error_log', (string) $old );
		$this->assertFalse( $took );
		$this->assertStringContainsString( 'REF-AB12CD email failed', (string) file_get_contents( $log ) );
		unlink( $log );
	}
}
