<?php
/**
 * C&R (ATF Type 03) checkout branch — OrderMeta.
 *
 * This is the security-critical half of the feature: `is_cr_selection()` is the
 * ONLY door into a code path that skips backend FFL verification, so the tests
 * that matter most here are the ones proving the door stays shut (E1/E2 in the
 * spec's regression set), not the ones proving it opens.
 *
 * The Store API cases drive the REAL save_from_store_api() with real
 * CartClassifier / ShippingOverride / RestrictedStatesGuard collaborators and a
 * recorded HTTP layer. Stubbing the classifier or verify_ffl() would mock away
 * the exact branch these tests exist to pin.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\OrderMeta;
use FflCore\ShippingOverride;
use FflCore\Tests\HttpRecorder;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-api-client.php';
require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states-guard.php';
require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';
require_once __DIR__ . '/../../opengunstore/includes/class-document-storage.php';
require_once __DIR__ . '/../../opengunstore/includes/class-order-meta.php';

// FflCoreCrFakeProduct now lives in tests/WcStubs.php — two suites build real
// orders with it, and one definition beats two that can drift.

/** The two WC_Session calls the selection goes through. */
final class CrTransferFakeSession {
	public array $data = array();
	public function get( $key, $default = null ) { return $this->data[ $key ] ?? $default; }
	public function set( $key, $value ): void { $this->data[ $key ] = $value; }
}

final class CrTransferOrderMetaTest extends TestCase {

	private const CR_NUMBER     = '1-23-456-03-7C-89012';
	private const DEALER_NUMBER = '1-22-061-01-00-12345';
	private const API_BASE      = 'http://ffl-api.test';

	protected function setUp(): void {
		// A CONFIGURED site: ApiClient refuses to sign (and so never calls out)
		// when the client id or key is missing, so a suite about what the backend
		// answers has to look like a site that can reach one.
		$GLOBALS['__ffl_test_options'] = array(
			'ffl_core_api_endpoint'    => self::API_BASE,
			'ffl_core_api_client_id'   => 'osa-wp',
			'ffl_core_api_hmac_secret' => 'test-secret',
		);
		HttpRecorder::reset();
		FflCoreTestWc::install( array() ); // WC() alive, session/cart null.
	}

	protected function tearDown(): void {
		$GLOBALS['__ffl_test_options'] = array();
		FflCoreTestWc::uninstall();
	}

	private function enable_cr(): void {
		$GLOBALS['__ffl_test_options'][ OrderMeta::OPTION_CR_ENABLED ] = '1';
	}

	/** An order carrying one firearm line, shipping to Texas. */
	private function firearm_order( string $state = 'TX' ): \WC_Order {
		$order                     = new \WC_Order();
		$order->id                 = 4242;
		$order->shipping_state     = $state;
		$order->shipping_country   = 'US';
		$order->shipping_address_1 = '9 Collector Way';
		$order->shipping_address_2 = 'Unit 3';
		$order->shipping_city      = 'Austin';
		$order->shipping_postcode  = '78701';
		$order->shipping_company   = '';
		$order->shipping_phone     = '5125550000';
		$order->items              = array(
			new \WC_Order_Item_Product(
				new FflCoreCrFakeProduct( array( \FflCore\ProductMeta::KEY_FIREARM => 'yes' ) ),
				'Colt 1911',
				1,
				899.00
			),
		);
		return $order;
	}

	private function accessory_order(): \WC_Order {
		$order                 = new \WC_Order();
		$order->id             = 4243;
		$order->shipping_state = 'TX';
		$order->items          = array(
			new \WC_Order_Item_Product( new FflCoreCrFakeProduct( array(), 7, 'Holster' ), 'Holster', 1, 39.00 ),
		);
		return $order;
	}

	/** @param array<string,mixed>|null $ffl */
	private function request( ?array $ffl ): \WP_REST_Request {
		return new \WP_REST_Request( array( 'extensions' => array( 'ffl-core' => array( 'ffl' => $ffl ) ) ) );
	}

	private function stub_dealer_lookup( string $license ): void {
		HttpRecorder::stub(
			self::API_BASE . '/v1/ffl/' . rawurlencode( $license ),
			200,
			(string) wp_json_encode(
				array(
					'license_number'  => $license,
					'expiration_date' => '2027-05-01',
					'license_name'    => 'ACME GUNS LLC',
					'trade_name'      => 'Acme Storefront',
					'voice_phone'     => '5125551234',
					'premise_street'  => '123 Main St',
					'premise_city'    => 'Dallas',
					'premise_state'   => 'TX',
					'premise_zip'     => '75201',
				)
			)
		);
	}

	private function ffl_lookup_calls(): array {
		return array_values(
			array_filter(
				HttpRecorder::$calls,
				static fn( $c ) => false !== strpos( (string) $c['url'], '/v1/ffl/' )
			)
		);
	}

	// ------------------------------------------------------- contract C2

	public function test_cr_regex_is_the_frozen_contract_pattern(): void {
		$this->assertSame(
			'/^\d-\d{2}-\d{3}-03-[0-9A-Za-z]{2}-\d{5}$/D',
			OrderMeta::CR_LICENSE_REGEX
		);
	}

	/**
	 * The /D modifier is the whole reason the new constant is not a copy-paste
	 * of LICENSE_REGEX: without it PHP's `$` matches before a trailing newline,
	 * so "…89012\n" would validate here and then reach the POS as a
	 * 21-character number that FastBound's de-hyphenated form cannot use.
	 */
	public function test_cr_regex_rejects_a_trailing_newline(): void {
		$this->assertSame( 1, preg_match( OrderMeta::CR_LICENSE_REGEX, self::CR_NUMBER ) );
		$this->assertSame( 0, preg_match( OrderMeta::CR_LICENSE_REGEX, self::CR_NUMBER . "\n" ) );
		// The pre-existing generic regex does NOT have /D — pinned so the
		// asymmetry is a documented fact rather than a surprise.
		$this->assertSame( 1, preg_match( OrderMeta::LICENSE_REGEX, self::DEALER_NUMBER . "\n" ) );
	}

	public function test_cr_regex_accepts_only_type_03(): void {
		foreach ( array( '01', '02', '07', '08', '09', '10', '11' ) as $type ) {
			$this->assertSame(
				0,
				preg_match( OrderMeta::CR_LICENSE_REGEX, "1-23-456-{$type}-7C-89012" ),
				"type {$type} must not validate as C&R"
			);
		}
	}

	// -------------------------------------------- is_cr_selection (red line)

	public function test_is_cr_selection_needs_all_three_conditions(): void {
		$this->enable_cr();
		$this->assertTrue(
			OrderMeta::is_cr_selection( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
		);
	}

	public function test_is_cr_selection_is_false_without_the_flag(): void {
		$this->enable_cr();
		$this->assertFalse( OrderMeta::is_cr_selection( array( 'license_number' => self::CR_NUMBER ) ) );
		$this->assertFalse(
			OrderMeta::is_cr_selection( array( 'is_cr' => false, 'license_number' => self::CR_NUMBER ) )
		);
	}

	/** The kill switch is a SERVER-side gate, not just a hidden checkbox. */
	public function test_is_cr_selection_is_false_while_the_switch_is_off(): void {
		$this->assertFalse(
			OrderMeta::is_cr_selection( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
		);
	}

	public function test_is_cr_selection_is_false_for_a_dealer_number(): void {
		$this->enable_cr();
		$this->assertFalse(
			OrderMeta::is_cr_selection( array( 'is_cr' => true, 'license_number' => self::DEALER_NUMBER ) )
		);
	}

	public function test_is_cr_selection_is_false_for_junk_input(): void {
		$this->enable_cr();
		foreach ( array( null, array(), array( 'is_cr' => true ), array( 'is_cr' => true, 'license_number' => '' ), 'string', 7 ) as $input ) {
			$this->assertFalse( OrderMeta::is_cr_selection( $input ) );
		}
	}

	public function test_is_cr_selection_tolerates_surrounding_whitespace(): void {
		$this->enable_cr();
		$this->assertTrue(
			OrderMeta::is_cr_selection( array( 'is_cr' => true, 'license_number' => '  ' . self::CR_NUMBER . " \n" ) )
		);
	}

	public function test_cr_transfers_are_off_by_default(): void {
		$this->assertFalse( OrderMeta::cr_enabled() );
	}

	// ------------------------------------------------------------ cr_fields

	public function test_cr_fields_keeps_the_number_and_blanks_everything_else(): void {
		$fields = OrderMeta::cr_fields( self::CR_NUMBER );
		$this->assertSame( self::CR_NUMBER, $fields['license_number'] );
		foreach ( array( 'expiration_date', 'license_name', 'trade_name', 'phone', 'premise_street', 'premise_city', 'premise_state', 'premise_zip' ) as $key ) {
			$this->assertSame( '', $fields[ $key ], "{$key} must be blank on a C&R order" );
		}
	}

	public function test_cr_fields_normalizes_the_number(): void {
		$this->assertSame( self::CR_NUMBER, OrderMeta::cr_fields( "  1-23-456-03-7c-89012\n" )['license_number'] );
	}

	// -------------------------------------------------------- bump_ffl_rev

	public function test_first_bump_is_one_and_records_the_state(): void {
		$order = new \WC_Order();
		$this->assertSame( 1, OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_CR ) );
		$this->assertSame( '1', $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		$this->assertSame( 'cr', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
	}

	public function test_bump_is_monotonic(): void {
		$order = new \WC_Order();
		OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_FFL );
		OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_CR );
		$this->assertSame( 3, OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_NONE ) );
		$this->assertSame( '3', $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		$this->assertSame( 'none', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
	}

	/**
	 * The POS discards any rev that is not strictly greater than the one it
	 * holds, so a rev that ever goes BACKWARDS silently disables backfill for
	 * that order. A junk value must therefore still produce a forward step.
	 */
	public function test_bump_recovers_from_a_corrupt_rev_value(): void {
		$order = new \WC_Order();
		$order->update_meta_data( OrderMeta::KEY_FFL_REV, 'not-a-number' );
		$this->assertSame( 1, OrderMeta::bump_ffl_rev( $order, OrderMeta::STATE_NONE ) );

		$order2 = new \WC_Order();
		$order2->update_meta_data( OrderMeta::KEY_FFL_REV, '-8' );
		$this->assertSame( 1, OrderMeta::bump_ffl_rev( $order2, OrderMeta::STATE_NONE ) );
	}

	/**
	 * An unrecognized state must never be written verbatim (the POS reads it as
	 * a three-value enum) and must never throw mid-checkout. It falls back to
	 * deriving the state from the meta that was just written.
	 */
	public function test_an_unknown_state_is_derived_from_the_meta(): void {
		$blank = new \WC_Order();
		OrderMeta::bump_ffl_rev( $blank, 'wat' );
		$this->assertSame( 'none', $blank->get_meta( OrderMeta::KEY_FFL_STATE ) );

		$dealer = new \WC_Order();
		$dealer->update_meta_data( OrderMeta::KEY_LICENSE, self::DEALER_NUMBER );
		OrderMeta::bump_ffl_rev( $dealer, 'wat' );
		$this->assertSame( 'ffl', $dealer->get_meta( OrderMeta::KEY_FFL_STATE ) );

		$cr = new \WC_Order();
		$cr->update_meta_data( OrderMeta::KEY_LICENSE, self::CR_NUMBER );
		$cr->update_meta_data( OrderMeta::KEY_IS_CR, 'yes' );
		OrderMeta::bump_ffl_rev( $cr, 'wat' );
		$this->assertSame( 'cr', $cr->get_meta( OrderMeta::KEY_FFL_STATE ) );
	}

	// ------------------------------------------------------ clear_ffl_meta

	public function test_clear_deletes_every_ffl_key_but_keeps_the_cart_facts(): void {
		$order = new \WC_Order();
		foreach ( OrderMeta::ffl_meta_keys() as $key ) {
			$order->update_meta_data( $key, 'x' );
		}
		$order->update_meta_data( '_order_shipment_type', 'ffl_only' );
		$order->update_meta_data( '_ffl_shipment_items', array( 'a' ) );
		$order->update_meta_data( 'ffl_core_uploaded_documents', array( 'doc' ) );

		OrderMeta::clear_ffl_meta( $order );

		foreach ( OrderMeta::ffl_meta_keys() as $key ) {
			$this->assertFalse( $order->meta_exists( $key ), "{$key} must be deleted, not blanked" );
		}
		$this->assertSame( 'ffl_only', $order->get_meta( '_order_shipment_type' ) );
		$this->assertSame( array( 'a' ), $order->get_meta( '_ffl_shipment_items' ) );
		$this->assertSame( array( 'doc' ), $order->get_meta( 'ffl_core_uploaded_documents' ) );
	}

	public function test_the_key_set_is_the_frozen_contract(): void {
		$this->assertSame(
			array(
				'_shipping_fflno',
				'_shipping_fflexp',
				'_shipping_ffl_name',
				'_shipping_ffl_phone',
				'_shipping_ffl_premise_street',
				'_shipping_ffl_premise_city',
				'_shipping_ffl_premise_state',
				'_shipping_ffl_premise_zip',
				'_shipping_ffl_is_cr',
			),
			OrderMeta::ffl_meta_keys()
		);
	}

	// ------------------------------------------------- Store API: C&R path

	public function test_a_cr_checkout_stores_only_the_license_number(): void {
		$this->enable_cr();
		$order = $this->firearm_order();

		( new OrderMeta() )->save_from_store_api(
			$order,
			$this->request( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
		);

		$this->assertSame( self::CR_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
		$this->assertSame( 'yes', $order->get_meta( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( 'cr', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
		$this->assertSame( '1', $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		foreach ( array( OrderMeta::KEY_EXPIRATION, OrderMeta::KEY_NAME, OrderMeta::KEY_PHONE, OrderMeta::KEY_PREMISE_STREET, OrderMeta::KEY_PREMISE_CITY, OrderMeta::KEY_PREMISE_STATE, OrderMeta::KEY_PREMISE_ZIP ) as $key ) {
			$this->assertSame( '', $order->get_meta( $key ), "{$key} must be an empty string on a C&R order" );
		}
	}

	/** The backend holds no Type 03 records, so it must not even be asked. */
	public function test_a_cr_checkout_never_calls_the_dealer_backend(): void {
		$this->enable_cr();
		( new OrderMeta() )->save_from_store_api(
			$this->firearm_order(),
			$this->request( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
		);
		$this->assertSame( array(), $this->ffl_lookup_calls() );
	}

	/** The gun ships to the collector — the address override must not fire. */
	public function test_a_cr_checkout_leaves_the_customer_address_alone(): void {
		$this->enable_cr();
		$order = $this->firearm_order();

		( new OrderMeta() )->save_from_store_api(
			$order,
			$this->request( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
		);

		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
		$this->assertSame( 'Unit 3', $order->get_shipping_address_2() );
		$this->assertSame( 'Austin', $order->get_shipping_city() );
		$this->assertSame( '78701', $order->get_shipping_postcode() );
		$this->assertSame( array(), $order->shipping, 'no shipping setter may run on a C&R order' );
		$this->assertFalse(
			$order->meta_exists( ShippingOverride::SNAPSHOT_META ),
			'nothing was overridden, so there is nothing to snapshot'
		);
	}

	/** Guard 3: a hostile client cannot smuggle a premise onto the order. */
	public function test_a_client_supplied_premise_is_discarded_on_a_cr_order(): void {
		$this->enable_cr();
		$order = $this->firearm_order();

		( new OrderMeta() )->save_from_store_api(
			$order,
			$this->request(
				array(
					'is_cr'          => true,
					'license_number' => self::CR_NUMBER,
					'license_name'   => 'TOTALLY REAL DEALER',
					'phone'          => '5550001111',
					'premise_street' => '1 Attacker Rd',
					'premise_city'   => 'Elsewhere',
					'premise_state'  => 'NV',
					'premise_zip'    => '89101',
					'expiration_date' => '2099-01-01',
				)
			)
		);

		$this->assertSame( '', $order->get_meta( OrderMeta::KEY_NAME ) );
		$this->assertSame( '', $order->get_meta( OrderMeta::KEY_PREMISE_STREET ) );
		$this->assertSame( '', $order->get_meta( OrderMeta::KEY_PREMISE_STATE ) );
		$this->assertSame( '', $order->get_meta( OrderMeta::KEY_EXPIRATION ) );
		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
	}

	// ------------------------------------------- Store API: security (E1/E2)

	/**
	 * E1 — the headline attack. A REAL dealer number flagged `is_cr:true` must
	 * still travel the backend-verification path and must not be marked C&R.
	 */
	public function test_a_dealer_number_flagged_is_cr_still_goes_through_backend_verification(): void {
		$this->enable_cr();
		$this->stub_dealer_lookup( self::DEALER_NUMBER );
		$order = $this->firearm_order();

		( new OrderMeta() )->save_from_store_api(
			$order,
			$this->request( array( 'is_cr' => true, 'license_number' => self::DEALER_NUMBER, 'premise_street' => '1 Attacker Rd' ) )
		);

		$this->assertCount( 1, $this->ffl_lookup_calls(), 'the backend MUST have been consulted' );
		$this->assertSame( self::DEALER_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
		$this->assertSame( 'ACME GUNS LLC', $order->get_meta( OrderMeta::KEY_NAME ) );
		$this->assertSame( '123 Main St', $order->get_meta( OrderMeta::KEY_PREMISE_STREET ) );
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( 'ffl', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
	}

	/**
	 * r2 [review MINOR-5] — an UNCONFIGURED site still fails closed.
	 *
	 * The "not configured" guard sits upstream of verify_ffl(), so the error that
	 * arrives here changed species: it is now produced locally instead of coming
	 * back as a 401. verify_ffl() only asks `is_wp_error`, never the code, so the
	 * behaviour is structurally the same — but "the kind of error changed" is
	 * exactly when a compliance path deserves a test rather than an argument.
	 *
	 * A dealer order must not be able to complete without a verified licence,
	 * whatever the reason verification was unavailable.
	 */
	public function test_a_site_with_no_api_credentials_still_blocks_a_firearm_order(): void {
		unset(
			$GLOBALS['__ffl_test_options']['ffl_core_api_client_id'],
			$GLOBALS['__ffl_test_options']['ffl_core_api_hmac_secret']
		);
		$order = $this->firearm_order();
		// A licence no other case in this process has looked up: verify_ffl()
		// memoises per licence in a function-static that outlives a test method,
		// so reusing DEALER_NUMBER would hand this case another test's cached
		// success and prove nothing.
		$unseen = '1-22-061-01-00-99999';

		try {
			( new OrderMeta() )->save_from_store_api(
				$order,
				$this->request( array( 'license_number' => $unseen ) )
			);
			$this->fail( 'an unverifiable FFL must never produce a firearm order' );
		} catch ( \PHPUnit\Framework\AssertionFailedError $e ) {
			throw $e; // Never swallow this suite's own failure signal.
		} catch ( \RuntimeException $e ) {
			// The shopper-facing sentence, not our configuration state.
			$this->assertStringContainsString( 'could not verify', $e->getMessage() );
			$this->assertStringNotContainsString( 'not configured', $e->getMessage() );
		}
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_LICENSE ) );
		$this->assertCount( 0, $this->ffl_lookup_calls(), 'and it must not have gone to the network to find out' );
	}

	/**
	 * E2 — an empty license with the C&R flag set must still block the order.
	 *
	 * ⚠ The WORDING here is C&R-specific since r1 (see checkout_error_for()), so
	 * this no longer matches spec §6 E2's literal "You must select an FFL
	 * dealer…". The blocking behaviour and the Store API error CODE
	 * (`ffl_core_required`) are unchanged — only the sentence the shopper reads.
	 * The dealer wording is still asserted by the sibling test below.
	 */
	public function test_is_cr_with_an_empty_license_still_blocks_checkout(): void {
		$this->enable_cr();
		$order = $this->firearm_order();

		try {
			( new OrderMeta() )->save_from_store_api(
				$order,
				$this->request( array( 'is_cr' => true, 'license_number' => '' ) )
			);
			$this->fail( 'an empty license must never produce an order' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'C&R license number', $e->getMessage() );
		}
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_LICENSE ) );
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
	}

	/**
	 * r1 [nit]: a shopper who has just ticked "I am a licensed Curio & Relic
	 * collector" and mistyped their number was told to "select an FFL dealer" —
	 * an answer to a question they did not ask, pointing at a control the C&R
	 * panel has hidden. Still aborts; only the wording changes.
	 */
	public function test_a_cr_shopper_gets_a_cr_shaped_error(): void {
		$this->enable_cr();
		try {
			( new OrderMeta() )->save_from_store_api(
				$this->firearm_order(),
				$this->request( array( 'is_cr' => true, 'license_number' => '1-23-456-03' ) )
			);
			$this->fail( 'checkout should have been aborted' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'C&R license number', $e->getMessage() );
			$this->assertStringNotContainsString( 'select an FFL dealer', $e->getMessage() );
		}
	}

	/** A dealer shopper must keep the dealer wording. */
	public function test_a_dealer_shopper_keeps_the_dealer_error(): void {
		$this->enable_cr();
		try {
			( new OrderMeta() )->save_from_store_api(
				$this->firearm_order(),
				$this->request( array( 'license_number' => '' ) )
			);
			$this->fail( 'checkout should have been aborted' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'select an FFL dealer', $e->getMessage() );
		}
	}

	/**
	 * A well-formed number that simply is not in the dealer file keeps the
	 * dealer wording — the shopper typed a dealer-lane number and deserves a
	 * dealer-lane answer, even with the C&R box ticked.
	 */
	public function test_a_well_formed_miss_keeps_the_dealer_error(): void {
		$this->enable_cr();
		try {
			( new OrderMeta() )->save_from_store_api(
				$this->firearm_order(),
				$this->request( array( 'is_cr' => true, 'license_number' => '4-56-789-01-22-33333' ) )
			);
			$this->fail( 'checkout should have been aborted' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'could not be found', $e->getMessage() );
		}
	}

	/** E2 — with the switch off, a perfectly valid 03 number is rejected. */
	public function test_a_valid_cr_number_is_rejected_while_the_switch_is_off(): void {
		// Deliberately NOT enable_cr(). The backend has no Type 03 records, so
		// the lookup returns the empty default body → not_found.
		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'The selected FFL could not be found' );

		( new OrderMeta() )->save_from_store_api(
			$this->firearm_order(),
			$this->request( array( 'is_cr' => true, 'license_number' => '2-34-567-03-8D-90123' ) )
		);
	}

	// -------------------------------------------- Store API: regression net

	/** Guard 5: no firearm on the order → the C&R payload is inert. */
	public function test_an_accessory_only_cart_ignores_a_cr_payload(): void {
		$this->enable_cr();
		$order = $this->accessory_order();

		( new OrderMeta() )->save_from_store_api(
			$order,
			$this->request( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
		);

		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( 'none', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
		$this->assertSame( array(), $this->ffl_lookup_calls() );
	}

	// ------------------------------- the choice kept in the WooCommerce session

	/** Start a session holding this selection, as the widget's cart update stores it. */
	private function choose( ?array $ffl ): void {
		WC()->session = new CrTransferFakeSession();
		( new OrderMeta() )->store_ffl_in_session( array( 'ffl' => $ffl ) );
	}

	/** What WooCommerce runs when a placed order empties the cart. */
	private function empty_the_cart(): void {
		ffl_test_reset_hooks();
		( new OrderMeta() )->register();
		foreach ( $GLOBALS['__ffl_test_hooks']['woocommerce_cart_emptied'] ?? array() as $hook ) {
			( $hook['callback'] )( true );
		}
	}

	public function test_the_next_order_does_not_reuse_the_last_ones_choice(): void {
		$this->enable_cr();
		$this->choose( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) );
		$first = $this->firearm_order();
		( new OrderMeta() )->save_from_store_api( $first, $this->request( null ) );
		$this->assertSame( 'cr', $first->get_meta( OrderMeta::KEY_FFL_STATE ) );

		$this->empty_the_cart();

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'You must select an FFL dealer' );
		( new OrderMeta() )->save_from_store_api( $this->firearm_order(), $this->request( null ) );
	}

	public function test_emptying_the_cart_without_a_session_is_harmless(): void {
		$this->empty_the_cart();
		$this->assertNull( WC()->session );
	}

	/** A holster bought after a gun: the dealer still in the session is not its destination. */
	public function test_an_order_with_nothing_for_a_dealer_carries_no_dealer(): void {
		$this->choose( array( 'license_number' => self::DEALER_NUMBER, 'license_name' => 'ACME GUNS LLC', 'premise_city' => 'Dallas' ) );
		$order = $this->accessory_order();
		// The same draft order held a gun on an earlier attempt.
		$order->update_meta_data( OrderMeta::KEY_LICENSE, self::DEALER_NUMBER );
		$order->update_meta_data( OrderMeta::KEY_NAME, 'ACME GUNS LLC' );

		( new OrderMeta() )->save_from_store_api( $order, $this->request( null ) );

		foreach ( OrderMeta::ffl_meta_keys() as $key ) {
			$this->assertFalse( $order->meta_exists( $key ), $key );
		}
		$this->assertSame( 'none', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
	}

	/** Declined as C&R, placed again with a dealer: the order is reused, the C&R mark is not. */
	public function test_a_retry_with_a_dealer_drops_the_cr_mark(): void {
		$this->enable_cr();
		$order = $this->firearm_order();
		$this->choose( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) );
		( new OrderMeta() )->save_from_store_api( $order, $this->request( null ) );
		$this->assertSame( 'yes', $order->get_meta( OrderMeta::KEY_IS_CR ) );

		$this->stub_dealer_lookup( '3-45-678-01-11-33333' );
		$this->choose( array( 'license_number' => '3-45-678-01-11-33333' ) );
		( new OrderMeta() )->save_from_store_api( $order, $this->request( null ) );

		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( '3-45-678-01-11-33333', $order->get_meta( OrderMeta::KEY_LICENSE ) );
		$this->assertSame( 'ffl', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
	}

	/** The checkout page has to be able to show the choice the server will use. */
	public function test_the_cart_tells_the_page_which_choice_is_held(): void {
		$this->assertNull( OrderMeta::store_api_data()['ffl'], 'no session' );
		$choice = array( 'is_cr' => true, 'license_number' => self::CR_NUMBER );
		$this->choose( $choice );
		$this->assertSame( $choice, OrderMeta::store_api_data()['ffl'] );
		$this->choose( null );
		$this->assertNull( OrderMeta::store_api_data()['ffl'] );
		$this->assertSame( array_keys( OrderMeta::store_api_ffl_schema() ), array_keys( OrderMeta::store_api_data() ), 'every declared property is answered' );
	}

	/** A5 — the ordinary dealer path, byte for byte as before plus the new signal. */
	public function test_the_dealer_path_still_overrides_the_address_and_snapshots_it(): void {
		$this->enable_cr(); // even with C&R available, a dealer pick is unaffected
		$this->stub_dealer_lookup( '3-45-678-01-11-22222' );
		$order = $this->firearm_order();

		( new OrderMeta() )->save_from_store_api(
			$order,
			$this->request( array( 'license_number' => '3-45-678-01-11-22222' ) )
		);

		$this->assertSame( '123 Main St', $order->get_shipping_address_1() );
		$this->assertSame( 'Dallas', $order->get_shipping_city() );
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( 'ffl', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
		$this->assertSame( '1', $order->get_meta( OrderMeta::KEY_FFL_REV ) );

		$snapshot = $order->get_meta( ShippingOverride::SNAPSHOT_META );
		$this->assertIsArray( $snapshot );
		$this->assertSame( '9 Collector Way', $snapshot['address_1'] );
		$this->assertSame( 'Unit 3', $snapshot['address_2'] );
		$this->assertSame( 'Austin', $snapshot['city'] );
		$this->assertSame( '78701', $snapshot['postcode'] );
	}

	/**
	 * A6 — a C&R order is judged against the COLLECTOR's state. Without this the
	 * premise state is blank, every firearm line reads as unknown_destination,
	 * and a legal order is parked on hold for no reason.
	 */
	public function test_a_restricted_state_blocks_a_local_cr_collector(): void {
		$this->enable_cr();
		$order          = $this->firearm_order( 'CA' );
		$order->items[0] = new \WC_Order_Item_Product(
			new FflCoreCrFakeProduct(
				array(
					\FflCore\ProductMeta::KEY_FIREARM          => 'yes',
					\FflCore\RestrictedStates::META_KEY => 'CA',
				)
			),
			'Colt 1911',
			1,
			899.00
		);

		try {
			( new OrderMeta() )->save_from_store_api(
				$order,
				$this->request( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
			);
			$this->fail( 'a CA collector buying a CA-restricted firearm must be blocked' );
		} catch ( \RuntimeException $e ) {
			// The DELIVERY path, not just the wording. block_message() has its own
			// unit tests, but they call it directly — nothing asserted that the
			// server's `is_cr` actually reaches it through
			// guard_ffl_for_selection() → guard_restricted_states(). r2 proved the
			// gap by dropping `is_cr` from the returned array: shoppers silently
			// got "choose a different transfer dealer" back and all 949 tests
			// stayed green. That sentence is the one QA burned a round finding.
			$this->assertStringContainsString( 'Curio & Relic collector', $e->getMessage() );
			$this->assertStringNotContainsString( 'transfer dealer', $e->getMessage() );
		}
	}

	public function test_a_restricted_state_does_not_hold_an_out_of_state_cr_collector(): void {
		$this->enable_cr();
		$order           = $this->firearm_order( 'TX' );
		$order->items[0] = new \WC_Order_Item_Product(
			new FflCoreCrFakeProduct(
				array(
					\FflCore\ProductMeta::KEY_FIREARM          => 'yes',
					\FflCore\RestrictedStates::META_KEY => 'CA',
				)
			),
			'Colt 1911',
			1,
			899.00
		);

		( new OrderMeta() )->save_from_store_api(
			$order,
			$this->request( array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ) )
		);

		$this->assertFalse(
			$order->meta_exists( \FflCore\RestrictedStates::HOLD_META ),
			'a Texas collector buying a CA-restricted gun must not be held'
		);
		$this->assertSame( 'cr', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
	}

	// --------------------------------------------------- Store API schema

	/**
	 * The `is_cr` flag has to survive Store API schema validation to exist at
	 * all — an undeclared property is dropped before OrderMeta ever sees it, and
	 * the order would silently fall back to dealer verification.
	 */
	public function test_the_store_api_schema_declares_is_cr(): void {
		$schema = OrderMeta::store_api_ffl_schema();
		$this->assertArrayHasKey( 'is_cr', $schema['ffl']['properties'] );
		$this->assertSame( array( 'boolean', 'null' ), $schema['ffl']['properties']['is_cr']['type'] );
	}

	/**
	 * The pre-existing dealer properties must all survive the addition, each
	 * nullable: the Store API fills an omitted key with null before checking it.
	 */
	public function test_the_store_api_schema_keeps_every_dealer_property(): void {
		$props = OrderMeta::store_api_ffl_schema()['ffl']['properties'];
		foreach ( array( 'license_number', 'license_name', 'trade_name', 'phone', 'premise_street', 'premise_city', 'premise_state', 'premise_zip', 'expiration_date' ) as $key ) {
			$this->assertArrayHasKey( $key, $props );
			$this->assertSame( array( 'string', 'null' ), $props[ $key ]['type'] );
		}
	}
}
