<?php
/**
 * The FFL card on the order screen: what each state shows, which More-menu
 * items exist, and that nothing in it needs window.confirm().
 *
 * The AJAX actions behind the buttons are covered by OrderScreenCrActionsTest;
 * this file is only about what staff are shown.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;
use FflCore\OrderMeta;
use FflCore\OrderScreen;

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

final class OrderScreenPanelTest extends TestCase {

	private const DEALER = '1-22-061-01-00-12345';
	private const CR     = '1-23-456-03-7C-89012';

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array( OrderMeta::OPTION_CR_ENABLED => '1' );
		FflCoreTestWc::install( array() );
	}

	protected function tearDown(): void {
		$GLOBALS['__ffl_test_options'] = array();
		FflCoreTestWc::uninstall();
	}

	private function no_ffl_order(): \WC_Order {
		$order     = new \WC_Order();
		$order->id = 77;
		return $order;
	}

	private function dealer_order(): \WC_Order {
		$order = $this->no_ffl_order();
		$order->update_meta_data( OrderMeta::KEY_LICENSE, self::DEALER );
		$order->update_meta_data( OrderMeta::KEY_NAME, 'ACME GUNS LLC' );
		$order->update_meta_data( OrderMeta::KEY_PHONE, '5125551234' );
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, '2099-05-01' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_STREET, '123 Main St' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_CITY, 'Dallas' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_STATE, 'TX' );
		$order->update_meta_data( OrderMeta::KEY_PREMISE_ZIP, '75201' );
		return $order;
	}

	private function cr_order(): \WC_Order {
		$order = $this->no_ffl_order();
		OrderMeta::write_ffl_meta( $order, OrderMeta::cr_fields( self::CR ) );
		$order->update_meta_data( OrderMeta::KEY_IS_CR, 'yes' );
		return $order;
	}

	private function render( \WC_Order $order ): string {
		ob_start();
		( new OrderScreen() )->render( $order );
		// Markup only: the script names element ids that may not be rendered.
		return (string) preg_replace( '#<script>.*?</script>#s', '', (string) ob_get_clean() );
	}

	private function lane_off(): void {
		unset( $GLOBALS['__ffl_test_options'][ OrderMeta::OPTION_CR_ENABLED ] );
	}

	// ------------------------------------------------------------ the three cards

	public function test_an_order_without_an_ffl_says_so_and_offers_add_dealer(): void {
		$html = $this->render( $this->no_ffl_order() );

		$this->assertStringContainsString( 'ffl-pill--none', $html );
		$this->assertStringContainsString( '>No FFL<', $html );
		$this->assertStringContainsString( '>Add dealer</button>', $html );
		$this->assertStringNotContainsString( 'Change dealer', $html );
		// Nothing to look up, remove or attach a copy to.
		$this->assertStringNotContainsString( 'ffl-core-remove-btn', $html );
		$this->assertStringNotContainsString( 'Open in ATF eZ Check', $html );
		$this->assertStringNotContainsString( 'ffl-core-copy-upload', $html );
	}

	public function test_a_dealer_order_shows_the_dealer_the_way_the_spec_lays_it_out(): void {
		$html = $this->render( $this->dealer_order() );

		$this->assertStringContainsString( 'ffl-pill--ok', $html );
		$this->assertStringContainsString( '>On ATF list<', $html );
		$this->assertStringContainsString( '<p class="ffl-panel__name">ACME GUNS LLC</p>', $html );
		$this->assertStringContainsString( '123 Main St<br />' . "\n" . 'Dallas, TX 75201', $html );
		$this->assertStringContainsString( '<code>' . self::DEALER . '</code> · expires May 2099', $html );
		$this->assertStringContainsString( '(512) 555-1234', $html );
		$this->assertStringContainsString( '>Change dealer</button>', $html );
		$this->assertStringContainsString( 'No signed copy', $html );
	}

	public function test_an_expired_license_is_not_called_on_the_atf_list(): void {
		$order = $this->dealer_order();
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, '2020-01-01' );
		$html = $this->render( $order );

		$this->assertStringContainsString( 'ffl-pill--expired', $html );
		$this->assertStringContainsString( '>License expired<', $html );
		$this->assertStringNotContainsString( 'On ATF list', $html );
		$this->assertStringContainsString( '<span class="ffl-panel__expired">expired Jan 2020</span>', $html );
		$this->assertStringNotContainsString( 'expires', $html );
		// The correction path stays: the dealer can still be changed or removed.
		$this->assertStringContainsString( '>Change dealer</button>', $html );
	}

	public function test_a_license_runs_to_the_end_of_its_expiry_month(): void {
		$order = $this->dealer_order();
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, gmdate( 'Y-m-01' ) );
		$this->assertStringContainsString( 'On ATF list', $this->render( $order ) );

		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, gmdate( 'Y-m-01', strtotime( 'first day of last month' ) ) );
		$this->assertStringContainsString( 'License expired', $this->render( $order ) );
	}

	public function test_the_two_digit_yymm_form_counts_too(): void {
		$order = $this->dealer_order();
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, '2001' ); // Jan 2020
		$this->assertStringContainsString( 'expired Jan 2020', $this->render( $order ) );
	}

	public function test_without_a_readable_expiry_it_stays_on_the_atf_list(): void {
		$order = $this->dealer_order();
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, '7C' );
		$html = $this->render( $order );

		$this->assertStringContainsString( 'On ATF list', $html );
		$this->assertStringNotContainsString( 'License expired', $html );
	}

	public function test_a_cr_order_is_never_flagged_expired(): void {
		$order = $this->cr_order();
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, '2020-01-01' );
		$html = $this->render( $order );

		$this->assertStringContainsString( 'C&amp;R (Type 03)', $html );
		$this->assertStringNotContainsString( 'License expired', $html );
	}

	public function test_an_unreadable_expiry_hides_the_expires_clause(): void {
		$order = $this->dealer_order();
		$order->update_meta_data( OrderMeta::KEY_EXPIRATION, '7C' ); // ATF's own 2-char code, not a date.
		$this->assertStringNotContainsString( 'expires', $this->render( $order ) );
	}

	public function test_a_cr_order_reads_as_ships_to_the_customer_not_as_a_dealer(): void {
		$html = $this->render( $this->cr_order() );

		$this->assertStringContainsString( 'ffl-pill--cr', $html );
		$this->assertStringContainsString( '>C&amp;R (Type 03)<', $html );
		$this->assertStringContainsString( 'Ships to the customer', $html );
		$this->assertStringContainsString( '<code>' . self::CR . '</code>', $html );
		$this->assertStringNotContainsString( 'On ATF list', $html );
		// A dealer is still what the primary button adds.
		$this->assertStringContainsString( '>Add dealer</button>', $html );
	}

	public function test_a_draft_order_only_asks_to_be_created_first(): void {
		$order         = $this->no_ffl_order();
		$order->status = 'auto-draft';
		$html          = $this->render( $order );

		$this->assertStringContainsString( 'You must create the order before adding an FFL.', $html );
		$this->assertStringNotContainsString( 'ffl-panel', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	// ------------------------------------------------------------ More menu

	/** @return array<int,string> The menuitem labels, in order. */
	private function menu_labels( string $html ): array {
		preg_match_all( '/role="menuitem"[^>]*>([^<]+)</', $html, $m );
		return array_map( 'html_entity_decode', $m[1] );
	}

	public function test_dealer_menu_has_cr_ezcheck_then_a_separator_and_remove(): void {
		$html = $this->render( $this->dealer_order() );

		$this->assertSame(
			array( 'Add C&R (03) license', 'Open in ATF eZ Check', 'Remove dealer' ),
			$this->menu_labels( $html )
		);
		$this->assertMatchesRegularExpression( '/eZ Check<\/a><div class="ffl-menu__sep" role="separator"><\/div><button[^>]*is-destructive/', $html );
		$this->assertStringContainsString( 'fflezcheck.atf.gov/FFLEzCheck/fflSearch?licsRegn=1&licsDis=22&licsSeq=12345', $html );
	}

	public function test_cr_menu_has_change_number_and_remove_but_never_ezcheck(): void {
		$html = $this->render( $this->cr_order() );

		$this->assertSame( array( 'Change C&R number', 'Remove C&R license' ), $this->menu_labels( $html ) );
		$this->assertStringNotContainsString( 'ATF eZ Check', $html );
	}

	public function test_no_ffl_menu_is_just_add_cr_and_has_no_separator(): void {
		$html = $this->render( $this->no_ffl_order() );

		$this->assertSame( array( 'Add C&R (03) license' ), $this->menu_labels( $html ) );
		$this->assertStringNotContainsString( 'ffl-menu__sep', $html );
	}

	public function test_switching_the_cr_lane_off_removes_only_the_cr_items(): void {
		$this->lane_off();

		$dealer = $this->render( $this->dealer_order() );
		$this->assertSame( array( 'Open in ATF eZ Check', 'Remove dealer' ), $this->menu_labels( $dealer ) );
		$this->assertStringNotContainsString( 'ffl-core-cr-form', $dealer );

		// An order that is already C&R keeps Remove (that is how it gets fixed) but not Change C&R.
		$cr = $this->render( $this->cr_order() );
		$this->assertSame( array( 'Remove C&R license' ), $this->menu_labels( $cr ) );
		$this->assertStringContainsString( 'ffl-core-change-btn', $cr );
		$this->assertStringNotContainsString( 'ffl-menu__sep', $cr );
	}

	public function test_no_ffl_with_the_lane_off_has_no_menu_at_all(): void {
		$this->lane_off();
		$html = $this->render( $this->no_ffl_order() );

		$this->assertStringNotContainsString( 'ffl-core-more-btn', $html );
		$this->assertStringContainsString( 'ffl-core-change-btn', $html );
	}

	// ------------------------------------------------------------ remove confirmation

	public function test_remove_confirms_in_the_page_and_says_what_happens(): void {
		$html = $this->render( $this->dealer_order() );

		$this->assertStringContainsString( '<dialog class="ffl-dialog" id="ffl-core-remove-dialog"', $html );
		$this->assertStringContainsString( '>Remove the dealer?</p>', $html );
		$this->assertStringContainsString( 'The order ships to the customer&#039;s address again.', $html );
		$this->assertStringContainsString( 'data-action="ffl_core_remove_order_ffl"', $html );
		$this->assertStringContainsString( '>Cancel</button>', $html );
		$this->assertStringContainsString( 'class="button ffl-danger" id="ffl-core-remove-yes">Remove dealer</button>', $html );
		// A native prompt blocks the browser and cannot be driven by QA automation.
		$this->assertStringNotContainsString( 'confirm(', $html );
	}

	public function test_a_cr_order_gets_the_cr_wording_in_the_confirmation(): void {
		$html = $this->render( $this->cr_order() );

		$this->assertStringContainsString( '>Remove the C&amp;R license?</p>', $html );
		$this->assertStringContainsString( 'The order will have no FFL on file.', $html );
	}

	public function test_no_ffl_has_no_remove_dialog(): void {
		$this->assertStringNotContainsString( '<dialog', $this->render( $this->no_ffl_order() ) );
	}

	// ------------------------------------------------------------ forms

	public function test_the_forms_carry_their_action_and_no_helper_paragraphs(): void {
		$html = $this->render( $this->no_ffl_order() );

		$this->assertStringContainsString( 'id="ffl-core-change-form" data-kind="dealer" data-action="ffl_core_change_order_ffl" hidden', $html );
		$this->assertStringContainsString( 'id="ffl-core-cr-form" data-kind="cr" data-action="ffl_core_set_order_cr" hidden', $html );
		$this->assertStringContainsString( 'placeholder="X-XX-XXX-XX-XX-XXXXX"', $html );
		$this->assertStringContainsString( 'placeholder="X-XX-XXX-03-XX-XXXXX"', $html );
		// The old three-step instructions are gone.
		$this->assertStringNotContainsString( 'Instructions', $html );
		$this->assertStringNotContainsString( 'Format:', $html );
		$this->assertStringNotContainsString( 'Click "Add FFL to Order"', $html );
	}

	public function test_the_cr_form_warns_about_replacing_a_dealer_only_when_there_is_one(): void {
		$this->assertStringContainsString( 'Replaces the dealer.', $this->render( $this->dealer_order() ) );
		$this->assertStringNotContainsString( 'Replaces the dealer.', $this->render( $this->no_ffl_order() ) );
		$this->assertStringNotContainsString( 'Replaces the dealer.', $this->render( $this->cr_order() ) );
	}

	public function test_the_panel_carries_the_order_id_and_the_shared_nonce(): void {
		$html = $this->render( $this->dealer_order() );
		$this->assertStringContainsString( 'id="ffl-core-panel" data-order="77" data-nonce="nonce:' . OrderScreen::ACTION_CHANGE_FFL . '"', $html );
	}

	public function test_the_scripts_words_come_from_translatable_strings_not_the_script(): void {
		ob_start();
		( new OrderScreen() )->render( $this->dealer_order() );
		$raw = (string) ob_get_clean();

		$this->assertSame( 1, preg_match( '/data-i18n="([^"]*)"/', $raw, $m ) );
		$strings = json_decode( html_entity_decode( $m[1], ENT_QUOTES ), true );
		$this->assertIsArray( $strings );
		foreach ( array( 'lookup', 'saved', 'removing', 'uploaded', 'update_failed', 'request_failed', 'dealer_invalid', 'cr_invalid' ) as $key ) {
			$this->assertNotEmpty( $strings[ $key ] ?? '', "missing string: {$key}" );
		}
		$script = (string) substr( $raw, (int) strpos( $raw, '<script>' ) );
		$this->assertStringContainsString( 'JSON.parse(root.dataset.i18n)', $script );
		foreach ( array( 'Looking up', 'Reloading', 'Update failed', 'Request failed', 'Type 03 license', 'Removing' ) as $english ) {
			$this->assertStringNotContainsString( $english, $script );
		}
	}

	// ------------------------------------------------------------ mixed split + documents

	public function test_a_mixed_order_lists_what_goes_where(): void {
		$order = $this->dealer_order();
		$order->update_meta_data( '_order_shipment_type', 'mixed' );
		$order->update_meta_data( '_ffl_shipment_items', array( array( 'name' => 'Colt 1911', 'qty' => 1 ) ) );
		$order->update_meta_data( '_regular_shipment_items', array( array( 'name' => 'Sling', 'qty' => 2 ) ) );
		$html = $this->render( $order );

		$this->assertStringContainsString( 'dashicons-building', $html );
		$this->assertStringContainsString( 'dashicons-admin-home', $html );
		$this->assertStringContainsString( 'Ships to FFL dealer:', $html );
		$this->assertStringContainsString( 'Ships to customer address:', $html );
		$this->assertStringContainsString( '<li>Colt 1911 × 1</li>', $html );
		$this->assertStringContainsString( '<li>Sling × 2</li>', $html );
	}

	public function test_a_split_with_one_side_empty_lists_only_the_other(): void {
		$order = $this->dealer_order();
		$order->update_meta_data( '_order_shipment_type', 'mixed' );
		$order->update_meta_data( '_ffl_shipment_items', array( array( 'name' => 'Colt 1911', 'qty' => 1 ) ) );
		$html = $this->render( $order );

		$this->assertStringContainsString( 'dashicons-building', $html );
		$this->assertStringNotContainsString( 'dashicons-admin-home', $html );
	}

	public function test_customer_documents_show_only_when_there_are_some(): void {
		$order = $this->dealer_order();
		$this->assertStringNotContainsString( 'Customer documents', $this->render( $order ) );

		$order->update_meta_data(
			'ffl_core_uploaded_documents',
			array( array( 'doc_type' => 'other', 'filename' => 'other_abc.pdf', 'size' => 2048 ) )
		);
		$html = $this->render( $order );
		$this->assertStringContainsString( 'Customer documents', $html );
		$this->assertStringContainsString( 'other_abc.pdf', $html );
		$this->assertStringContainsString( '2.0 KB', $html );
		$this->assertStringContainsString( 'filename=other_abc.pdf', $html );
	}
}
