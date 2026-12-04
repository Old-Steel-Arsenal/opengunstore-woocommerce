<?php
/**
 * Order-screen AJAX actions: Add C&R (03) and Remove FFL.
 *
 * These two endpoints change a firearm order's DESTINATION from wp-admin, so
 * the tests weighted here are the ones a mistake would be expensive in:
 * authorization, the 03-only format gate, idempotency (a repeated click must not
 * bump the POS revision, because every bump makes the POS discard the staff's
 * C&R verification), and the audit note that makes the change traceable.
 *
 * wp_send_json_*() is stubbed to THROW rather than no-op (see bootstrap.php):
 * the real functions end the request, so a no-op stub would let a handler run
 * on past its own 403 and turn a rejection test green for the wrong reason.
 * Everything else — meta writes, revision bumps, address restore, notes — is the
 * production code.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\OrderMeta;
use FflCore\OrderScreen;
use FflCore\ShippingOverride;
use FflCore\Tests\HttpRecorder;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }
if ( ! defined( 'FFL_CORE_VERSION' ) ) { define( 'FFL_CORE_VERSION', 'test' ); }

require_once __DIR__ . '/../HookStubs.php';
require_once __DIR__ . '/../WcStubs.php';
require_once __DIR__ . '/../../opengunstore/includes/class-api-client.php';
require_once __DIR__ . '/../../opengunstore/includes/class-product-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-cart-classifier.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states.php';
require_once __DIR__ . '/../../opengunstore/includes/class-restricted-states-guard.php';
require_once __DIR__ . '/../../opengunstore/includes/class-shipping-override.php';
require_once __DIR__ . '/../../opengunstore/includes/class-document-storage.php';
require_once __DIR__ . '/../../opengunstore/includes/class-order-meta.php';
require_once __DIR__ . '/../../opengunstore/includes/class-serials.php';
require_once __DIR__ . '/../../opengunstore/public/class-ajax-handler.php';
require_once __DIR__ . '/../../opengunstore/admin/class-order-screen.php';

final class OrderScreenCrActionsTest extends TestCase {

	private const CR_NUMBER     = '1-23-456-03-7C-89012';
	private const CR_NUMBER_2   = '2-34-567-03-8D-90123';
	private const DEALER_NUMBER   = '1-22-061-01-00-12345';
	private const DEALER_NUMBER_2 = '3-45-678-01-11-22222';
	private const ORDER_ID      = 501;
	private const API_BASE      = 'http://ffl-api.test';

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options']    = array(
			// A CONFIGURED site: ApiClient refuses to sign (and so never calls
			// out) when the client id or key is missing, so a suite about what
			// the backend answers has to look like a site that can reach one.
			'ffl_core_api_endpoint'    => self::API_BASE,
			'ffl_core_api_client_id'   => 'osa-wp',
			'ffl_core_api_hmac_secret' => 'test-secret',
			// The lane is OFF by default site-wide; the order-screen suite runs
			// with it on except where a case switches it off explicitly.
			OrderMeta::OPTION_CR_ENABLED => '1',
		);
		$GLOBALS['__ffl_test_caps']       = array( 'edit_shop_orders' => true );
		$GLOBALS['__ffl_test_user_login'] = 'lisa';
		$GLOBALS['__ffl_test_orders']     = array();
		$_POST                            = array();
		HttpRecorder::reset();
		FflCoreTestWc::install( array() );
	}

	protected function tearDown(): void {
		$GLOBALS['__ffl_test_options'] = array();
		$GLOBALS['__ffl_test_caps']    = array();
		$GLOBALS['__ffl_test_orders']  = array();
		$_POST                         = array();
		FflCoreTestWc::uninstall();
	}

	/** An order already shipping to a dealer, with the customer's address on file. */
	private function dealer_order(): \WC_Order {
		$order                     = new \WC_Order();
		$order->id                 = self::ORDER_ID;
		$order->shipping_address_1 = '123 Main St';
		$order->shipping_city      = 'Dallas';
		$order->shipping_state     = 'TX';
		$order->shipping_postcode  = '75201';
		$order->shipping_company   = 'Acme Storefront';
		$order->update_meta_data( OrderMeta::KEY_LICENSE, self::DEALER_NUMBER );
		$order->update_meta_data( OrderMeta::KEY_NAME, 'ACME GUNS LLC' );
		$order->update_meta_data( OrderMeta::KEY_PHONE, '5125551234' );
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, '2027-05-01' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_STREET, '123 Main St' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_CITY, 'Dallas' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_STATE, 'TX' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_ZIP, '75201' );
		$order->update_meta_data( OrderMeta::KEY_FFL_REV, '1' );
		$order->update_meta_data( OrderMeta::KEY_FFL_STATE, OrderMeta::STATE_FFL );
		$order->update_meta_data( '_order_shipment_type', 'ffl_only' );
		$order->update_meta_data( '_ffl_shipment_items', array( array( 'name' => 'Colt 1911' ) ) );
		$order->update_meta_data(
			ShippingOverride::SNAPSHOT_META,
			array(
				'company'   => '',
				'address_1' => '9 Collector Way',
				'address_2' => 'Unit 3',
				'city'      => 'Austin',
				'state'     => 'TX',
				'postcode'  => '78701',
				'phone'     => '5125550000',
			)
		);
		$GLOBALS['__ffl_test_orders'][ self::ORDER_ID ] = $order;
		return $order;
	}

	/** Same, minus the snapshot: an order created before the snapshot existed. */
	private function legacy_dealer_order(): \WC_Order {
		$order = $this->dealer_order();
		$order->delete_meta_data( ShippingOverride::SNAPSHOT_META );
		return $order;
	}

	private function order_without_ffl(): \WC_Order {
		$order                     = new \WC_Order();
		$order->id                 = self::ORDER_ID;
		$order->shipping_address_1 = '9 Collector Way';
		$order->shipping_city      = 'Austin';
		$order->shipping_state     = 'TX';
		$order->update_meta_data( '_order_shipment_type', 'ffl_only' );
		$GLOBALS['__ffl_test_orders'][ self::ORDER_ID ] = $order;
		return $order;
	}

	private function post( array $extra = array() ): void {
		$_POST = array_merge(
			array(
				'_nonce'   => wp_create_nonce( OrderScreen::ACTION_CHANGE_FFL ),
				'order_id' => (string) self::ORDER_ID,
			),
			$extra
		);
	}

	/** Invoke a handler and capture the terminating JSON response. */
	private function call( string $method ): FflCoreTestJsonResponse {
		try {
			( new OrderScreen() )->{$method}();
		} catch ( FflCoreTestJsonResponse $r ) {
			return $r;
		}
		$this->fail( "{$method}() returned without sending a JSON response" );
	}

	// -------------------------------------------------------------- wiring

	public function test_both_actions_are_registered(): void {
		ffl_test_reset_hooks();
		( new OrderScreen() )->register();

		$this->assertNotNull( ffl_test_hook( 'wp_ajax_' . OrderScreen::ACTION_SET_CR, 'handle_set_cr' ) );
		$this->assertNotNull( ffl_test_hook( 'wp_ajax_' . OrderScreen::ACTION_REMOVE_FFL, 'handle_remove_ffl' ) );
		// The pre-existing action must still be wired.
		$this->assertNotNull( ffl_test_hook( 'wp_ajax_' . OrderScreen::ACTION_CHANGE_FFL, 'handle_change_ffl' ) );
	}

	/**
	 * All three actions share ONE nonce, because the metabox prints exactly one.
	 * If a handler ever verified against its own action name it would reject
	 * every real request from the page.
	 */
	public function test_the_shared_nonce_is_the_change_ffl_action(): void {
		$this->dealer_order();
		$this->post(
			array(
				'license_number' => self::CR_NUMBER,
				'_nonce'         => wp_create_nonce( OrderScreen::ACTION_SET_CR ), // wrong one
			)
		);
		$this->assertSame( 403, $this->call( 'handle_set_cr' )->status );
	}

	// ------------------------------------------------------- authorization

	public function test_add_cr_refuses_a_user_without_the_capability(): void {
		$GLOBALS['__ffl_test_caps'] = array();
		$order                      = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertFalse( $response->success );
		$this->assertSame( 403, $response->status );
		$this->assertSame( 'Forbidden', $response->data['message'] );
		$this->assertSame( self::DEALER_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ), 'nothing may change' );
		$this->assertSame( 0, $order->save_count );
	}

	public function test_remove_refuses_a_user_without_the_capability(): void {
		$GLOBALS['__ffl_test_caps'] = array();
		$order                      = $this->dealer_order();
		$this->post();

		$response = $this->call( 'handle_remove_ffl' );

		$this->assertSame( 403, $response->status );
		$this->assertSame( self::DEALER_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
	}

	/** manage_woocommerce is the second accepted capability, as on Change FFL. */
	public function test_manage_woocommerce_is_also_accepted(): void {
		$GLOBALS['__ffl_test_caps'] = array( 'manage_woocommerce' => true );
		$this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$this->assertTrue( $this->call( 'handle_set_cr' )->success );
	}

	public function test_add_cr_rejects_a_bad_nonce(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER, '_nonce' => 'forged' ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertSame( 403, $response->status );
		$this->assertSame( 'Bad nonce', $response->data['message'] );
		$this->assertSame( self::DEALER_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
	}

	public function test_remove_rejects_a_bad_nonce(): void {
		$this->dealer_order();
		$this->post( array( '_nonce' => 'forged' ) );
		$this->assertSame( 403, $this->call( 'handle_remove_ffl' )->status );
	}

	public function test_a_missing_order_is_a_404(): void {
		$this->post( array( 'license_number' => self::CR_NUMBER, 'order_id' => '999999' ) );
		$this->assertSame( 404, $this->call( 'handle_set_cr' )->status );

		$this->post( array( 'order_id' => '999999' ) );
		$this->assertSame( 404, $this->call( 'handle_remove_ffl' )->status );
	}

	// ------------------------------------------------------- format gate

	public function test_a_dealer_number_is_rejected_with_a_422(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertSame( 422, $response->status );
		$this->assertStringContainsString( 'fourth group must be 03', $response->data['message'] );
		$this->assertSame( self::DEALER_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( '1', $order->get_meta( OrderMeta::KEY_FFL_REV ), 'a rejected edit must not bump' );
		$this->assertSame( 0, $order->save_count );
	}

	public function test_junk_and_empty_numbers_are_rejected(): void {
		foreach ( array( '', 'hello', '1-23-456-03-7C-8901', '123456037C89012' ) as $bad ) {
			$this->dealer_order();
			$this->post( array( 'license_number' => $bad ) );
			$this->assertSame( 422, $this->call( 'handle_set_cr' )->status, "'{$bad}' must be rejected" );
		}
	}

	/** The order screen must NOT consult the dealer backend for a C&R number. */
	public function test_add_cr_never_calls_the_backend(): void {
		$this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );

		$this->assertSame( array(), HttpRecorder::$calls );
	}

	// ----------------------------------------------------------- Add C&R

	public function test_add_cr_replaces_the_dealer_with_the_collector(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertTrue( $response->success );
		$this->assertSame( 'cr', $response->data['state'] );
		$this->assertSame( self::CR_NUMBER, $response->data['license_number'] );
		$this->assertSame( 2, $response->data['rev'] );

		$this->assertSame( self::CR_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
		$this->assertSame( 'yes', $order->get_meta( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( 'cr', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
		$this->assertSame( '2', $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		// Every dealer field must be blanked — a leftover premise would tell the
		// POS to dispose to a dealer this order no longer goes to.
		foreach ( array( OrderMeta::KEY_NAME, OrderMeta::KEY_PHONE, OrderMeta::KEY_EXPIRATION, OrderMeta::KEY_PREMISE_STREET, OrderMeta::KEY_PREMISE_CITY, OrderMeta::KEY_PREMISE_STATE, OrderMeta::KEY_PREMISE_ZIP ) as $key ) {
			$this->assertSame( '', $order->get_meta( $key ), "{$key} must be blanked" );
		}
		$this->assertSame( 1, $order->save_count, 'save() is what fires the order.updated webhook' );
	}

	public function test_add_cr_normalizes_the_submitted_number(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => '  1-23-456-03-7c-89012 ' ) );

		$this->assertTrue( $this->call( 'handle_set_cr' )->success );
		$this->assertSame( self::CR_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
	}

	public function test_add_cr_restores_the_customer_address(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertTrue( $response->data['address_restored'] );
		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
		$this->assertSame( 'Austin', $order->get_shipping_city() );
		$this->assertSame( '', $order->get_shipping_company() );
		$this->assertStringContainsString(
			'Shipping address restored',
			implode( "\n", $order->notes )
		);
	}

	/**
	 * A C&R order says "ships to the collector", but on a legacy order the
	 * address on file is still the DEALER's premise and we have no snapshot to
	 * undo it. Silence here is a mis-ship; the note is the only thing standing
	 * between that and a human.
	 */
	public function test_add_cr_warns_when_it_cannot_restore_a_dealer_address(): void {
		$order = $this->legacy_dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertFalse( $response->data['address_restored'] );
		$this->assertSame( '123 Main St', $order->get_shipping_address_1(), 'we must not guess an address' );
		$this->assertStringContainsString( 'verify it manually', implode( "\n", $order->notes ) );
	}

	/** Adding C&R to an order that never had an FFL has no address to warn about. */
	public function test_add_cr_on_a_bare_order_does_not_warn(): void {
		$order = $this->order_without_ffl();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$this->call( 'handle_set_cr' );

		$this->assertStringNotContainsString( 'verify it manually', implode( "\n", $order->notes ) );
		$this->assertSame( '1', $order->get_meta( OrderMeta::KEY_FFL_REV ) );
	}

	public function test_add_cr_writes_an_audit_note_naming_the_operator(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );

		$notes = implode( "\n", $order->notes );
		$this->assertStringContainsString( 'lisa', $notes );
		$this->assertStringContainsString( self::CR_NUMBER, $notes );
	}

	/**
	 * Idempotency is not cosmetic: every revision bump makes the POS treat the
	 * order as authoritatively changed and WIPE the staff's C&R verification
	 * (name, premise, expiry), forcing the dispose dialog to be re-done. A double
	 * click must not cost that.
	 */
	public function test_re_submitting_the_same_cr_number_changes_nothing(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );

		$rev_after_first   = $order->get_meta( OrderMeta::KEY_FFL_REV );
		$notes_after_first = count( $order->notes );
		$saves_after_first = $order->save_count;

		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$response = $this->call( 'handle_set_cr' );

		$this->assertTrue( $response->success );
		$this->assertFalse( $response->data['changed'] );
		$this->assertSame( $rev_after_first, $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		$this->assertCount( $notes_after_first, $order->notes );
		$this->assertSame( $saves_after_first, $order->save_count );
	}

	/** A DIFFERENT C&R number is a real change and must bump. */
	public function test_switching_to_another_cr_number_does_bump(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );

		$this->post( array( 'license_number' => self::CR_NUMBER_2 ) );
		$response = $this->call( 'handle_set_cr' );

		$this->assertTrue( $response->data['changed'] );
		$this->assertSame( 3, $response->data['rev'] );
		$this->assertSame( self::CR_NUMBER_2, $order->get_meta( OrderMeta::KEY_LICENSE ) );
	}

	// --------------------------------------------------------- Remove FFL

	public function test_remove_deletes_every_ffl_key(): void {
		$order = $this->dealer_order();
		$this->post();

		$response = $this->call( 'handle_remove_ffl' );

		$this->assertTrue( $response->success );
		$this->assertTrue( $response->data['removed'] );
		$this->assertSame( 'none', $response->data['state'] );
		$this->assertSame( 2, $response->data['rev'] );

		foreach ( OrderMeta::ffl_meta_keys() as $key ) {
			$this->assertFalse( $order->meta_exists( $key ), "{$key} must be deleted" );
		}
		$this->assertSame( 'none', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
		$this->assertSame( '2', $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		$this->assertSame( 1, $order->save_count );
	}

	/** Cart composition is a fact about what was bought — removal must not touch it. */
	public function test_remove_keeps_the_cart_composition_meta(): void {
		$order = $this->dealer_order();
		$this->post();
		$this->call( 'handle_remove_ffl' );

		$this->assertSame( 'ffl_only', $order->get_meta( '_order_shipment_type' ) );
		$this->assertSame( array( array( 'name' => 'Colt 1911' ) ), $order->get_meta( '_ffl_shipment_items' ) );
	}

	public function test_remove_restores_the_customer_address(): void {
		$order = $this->dealer_order();
		$this->post();

		$response = $this->call( 'handle_remove_ffl' );

		$this->assertTrue( $response->data['address_restored'] );
		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
		$this->assertSame( '78701', $order->get_shipping_postcode() );
		$this->assertStringContainsString( 'Shipping address restored', implode( "\n", $order->notes ) );
	}

	public function test_remove_on_a_legacy_order_warns_instead_of_guessing(): void {
		$order = $this->legacy_dealer_order();
		$this->post();

		$response = $this->call( 'handle_remove_ffl' );

		$this->assertFalse( $response->data['address_restored'] );
		$this->assertSame( '123 Main St', $order->get_shipping_address_1() );
		$this->assertStringContainsString( 'verify it manually', implode( "\n", $order->notes ) );
	}

	public function test_remove_writes_an_audit_note_with_the_previous_ffl(): void {
		$order = $this->dealer_order();
		$this->post();
		$this->call( 'handle_remove_ffl' );

		$notes = implode( "\n", $order->notes );
		$this->assertStringContainsString( 'lisa', $notes );
		$this->assertStringContainsString( self::DEALER_NUMBER, $notes );
		$this->assertStringContainsString( 'ACME GUNS LLC', $notes );
	}

	public function test_removing_a_cr_transfer_names_it_as_such(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );
		$notes_before = count( $order->notes );

		$this->post();
		$this->call( 'handle_remove_ffl' );

		$new_notes = implode( "\n", array_slice( $order->notes, $notes_before ) );
		$this->assertStringContainsString( 'C&R', $new_notes );
		$this->assertStringContainsString( self::CR_NUMBER, $new_notes );
		// Nothing was overridden for a C&R order, so no manual-verify scare.
		$this->assertStringNotContainsString( 'verify it manually', $new_notes );
	}

	/** Second click on an order that already has no FFL: report, do nothing. */
	public function test_removing_twice_is_a_no_op(): void {
		$order = $this->dealer_order();
		$this->post();
		$this->call( 'handle_remove_ffl' );

		$rev   = $order->get_meta( OrderMeta::KEY_FFL_REV );
		$notes = count( $order->notes );
		$saves = $order->save_count;

		$this->post();
		$response = $this->call( 'handle_remove_ffl' );

		$this->assertTrue( $response->success );
		$this->assertFalse( $response->data['removed'] );
		$this->assertSame( $rev, $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		$this->assertCount( $notes, $order->notes );
		$this->assertSame( $saves, $order->save_count );
	}

	// ------------------------------------------- Change FFL (back to a dealer)

	// ------------------------------------------- restricted-states warnings
	//
	// r1 [major]: this branch had no coverage at all, because every order double
	// here was item-less and check_order() over an empty list can only ever
	// return PASS. It is the ONLY restriction signal staff get when converting an
	// order to C&R by hand, and it lives inside an AJAX handler — an exception
	// here is a 500 on a button click.

	/**
	 * An order whose single firearm line is restricted in California.
	 *
	 * The snapshot's state has to agree with the ship-to state: Add C&R restores
	 * the customer's address BEFORE re-checking restrictions, so the check runs
	 * against the restored state. A fixture whose snapshot said TX while the
	 * order said CA tested nothing — which is exactly how this branch went
	 * uncovered in the first place.
	 */
	private function ca_restricted_order( string $ship_state ): \WC_Order {
		$order                 = $this->dealer_order();
		$order->shipping_state = $ship_state;
		$snapshot              = $order->get_meta( ShippingOverride::SNAPSHOT_META );
		$snapshot['state']     = $ship_state;
		$order->update_meta_data( ShippingOverride::SNAPSHOT_META, $snapshot );
		$order->items          = array(
			new \WC_Order_Item_Product(
				new FflCoreCrFakeProduct(
					array(
						\FflCore\ProductMeta::KEY_FIREARM   => 'yes',
						\FflCore\RestrictedStates::META_KEY => 'CA',
					)
				),
				'Colt 1911',
				1,
				899.00
			),
		);
		return $order;
	}

	public function test_add_cr_warns_when_the_collector_is_in_a_restricted_state(): void {
		$order = $this->ca_restricted_order( 'CA' );
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertTrue( $response->success, 'the warning must NOT block the correction' );
		$this->assertNotEmpty( $response->data['warnings'] );
		$this->assertStringContainsString( 'Colt 1911', implode( ' ', $response->data['warnings'] ) );
		// Also written down, so the finding outlives the browser tab it appeared in.
		$this->assertStringContainsString(
			$response->data['warnings'][0],
			implode( "\n", $order->notes )
		);
		// The edit still went through — warning, not veto.
		$this->assertSame( self::CR_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
	}

	public function test_add_cr_stays_quiet_for_an_out_of_state_collector(): void {
		$order = $this->ca_restricted_order( 'TX' );
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertSame( array(), $response->data['warnings'] );
		$this->assertStringNotContainsString( 'cannot be shipped', implode( "\n", $order->notes ) );
	}

	/** A real order with real line items must not blow up inside the handler. */
	public function test_add_cr_survives_an_order_with_real_line_items(): void {
		$order = $this->ca_restricted_order( 'TX' );
		$order->items[] = new \WC_Order_Item_Product(
			new FflCoreCrFakeProduct( array(), 9, 'Holster' ),
			'Holster',
			1,
			39.00
		);
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$this->assertTrue( $this->call( 'handle_set_cr' )->success );
	}

	// --------------------------------------------------- the site kill switch
	//
	// r1 + lead ruling (a): the switch is defined as a server-side kill switch,
	// and a kill switch with a bypass is not a kill switch. Add C&R is gated;
	// Change FFL and Remove FFL deliberately are NOT — they are the correction
	// channel for orders that already exist.

	public function test_add_cr_is_refused_while_the_lane_is_switched_off(): void {
		unset( $GLOBALS['__ffl_test_options'][ OrderMeta::OPTION_CR_ENABLED ] );
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );

		$response = $this->call( 'handle_set_cr' );

		$this->assertFalse( $response->success );
		$this->assertSame( 409, $response->status );
		$this->assertSame( self::DEALER_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( '1', $order->get_meta( OrderMeta::KEY_FFL_REV ), 'a refused edit must not bump' );
		$this->assertSame( 0, $order->save_count );
	}

	public function test_remove_still_works_while_the_lane_is_switched_off(): void {
		unset( $GLOBALS['__ffl_test_options'][ OrderMeta::OPTION_CR_ENABLED ] );
		$order = $this->dealer_order();
		$this->post();

		$this->assertTrue( $this->call( 'handle_remove_ffl' )->success );
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_LICENSE ) );
	}

	/** Existing C&R orders must stay fixable after the lane is switched off. */
	public function test_change_ffl_still_works_while_the_lane_is_switched_off(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );

		unset( $GLOBALS['__ffl_test_options'][ OrderMeta::OPTION_CR_ENABLED ] );
		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );

		$this->assertTrue( $this->call( 'handle_change_ffl' )->success );
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
	}

	private function stub_dealer( string $license ): void {
		HttpRecorder::stub(
			self::API_BASE . '/v1/ffl/' . rawurlencode( $license ),
			200,
			(string) wp_json_encode(
				array(
					'license_number' => $license,
					'license_name'   => 'ACME GUNS LLC',
					'premise_street' => '123 Main St',
					'premise_city'   => 'Dallas',
					'premise_state'  => 'TX',
					'premise_zip'    => '75201',
					'voice_phone'    => '5125551234',
				)
			)
		);
	}

	// ----------------------------------------------------------- rendered UI

	private function render( \WC_Order $order ): string {
		ob_start();
		( new OrderScreen() )->render( $order );
		return (string) ob_get_clean();
	}

	public function test_the_add_cr_button_is_offered_while_the_lane_is_on(): void {
		$html = $this->render( $this->dealer_order() );
		$this->assertStringContainsString( 'ffl-core-cr-btn', $html );
		$this->assertStringContainsString( 'ffl-core-cr-form', $html );
	}

	public function test_the_add_cr_button_disappears_while_the_lane_is_off(): void {
		unset( $GLOBALS['__ffl_test_options'][ OrderMeta::OPTION_CR_ENABLED ] );
		$html = $this->render( $this->dealer_order() );

		$this->assertStringNotContainsString( 'ffl-core-cr-btn', $html );
		$this->assertStringNotContainsString( 'ffl-core-cr-form', $html );
		// The correction channel stays available.
		$this->assertStringContainsString( 'ffl-core-change-btn', $html );
		$this->assertStringContainsString( 'ffl-core-remove-btn', $html );
	}

	public function test_the_no_ffl_screen_also_hides_the_cr_button_when_off(): void {
		unset( $GLOBALS['__ffl_test_options'][ OrderMeta::OPTION_CR_ENABLED ] );
		$html = $this->render( $this->order_without_ffl() );

		$this->assertStringNotContainsString( 'ffl-core-cr-btn', $html );
		$this->assertStringContainsString( 'ffl-core-change-btn', $html );
	}

	/**
	 * r1 [minor]: a C&R order was still captioned "Ships to FFL dealer:" and
	 * "Signed FFL Copy" while the card three inches above said it ships to the
	 * collector. Staff read both.
	 */
	public function test_the_shipment_and_document_captions_follow_the_lane(): void {
		$this->assertSame( 'Ships to FFL dealer:', OrderScreen::breakdown_ffl_heading( false ) );
		$this->assertSame( 'Ships to the collector (Type 03):', OrderScreen::breakdown_ffl_heading( true ) );
		$this->assertSame( 'Signed copy on file', OrderScreen::ffl_copy_label( false, 'on_file' ) );
		$this->assertSame( 'No signed copy', OrderScreen::ffl_copy_label( false, 'missing' ) );
		$this->assertSame( 'License copy on file', OrderScreen::ffl_copy_label( true, 'on_file' ) );
		$this->assertSame( 'No license copy', OrderScreen::ffl_copy_label( true, 'missing' ) );
		$this->assertSame( 'License attached at checkout', OrderScreen::ffl_copy_label( true, 'checkout' ) );
	}

	/** The shipment breakdown, which carries the lane caption, only renders for a mixed order. */
	private static function make_mixed( $order ): void {
		$order->update_meta_data( '_order_shipment_type', 'mixed' );
		$order->update_meta_data( '_regular_shipment_items', array( array( 'name' => 'Sling' ) ) );
	}

	public function test_a_single_lane_order_has_no_shipment_breakdown(): void {
		$this->assertStringNotContainsString( 'ffl-panel__split', $this->render( $this->dealer_order() ) );
	}

	public function test_a_cr_order_renders_the_cr_captions(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );
		self::make_mixed( $order );

		$html = $this->render( $order );

		$this->assertStringContainsString( 'Ships to the collector (Type 03):', $html );
		$this->assertStringContainsString( 'No license copy', $html );
		$this->assertStringNotContainsString( 'Ships to FFL dealer:', $html );
		$this->assertStringNotContainsString( 'No signed copy', $html );
		$this->assertStringNotContainsString( 'Signed copy on file', $html );
	}

	public function test_a_dealer_order_keeps_the_dealer_captions(): void {
		$order = $this->dealer_order();
		self::make_mixed( $order );
		$html = $this->render( $order );
		$this->assertStringContainsString( 'Ships to FFL dealer:', $html );
		$this->assertStringContainsString( 'No signed copy', $html );
		$this->assertStringNotContainsString( 'No license copy', $html );
	}

	// ------------------------------------- "is this address the customer's?"
	//
	// r1 [minor] ×2, same root cause: whether the address on an order is the
	// CUSTOMER's was only inferrable from the snapshot, which restore_customer_address()
	// consumes. So a restored order looked identical to a legacy one.

	/**
	 * C&R → Change FFL. Add C&R restored the customer's address and consumed the
	 * snapshot; the dealer override that follows must take a FRESH one, or the
	 * customer's address becomes unrecoverable from here on.
	 */
	public function test_change_ffl_after_add_cr_captures_a_fresh_snapshot(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );
		$this->assertFalse( $order->meta_exists( ShippingOverride::SNAPSHOT_META ), 'consumed by the restore' );
		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );

		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$snapshot = $order->get_meta( ShippingOverride::SNAPSHOT_META );
		$this->assertIsArray( $snapshot, 'the customer address must be recoverable again' );
		$this->assertSame( '9 Collector Way', $snapshot['address_1'] );

		// And it round-trips: Remove now restores rather than shrugging.
		$this->post();
		$this->assertTrue( $this->call( 'handle_remove_ffl' )->data['address_restored'] );
		$this->assertSame( '9 Collector Way', $order->get_shipping_address_1() );
	}

	/**
	 * The trap r1 flagged: on a legacy order Add C&R CANNOT restore (no
	 * snapshot), so the address on file is still the dealer's even though
	 * `is_cr` is now yes. A later Change FFL must still decline to capture —
	 * capturing here would file a dealer address as "the customer's".
	 */
	public function test_change_ffl_after_a_failed_restore_still_declines_to_capture(): void {
		$order = $this->legacy_dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->assertFalse( $this->call( 'handle_set_cr' )->data['address_restored'] );

		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$this->assertFalse(
			$order->meta_exists( ShippingOverride::SNAPSHOT_META ),
			'the address on file is the previous dealer premise — it must not be filed as the customer\'s'
		);
	}

	/**
	 * A mixed cart (firearm + accessory) in the default ffl_only mode is never
	 * address-overridden, so the address has been the customer's all along.
	 * Removing the FFL used to shout "verify it manually" anyway — a false alarm
	 * that dilutes the note for the cases where it is real.
	 */
	public function test_removing_from_a_never_overridden_order_does_not_cry_wolf(): void {
		$order = $this->dealer_order();
		$order->delete_meta_data( ShippingOverride::SNAPSHOT_META ); // never overridden
		$order->shipping_address_1 = '9 Collector Way';             // still the customer's
		$order->shipping_city      = 'Austin';
		ShippingOverride::mark_customer_address( $order );

		$this->post();
		$response = $this->call( 'handle_remove_ffl' );

		$this->assertFalse( $response->data['address_restored'] );
		$this->assertStringNotContainsString( 'verify it manually', implode( "\n", $order->notes ) );
	}

	/** A genuinely unknown address still warns — the fail-safe must survive. */
	public function test_a_legacy_order_still_warns(): void {
		$order = $this->legacy_dealer_order();
		$this->post();
		$this->call( 'handle_remove_ffl' );

		$this->assertStringContainsString( 'verify it manually', implode( "\n", $order->notes ) );
	}

	// --------------------------------------------------- BUG-1 (QA, major)
	//
	// A C&R order placed at checkout, then switched to a dealer from the order
	// screen, silently lost the customer's address: the old predicate asked "is
	// there no licence yet?" and a C&R order HAS one, so it never snapshotted.
	// The order ended up carrying a dealer's address with no FFL attached —
	// precisely the state ShippingOverride's own docblock exists to prevent.
	//
	// QA could not make it deterministic and (correctly) refused to close it:
	// their orders 664/665 behaved because by then the fixed build was in the
	// copy, while 659–663 had been created under the old one. The acceptance
	// criteria could not catch it either — B4b asserts "no snapshot → verify
	// manually", which this bug satisfies. The order should never have reached
	// "no snapshot" at all, so the assertion below is on the snapshot's
	// CONTENTS, not on a boolean.

	/** A C&R order exactly as checkout builds one — no Add C&R involved. */
	private function checkout_cr_order(): \WC_Order {
		$order                     = new \WC_Order();
		$order->id                 = self::ORDER_ID;
		$order->shipping_address_1 = '100 Test Range Rd';
		$order->shipping_address_2 = 'Apt 7';
		$order->shipping_city      = 'Austin';
		$order->shipping_state     = 'TX';
		$order->shipping_postcode  = '78701';
		$order->items              = array(
			new \WC_Order_Item_Product(
				new FflCoreCrFakeProduct( array( \FflCore\ProductMeta::KEY_FIREARM => 'yes' ) ),
				'Colt AR15A4',
				1,
				899.00
			),
		);
		$request = new \WP_REST_Request(
			array(
				'extensions' => array(
					'ffl-core' => array(
						'ffl' => array( 'is_cr' => true, 'license_number' => self::CR_NUMBER ),
					),
				),
			)
		);
		( new \FflCore\OrderMeta() )->save_from_store_api( $order, $request );
		$GLOBALS['__ffl_test_orders'][ self::ORDER_ID ] = $order;
		return $order;
	}

	public function test_a_checkout_cr_order_keeps_its_address_through_change_ffl(): void {
		$order = $this->checkout_cr_order();
		$this->assertSame( 'cr', $order->get_meta( OrderMeta::KEY_FFL_STATE ), 'precondition' );

		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		// The assertion QA asked for: the snapshot must EXIST and must hold the
		// customer's address. "restore returned true" would have passed on a
		// broken build, because there was simply nothing to restore.
		$snapshot = $order->get_meta( ShippingOverride::SNAPSHOT_META );
		$this->assertIsArray( $snapshot, 'the customer address must be captured before the dealer overwrites it' );
		$this->assertSame( '100 Test Range Rd', $snapshot['address_1'] );
		$this->assertSame( 'Apt 7', $snapshot['address_2'] );
		$this->assertSame( 'Austin', $snapshot['city'] );
		$this->assertSame( '78701', $snapshot['postcode'] );

		// And the address really was redirected, so the snapshot is load-bearing.
		$this->assertSame( '123 Main St', $order->get_shipping_address_1() );
	}

	/** The round trip: Remove must put the customer's own address back. */
	public function test_a_checkout_cr_order_survives_change_then_remove(): void {
		$order = $this->checkout_cr_order();
		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$this->post();
		$response = $this->call( 'handle_remove_ffl' );

		$this->assertTrue( $response->data['address_restored'] );
		$this->assertSame( '100 Test Range Rd', $order->get_shipping_address_1() );
		$this->assertSame( 'Apt 7', $order->get_shipping_address_2() );
		$this->assertSame( '78701', $order->get_shipping_postcode() );
		// The order must NOT end up with a dealer address and no FFL.
		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_LICENSE ) );
		$this->assertStringNotContainsString( 'verify it manually', implode( "\n", $order->notes ) );
	}

	/**
	 * The marker is written once at order creation and nothing may quietly drop
	 * it — QA's leading hypothesis was that it failed to persist. It does
	 * persist; what they saw was orders created before the fix existed. Pinned
	 * so a future edit cannot make that hypothesis true after the fact.
	 */
	public function test_the_marker_survives_the_whole_action_sequence(): void {
		$order = $this->checkout_cr_order();
		$this->assertTrue( ShippingOverride::shipping_is_customer_address( $order ) );

		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );
		$this->assertFalse(
			ShippingOverride::shipping_is_customer_address( $order ),
			'the address is a dealer premise now'
		);

		$this->post();
		$this->call( 'handle_remove_ffl' );
		$this->assertTrue(
			ShippingOverride::shipping_is_customer_address( $order ),
			'restored, so it is the customer address again'
		);
	}

	/**
	 * Orders that predate the marker cannot be reasoned about — their address
	 * may already be some previous dealer's premise, and nothing on the order
	 * distinguishes that from the customer's. We still refuse to guess, but
	 * refusing SILENTLY is how the address disappears without anyone noticing
	 * until Remove, by which point it is gone. Say so while it still exists.
	 */
	public function test_change_ffl_on_a_legacy_order_says_it_could_not_preserve_the_address(): void {
		$order = $this->legacy_dealer_order();
		$order->delete_meta_data( ShippingOverride::CUSTOMER_ADDRESS_META );

		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$this->assertFalse( $order->meta_exists( ShippingOverride::SNAPSHOT_META ) );
		$this->assertStringContainsString(
			'Shipping address before this change',
			implode( "\n", $order->notes )
		);
	}

	/**
	 * The cell r2 found uncovered, and the one where it matters most: a legacy
	 * order with NO FFL at all. Nothing has ever overwritten its address, so
	 * what is about to be destroyed is definitely the customer's — and we still
	 * (correctly) refuse to snapshot it, because "no licence now" does not prove
	 * "never had one": an FFL removed from a legacy order leaves the dealer's
	 * premise behind with no licence attached.
	 *
	 * Refusing is the right call. Losing the address silently is not. The note
	 * is the only place it survives, so assert the ADDRESS is in it — asserting
	 * that some note exists would pass on the wording this replaces.
	 */
	public function test_change_ffl_on_a_legacy_order_with_no_ffl_records_the_address(): void {
		$order                     = new \WC_Order();
		$order->id                 = self::ORDER_ID;
		$order->shipping_address_1 = '100 Test Range Rd';
		$order->shipping_address_2 = 'Apt 7';
		$order->shipping_city      = 'Austin';
		$order->shipping_state     = 'TX';
		$order->shipping_postcode  = '78701';
		$order->shipping_phone     = '5125550000';
		$order->update_meta_data( '_order_shipment_type', 'ffl_only' );
		// No marker, no snapshot, no licence — an order placed before any of this.
		$GLOBALS['__ffl_test_orders'][ self::ORDER_ID ] = $order;

		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$this->assertFalse( $order->meta_exists( ShippingOverride::SNAPSHOT_META ), 'still refuses to guess' );
		$this->assertSame( '123 Main St', $order->get_shipping_address_1(), 'and the address really is gone' );

		$note = implode( "\n", $order->notes );
		foreach ( array( '100 Test Range Rd', 'Apt 7', 'Austin', 'TX', '78701' ) as $fragment ) {
			$this->assertStringContainsString( $fragment, $note, "the note must carry '{$fragment}'" );
		}
	}

	/**
	 * The note states what was on the order; it must not characterise it. Saying
	 * "the customer's address" here would assert exactly the thing we just
	 * declined to determine — and a later reader would take it as established.
	 */
	public function test_the_legacy_note_makes_no_claim_about_whose_address_it_was(): void {
		$order = $this->legacy_dealer_order();
		$order->delete_meta_data( ShippingOverride::CUSTOMER_ADDRESS_META );

		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$note = implode( "\n", $order->notes );
		foreach ( array( "customer's original", 'customer\'s own', 'belongs to' ) as $claim ) {
			$this->assertStringNotContainsString( $claim, $note, "must not assert ownership: '{$claim}'" );
		}
		// And it must not send anyone somewhere the data is not.
		$this->assertStringNotContainsString( 'order history', $note );
	}

	/** An order we DO understand must not get that scary note. */
	public function test_change_ffl_on_a_known_order_stays_quiet(): void {
		$order = $this->checkout_cr_order();
		$this->stub_dealer( self::DEALER_NUMBER );
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$this->assertStringNotContainsString( 'could not be recorded', implode( "\n", $order->notes ) );
	}

	// ------------------------------------------------------ BUG-4 (QA, minor)

	/** The other two actions name the operator; this one said "admin". */
	public function test_change_ffl_names_the_operator_like_the_other_actions(): void {
		$order = $this->dealer_order();
		$this->stub_dealer( self::DEALER_NUMBER_2 );
		$this->post( array( 'license_number' => self::DEALER_NUMBER_2 ) );
		$this->call( 'handle_change_ffl' );

		$notes = implode( "\n", $order->notes );
		$this->assertStringContainsString( 'lisa', $notes );
		$this->assertStringNotContainsString( 'by admin', $notes );
	}

	/**
	 * Switching a C&R order back to a real dealer has to clear the C&R marker
	 * AND bump — otherwise the POS keeps `is_cr_transfer` set and would try to
	 * book a Type 03 contact for a number that is not one.
	 */
	public function test_change_ffl_clears_the_cr_marker_and_bumps(): void {
		$order = $this->dealer_order();
		$this->post( array( 'license_number' => self::CR_NUMBER ) );
		$this->call( 'handle_set_cr' );
		$this->assertSame( 'yes', $order->get_meta( OrderMeta::KEY_IS_CR ) );

		HttpRecorder::stub(
			self::API_BASE . '/v1/ffl/' . rawurlencode( self::DEALER_NUMBER ),
			200,
			(string) wp_json_encode(
				array(
					'license_number' => self::DEALER_NUMBER,
					'license_name'   => 'ACME GUNS LLC',
					'premise_street' => '123 Main St',
					'premise_city'   => 'Dallas',
					'premise_state'  => 'TX',
					'premise_zip'    => '75201',
					'voice_phone'    => '5125551234',
				)
			)
		);
		$this->post( array( 'license_number' => self::DEALER_NUMBER ) );
		$this->call( 'handle_change_ffl' );

		$this->assertFalse( $order->meta_exists( OrderMeta::KEY_IS_CR ) );
		$this->assertSame( 'ffl', $order->get_meta( OrderMeta::KEY_FFL_STATE ) );
		$this->assertSame( '3', $order->get_meta( OrderMeta::KEY_FFL_REV ) );
		$this->assertSame( self::DEALER_NUMBER, $order->get_meta( OrderMeta::KEY_LICENSE ) );
	}
}
