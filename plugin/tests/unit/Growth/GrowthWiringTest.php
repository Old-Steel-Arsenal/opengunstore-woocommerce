<?php
/**
 * The core pieces the marketing modules lean on: what keeps a module from
 * running, who the emails come from (Brand), and the coupon terms the FFL
 * Core screen saves.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

namespace FflCore\Tests\Unit\Growth;

use FflCore\Growth\Brand;
use FflCore\Plugin;
use FflCore\SignupCoupon;
use FflCore\StoreIdentity;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_specialchars_decode' ) ) {
	function wp_specialchars_decode( $s, $q = ENT_NOQUOTES ) { return htmlspecialchars_decode( (string) $s, $q ); }
}

require_once __DIR__ . '/../../../opengunstore/includes/growth/class-brand.php';
require_once __DIR__ . '/../../../opengunstore/includes/growth/class-doctor.php';
require_once __DIR__ . '/../../../opengunstore/admin/class-settings-page.php';
require_once __DIR__ . '/../../../opengunstore/admin/class-admin-rest.php';

final class GrowthWiringTest extends TestCase {

	protected function setUp(): void {
		unset( $GLOBALS['__ffl_test_options'][ Brand::OPTION ], $GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ], $GLOBALS['__ffl_test_options'][ SignupCoupon::OPTION_TERMS ], $GLOBALS['__ffl_test_options'][ SignupCoupon::OPTION_ENABLED ], $GLOBALS['__ffl_test_options']['osa_ga4_settings'] );
	}

	/** The store values every module needs, filled in. */
	private static function fill_values(): void {
		$GLOBALS['__ffl_test_options'][ Brand::OPTION ]               = array( 'from' => 'noreply@example.test', 'review_url' => 'https://g.page/r/x/review' );
		$GLOBALS['__ffl_test_options'][ SignupCoupon::OPTION_TERMS ] = array( 'amount' => 20, 'minimum' => 0, 'days' => 3 );
		$GLOBALS['__ffl_test_options']['osa_ga4_settings']           = array( 'measurement_id' => 'G-TEST' );
	}

	public function test_a_needy_module_is_blocked_by_each_missing_plugin_and_the_rest_are_not(): void {
		// This process has neither FluentCRM nor Cart Abandonment Recovery loaded.
		$this->assertFalse( defined( 'FLUENTCRM' ) );
		self::fill_values();
		$this->assertSame( array( 'FluentCRM' ), Plugin::blockers( 'reviews' ) );
		$this->assertSame( array( 'FluentCRM', 'Cart Abandonment Recovery' ), Plugin::blockers( 'cart_sync' ) );
		$this->assertFalse( Plugin::runs( 'capture' ), 'switched on (no option) but FluentCRM is missing' );
		foreach ( array( 'ga4', 'heard_from', 'seo', 'map', '' ) as $free ) {
			$this->assertSame( array(), Plugin::blockers( $free ), $free );
			$this->assertTrue( Plugin::runs( $free ), $free );
		}
		foreach ( array_keys( Plugin::NEEDS ) as $id ) {
			$this->assertContains( $id, Plugin::GROWTH, "{$id} needs a plugin but is not a marketing module" );
		}
		$this->assertSame( Plugin::GROWTH, array_values( array_intersect( array_keys( Plugin::MODULES ), Plugin::GROWTH ) ), 'every marketing module is switchable, in order' );
	}

	public function test_an_empty_store_value_blocks_the_module_that_needs_it(): void {
		$this->assertSame( array( 'FluentCRM', 'From address', 'Google review link' ), Plugin::missing( 'reviews' ) );
		// Without FluentCRM the forms and the queue send nothing themselves: no From address asked of them.
		$this->assertSame( array( 'FluentCRM', 'coupon amount' ), Plugin::missing( 'capture' ) );
		$this->assertSame( array( 'FluentCRM' ), Plugin::missing( 'new_arrivals' ) );
		$this->assertSame( array( 'FluentCRM', 'From address' ), Plugin::missing( 'back_in_stock' ) );
		$this->assertSame( array( 'GA4 measurement ID' ), Plugin::blockers( 'ga4' ) );
		$this->assertSame( array( 'FluentCRM' ), Plugin::missing( 'crm_buyers' ), 'sends nothing itself' );

		// Coupon switched off: no amount needed.
		$GLOBALS['__ffl_test_options'][ SignupCoupon::OPTION_ENABLED ] = '';
		$this->assertNotContains( 'coupon amount', Plugin::missing( 'capture' ) );

		self::fill_values();
		foreach ( array( 'reviews', 'capture', 'back_in_stock', 'new_arrivals', 'ga4' ) as $id ) {
			$this->assertSame( 'ga4' === $id ? array() : array( 'FluentCRM' ), Plugin::missing( $id ), $id );
		}
		// The doctor lists what is on and missing something; a module switched off is not its business.
		$GLOBALS['__ffl_test_options'][ Plugin::OPTION ] = array( 'cart_sync' => 0 );
		$problems = \FflCore\Growth\Doctor::problems();
		$this->assertSame( array( 'reviews', 'capture', 'back_in_stock', 'new_arrivals', 'crm_buyers', 'email_opens' ), array_keys( $problems ) );
		unset( $GLOBALS['__ffl_test_options'][ Plugin::OPTION ] );
	}

	public function test_a_blocked_module_cannot_be_switched_and_its_stored_switch_is_kept(): void {
		self::fill_values();
		$GLOBALS['__ffl_test_caps']                      = array( 'manage_woocommerce' => true );
		$GLOBALS['__ffl_test_options'][ Plugin::OPTION ] = array( 'cart_sync' => 1 );

		$cards = array();
		foreach ( \FflCore\AdminRest::feature_groups() as $group ) {
			foreach ( $group['modules'] as $card ) {
				$cards[ $card['id'] ] = $card;
			}
		}
		$this->assertSame( 'Needs FluentCRM, Cart Abandonment Recovery', $cards['cart_sync']['blocked'] );
		$this->assertSame( '', $cards['ga4']['blocked'] );

		$response = ( new \FflCore\AdminRest() )->post_module( new \WP_REST_Request( array( 'id' => 'cart_sync', 'on' => false ) ) );
		$this->assertInstanceOf( \WP_Error::class, $response );
		$this->assertSame( 409, $response->get_error_data()['status'] );
		$this->assertSame( array( 'cart_sync' => 1 ), $GLOBALS['__ffl_test_options'][ Plugin::OPTION ], 'a refused switch writes nothing' );
		unset( $GLOBALS['__ffl_test_options'][ Plugin::OPTION ] );
	}

	public function test_the_emails_come_from_the_store_and_its_settings(): void {
		$GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ] = array( 'profile' => array( 'name' => 'Guns &amp; Ammo Co', 'email' => 'shop@example.test' ) );
		$this->assertSame( 'Guns & Ammo Co', Brand::name() );
		// No sender set: no From header (the site's mailer decides); replies go to the public email.
		$this->assertSame( array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: Guns & Ammo Co <shop@example.test>' ), Brand::headers() );
		$this->assertStringContainsString( '>Guns &amp; Ammo Co</p>', Brand::logo_html(), 'no logo: the name, escaped' );

		// A comma in the name: wp_mail() splits Reply-To on it, so only the address goes.
		$GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ]['profile']['name'] = 'Guns, LLC';
		$this->assertContains( 'Reply-To: shop@example.test', Brand::headers() );
		$GLOBALS['__ffl_test_options'][ StoreIdentity::OPTION ]['profile']['name'] = 'Guns &amp; Ammo Co';

		$GLOBALS['__ffl_test_options'][ Brand::OPTION ] = Brand::sanitize(
			array( 'from' => ' noreply@example.test ', 'reply_to' => 'sales@example.test', 'logo' => 'https://example.test/l.png', 'address' => '1 Main St <b>', 'review_url' => 'https://g.page/r/x/review', 'tagline' => 'Honest work.', 'junk' => 'x' )
		);
		$this->assertSame( array( 'from', 'reply_to', 'logo', 'address', 'review_url', 'tagline' ), array_keys( $GLOBALS['__ffl_test_options'][ Brand::OPTION ] ) );
		$this->assertSame(
			array( 'Content-Type: text/html; charset=UTF-8', 'From: Guns & Ammo Co <noreply@example.test>', 'Reply-To: Guns & Ammo Co <sales@example.test>' ),
			Brand::headers()
		);
		$this->assertSame(
			'<img src="https://example.test/l.png" width="150" alt="Guns &amp; Ammo Co" style="display:block; width:150px; max-width:60%; height:auto; margin:0 auto;">',
			Brand::logo_html()
		);
		$this->assertSame( 'example.test', Brand::host() );
	}

	public function test_coupon_terms_apply_only_once_saved(): void {
		$coupon = new SignupCoupon();
		$module = array( 'enabled' => true, 'amount' => 20.0, 'minimum' => 300.0, 'days' => 3, 'excluded' => array( 5 ) );

		// Nothing saved (the companion plugin's own terms stay as they are).
		$this->assertSame( $module, $coupon->apply_switch( $module ) );

		$GLOBALS['__ffl_test_options'][ SignupCoupon::OPTION_TERMS ] = SignupCoupon::sanitize_terms( array( 'amount' => '25', 'minimum' => '-5', 'days' => '0' ) );
		$this->assertSame( array( 'amount' => 25.0, 'minimum' => 0.0, 'days' => 1 ), SignupCoupon::saved_terms() );
		$this->assertSame(
			array( 'enabled' => true, 'amount' => 25.0, 'minimum' => 0.0, 'days' => 1, 'excluded' => array( 5 ) ),
			$coupon->apply_switch( $module )
		);
		$this->assertSame( array( 'amount' => 0.0, 'minimum' => 0.0, 'days' => 1 ), SignupCoupon::sanitize_terms( 'junk' ) );
	}
}
