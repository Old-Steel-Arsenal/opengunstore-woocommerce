<?php
/**
 * The anonymous FFL search endpoint's failure surface (review MINOR-3).
 *
 * `wp_ajax_nopriv_ffl_core_search` is the one ApiClient caller whose audience is
 * a shopper standing at checkout. It used to answer with the raw WP_Error
 * message, which since the "not configured" guard landed meant an anonymous
 * visitor could be told, verbatim:
 *
 *     FFL Core API is not configured: endpoint, client_id, secret
 *
 * — untranslated internal copy that enumerates which of our settings are empty.
 * The other three callers are fine (the two order paths translate any WP_Error
 * into one customer sentence, and the order screen is admin-only), so the fix
 * belongs on this boundary: shoppers get one neutral sentence, the real reason
 * goes to the error log where staff can read it.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\AjaxHandler;
use FflCore\Tests\HttpRecorder;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'HOUR_IN_SECONDS' ) ) { define( 'HOUR_IN_SECONDS', 3600 ); }

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) { return $GLOBALS['__ffl_test_transients'][ $key ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $ttl = 0 ): bool {
		$GLOBALS['__ffl_test_transients'][ $key ] = $value;
		return true;
	}
}

require_once __DIR__ . '/../../opengunstore/public/class-ajax-handler.php';

final class AjaxSearchErrorTest extends TestCase {

	private const SEARCH_URL = 'https://api.test/v1/ffl/search';

	protected function setUp(): void {
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_transients'] = array();
		$GLOBALS['wpdb']                  = new \FflCore\Tests\RateLimitDb();
		$GLOBALS['__ffl_test_options']    = array(
			'ffl_core_api_endpoint'    => 'https://api.test',
			'ffl_core_api_client_id'   => 'osa-wp',
			'ffl_core_api_hmac_secret' => 'test-secret',
		);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REMOTE_ADDR']    = '203.0.113.7';
		$_POST                     = array(
			'_nonce'       => 'nonce:' . AjaxHandler::NONCE_ACTION,
			'zip'          => '10001',
			'radius_miles' => '25',
		);
	}

	protected function tearDown(): void {
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['REMOTE_ADDR'] );
		unset( $GLOBALS['wpdb'] );
	}

	private function search(): FflCoreTestJsonResponse {
		try {
			( new AjaxHandler() )->handle_search();
		} catch ( FflCoreTestJsonResponse $r ) {
			return $r;
		}
		$this->fail( 'handler returned without sending a JSON response' );
	}

	/** Nothing a shopper sees may describe our configuration or the backend. */
	private function assertSaysNothingInternal( string $message ): void {
		foreach (
			array(
				'not configured',
				'client_id',
				'endpoint',
				'secret',
				'Backend returned',
				'401',
				'HMAC',
				'api.test',
			) as $internal
		) {
			$this->assertStringNotContainsStringIgnoringCase( $internal, $message, "leaked: {$internal}" );
		}
	}

	public function test_an_unconfigured_site_tells_the_shopper_nothing_about_our_settings(): void {
		$GLOBALS['__ffl_test_options'] = array(); // no endpoint, no client id, no key

		$r = $this->search();

		$this->assertFalse( $r->success );
		$this->assertSaysNothingInternal( (string) $r->data['message'] );
		// A dead end is not enough: say what they can do.
		$this->assertMatchesRegularExpression( '/try again|contact/i', (string) $r->data['message'] );
		$this->assertCount( 0, HttpRecorder::$calls );
	}

	public function test_the_error_code_is_not_a_configuration_readout_either(): void {
		// The block only renders data.message, but the payload is public: a code
		// of `ffl_core_not_configured` says the same thing in a machine-readable
		// field.
		$GLOBALS['__ffl_test_options'] = array();

		$r = $this->search();

		$this->assertNotSame( 'ffl_core_not_configured', $r->data['code'] ?? null );
		$this->assertSaysNothingInternal( (string) ( $r->data['code'] ?? '' ) );
	}

	public function test_an_upstream_rejection_is_not_narrated_to_the_shopper_either(): void {
		// Same boundary, older leak: "Backend returned 401" told an anonymous
		// visitor how our auth is doing.
		HttpRecorder::stub( self::SEARCH_URL, 401, '{"detail":"bad signature"}' );

		$r = $this->search();

		$this->assertFalse( $r->success );
		$this->assertSaysNothingInternal( (string) $r->data['message'] );
	}

	public function test_a_working_search_still_returns_its_results(): void {
		// The neutralising must not swallow the success path.
		HttpRecorder::stub(
			self::SEARCH_URL,
			200,
			'{"results":[{"license_number":"1-22-061-01-2A-12345","license_name":"ACME"}],"stale":false}'
		);

		$r = $this->search();

		$this->assertTrue( $r->success );
		$this->assertSame( 'ACME', $r->data['results'][0]['license_name'] );
	}

	// ---- Search by FFL number (exact lookup, no location) ----------------

	public function test_a_license_number_searches_by_number_alone(): void {
		// ZIP, radius and name are not required and must not narrow an exact
		// lookup — the shopper may have typed a ZIP before pasting the number.
		HttpRecorder::stub(
			self::SEARCH_URL,
			200,
			'{"results":[{"license_number":"1-22-061-01-2A-12345","license_name":"ACME"}],"stale":false}'
		);
		$_POST = array(
			'_nonce'         => 'nonce:' . AjaxHandler::NONCE_ACTION,
			'license_number' => '1-22-061-01-2a-12345',
			'zip'            => 'not-a-zip',
		);

		$r = $this->search();

		$this->assertTrue( $r->success );
		$this->assertSame( 'ACME', $r->data['results'][0]['license_name'] );
		$this->assertSame(
			array( 'license_number' => '1-22-061-01-2A-12345' ),
			json_decode( HttpRecorder::$calls[0]['args']['body'], true )
		);
	}

	public function test_a_typed_number_is_normalized_whatever_surrounds_it(): void {
		// Copied off an email, a PDF or a photo of the license: separators,
		// case and a label vary; the 15 characters do not.
		foreach (
			array(
				'1-22-061-01-2A-12345',
				'1-22-061-01-2a-12345',
				'122061012A12345',
				' 1 22 061 01 2A 12345 ',
				"1\u{2013}22\u{2013}061\u{2013}01\u{2013}2A\u{2013}12345", // en dash
				"1\u{2011}22\u{2011}061\u{2011}01\u{2011}2A\u{2011}12345", // non-breaking hyphen
				'FFL# 1-22-061-01-2A-12345',
				'FFL 01: 1-22-061-01-2A-12345',
				'1-22-061-01-2A-12345 (exp 2027)',
				'<1-22-061-01-2A-12345>',
			) as $typed
		) {
			$this->assertSame( '1-22-061-01-2A-12345', AjaxHandler::normalize_license( $typed ), $typed );
		}
		foreach ( array( '1-22-061-01-2A-1234', '1-22-061-01-2A-123456', '91-22-061-01-2A-12345', '1-22-061-0A-2A-12345', 'FFL#', '' ) as $bad ) {
			$this->assertSame( '', AjaxHandler::normalize_license( $bad ), $bad );
		}
	}

	public function test_a_collectors_own_number_is_named_as_such(): void {
		// The search returns dealer types only, so a Type 03 number would come
		// back "not found" and read as a typo.
		$_POST = array(
			'_nonce'         => 'nonce:' . AjaxHandler::NONCE_ACTION,
			'license_number' => '1-23-456-03-7C-89012',
		);

		$r = $this->search();

		$this->assertSame( 422, $r->status );
		$this->assertStringContainsString( 'Curio & Relic', (string) $r->data['message'] );
		$this->assertCount( 0, HttpRecorder::$calls );
	}

	public function test_with_cr_on_the_message_points_at_the_cr_choice(): void {
		$GLOBALS['__ffl_test_options'][ \FflCore\OrderMeta::OPTION_CR_ENABLED ] = 1;
		$_POST = array(
			'_nonce'         => 'nonce:' . AjaxHandler::NONCE_ACTION,
			'license_number' => '1-23-456-03-7C-89012',
		);

		$r = $this->search();

		$this->assertSame( 422, $r->status );
		$this->assertStringEndsWith( 'To ship to your own licensed premises, choose C&R above.', (string) $r->data['message'] );
	}

	public function test_a_malformed_license_number_never_reaches_the_api(): void {
		foreach ( array( '1-22-061-01-2A-1234', '1-22-061-01-2A', 'not a number' ) as $bad ) {
			HttpRecorder::reset();
			$_POST = array(
				'_nonce'         => 'nonce:' . AjaxHandler::NONCE_ACTION,
				'license_number' => $bad,
			);

			$r = $this->search();

			$this->assertFalse( $r->success, $bad );
			$this->assertSame( 422, $r->status, $bad );
			$this->assertCount( 0, HttpRecorder::$calls, $bad );
		}
	}
}
