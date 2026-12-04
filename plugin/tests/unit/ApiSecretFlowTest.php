<?php
/**
 * FFL Core settings — how the API key reaches this site, and how a mismatch
 * is diagnosed.
 *
 * The screen used to describe an architecture that no longer exists: it
 * generated a key locally and told the operator to paste it into a backend env
 * file. Following those instructions today breaks the site (the key the API
 * checks lives in the console's `api_clients` row, not in an env file) and
 * leaves no diagnostic behind. So two properties are pinned here:
 *
 *   1. nothing offers a way to mint or read back a key — the console is the
 *      only issuer; the Settings page's REST read says only whether one is set; and
 *   2. Test connection turns every failure mode into a different, actionable
 *      sentence, none of which contains the key or any part of it.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\SettingsPage;
use FflCore\Tests\HttpRecorder;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool { return true; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $v ): int { return abs( (int) $v ); }
}

require_once __DIR__ . '/../../opengunstore/admin/class-settings-page.php';
require_once __DIR__ . '/../../opengunstore/admin/class-admin-rest.php';
require_once __DIR__ . '/../../opengunstore/admin/class-attention.php';
require_once __DIR__ . '/../../opengunstore/public/class-cart-addon-services.php';
require_once __DIR__ . '/../../opengunstore/includes/catalog/class-price-badges.php';
// AdminRest::fields() reads SellAjax::DEFAULT_RETENTION_DAYS (public/ is outside
// the composer classmap, which only covers includes/) and SignupCoupon.
require_once __DIR__ . '/../../opengunstore/public/class-sell-ajax.php';
require_once __DIR__ . '/../../opengunstore/includes/class-signup-coupon.php';
require_once __DIR__ . '/../../opengunstore/includes/pos/class-connection-route.php';

use FflCore\AdminRest;

final class ApiSecretFlowTest extends TestCase {

	/** A stored key, long enough to be realistic. */
	private const KEY = 'Kq7ZvR3nT1uY8sD2fG6hJ4kL9mN0pQ5rS7tV1wX3yZ6a';

	protected function setUp(): void {
		HttpRecorder::reset();
		ffl_test_reset_hooks();
		$GLOBALS['__ffl_test_options'] = array(
			'ffl_core_api_endpoint'    => 'https://api.test',
			'ffl_core_api_client_id'   => 'osa-wp',
			'ffl_core_api_hmac_secret' => self::KEY,
		);
		$GLOBALS['__ffl_test_caps'] = array( 'manage_options' => true, 'manage_woocommerce' => true );
	}

	/** POST /admin/test/data-service as the page sends it: the REST nonce, then the handler. */
	private function probe( string $nonce = 'nonce:wp_rest' ) {
		$request = new WP_REST_Request( array( 'target' => 'data-service' ), array( 'x_wp_nonce' => $nonce ) );
		$allowed = AdminRest::allowed( $request );
		return true === $allowed ? ( new AdminRest() )->post_test( $request ) : $allowed;
	}

	/** @return object{success:bool,status:int,message:string} */
	private function test_connection(): object {
		$r = $this->probe();
		if ( $r instanceof \WP_Error ) {
			return (object) array( 'success' => false, 'status' => (int) ( $r->get_error_data()['status'] ?? 0 ), 'message' => $r->get_error_message() );
		}
		$data = $r->get_data();
		return (object) array( 'success' => (bool) $data['ok'], 'status' => 200, 'message' => (string) $data['message'] );
	}

	private function message( object $r ): string {
		return $r->message;
	}

	/** No verdict may leak the key — not whole, not its head, not its tail. */
	private function assertNoKeyLeak( string $text ): void {
		$this->assertStringNotContainsString( self::KEY, $text );
		$this->assertStringNotContainsString( substr( self::KEY, 0, 6 ), $text );
		$this->assertStringNotContainsString( substr( self::KEY, -4 ), $text );
	}

	// ------------------------------------------------------------- the wiring

	public function test_the_local_key_handlers_are_gone_entirely(): void {
		// Deleting the buttons but leaving the routes would keep the old behaviour
		// one crafted URL away.
		$this->assertFalse( method_exists( SettingsPage::class, 'handle_regen_secret' ) );
		$this->assertFalse( method_exists( SettingsPage::class, 'handle_reveal_secret' ) );
		$this->assertFalse( method_exists( SettingsPage::class, 'handle_ping' ) );
	}

	public function test_registration_leaves_no_admin_post_route_behind(): void {
		( new SettingsPage() )->register();
		foreach ( array_keys( $GLOBALS['__ffl_test_hooks'] ?? array() ) as $hook ) {
			$this->assertStringStartsNotWith( 'admin_post_', (string) $hook, "orphan route: {$hook}" );
			$this->assertStringStartsNotWith( 'wp_ajax_', (string) $hook, "the probe is a REST route now: {$hook}" );
		}
	}

	// -------------------------------------------------------------- the field

	public function test_the_settings_read_never_returns_the_stored_key(): void {
		$payload = AdminRest::settings_payload();
		$this->assertNoKeyLeak( (string) wp_json_encode( $payload ) );
		$this->assertArrayNotHasKey( 'ffl_core_api_hmac_secret', $payload['values'] );
		// It still has to say whether one is stored.
		$this->assertSame( array( 'set' => true ), $payload['secrets']['ffl_core_api_hmac_secret'] );
	}

	public function test_the_settings_read_says_a_key_is_missing_when_it_is(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_api_hmac_secret'] = '';
		$this->assertSame( array( 'set' => false ), AdminRest::settings_payload()['secrets']['ffl_core_api_hmac_secret'] );
	}

	public function test_the_app_offers_no_local_generation_and_no_retired_instructions(): void {
		$src = '';
		foreach ( glob( __DIR__ . '/../../opengunstore/admin/app/src/*' ) as $file ) {
			$src .= (string) file_get_contents( $file );
		}
		$src .= (string) file_get_contents( __DIR__ . '/../../opengunstore/admin/class-settings-page.php' );
		foreach ( array( 'Regenerate', 'Reveal', 'Copy to clipboard', 'ffl_core_regen_secret', 'ffl_core_reveal_secret', 'ffl_core_ping', 'HMAC_SECRET', '/etc/ffl-core', 'ffl-core-api', 'sed -i', 'systemctl' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $src );
		}
	}

	public function test_the_page_is_the_app_mount_and_nothing_else(): void {
		$_GET = array( 'page' => SettingsPage::PAGE_SLUG );
		ob_start();
		( new SettingsPage() )->render_page();
		$html = (string) ob_get_clean();
		$_GET = array();

		$this->assertStringContainsString( 'id="opengunstore-admin" data-view="settings"', $html );
		$this->assertNoKeyLeak( $html );
		$this->assertStringNotContainsString( 'options.php', $html, 'the old form channel is gone' );
	}

	// ----------------------------------------------------- Test connection: OK

	public function test_a_signed_call_that_succeeds_reports_connected(): void {
		HttpRecorder::stub(
			'https://api.test/v1/sync/status',
			200,
			'{"last_success_at":"2026-08-01T04:00:00Z","rows_total":77000,"stale":false,"hard_fail":false}'
		);

		$r = $this->test_connection();

		$this->assertTrue( $r->success );
		$this->assertStringContainsString( 'Connected', $this->message( $r ) );
		$this->assertNoKeyLeak( $this->message( $r ) );
	}

	public function test_a_successful_call_still_surfaces_a_stale_listing(): void {
		// Auth is fine but the API's own data is old: that is a different problem
		// from a key problem, and saying "Connected" alone would hide it.
		HttpRecorder::stub(
			'https://api.test/v1/sync/status',
			200,
			'{"last_success_at":"2026-01-01T04:00:00Z","rows_total":77000,"stale":true,"hard_fail":false}'
		);

		$r = $this->test_connection();

		$this->assertTrue( $r->success );
		$this->assertMatchesRegularExpression( '/60 days/i', $this->message( $r ) );
	}

	public function test_a_successful_call_escalates_a_dead_sync(): void {
		HttpRecorder::stub(
			'https://api.test/v1/sync/status',
			200,
			'{"last_success_at":null,"rows_total":null,"stale":true,"hard_fail":true}'
		);

		$r = $this->test_connection();

		$this->assertTrue( $r->success );
		$this->assertMatchesRegularExpression( '/90 days/i', $this->message( $r ) );
	}

	// ---------------------------------------------------- Test connection: 401

	/**
	 * 401 covers four different accidents and only one of them is "the key is
	 * wrong". Telling someone to re-paste a key when their tenant is suspended
	 * costs a round of confusion and changes nothing, so each detail the API
	 * documents gets its own next action.
	 */
	public function test_a_bad_signature_is_the_key_not_matching(): void {
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 401, '{"detail":"bad signature"}' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( '401', $msg );
		$this->assertMatchesRegularExpression( '/\bkey\b/i', $msg );
		$this->assertMatchesRegularExpression( '/rotat/i', $msg );
		$this->assertMatchesRegularExpression( '/24 hours/i', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_an_unknown_client_is_the_client_id_not_the_key(): void {
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 401, '{"detail":"unknown client"}' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( 'Client ID', $msg );
		// The wrong move in this state is rotating the key.
		$this->assertMatchesRegularExpression( '/a (new|different) key (will not|won\'t)/i', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_a_disabled_client_says_the_account_is_off_not_the_key(): void {
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 401, '{"detail":"client disabled"}' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertMatchesRegularExpression( '/disabled|switched off|turned off/i', $msg );
		$this->assertMatchesRegularExpression( '/(re-?enable|enable it)/i', $msg );
		$this->assertMatchesRegularExpression( '/(new|different) key (will not|won\'t)/i', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_a_suspended_tenant_says_so(): void {
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 401, '{"detail":"tenant suspended"}' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertMatchesRegularExpression( '/suspend/i', $msg );
		$this->assertMatchesRegularExpression( '/(new|different) key (will not|won\'t)/i', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_a_401_with_no_detail_points_away_from_the_api_not_at_the_key(): void {
		// Every 401 osa-api raises carries a `detail` (7 raise points, all with
		// one). So a reason-less 401 is evidence that something OTHER than the API
		// answered — a proxy, a login page, a firewall. Sending the operator to
		// re-check the Client ID and re-paste the key would be exactly the kind of
		// unchecked claim this screen stopped making about 403.
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 401, '{}' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( '401', $msg );
		$this->assertStringContainsString( 'Endpoint URL', $msg );
		$this->assertDoesNotMatchRegularExpression( '/paste|rotat/i', $msg );
		$this->assertStringNotContainsString( 'Client ID', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_an_unrecognised_401_detail_is_quoted_not_interpreted(): void {
		// e.g. "timestamp out of range" (clock skew), which this page has no
		// mapping for. Quoting it beats inventing a cause — and the quote must not
		// carry an instruction that is wrong for the cause we just admitted we
		// cannot read: telling someone to re-paste a correct key wastes the one
		// thing this screen exists to save them.
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 401, '{"detail":"timestamp out of range"}' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( 'timestamp out of range', $msg );
		$this->assertMatchesRegularExpression( '/said|reported/i', $msg, 'an unreadable reason must be marked as a quote' );
		$this->assertDoesNotMatchRegularExpression( '/paste|rotat/i', $msg );
		$this->assertStringNotContainsString( 'Client ID', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	// ---------------------------------------------------- Test connection: 403

	public function test_a_missing_scope_says_so_and_says_a_new_key_will_not_help(): void {
		// The expensive wrong move here is rotating the key, which changes nothing
		// and costs a round of confusion. The scope named is the API's own
		// (`missing scope <name>`), not a constant this page believes in.
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 403, '{"detail":"missing scope sync:read"}' );

		$r   = $this->test_connection();
		$msg = $this->message( $r );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( '403', $msg );
		$this->assertStringContainsString( 'sync:read', $msg );
		$this->assertMatchesRegularExpression( '/scope/i', $msg );
		$this->assertMatchesRegularExpression( '/console/i', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_a_403_from_something_other_than_a_scope_is_not_diagnosed_as_one(): void {
		// A reverse proxy, WAF or CDN in front of the API answers 403 too. Saying
		// "grant this client sync:read in the console" then sends the operator to
		// a screen that cannot fix it — the exact defect class this branch exists
		// to remove, in miniature.
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 403, '{"detail":"Forbidden by administrative rules"}' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( 'Forbidden by administrative rules', $msg );
		$this->assertStringNotContainsString( 'sync:read', $msg );
		$this->assertDoesNotMatchRegularExpression( '/grant/i', $msg );
	}

	public function test_a_403_with_no_detail_claims_nothing(): void {
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 403, '' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( '403', $msg );
		$this->assertStringNotContainsString( 'sync:read', $msg );
		$this->assertDoesNotMatchRegularExpression( '/scope/i', $msg );
	}

	public function test_a_reply_that_is_not_json_is_an_endpoint_problem_not_a_network_one(): void {
		// A captive portal or a parked-domain page answers 200 with HTML. Reporting
		// "Could not reach the API" for something that demonstrably answered sends
		// the operator to the firewall instead of to the Endpoint URL — the same
		// trap as the 404 case one row down.
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 200, '<html><body>Hi</body></html>' );

		$msg = $this->message( $r = $this->test_connection() );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( 'Endpoint URL', $msg );
		$this->assertDoesNotMatchRegularExpression( '/could not reach/i', $msg );
	}

	// ------------------------------------ Test connection: network / endpoint

	public function test_an_unreachable_endpoint_is_named_as_a_transport_problem(): void {
		HttpRecorder::$responses['https://api.test/v1/sync/status'] =
			new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );

		$r   = $this->test_connection();
		$msg = $this->message( $r );

		$this->assertFalse( $r->success );
		$this->assertMatchesRegularExpression( '/could not reach/i', $msg );
		$this->assertStringContainsString( 'Could not resolve host', $msg );
		$this->assertStringContainsString( 'Endpoint URL', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_a_wrong_endpoint_path_is_not_reported_as_success(): void {
		// A 404 means the host answered but /v1/sync/status is not there — the
		// endpoint is wrong, not the key. ApiClient returns an empty array for 404,
		// which must never read as "connected".
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 404, '{"detail":"Not Found"}' );

		$r   = $this->test_connection();
		$msg = $this->message( $r );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( 'Endpoint URL', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	public function test_a_server_error_does_not_send_the_operator_after_the_key(): void {
		HttpRecorder::stub( 'https://api.test/v1/sync/status', 500, '{"detail":"boom"}' );

		$r   = $this->test_connection();
		$msg = $this->message( $r );

		$this->assertFalse( $r->success );
		$this->assertStringContainsString( '500', $msg );
		$this->assertMatchesRegularExpression( '/key/i', $msg );
		$this->assertNoKeyLeak( $msg );
	}

	// ------------------------------------------- Test connection: the guards

	public function test_nothing_is_probed_before_the_endpoint_and_key_are_saved(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_api_hmac_secret'] = '';

		$r = $this->test_connection();

		$this->assertFalse( $r->success );
		$this->assertCount( 0, HttpRecorder::$calls, 'an unconfigured site must not make a signed call' );
		$this->assertMatchesRegularExpression( '/nothing to test|not configured/i', $this->message( $r ) );
		$this->assertMatchesRegularExpression( '/\bkey\b/i', $this->message( $r ) );
	}

	public function test_an_unset_client_id_is_its_own_state_not_a_401(): void {
		// Before, an empty client id was signed as-is and came back 401, sending
		// the operator after the key. It is a configuration gap, and the console
		// is where the client id comes from.
		$GLOBALS['__ffl_test_options']['ffl_core_api_client_id'] = '';

		$r = $this->test_connection();

		$this->assertFalse( $r->success );
		$this->assertCount( 0, HttpRecorder::$calls );
		$this->assertStringContainsString( 'Client ID', $this->message( $r ) );
		$this->assertStringContainsString( 'console', strtolower( $this->message( $r ) ) );
	}

	public function test_an_unset_endpoint_is_reported_as_configuration_too(): void {
		$GLOBALS['__ffl_test_options']['ffl_core_api_endpoint'] = '';

		$r = $this->test_connection();

		$this->assertFalse( $r->success );
		$this->assertCount( 0, HttpRecorder::$calls );
		$this->assertStringContainsString( 'Endpoint URL', $this->message( $r ) );
		// The endpoint is not something the console issues; don't send them there.
		$this->assertStringNotContainsString( 'issued by the Data Service console', $this->message( $r ) );
	}

	// ------------------------------------------------ the identity's default

	public function test_a_fresh_install_has_no_client_id_at_all(): void {
		// The old default was our own shop's client id. Shipping that as a default
		// means any other store that installs this plugin signs as US until someone
		// notices. An empty default is a loud, local failure instead.
		$GLOBALS['__ffl_test_options'] = array();

		$this->assertSame( '', AdminRest::settings_payload()['values']['ffl_core_api_client_id'] );
	}

	public function test_the_field_is_not_labelled_after_the_env_variable_it_no_longer_is(): void {
		// The option key stays `ffl_core_api_hmac_secret` (existing data), but the
		// label is what an operator reads, and "HMAC Secret" pointed at the retired
		// HMAC_SECRET env hunt.
		$src = (string) file_get_contents( __DIR__ . '/../../opengunstore/admin/app/src/settings.js' );
		$this->assertMatchesRegularExpression( "/<Secret label=\\{ __\\( 'API key', 'opengunstore' \\) \\} set=\\{ secrets\\.ffl_core_api_hmac_secret\\.set/", $src );
		$this->assertDoesNotMatchRegularExpression( "/__\\(\\s*'[^']*HMAC/i", $src, 'no visible text names HMAC' );
	}

	public function test_activation_neither_claims_an_identity_nor_invents_a_key(): void {
		// The seeder is the back door around both of the above: it wrote our client
		// id and a locally generated 48-char "key" into every fresh install, so the
		// screen said "A key is stored" while holding a value the API has never
		// heard of. Asserted against the source because activate() needs a live
		// database to run.
		$src = (string) file_get_contents( __DIR__ . '/../../opengunstore/includes/class-ffl-core-plugin.php' );
		// Matched loosely on purpose (review MINOR-4): a literal string assertion
		// is defeated by re-indentation, double quotes, or a switch to add_option()
		// — none of which would make the seeding any less wrong.
		$this->assertDoesNotMatchRegularExpression(
			'/(update|add)_option\s*\(\s*[\'"]ffl_core_api_(client_id|hmac_secret)[\'"]/',
			$src
		);
		$this->assertStringNotContainsString( 'ffl-core-wp', $src );
		$this->assertStringNotContainsString( 'wp_generate_password', $src );
	}

	public function test_a_stale_page_cannot_probe(): void {
		$r = $this->probe( 'nonce:something-else' );
		$r = (object) array( 'success' => false, 'status' => (int) ( $r->get_error_data()['status'] ?? 0 ) );

		$this->assertFalse( $r->success );
		$this->assertSame( 403, $r->status );
		$this->assertCount( 0, HttpRecorder::$calls );
	}

	public function test_a_shop_manager_cannot_probe(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );

		$r = $this->test_connection();

		$this->assertFalse( $r->success );
		$this->assertSame( 403, $r->status );
		$this->assertCount( 0, HttpRecorder::$calls );
	}
}
