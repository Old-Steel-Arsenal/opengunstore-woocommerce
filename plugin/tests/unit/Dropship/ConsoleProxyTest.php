<?php
/**
 * Dropship console — server-side proxy.
 *
 * The browser never talks to the POS. Metabox JS → this proxy (capability +
 * nonce) → POS with a scoped Frappe key that exists only server-side. These are
 * the decisions that make that boundary hold.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-data.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-proxy.php';

use FflCore\Dropship\ConsoleProxy;

final class ConsoleProxyTest extends TestCase {

	// ------------------------------------------------------------ authorize

	public function test_a_capable_user_with_a_valid_nonce_is_allowed(): void {
		$this->assertNull( ConsoleProxy::authorize( true, true ) );
	}

	public function test_a_user_without_the_capability_is_refused(): void {
		$denial = ConsoleProxy::authorize( false, true );
		$this->assertIsArray( $denial );
		$this->assertSame( 403, $denial['status'] );
	}

	public function test_a_bad_nonce_is_refused(): void {
		$denial = ConsoleProxy::authorize( true, false );
		$this->assertIsArray( $denial );
		$this->assertSame( 403, $denial['status'] );
	}

	/**
	 * Capability is checked even when the nonce is bad, and vice versa — a
	 * refusal must never depend on evaluation order.
	 */
	public function test_failing_both_checks_is_still_a_single_refusal(): void {
		$denial = ConsoleProxy::authorize( false, false );
		$this->assertIsArray( $denial );
		$this->assertSame( 403, $denial['status'] );
	}

	public function test_a_refusal_does_not_leak_why(): void {
		// Distinguishing "wrong capability" from "stale nonce" tells an attacker
		// which half to work on; staff see the same sentence either way.
		$this->assertSame(
			ConsoleProxy::authorize( false, true )['message'],
			ConsoleProxy::authorize( true, false )['message']
		);
	}

	// ------------------------------------------------------- action allowlist

	/** @dataProvider allowed_actions */
	public function test_console_actions_map_to_a_pos_method( string $action, string $method ): void {
		$this->assertSame( $method, ConsoleProxy::pos_method( $action ) );
	}

	/** @return array<string,array{0:string,1:string}> */
	public static function allowed_actions(): array {
		return array(
			'options'    => array( 'options', 'osa_dropship.options.fulfillment_options_for_order' ),
			// §30 frozen contract: the web create, source-linked + selection-based.
			'create'     => array( 'create', 'osa_dropship.console.create_web_orders' ),
			'confirm'    => array( 'confirm', 'ffl_integrations.distributor.api.confirm_order' ),
			'cancel'     => array( 'cancel', 'ffl_integrations.distributor.api.cancel_order' ),
			'update_ffl' => array( 'update_ffl', 'ffl_integrations.distributor.router.update_order_ffl' ),
			// §12.2: the live re-confirm behind the stale-feed path.
			'check'      => array( 'check', 'ffl_integrations.distributor.api.check_availability' ),
		);
	}

	/**
	 * The proxy holds a key that can reach the POS. If it forwarded whatever
	 * method name the browser asked for, that key would be a general-purpose
	 * remote-call credential exposed behind a wp-admin nonce.
	 *
	 * @dataProvider forbidden_actions
	 */
	public function test_anything_outside_the_console_surface_is_refused( string $action ): void {
		$this->assertNull( ConsoleProxy::pos_method( $action ) );
	}

	/** @return array<string,array{0:string}> */
	public static function forbidden_actions(): array {
		return array(
			'place directly'   => array( 'place_order' ),
			'settings'         => array( 'update_settings' ),
			'arbitrary method' => array( 'ffl_integrations.distributor.api.place_order' ),
			'frappe internals' => array( 'frappe.client.delete' ),
			'empty'            => array( '' ),
			'near miss'        => array( 'options ' ),
		);
	}

	// ------------------------------------------------------ per-verb arg shape

	/**
	 * The args each verb sends the POS. These are the assertions that would have
	 * caught the two wiring bugs review found — create sending the wrong shape,
	 * and `check` sending `{woo_online_order, selections}` when
	 * check_availability wants `lines`. A pure builder makes them testable.
	 */
	public function test_options_sends_only_the_order(): void {
		$this->assertSame(
			array( 'woo_online_order' => 'WOO-1' ),
			ConsoleProxy::build_args( 'options', 'WOO-1', array() )
		);
	}

	public function test_create_sends_order_plus_line_scoped_selections(): void {
		$args = ConsoleProxy::build_args( 'create', 'WOO-1', array(
			'selections' => array( array( 'woo_line_id' => '11', 'distributor' => 'RSR', 'sku' => 'X', 'qty' => 2 ) ),
		) );
		$this->assertSame( 'WOO-1', $args['woo_online_order'] );
		// §30: woo_line_id + distributor + qty. No lane, no sku.
		$this->assertSame( array( array( 'woo_line_id' => '11', 'distributor' => 'RSR', 'qty' => 2 ) ), $args['selections'] );
		$this->assertArrayNotHasKey( 'lane', $args );
	}

	/**
	 * The M-1 fix: `check` calls check_availability(lines, distributor), so it
	 * sends `lines=[{sku, qty}]` — the sku the create path drops is REQUIRED
	 * here — not the order/selection shape.
	 */
	public function test_check_sends_lines_with_sku_not_the_order(): void {
		$args = ConsoleProxy::build_args( 'check', 'WOO-1', array(
			'selections' => array( array( 'woo_line_id' => '11', 'distributor' => 'RSR', 'sku' => 'DEV-ACC-1', 'qty' => 2 ) ),
		) );
		$this->assertArrayHasKey( 'lines', $args );
		$this->assertSame( array( array( 'sku' => 'DEV-ACC-1', 'qty' => 2 ) ), $args['lines'] );
		$this->assertArrayNotHasKey( 'woo_online_order', $args, 'check_availability takes lines, not an order' );
		$this->assertArrayNotHasKey( 'selections', $args );
	}

	public function test_check_carries_a_single_distributor_when_unambiguous(): void {
		$args = ConsoleProxy::build_args( 'check', 'WOO-1', array(
			'selections' => array(
				array( 'sku' => 'A', 'qty' => 1, 'distributor' => 'RSR' ),
				array( 'sku' => 'B', 'qty' => 1, 'distributor' => 'RSR' ),
			),
		) );
		$this->assertSame( 'RSR', $args['distributor'] );
	}

	// The keys are the POS kwarg names — confirm_order(do_name),
	// cancel_order(do_name, ...), update_order_ffl(do_name, ffl_license). A
	// wrong key is a TypeError on the POS ("missing 1 required positional
	// argument"), which is how WOO-15353 (2026-10-10) found the old ones.
	public function test_confirm_and_cancel_send_just_the_do_name(): void {
		$this->assertSame(
			array( 'do_name' => 'DO-1' ),
			ConsoleProxy::build_args( 'confirm', 'WOO-1', array( 'distributor_order' => 'DO-1', 'ffl_license' => 'x' ) )
		);
		$this->assertSame(
			array( 'do_name' => 'DO-1' ),
			ConsoleProxy::build_args( 'cancel', 'WOO-1', array( 'distributor_order' => 'DO-1', 'confirmed' => true ) )
		);
	}

	public function test_update_ffl_sends_the_server_side_ffl_never_the_browsers(): void {
		$this->assertSame(
			array( 'do_name' => 'DO-1', 'ffl_license' => '1-57-000-00-0A-00001' ),
			ConsoleProxy::build_args( 'update_ffl', 'WOO-1',
				array( 'distributor_order' => 'DO-1', 'ffl_license' => '9-99-999-99-9Z-99999' ), '1-57-000-00-0A-00001' )
		);
		$this->assertSame( '', ConsoleProxy::build_args( 'update_ffl', 'WOO-1',
			array( 'distributor_order' => 'DO-1', 'ffl_license' => '9-99-999-99-9Z-99999' ) )['ffl_license'] );
	}

	// -------------------------------------------------- order_refusal / do_refusal

	private const FFL   = '1-57-000-01-0A-00001';
	private const OTHER = '1-57-000-01-0A-00002';

	private static function pos_order( string $status, string $ffl = '' ): array {
		return array( 'distributor_orders' => array(
			array( 'name' => 'DO-1', 'status' => $status, 'transfer_ffl_license' => $ffl ),
		) );
	}

	public function test_only_a_paid_unrefunded_order_sends_more_but_any_order_may_cancel(): void {
		$this->assertNull( ConsoleProxy::order_refusal( 'confirm', true, false, '' ) );
		$this->assertNotNull( ConsoleProxy::order_refusal( 'confirm', false, false, '' ) );   // on-hold / pending / refunded / trash
		$this->assertNotNull( ConsoleProxy::order_refusal( 'confirm', true, true, '' ) );     // partial refund
		$this->assertNotNull( ConsoleProxy::order_refusal( 'update_ffl', false, false, self::FFL ) );
		$this->assertNull( ConsoleProxy::order_refusal( 'cancel', false, true, '' ) );
	}

	public function test_update_ffl_without_an_ffl_on_the_order_is_refused(): void {
		$this->assertNotNull( ConsoleProxy::order_refusal( 'update_ffl', true, false, '' ) );
		$this->assertNull( ConsoleProxy::order_refusal( 'update_ffl', true, false, self::FFL ) );
	}

	public function test_a_do_still_offering_the_action_may_proceed(): void {
		$this->assertNull( ConsoleProxy::do_refusal( 'confirm', 'DO-1', self::pos_order( 'Draft' ), '' ) );
		$this->assertNull( ConsoleProxy::do_refusal( 'confirm', 'DO-1', self::pos_order( 'Draft', self::FFL ), strtolower( self::FFL ) ) );
		$this->assertNull( ConsoleProxy::do_refusal( 'cancel', 'DO-1', self::pos_order( 'Queued' ), '' ) );
		$this->assertNull( ConsoleProxy::do_refusal( 'update_ffl', 'DO-1', self::pos_order( 'Hold', self::OTHER ), self::FFL ) );
	}

	public function test_a_do_from_another_order_is_refused(): void {
		$this->assertNotNull( ConsoleProxy::do_refusal( 'confirm', 'DO-9', self::pos_order( 'Draft' ), '' ) );
		$this->assertNotNull( ConsoleProxy::do_refusal( 'confirm', '', self::pos_order( 'Draft' ), '' ) );
		$this->assertNotNull( ConsoleProxy::do_refusal( 'confirm', 'DO-1', array(), '' ) );
	}

	public function test_an_action_the_do_no_longer_offers_is_refused(): void {
		$this->assertStringContainsString( 'Placed', (string) ConsoleProxy::do_refusal( 'cancel', 'DO-1', self::pos_order( 'Placed' ), '' ) );
		$this->assertNotNull( ConsoleProxy::do_refusal( 'confirm', 'DO-1', self::pos_order( 'Queued' ), '' ) );
		$this->assertNotNull( ConsoleProxy::do_refusal( 'update_ffl', 'DO-1', self::pos_order( 'Hold' ), self::FFL ) );   // not FDS
		$this->assertStringNotContainsString( 'is now .', (string) ConsoleProxy::do_refusal( 'confirm', 'DO-1', self::pos_order( '' ), '' ) );
	}

	// A Draft FDS order ships to the FFL it was built with; the POS doesn't carry
	// a later Change FFL onto it.
	public function test_confirm_refuses_when_the_order_ffl_changed_since_the_do_was_built(): void {
		$refusal = (string) ConsoleProxy::do_refusal( 'confirm', 'DO-1', self::pos_order( 'Draft', self::FFL ), self::OTHER );
		$this->assertStringContainsString( self::FFL, $refusal );
		$this->assertStringContainsString( self::OTHER, $refusal );
		$this->assertNotNull( ConsoleProxy::do_refusal( 'confirm', 'DO-1', self::pos_order( 'Draft', self::FFL ), '' ) );
	}

	public function test_update_ffl_refuses_to_resend_the_ffl_the_order_is_held_on(): void {
		$this->assertNotNull( ConsoleProxy::do_refusal( 'update_ffl', 'DO-1', self::pos_order( 'Hold', self::FFL ), self::FFL ) );
	}

	public function test_only_the_three_do_verbs_are_rechecked(): void {
		foreach ( array( 'confirm', 'cancel', 'update_ffl' ) as $verb ) {
			$this->assertTrue( ConsoleProxy::is_do_verb( $verb ) );
		}
		foreach ( array( 'options', 'create', 'check', 'use_store' ) as $verb ) {
			$this->assertFalse( ConsoleProxy::is_do_verb( $verb ) );
		}
	}

	// The real shape from the POS webhook: placeholder `00` + the code apart.
	public function test_the_ffl_gets_its_real_expiration_code(): void {
		$this->assertSame( '5-43-189-01-9C-11762', \FflCore\OrderMeta::canonical_license( '5-43-189-01-00-11762', '9c' ) );
		$this->assertSame( '5-43-189-01-7A-11762', \FflCore\OrderMeta::canonical_license( '5-43-189-01-7A-11762', '9C' ) );
		$this->assertSame( '5-43-189-01-00-11762', \FflCore\OrderMeta::canonical_license( ' 5-43-189-01-00-11762 ', '' ) );
		$this->assertSame( 'junk', \FflCore\OrderMeta::canonical_license( 'junk', '9C' ) );
	}

	public function test_use_store_sends_the_order_and_the_line_only(): void {
		$args = ConsoleProxy::build_args( 'use_store', 'WOO-1', array( 'woo_line_id' => 11, 'qty' => 5 ) );
		$this->assertSame( array( 'woo_online_order' => 'WOO-1', 'woo_line_id' => '11' ), $args );
		$this->assertSame( 'osa_dropship.console.use_store_stock', ConsoleProxy::pos_method( 'use_store' ) );
	}

	public function test_a_selection_with_a_zero_quantity_is_dropped(): void {
		$args = ConsoleProxy::build_args( 'create', 'WOO-1', array(
			'selections' => array(
				array( 'woo_line_id' => '11', 'distributor' => 'RSR', 'sku' => 'X', 'qty' => 0 ),
				array( 'woo_line_id' => '12', 'distributor' => 'RSR', 'sku' => 'Y', 'qty' => 3 ),
			),
		) );
		$this->assertCount( 1, $args['selections'] );
		$this->assertSame( '12', $args['selections'][0]['woo_line_id'] );
	}

	public function test_an_unknown_verb_builds_no_args(): void {
		$this->assertSame( array(), ConsoleProxy::build_args( 'place_order', 'WOO-1', array( 'x' => 1 ) ) );
	}

	public function test_the_allowlist_has_no_placement_or_settings_method(): void {
		// spec §25.3: the Distributor Console role unlocks this panel's read and
		// confirm surface, never direct placement or settings.
		$methods = implode( ' ', ConsoleProxy::pos_methods() );
		$this->assertStringNotContainsString( 'place_order', $methods );
		$this->assertStringNotContainsString( 'settings', $methods );
	}

	// ------------------------------------------------------ credential safety

	/**
	 * The scoped Frappe key lives server-side only. Anything handed to the
	 * browser (the localized boot payload) must be free of it.
	 */
	public function test_the_boot_payload_carries_no_credential(): void {
		$payload = ConsoleProxy::boot_payload( 42, 'nonce-value', array( 'base_url' => 'https://pos.example.test', 'api_key' => 'KEY123', 'api_secret' => 'SECRET456' ) );
		$flat    = strtolower( wp_json_encode_stub( $payload ) );
		foreach ( array( 'key123', 'secret456', 'api_key', 'api_secret' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $flat, "boot payload must not carry {$needle}" );
		}
	}

	public function test_the_boot_payload_carries_what_the_ui_needs(): void {
		$payload = ConsoleProxy::boot_payload( 42, 'nonce-value', array() );
		$this->assertSame( 42, $payload['order_id'] );
		$this->assertSame( 'nonce-value', $payload['nonce'] );
	}

	public function test_the_boot_payload_carries_only_an_http_pos_address(): void {
		$this->assertSame( 'https://pos.example.test', ConsoleProxy::boot_payload( 1, 'n', array( 'base_url' => 'https://pos.example.test/' ) )['pos_url'] );
		$this->assertSame( '', ConsoleProxy::boot_payload( 1, 'n', array( 'base_url' => 'javascript:alert(1)' ) )['pos_url'] );
		$this->assertSame( '', ConsoleProxy::boot_payload( 1, 'n', array() )['pos_url'] );
	}

	// ---------------------------------------------------- failure degradation

	/**
	 * AC-55: the options call and the DO grid must not sink each other. A POS
	 * timeout is reported as a retryable error, never as "no options" — an empty
	 * ladder reads as "nothing is available to order", which is a different and
	 * dangerous claim.
	 */
	public function test_an_unreachable_pos_is_retryable_not_empty(): void {
		// PosClient reports a timeout as `unreachable` (a WP_Error from the transport).
		$result = ConsoleProxy::error_payload( 'unreachable', 'cURL error 28: Connection timed out' );
		$this->assertTrue( $result['retryable'] );
		$this->assertArrayNotHasKey( 'lines', $result );
	}

	public function test_a_refused_credential_is_not_presented_as_retryable(): void {
		// Retrying a 403 just burns the operator's time; it needs an administrator.
		$result = ConsoleProxy::error_payload( 'forbidden', 'Not permitted' );
		$this->assertFalse( $result['retryable'] );
	}

	/**
	 * A missing order and a refused credential are both "403 PermissionError"
	 * from Frappe, which masks not-found to stop record enumeration. Telling
	 * staff "not allowed" when the truth is "no such order" sends them to an
	 * administrator for a problem an administrator cannot fix — it cost a real
	 * misdiagnosis on this project. Classified separately as soon as the POS
	 * distinguishes them behind the gate.
	 */
	public function test_a_missing_record_is_classified_apart_from_a_refusal(): void {
		$this->assertSame( 'not_found', ConsoleProxy::classify( 404, array() ) );
		$this->assertSame( 'forbidden', ConsoleProxy::classify( 403, array() ) );
	}

	public function test_a_masked_not_found_is_recognised_once_the_pos_names_it(): void {
		// Forward-compatible with the POS reporting DoesNotExistError behind the
		// gate: whoever passed the gate needs no enumeration protection.
		$this->assertSame(
			'not_found',
			ConsoleProxy::classify( 403, array( 'exception' => 'frappe.exceptions.DoesNotExistError' ) )
		);
	}

	public function test_a_missing_record_is_not_retryable_but_says_something_different(): void {
		$missing = ConsoleProxy::error_payload( 'not_found', 'no such order' );
		$refused = ConsoleProxy::error_payload( 'forbidden', 'not permitted' );
		$this->assertFalse( $missing['retryable'] );
		$this->assertNotSame( $refused['message'], $missing['message'] );
	}

	public function test_server_faults_stay_retryable(): void {
		$this->assertSame( 'http_error', ConsoleProxy::classify( 500, array() ) );
		$this->assertTrue( ConsoleProxy::error_payload( 'http_error', 'boom' )['retryable'] );
	}

	/**
	 * A whitelisted method that does not exist yet (a POS endpoint pending
	 * deployment) comes back as a 417 with "Failed to get method … has no
	 * attribute", NOT a 404. Retrying it is pointless — it needs a deploy — and
	 * "POS returned 417" is meaningless to an operator, so it gets its own class
	 * and a plain message.
	 */
	public function test_a_missing_method_is_recognised_as_not_deployed(): void {
		$body = array( 'exception' => "frappe.exceptions.ValidationError: Failed to get method for command x with module 'y' has no attribute 'create_web_orders'" );
		$this->assertSame( 'not_deployed', ConsoleProxy::classify( 417, $body ) );
	}

	public function test_not_deployed_is_not_retryable_and_reads_plainly(): void {
		$out = ConsoleProxy::error_payload( 'not_deployed', 'Failed to get method …' );
		$this->assertFalse( $out['retryable'] );
		$this->assertStringNotContainsString( '417', $out['message'] );
		$this->assertStringNotContainsString( 'get method', $out['message'] );
	}

	public function test_an_ordinary_417_validation_error_is_still_shown(): void {
		// A real frappe.throw (a business rule) must not be swallowed as "not
		// deployed" — only the missing-method signature is.
		$this->assertSame( 'http_error', ConsoleProxy::classify( 417, array( 'exception' => 'ValidationError: order already routed' ) ) );
	}

	public function test_an_error_payload_never_echoes_a_credential(): void {
		// Frappe error bodies can quote the request; the proxy must not relay one.
		$result = ConsoleProxy::error_payload( 'timeout', 'auth failed for api_key KEY123 secret SECRET456' );
		$this->assertStringNotContainsString( 'KEY123', $result['message'] );
		$this->assertStringNotContainsString( 'SECRET456', $result['message'] );
	}
}

/** Minimal stand-in so the test can flatten a payload without WordPress. */
function wp_json_encode_stub( $data ): string {
	return (string) json_encode( $data );
}
