<?php
/**
 * "Ask about this gun": when the button shows, what the markup carries, and the
 * public endpoint's guards (token, honeypot, age window, rate limit, validation)
 * and hand-off (POS CRM, and a staff email either way).
 */

declare( strict_types=1 );

use FflCore\Crm\AskAboutGun;
use FflCore\Dropship\ConsoleProxy;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }
if ( ! defined( 'FFL_CORE_URL' ) ) { define( 'FFL_CORE_URL', 'https://example.test/wp-content/plugins/opengunstore/' ); }
if ( ! defined( 'FFL_CORE_VERSION' ) ) { define( 'FFL_CORE_VERSION', 'test' ); }
if ( ! defined( 'FFL_CORE_DIR' ) ) { define( 'FFL_CORE_DIR', dirname( __DIR__, 3 ) . '/opengunstore/' ); }
if ( ! function_exists( 'absint' ) ) {
	function absint( $v ): int { return abs( (int) $v ); }
}
if ( ! function_exists( 'wc_get_product' ) ) {
	function wc_get_product( $id ) { return $GLOBALS['__ffl_test_products'][ (int) $id ] ?? false; }
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) { return $GLOBALS['__ffl_test_transients'][ $key ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ): bool { $GLOBALS['__ffl_test_transients'][ $key ] = $value; return true; }
}
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$GLOBALS['__ffl_test_mail'][] = compact( 'to', 'subject', 'message', 'headers' );
		return $GLOBALS['__ffl_test_mail_result'] ?? true;
	}
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( $handle, ...$args ) { $GLOBALS['__ffl_test_enqueued'][] = $handle; }
}
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( $handle, ...$args ) { $GLOBALS['__ffl_test_enqueued'][] = $handle; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}

require_once __DIR__ . '/../../../opengunstore/includes/crm/class-ask-about-gun.php';

/** Product double: the getters AskAboutGun reads. */
final class AskFakeProduct extends \WC_Product {
	public function __construct(
		private int $id,
		private string $sku = 'ITEM-1::SN123',
		private string $status = 'publish',
		private string $name = 'Colt M1911 .45 ACP',
		private bool $in_stock = true
	) {}
	public function is_in_stock(): bool { return $this->in_stock; }
	public function get_id(): int { return $this->id; }
	public function get_sku( $context = 'view' ): string { return $this->sku; }
	public function get_status( $context = 'view' ): string { return $this->status; }
	public function get_name(): string { return $this->name; }
	public function get_permalink(): string { return 'https://example.test/product/colt-' . $this->id . '/'; }
}

final class AskAboutGunTest extends TestCase {
	public function test_a_sold_gun_is_not_one_to_ask_about(): void {
		$this->assertTrue( AskAboutGun::askable( new AskFakeProduct( 7 ) ) );
		$this->assertFalse( AskAboutGun::askable( new AskFakeProduct( 7, 'ITEM-1::SN123', 'publish', 'Colt', false ) ) );
	}


	private const POS_URL = 'https://pos.test/api/method/ffl_woo_sync.woocommerce.client_api.web_inquiry';
	private const IP      = '203.0.113.9';

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_products']   = array( 7 => new AskFakeProduct( 7 ) );
		$GLOBALS['__ffl_test_transients'] = array();
		$GLOBALS['wpdb']                  = new \FflCore\Tests\RateLimitDb();
		$GLOBALS['__ffl_test_mail']       = array();
		$GLOBALS['__ffl_test_enqueued']   = array();
		$GLOBALS['osa_bc']                = array( 'is_product' => true, 'queried_id' => 7 );
		$GLOBALS['__ffl_test_options']    = array(
			'admin_email'                 => 'owner@example.test',
			'ffl_core_map_recipient'      => 'sales@example.test',
			ConsoleProxy::OPTION_SETTINGS => array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's' ),
		);
		unset( $GLOBALS['__ffl_test_mail_result'] );
		$_SERVER['REMOTE_ADDR']    = self::IP;
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array();
		ffl_test_reset_hooks();
	}

	protected function tearDown(): void {
		$GLOBALS['osa_bc'] = array();
		$_POST             = array();
		unset( $GLOBALS['wpdb'] );
		ffl_test_reset_hooks();
	}

	// ─── When the button shows ────────────────────────────────────────────────

	private const BUY_ROW = array(
		'blockName'   => 'core/group',
		'innerBlocks' => array( array( 'blockName' => 'woocommerce/product-price' ), array( 'blockName' => 'woocommerce/add-to-cart-form' ) ),
	);

	private function page( array $block = self::BUY_ROW ): string {
		return (string) ( new AskAboutGun() )->filter_buy_row( '<div class="buy-row">ROW</div>', $block );
	}

	public function test_a_serial_sku_with_a_configured_pos_gets_the_button_after_the_buy_row(): void {
		$html = $this->page();
		$this->assertStringStartsWith( '<div class="buy-row">ROW</div><div class="osa-ask"', $html );
		$this->assertStringContainsString( '>Ask about this gun</button>', $html );
		$this->assertSame( array( 'ffl-core-ask-gun', 'ffl-core-ask-gun' ), $GLOBALS['__ffl_test_enqueued'], 'style + script' );
	}

	public function test_it_also_shows_where_the_price_is_hidden(): void {
		// The MAP box replaces the add-to-cart form inside the same buy row: the
		// group is still the buy row, so nothing here depends on the form's output.
		$GLOBALS['ffl_test_post_meta'][7] = array( '_osa_map_price' => '999.00', '_osa_map_mode' => 'Email for price' );
		$this->assertStringContainsString( 'osa-ask__toggle', $this->page() );
	}

	public function test_no_button_without_a_serial_in_the_sku(): void {
		foreach ( array( 'ITEM-1', '', 'ITEM-1::', 'ITEM-1:: ' ) as $sku ) {
			$GLOBALS['__ffl_test_products'][7] = new AskFakeProduct( 7, $sku );
			$this->assertSame( '<div class="buy-row">ROW</div>', $this->page(), 'sku "' . $sku . '"' );
		}
		$this->assertSame( array(), $GLOBALS['__ffl_test_enqueued'] );
	}

	public function test_no_button_when_the_pos_is_not_configured(): void {
		foreach ( array( array(), array( 'base_url' => 'https://pos.test', 'api_key' => 'k' ) ) as $settings ) {
			$GLOBALS['__ffl_test_options'][ ConsoleProxy::OPTION_SETTINGS ] = $settings;
			$this->assertSame( '<div class="buy-row">ROW</div>', $this->page() );
		}
	}

	public function test_no_button_elsewhere(): void {
		$GLOBALS['__ffl_test_products'][7] = new AskFakeProduct( 7, 'ITEM-1::SN123', 'draft' );
		$this->assertSame( '<div class="buy-row">ROW</div>', $this->page(), 'unpublished' );
		$GLOBALS['__ffl_test_products'][7] = new AskFakeProduct( 7 );
		$this->assertSame( '<div class="buy-row">ROW</div>', $this->page( array( 'blockName' => 'core/group', 'innerBlocks' => array() ) ), 'any other group' );
		$GLOBALS['osa_bc']['is_product'] = false;
		$this->assertSame( '<div class="buy-row">ROW</div>', $this->page(), 'not a product page' );
		$GLOBALS['osa_bc'] = array( 'is_product' => true, 'queried_id' => 999 );
		$this->assertSame( '<div class="buy-row">ROW</div>', $this->page(), 'no such product' );
	}

	public function test_the_box_renders_once_per_page(): void {
		$ask = new AskAboutGun();
		$ask->filter_buy_row( 'A', self::BUY_ROW );
		$this->assertSame( 'B', $ask->filter_buy_row( 'B', self::BUY_ROW ) );
	}

	public function test_markup_is_cacheable_and_accessible(): void {
		$html = $this->page();
		$this->assertStringNotContainsString( 'nonce', strtolower( $html ), 'nothing per visitor in a cached page' );
		$this->assertDoesNotMatchRegularExpression( '/name="(_nonce|ts|sig)"/', $html );
		$this->assertStringContainsString( 'data-ajax="https://example.test/wp-admin/admin-ajax.php"', $html );
		$this->assertStringContainsString( 'data-token-action="ffl_core_ask_token"', $html );
		$this->assertStringContainsString( 'data-submit-action="ffl_core_ask_submit"', $html );
		$this->assertStringContainsString( 'aria-expanded="false" aria-controls="osa-ask-7-form"', $html );
		$this->assertMatchesRegularExpression( '/<form [^>]*id="osa-ask-7-form"[^>]*method="post"[^>]*hidden>/', $html );
		foreach ( array( 'name', 'email', 'phone', 'message' ) as $field ) {
			$this->assertStringContainsString( 'for="osa-ask-7-' . $field . '"', $html, "label for $field" );
			$this->assertMatchesRegularExpression( '/<(input|textarea) id="osa-ask-7-' . $field . '"/', $html );
		}
		$this->assertStringContainsString( 'role="status" aria-live="polite"', $html );
		$this->assertStringContainsString( 'name="osa_ask_qx"', $html, 'honeypot' );
		$this->assertStringContainsString( 'name="product_id" value="7"', $html );
		$this->assertMatchesRegularExpression( '/name="email"[^>]*required/', $html );
		$this->assertDoesNotMatchRegularExpression( '/name="phone"[^>]*required/', $html, 'phone is optional' );
	}

	public function test_register_wires_the_endpoints_and_the_block_filter(): void {
		( new AskAboutGun() )->register();
		foreach ( array( 'wp_ajax_', 'wp_ajax_nopriv_' ) as $prefix ) {
			$this->assertNotNull( ffl_test_hook( $prefix . 'ffl_core_ask_token', 'handle_token' ) );
			$this->assertNotNull( ffl_test_hook( $prefix . 'ffl_core_ask_submit', 'handle_submit' ) );
		}
		$row = ffl_test_hook( 'render_block_core/group', 'filter_buy_row' );
		$this->assertSame( array( 9, 2 ), array( $row['priority'], $row['accepted_args'] ), 'before the guides (10), with the block' );
	}

	// ─── Token ────────────────────────────────────────────────────────────────

	private function call( string $method ): FflCoreTestJsonResponse {
		try {
			( new AskAboutGun() )->$method();
		} catch ( FflCoreTestJsonResponse $response ) {
			return $response;
		}
		$this->fail( 'handler returned without sending a JSON response' );
	}

	/** The signature a token carries, built the way handle_token() builds it. */
	private static function sig( int $ts ): string {
		return hash_hmac( 'sha256', 'ask|' . $ts, wp_salt( 'nonce' ) );
	}

	public function test_the_token_endpoint_hands_out_a_nonce_and_a_signed_timestamp(): void {
		$res = $this->call( 'handle_token' );
		$this->assertTrue( $res->success );
		$this->assertSame( 'nonce:ffl_core_ask', $res->data['nonce'] );
		$this->assertEqualsWithDelta( time(), $res->data['ts'], 2 );
		$this->assertSame( self::sig( $res->data['ts'] ), $res->data['sig'] );
	}

	// ─── Submit ───────────────────────────────────────────────────────────────

	/** A POST a patient visitor would send: token fetched 10 s ago. */
	private static function post( array $over = array() ): array {
		$ts = time() - 10;
		return $over + array(
			'_nonce'     => 'nonce:ffl_core_ask',
			'ts'         => (string) $ts,
			'sig'        => self::sig( $ts ),
			'osa_ask_qx' => '',
			'product_id' => '7',
			'name'       => 'Ann Lee',
			'email'      => 'ann@example.com',
			'phone'      => '(254) 555-0100',
			'message'    => "Is the bore bright?\nWould you ship to CA?",
		);
	}

	private function submit( array $over = array() ): FflCoreTestJsonResponse {
		$_POST = self::post( $over );
		return $this->call( 'handle_submit' );
	}

	private function assertRefused( int $status, FflCoreTestJsonResponse $res ): void {
		$this->assertFalse( $res->success );
		$this->assertSame( $status, $res->status );
		$this->assertSame( array(), HttpRecorder::$calls, 'nothing reaches the POS' );
		$this->assertSame( array(), $GLOBALS['__ffl_test_mail'], 'nothing is emailed' );
		$this->assertSame( array(), $GLOBALS['__ffl_test_transients'], 'a refused request spends no budget' );
	}

	public function test_a_valid_question_goes_to_the_pos_and_staff_get_a_notice(): void {
		HttpRecorder::stub( self::POS_URL, 200, '{"message":{"filed":true,"doctype":"CRM Lead","name":"L-1","created":true}}' );

		$res = $this->submit();

		$this->assertTrue( $res->success );
		$this->assertSame( 'Thanks. We will get back to you by email.', $res->data['message'] );
		$this->assertCount( 1, HttpRecorder::$calls );
		$sent = json_decode( HttpRecorder::$calls[0]['args']['body'], true );
		$this->assertNotSame( '', $sent['event_id'] );
		unset( $sent['event_id'] );
		$this->assertSame(
			array(
				'kind'      => 'ask',
				'full_name' => 'Ann Lee',
				'email'     => 'ann@example.com',
				'phone'     => '(254) 555-0100',
				'message'   => "Is the bore bright?\nWould you ship to CA?",
				'sku'       => 'ITEM-1::SN123',
				'url'       => 'https://example.test/product/colt-7/',
			),
			$sent
		);
		$this->assertCount( 1, $GLOBALS['__ffl_test_mail'] );
		$mail = $GLOBALS['__ffl_test_mail'][0];
		$this->assertSame( 'sales@example.test', $mail['to'] );
		$this->assertSame( 'Question about Colt M1911 .45 ACP', $mail['subject'] );
		$this->assertStringContainsString( 'ann@example.com', $mail['message'] );
		$this->assertSame( array(), $mail['headers'], 'with Reply-To the team mailbox would pull it into the CRM as a second copy' );
		$this->assertSame( 1, \FflCore\RateLimit::count( 'ask', self::IP, HOUR_IN_SECONDS ) );

		// The notice failing does not fail a question the POS filed.
		$GLOBALS['__ffl_test_mail_result'] = false;
		$this->assertTrue( $this->submit()->success );
	}

	public function test_when_the_pos_does_not_file_it_staff_get_a_plain_email(): void {
		$cases = array(
			'filed false' => static function (): void { HttpRecorder::stub( self::POS_URL, 200, '{"message":{"filed":false,"reason":"x"}}' ); },
			'unreachable' => static function (): void { HttpRecorder::$responses[ self::POS_URL ] = new WP_Error( 'http_request_failed', 'timed out' ); },
			'not set up'  => static function (): void { $GLOBALS['__ffl_test_options'][ ConsoleProxy::OPTION_SETTINGS ] = array(); },
		);
		foreach ( $cases as $label => $arrange ) {
			$GLOBALS['__ffl_test_mail']       = array();
			$GLOBALS['__ffl_test_transients'] = array();
			$arrange();

			$res = $this->submit();

			$this->assertTrue( $res->success, $label );
			$this->assertSame( 'Thanks. We will get back to you by email.', $res->data['message'], $label );
			$this->assertCount( 1, $GLOBALS['__ffl_test_mail'], $label );
			$mail = $GLOBALS['__ffl_test_mail'][0];
			$this->assertSame( 'sales@example.test', $mail['to'], $label );
			$this->assertSame( 'Question about Colt M1911 .45 ACP', $mail['subject'] );
			$this->assertSame( array( 'Reply-To: ann@example.com' ), $mail['headers'] );
			foreach ( array( 'Ann Lee <ann@example.com>', '(254) 555-0100', 'Is the bore bright?', 'ITEM-1::SN123', 'https://example.test/product/colt-7/', self::IP ) as $needle ) {
				$this->assertStringContainsString( $needle, $mail['message'], $label );
			}
		}
	}

	public function test_if_neither_the_pos_nor_the_email_took_it_the_visitor_is_told(): void {
		$GLOBALS['__ffl_test_options'][ ConsoleProxy::OPTION_SETTINGS ] = array();
		$GLOBALS['__ffl_test_mail_result'] = false;
		$log = tempnam( sys_get_temp_dir(), 'ask' );
		$old = ini_set( 'error_log', $log );

		$res = $this->submit();

		ini_set( 'error_log', (string) $old );
		$this->assertFalse( $res->success );
		$this->assertSame( 500, $res->status );
		$this->assertStringContainsString( 'reached neither the POS nor email', (string) file_get_contents( $log ) );
		unlink( $log );
	}

	public function test_the_honeypot_pretends_success_and_does_nothing(): void {
		$res = $this->submit( array( 'osa_ask_qx' => 'http://spam.example' ) );
		$this->assertTrue( $res->success );
		$this->assertSame( array(), HttpRecorder::$calls );
		$this->assertSame( array(), $GLOBALS['__ffl_test_mail'] );
		$this->assertSame( array(), $GLOBALS['__ffl_test_transients'] );
	}

	public function test_only_post_is_accepted(): void {
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertRefused( 405, $this->call( 'handle_submit' ) );
	}

	public function test_a_bad_or_missing_nonce_is_refused(): void {
		$this->assertRefused( 403, $this->submit( array( '_nonce' => 'nonce:ffl_core_sell' ) ) );
		$this->assertRefused( 403, $this->submit( array( '_nonce' => '' ) ) );
	}

	public function test_the_signed_timestamp_must_be_genuine_and_inside_the_window(): void {
		$now   = time();
		$cases = array(
			'forged ts'        => array( 'ts' => (string) ( $now - 60 ), 'sig' => self::sig( $now - 10 ) ),
			'no signature'     => array( 'sig' => '' ),
			'no timestamp'     => array( 'ts' => '', 'sig' => '' ),
			'sell form token'  => array( 'sig' => hash_hmac( 'sha256', (string) ( $now - 10 ), wp_salt( 'nonce' ) ) ),
			'too fast (bot)'   => array( 'ts' => (string) ( $now - 1 ), 'sig' => self::sig( $now - 1 ) ),
			'from the future'  => array( 'ts' => (string) ( $now + 600 ), 'sig' => self::sig( $now + 600 ) ),
			'stale (> 12 h)'   => array( 'ts' => (string) ( $now - 13 * 3600 ), 'sig' => self::sig( $now - 13 * 3600 ) ),
		);
		foreach ( $cases as $label => $over ) {
			$this->assertRefused( 422, $this->submit( $over ) );
		}
		$ts = $now - AskAboutGun::MIN_FILL_SECONDS - 1;
		$this->assertTrue( $this->submit( array( 'ts' => (string) $ts, 'sig' => self::sig( $ts ) ) )->success, 'just inside the window' );
	}

	public function test_the_per_ip_limit_counts_valid_questions_only(): void {
		for ( $i = 1; $i <= AskAboutGun::RL_HOUR_MAX; $i++ ) {
			$this->assertTrue( $this->submit()->success );
		}
		$this->assertSame( AskAboutGun::RL_HOUR_MAX, \FflCore\RateLimit::count( 'ask', self::IP, HOUR_IN_SECONDS ) );
		$mails = count( $GLOBALS['__ffl_test_mail'] );
		$res   = $this->submit();
		$this->assertFalse( $res->success );
		$this->assertSame( 429, $res->status );
		$this->assertCount( $mails, $GLOBALS['__ffl_test_mail'], 'the refused one sends nothing' );

		$_SERVER['REMOTE_ADDR'] = '198.51.100.4';
		$this->assertTrue( $this->submit()->success, 'another connection has its own budget' );
	}

	public function test_invalid_fields_are_refused_with_the_field_named(): void {
		$cases = array(
			'name'    => array( array( 'name' => '' ), array( 'name' => '<b></b>' ), array( 'name' => str_repeat( 'a', 101 ) ) ),
			'email'   => array( array( 'email' => '' ), array( 'email' => 'not-an-email' ), array( 'email' => 'ann@example.com, bob@example.com' ), array( 'email' => str_repeat( 'a', 95 ) . '@example.com' ) ),
			'phone'   => array( array( 'phone' => 'call me' ), array( 'phone' => str_repeat( '1', 31 ) ) ),
			'message' => array( array( 'message' => '' ), array( 'message' => "  \n " ), array( 'message' => str_repeat( 'a', 2001 ) ) ),
		);
		foreach ( $cases as $field => $variants ) {
			foreach ( $variants as $over ) {
				$res = $this->submit( $over );
				$this->assertRefused( 422, $res );
				$this->assertArrayHasKey( $field, $res->data['errors'], json_encode( $over ) );
			}
		}
	}

	public function test_a_non_scalar_field_reads_as_empty_not_as_array(): void {
		$res = $this->submit( array( 'email' => array( 'ann@example.com' ) ) );
		$this->assertRefused( 422, $res );
		$this->assertArrayHasKey( 'email', $res->data['errors'] );
	}

	public function test_an_optional_phone_may_be_left_out(): void {
		$res = $this->submit( array( 'phone' => '' ) );
		$this->assertTrue( $res->success );
	}

	public function test_the_product_must_exist_be_published_and_carry_a_serial(): void {
		$GLOBALS['__ffl_test_products'][8]  = new AskFakeProduct( 8, 'ITEM-1::SN9', 'draft' );
		$GLOBALS['__ffl_test_products'][9]  = new AskFakeProduct( 9, 'PLAIN-SKU' );
		$GLOBALS['__ffl_test_products'][10] = new AskFakeProduct( 10, 'ITEM-1::SN9', 'private' );
		foreach ( array( '', '0', '999', '8', '9', '10', 'abc' ) as $id ) {
			$this->assertRefused( 404, $this->submit( array( 'product_id' => $id ) ) );
		}
	}
}
