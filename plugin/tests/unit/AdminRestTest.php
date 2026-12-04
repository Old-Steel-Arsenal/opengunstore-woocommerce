<?php
/**
 * opengunstore/v1/admin/*: who may call it, what it accepts, that every
 * setting goes through its old screen's callback, and that no secret comes back.
 *
 * The Needs attention counts run against real orders on wp-env instead
 * (tests/live/admin-rest.php): they are database queries.
 */
declare( strict_types=1 );

use FflCore\AdminRest;
use FflCore\CartAddonServices;
use FflCore\Growth\Brand;
use FflCore\Growth\Copy;
use FflCore\Plugin;
use FflCore\Pos\Connection;
use FflCore\SettingsPage;
use FflCore\SignupCoupon;
use FflCore\StoreIdentity;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'is_admin' ) ) {
	function is_admin(): bool { return true; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $v ): int { return abs( (int) $v ); }
}
// The coupon code is loaded on a real site (includes/growth/signupcoupon.php):
// only then are the coupon settings offered.
if ( ! function_exists( 'osa_signupcoupon_issue' ) ) {
	function osa_signupcoupon_issue() {}
}

require_once __DIR__ . '/../../opengunstore/admin/class-settings-page.php';
require_once __DIR__ . '/../../opengunstore/admin/class-admin-rest.php';
require_once __DIR__ . '/../../opengunstore/admin/class-attention.php';
require_once __DIR__ . '/../../opengunstore/public/class-cart-addon-services.php';
require_once __DIR__ . '/../../opengunstore/public/class-sell-ajax.php';
require_once __DIR__ . '/../../opengunstore/includes/catalog/class-price-badges.php';
require_once __DIR__ . '/../../opengunstore/includes/class-signup-coupon.php';
require_once __DIR__ . '/../../opengunstore/includes/pos/class-connection-route.php';

final class AdminRestTest extends TestCase {

	private const HMAC   = 'hmac-secret-test-0123456789abcdef';
	private const KEY    = 'apikeytest9f3c';
	private const SECRET = 'apisecret-test-xyz';
	private const HOOK   = 'whsec-test-123';

	protected function setUp(): void {
		$GLOBALS['__ffl_test_caps']    = array( 'manage_woocommerce' => true, 'manage_options' => true );
		$GLOBALS['__ffl_test_options'] = array(
			'ffl_core_api_endpoint'    => 'https://api.test',
			'ffl_core_api_client_id'   => 'store-1',
			'ffl_core_api_hmac_secret' => self::HMAC,
			Connection::OPTION         => array( 'base_url' => 'https://pos.test', 'api_key' => self::KEY, 'api_secret' => self::SECRET, 'webhook_secret' => self::HOOK ),
			StoreIdentity::OPTION      => array( 'profile' => array( 'name' => 'Shop' ), 'separator' => '|' ),
			'ffl_core_in_store_pickup_license' => '1-23-456-78-9A-12345',
		);
		$GLOBALS['wp_settings_errors'] = array();
	}

	private static function request( array $params = array(), string $nonce = 'nonce:wp_rest' ): WP_REST_Request {
		return new WP_REST_Request( $params, '' === $nonce ? array() : array( 'x_wp_nonce' => $nonce ) );
	}

	/** POST /admin/settings, permission check included. */
	private static function post( array $values ) {
		$request = self::request( array( 'values' => $values ) );
		$allowed = AdminRest::allowed( $request );
		return true === $allowed ? ( new AdminRest() )->post_settings( $request ) : $allowed;
	}

	private static function http_status( $response ): int {
		return $response instanceof WP_Error ? (int) ( $response->get_error_data()['status'] ?? 0 ) : 200;
	}

	// ── who may call ──────────────────────────────────────────────────────

	public function test_without_manage_woocommerce_every_route_is_403(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'edit_posts' => true );
		$this->assertSame( 403, self::http_status( AdminRest::allowed( self::request() ) ) );
	}

	public function test_without_the_rest_nonce_it_is_403_even_for_an_administrator(): void {
		$this->assertSame( 403, self::http_status( AdminRest::allowed( self::request( array(), '' ) ) ) );
		$this->assertSame( 403, self::http_status( AdminRest::allowed( self::request( array(), 'nonce:other' ) ) ) );
		$this->assertTrue( AdminRest::allowed( self::request() ) );
	}

	public function test_a_shop_manager_saves_store_settings_but_not_the_credentials(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );

		$this->assertSame( 200, self::http_status( self::post( array( 'store' => array( 'phone' => '555' ) ) ) ) );
		$this->assertSame( '555', StoreIdentity::field( 'phone' ) );

		foreach ( array( 'ffl_core_api_endpoint' => 'https://evil.test', Connection::OPTION => array( 'base_url' => 'https://evil.test' ), 'ffl_core_api_hmac_secret' => str_repeat( 'x', 20 ) ) as $key => $value ) {
			$this->assertSame( 403, self::http_status( self::post( array( $key => $value ) ) ), $key );
		}
		$this->assertSame( 'https://pos.test', $GLOBALS['__ffl_test_options'][ Connection::OPTION ]['base_url'] );
		$this->assertSame( 'https://api.test', $GLOBALS['__ffl_test_options']['ffl_core_api_endpoint'] );
		// And the probes.
		$this->assertSame( 403, self::http_status( ( new AdminRest() )->post_test( self::request( array( 'target' => 'pos' ) ) ) ) );
	}

	public function test_a_shop_manager_does_not_see_the_api_keys_last_four(): void {
		$this->assertSame( '9f3c', AdminRest::settings_payload()['secrets'][ Connection::OPTION ]['api_key']['last4'] );
		$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );
		$this->assertSame( '', AdminRest::settings_payload()['secrets'][ Connection::OPTION ]['api_key']['last4'] );
	}

	// ── secrets ───────────────────────────────────────────────────────────

	public function test_no_secret_is_in_the_settings_read(): void {
		$json = (string) wp_json_encode( AdminRest::settings_payload() );
		foreach ( array( self::HMAC, self::KEY, self::SECRET, self::HOOK ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json );
		}
		$this->assertStringContainsString( '9f3c', $json, 'the API key is recognisable by its last four' );
		$this->assertStringNotContainsString( 'apikeytest', $json );
	}

	public function test_a_blank_secret_keeps_the_stored_one(): void {
		$this->assertSame( 200, self::http_status( self::post( array( 'ffl_core_api_hmac_secret' => '', Connection::OPTION => array( 'api_key' => '', 'api_secret' => '', 'webhook_secret' => '' ) ) ) ) );
		$this->assertSame( self::HMAC, $GLOBALS['__ffl_test_options']['ffl_core_api_hmac_secret'] );
		$this->assertSame( array( 'base_url' => 'https://pos.test', 'api_key' => self::KEY, 'api_secret' => self::SECRET, 'webhook_secret' => self::HOOK ), $GLOBALS['__ffl_test_options'][ Connection::OPTION ] );
	}

	public function test_null_clears_a_secret_and_null_for_the_pos_disconnects(): void {
		self::post( array( 'ffl_core_api_hmac_secret' => null, Connection::OPTION => array( 'webhook_secret' => null ) ) );
		$this->assertSame( '', $GLOBALS['__ffl_test_options']['ffl_core_api_hmac_secret'] );
		$this->assertSame( '', $GLOBALS['__ffl_test_options'][ Connection::OPTION ]['webhook_secret'] );
		$this->assertSame( self::KEY, $GLOBALS['__ffl_test_options'][ Connection::OPTION ]['api_key'], 'only the webhook secret is clearable' );

		self::post( array( Connection::OPTION => null ) );
		$this->assertSame( array(), $GLOBALS['__ffl_test_options'][ Connection::OPTION ] );
		$this->assertFalse( Connection::configured() );
	}

	public function test_null_does_not_clear_an_ordinary_setting(): void {
		$r = self::post( array( 'ffl_core_in_store_pickup_license' => null ) );
		$this->assertSame( 400, self::http_status( $r ) );
		$this->assertSame( '1-23-456-78-9A-12345', $GLOBALS['__ffl_test_options']['ffl_core_in_store_pickup_license'] );
	}

	// ── what is accepted ──────────────────────────────────────────────────

	public function test_unknown_keys_are_ignored(): void {
		$r = self::post( array( 'siteurl' => 'https://evil.test', 'ffl_core_modules' => array( 'seo' => 0 ), 'store' => array( 'phone' => '1' ) ) );
		$this->assertSame( array( 'store' ), $r->get_data()['saved'] );
		$this->assertArrayNotHasKey( 'siteurl', $GLOBALS['__ffl_test_options'] );
		$this->assertArrayNotHasKey( Plugin::OPTION, $GLOBALS['__ffl_test_options'], 'modules have their own route' );
	}

	public function test_each_setting_is_saved_through_its_old_screens_callback(): void {
		$page   = SettingsPage::class;
		$fields = AdminRest::fields();
		$named  = static fn( string $key ) => is_array( $fields[ $key ]['write'] ) ? array( is_object( $fields[ $key ]['write'][0] ) ? get_class( $fields[ $key ]['write'][0] ) : $fields[ $key ]['write'][0], $fields[ $key ]['write'][1] ) : $fields[ $key ]['write'];

		$this->assertSame( array( $page, 'sanitize_ffl_number' ), $named( 'ffl_core_in_store_pickup_license' ) );
		$this->assertSame( array( $page, 'sanitize_override_mode' ), $named( 'ffl_core_shipping_override_mode' ) );
		$this->assertSame( array( $page, 'sanitize_checkbox' ), $named( 'ffl_core_cr_transfer_enabled' ) );
		$this->assertSame( array( $page, 'sanitize_checkbox' ), $named( 'ffl_core_shipping_includes_tax' ) );
		$this->assertSame( array( $page, 'sanitize_notify_emails' ), $named( 'ffl_core_sell_notify_email' ) );
		$this->assertSame( array( $page, 'sanitize_checkbox' ), $named( SignupCoupon::OPTION_ENABLED ) );
		$this->assertSame( array( CartAddonServices::class, 'sanitize_ids' ), $named( CartAddonServices::OPTION_IDS ) );
		$this->assertSame( array( Brand::class, 'sanitize' ), $named( Brand::OPTION ) );
		$this->assertSame( array( Copy::class, 'sanitize' ), $named( Copy::OPTION ) );
		$this->assertSame( array( SignupCoupon::class, 'sanitize_terms' ), $named( SignupCoupon::OPTION_TERMS ) );
		$this->assertSame( 'sanitize_text_field', $named( 'ffl_core_product_notice' ) );
		$this->assertSame( 'esc_url_raw', $named( 'ffl_core_api_endpoint' ) );
		$this->assertSame( 'sanitize_text_field', $named( 'ffl_core_api_client_id' ) );
		$this->assertSame( 'absint', $named( 'ffl_core_sell_retention_days' ) );
		$this->assertSame( array( AdminRest::class, 'write_pos' ), $named( Connection::OPTION ) );
	}

	public function test_the_callbacks_shape_what_is_stored(): void {
		self::post(
			array(
				'store'                           => array( 'phone' => ' <b>555</b> ' ),
				'ffl_core_shipping_override_mode' => 'junk',
				'ffl_core_cr_transfer_enabled'    => true,
				'ffl_core_shipping_includes_tax'  => false,
				CartAddonServices::OPTION_IDS     => '12, abc,12, 34',
				Brand::OPTION                     => array( 'from' => 'not an email' ),
				Copy::OPTION                      => array( 'oos_label' => 'Sold out', 'signup_head' => 'Hi <span>there</span>' ),
				SignupCoupon::OPTION_TERMS        => array( 'amount' => '12.345' ),
			)
		);
		$o = $GLOBALS['__ffl_test_options'];
		// The Store fields merge into the SEO option and leave its other keys.
		$this->assertSame( array( 'profile' => array( 'name' => 'Shop', 'phone' => '555' ), 'separator' => '|' ), $o[ StoreIdentity::OPTION ] );
		$this->assertSame( 'ffl_only', $o['ffl_core_shipping_override_mode'] );
		$this->assertSame( '1', $o['ffl_core_cr_transfer_enabled'] );
		$this->assertSame( '', $o['ffl_core_shipping_includes_tax'] );
		$this->assertSame( '12, 34', $o[ CartAddonServices::OPTION_IDS ] );
		$this->assertSame( '', $o[ Brand::OPTION ]['from'] );
		// A field left at its default is stored empty (Copy::sanitize's rule).
		$this->assertSame( '', $o[ Copy::OPTION ]['oos_label'] );
		$this->assertSame( 'Hi there', $o[ Copy::OPTION ]['signup_head'] );
		$this->assertSame( array( 'amount' => 12.35, 'minimum' => 0.0, 'days' => 1 ), $o[ SignupCoupon::OPTION_TERMS ] );
	}

	public function test_a_refused_field_saves_nothing_and_says_why_under_that_field(): void {
		$r = self::post( array( 'store' => array( 'phone' => '999' ), 'ffl_core_in_store_pickup_license' => '12-345', 'ffl_core_sell_notify_email' => 'a@b.test, nope' ) );

		$this->assertSame( 400, self::http_status( $r ) );
		$errors = $r->get_error_data()['errors'];
		$this->assertSame( array( 'ffl_core_in_store_pickup_license', 'ffl_core_sell_notify_email' ), array_keys( $errors ) );
		$this->assertStringContainsString( '1-23-456-78-9A-12345', $errors['ffl_core_in_store_pickup_license'] );
		$this->assertStringContainsString( 'nope', $errors['ffl_core_sell_notify_email'] );
		$this->assertSame( '', StoreIdentity::field( 'phone' ), 'all or nothing' );
		$this->assertSame( array(), $GLOBALS['wp_settings_errors'], 'the errors do not leak into the page' );
	}

	public function test_a_short_data_service_key_is_refused_not_stored(): void {
		$r = self::post( array( 'ffl_core_api_hmac_secret' => 'short' ) );
		$this->assertSame( 400, self::http_status( $r ) );
		$this->assertArrayHasKey( 'ffl_core_api_hmac_secret', $r->get_error_data()['errors'] );
		$this->assertSame( self::HMAC, $GLOBALS['__ffl_test_options']['ffl_core_api_hmac_secret'] );
	}

	public function test_a_value_of_the_wrong_shape_is_refused(): void {
		$this->assertSame( 400, self::http_status( self::post( array( 'ffl_core_product_notice' => array( 'x' ) ) ) ) );
		$this->assertSame( 400, self::http_status( self::post( array( Brand::OPTION => 'x' ) ) ) );
	}

	public function test_saving_what_is_already_stored_writes_nothing(): void {
		$r = self::post( array( 'ffl_core_in_store_pickup_license' => '1-23-456-78-9A-12345' ) );
		$this->assertSame( array(), $r->get_data()['saved'] );
	}

	public function test_switching_off_a_setting_that_defaults_on_is_stored(): void {
		// Missing reads as on for these two, so "off" must become a stored ''.
		$this->assertArrayNotHasKey( 'ffl_core_shipping_includes_tax', $GLOBALS['__ffl_test_options'] );
		self::post( array( 'ffl_core_shipping_includes_tax' => false, SignupCoupon::OPTION_ENABLED => false ) );
		$this->assertSame( '', $GLOBALS['__ffl_test_options']['ffl_core_shipping_includes_tax'] );
		$this->assertSame( '', $GLOBALS['__ffl_test_options'][ SignupCoupon::OPTION_ENABLED ] );
		$this->assertFalse( AdminRest::settings_payload()['values']['ffl_core_shipping_includes_tax'] );
	}

	public function test_blank_credentials_on_a_store_that_never_had_them_add_no_option(): void {
		unset( $GLOBALS['__ffl_test_options'][ Connection::OPTION ], $GLOBALS['__ffl_test_options']['ffl_core_api_hmac_secret'] );
		self::post( array( Connection::OPTION => array( 'api_key' => '' ), 'ffl_core_api_hmac_secret' => '' ) );
		$this->assertArrayNotHasKey( Connection::OPTION, $GLOBALS['__ffl_test_options'] );
		$this->assertArrayNotHasKey( 'ffl_core_api_hmac_secret', $GLOBALS['__ffl_test_options'] );
	}

	public function test_sell_settings_are_not_offered_or_saved_while_the_form_is_off(): void {
		$GLOBALS['__ffl_test_options'][ Plugin::OPTION ] = array( 'sell' => 0 );
		$this->assertArrayNotHasKey( 'ffl_core_sell_notify_email', AdminRest::settings_payload()['values'] );
		self::post( array( 'ffl_core_sell_notify_email' => 'x@y.test' ) );
		$this->assertArrayNotHasKey( 'ffl_core_sell_notify_email', $GLOBALS['__ffl_test_options'] );
	}

	// ── modules ───────────────────────────────────────────────────────────

	public function test_a_core_feature_cannot_be_switched_off(): void {
		foreach ( array( 'ffl_checkout', 'core', '' ) as $id ) {
			$this->assertSame( 400, self::http_status( ( new AdminRest() )->post_module( self::request( array( 'id' => $id, 'on' => false ) ) ) ), $id );
		}
		$this->assertArrayNotHasKey( Plugin::OPTION, $GLOBALS['__ffl_test_options'] );
	}

	public function test_a_module_switch_keeps_the_others(): void {
		$GLOBALS['__ffl_test_options'][ Plugin::OPTION ] = Plugin::FRESH;
		( new AdminRest() )->post_module( self::request( array( 'id' => 'seo', 'on' => true ) ) );
		$this->assertSame( array( 'hardening' => 0, 'seo' => 1, 'dropship' => 0, 'map' => 0 ), $GLOBALS['__ffl_test_options'][ Plugin::OPTION ] );
		( new AdminRest() )->post_module( self::request( array( 'id' => 'tracking', 'on' => 'false' ) ) );
		$this->assertSame( 0, $GLOBALS['__ffl_test_options'][ Plugin::OPTION ]['tracking'] );
	}

	public function test_every_module_has_exactly_one_feature_card(): void {
		$ids = array();
		foreach ( AdminRest::feature_groups() as $group ) {
			foreach ( $group['modules'] as $card ) {
				$ids[] = $card['id'];
			}
		}
		sort( $ids );
		$modules = array_keys( Plugin::MODULES );
		sort( $modules );
		$this->assertSame( $modules, $ids );
	}

	// ── Home ──────────────────────────────────────────────────────────────

	public function test_onboarding_is_for_a_new_install_without_an_ffl_source(): void {
		$GLOBALS['__ffl_test_options'] = array( Plugin::OPTION => Plugin::FRESH );
		$this->assertTrue( AdminRest::onboarding_due() );

		$GLOBALS['__ffl_test_options'][ SettingsPage::ONBOARDING_OPTION ] = '1';
		$this->assertFalse( AdminRest::onboarding_due(), 'finished or skipped' );

		// An existing store (modules seeded as all on) never sees it.
		$GLOBALS['__ffl_test_options'] = array( Plugin::OPTION => array() );
		$this->assertFalse( AdminRest::onboarding_due() );

		$GLOBALS['__ffl_test_options'] = array( Plugin::OPTION => Plugin::FRESH, Connection::OPTION => array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's' ) );
		$this->assertFalse( AdminRest::onboarding_due(), 'the POS already connected itself' );
	}

	public function test_the_list_age_counts_from_the_first_of_its_month(): void {
		$this->assertSame( 63, AdminRest::list_age_days( '2026-10', (int) strtotime( '2026-12-03 12:00:00 UTC' ) ) );
		$this->assertSame( 0, AdminRest::list_age_days( '2026-12', (int) strtotime( '2026-12-01 00:00:00 UTC' ) ) );
		$this->assertNull( AdminRest::list_age_days( '', time() ) );
	}

	public function test_the_data_service_listing_reads_its_sync_status(): void {
		$now = (int) strtotime( '2026-12-03 12:00:00 UTC' );
		$ok  = AdminRest::service_list( array( 'last_success_at' => '2026-11-26T08:07:40Z', 'rows_total' => 75708, 'stale' => false, 'hard_fail' => false ), $now );
		$this->assertSame( array( 'reachable' => true, 'syncedAt' => (int) strtotime( '2026-11-26T08:07:40Z' ), 'rows' => 75708, 'ageDays' => 7, 'tone' => 'success' ), $ok );

		$this->assertSame( 'warning', AdminRest::service_list( array( 'last_success_at' => '2026-09-01T00:00:00Z', 'rows_total' => 1, 'stale' => true, 'hard_fail' => false ), $now )['tone'] );
		$this->assertSame( 'error', AdminRest::service_list( array( 'last_success_at' => null, 'rows_total' => null, 'stale' => true, 'hard_fail' => true ), $now )['tone'] );
		$this->assertNull( AdminRest::service_list( array( 'last_success_at' => null, 'stale' => true, 'hard_fail' => true ), $now )['ageDays'] );

		// A transport error, a 404 (empty array) or a foreign body is not a sync status.
		$this->assertFalse( AdminRest::service_list( new \WP_Error( 'http', 'down' ), $now )['reachable'] );
		$this->assertFalse( AdminRest::service_list( array(), $now )['reachable'] );
		$this->assertFalse( AdminRest::service_list( array( 'html' => '<p>' ), $now )['reachable'] );
	}
}
