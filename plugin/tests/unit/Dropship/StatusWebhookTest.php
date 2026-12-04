<?php
/**
 * Inbound drop-ship status webhook (POS → shop): signature, cleaning, idempotent
 * apply, tracking hand-off to OrderTracking, and the offline legs view.
 */
declare( strict_types=1 );

use FflCore\Dropship\StatusWebhook;
use FflCore\OrderTracking;
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'absint' ) ) {
	function absint( $v ): int { return abs( (int) $v ); }
}
if ( ! function_exists( 'rest_ensure_response' ) ) {
	function rest_ensure_response( $r ) { return $r; }
}
if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $ns, $route, $args ) { $GLOBALS['__ffl_test_routes'][] = array( $ns, $route, $args ); return true; }
}

require_once __DIR__ . '/../../../opengunstore/includes/class-order-tracking.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-console-proxy.php';
require_once __DIR__ . '/../../../opengunstore/includes/dropship/class-status-webhook.php';
require_once __DIR__ . '/../../../opengunstore/admin/class-console-ajax.php';

/** A request double with the two accessors permit()/handle() use. */
final class StatusWebhookFakeRequest {
	/** @param array<string,string> $headers */
	public function __construct( private string $body, private array $headers = array() ) {}
	public function get_body(): string { return $this->body; }
	public function get_header( $k ) { return $this->headers[ strtolower( $k ) ] ?? null; }
}

/** Just enough $wpdb for the named lock. */
final class StatusWebhookFakeDb {
	public string $prefix = 'wp_';
	/** @var array<int,string> */
	public array $sql = array();
	public function __construct( public string $lock_answer = '1' ) {}
	public function prepare( string $q, ...$args ): string { return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $q ), $args ); }
	public function get_var( string $q ) { $this->sql[] = $q; return $this->lock_answer; }
	public function query( string $q ) { $this->sql[] = $q; return 1; }
}

final class StatusWebhookTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}


	private const SECRET = 's3cret';

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array( 'ffl_core_dropship_pos' => array( 'webhook_secret' => self::SECRET ) );
		$GLOBALS['__ffl_test_orders']  = array();
	}

	private function sign( string $ts, string $body, string $secret = self::SECRET ): string {
		return hash_hmac( 'sha256', $ts . '.' . $body, $secret );
	}

	/** @return array<string,mixed> */
	private function event( array $over = array() ): array {
		return array_merge(
			array(
				'event_id'     => 'DO-1:Placed:2026-09-22 10:00:00',
				'do_name'      => 'DO-1',
				'woo_order_id' => 1609,
				'site'         => 'retail',
				'distributor'  => 'RSR',
				'status'       => 'Placed',
				'hold_reason'  => '',
				'web_ref'      => 'W123',
				'lines'        => array( array( 'item_code' => 'GLK19', 'sku' => 'GLK19G5', 'qty' => 1, 'fulfillment' => 'fds', 'line_status' => 'Acked', 'tracking' => array() ) ),
				'tracking'     => array(),
			),
			$over
		);
	}

	// ----------------------------------------------------------- signature

	public function test_a_correctly_signed_fresh_request_verifies(): void {
		$body = '{"a":1}';
		$this->assertTrue( StatusWebhook::verify( self::SECRET, '1700000000', $this->sign( '1700000000', $body ), $body, 1700000100 ) );
	}

	public function test_signature_is_over_the_raw_body_so_a_changed_byte_fails(): void {
		$sig = $this->sign( '1700000000', '{"a":1}' );
		$this->assertFalse( StatusWebhook::verify( self::SECRET, '1700000000', $sig, '{"a":2}', 1700000000 ) );
	}

	public function test_a_stale_timestamp_fails_even_when_signed(): void {
		$body = '{}';
		$this->assertFalse( StatusWebhook::verify( self::SECRET, '1700000000', $this->sign( '1700000000', $body ), $body, 1700000000 + 301 ) );
		$this->assertTrue( StatusWebhook::verify( self::SECRET, '1700000000', $this->sign( '1700000000', $body ), $body, 1700000000 + 300 ) );
	}

	public function test_fails_closed_without_a_secret_or_headers(): void {
		$body = '{}';
		$this->assertFalse( StatusWebhook::verify( '', '1700000000', $this->sign( '1700000000', $body ), $body, 1700000000 ) );
		$this->assertFalse( StatusWebhook::verify( self::SECRET, '', 'x', $body, 1700000000 ) );
		$this->assertFalse( StatusWebhook::verify( self::SECRET, '1700000000', '', $body, 1700000000 ) );
		$this->assertFalse( StatusWebhook::verify( self::SECRET, 'yesterday', $this->sign( 'yesterday', $body ), $body, 1700000000 ) );
	}

	public function test_permit_reads_the_stored_secret_and_the_headers(): void {
		$body = wp_json_encode( $this->event() );
		$ts   = (string) time();
		$req  = new StatusWebhookFakeRequest( $body, array( 'x-osa-timestamp' => $ts, 'x-osa-signature' => $this->sign( $ts, $body ) ) );
		$this->assertTrue( ( new StatusWebhook() )->permit( $req ) );

		$bad = new StatusWebhookFakeRequest( $body, array( 'x-osa-timestamp' => $ts, 'x-osa-signature' => $this->sign( $ts, $body, 'wrong' ) ) );
		$this->assertInstanceOf( \WP_Error::class, ( new StatusWebhook() )->permit( $bad ) );
	}

	// -------------------------------------------------------------- apply

	public function test_apply_records_the_leg_and_a_note_and_saves_once(): void {
		$order = new \WC_Order( 1609 );
		$out   = StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event() ) );
		$this->assertSame( array( 'ok' => true, 'duplicate' => false, 'stale' => false, 'noted' => true, 'event_id' => 'DO-1:Placed:2026-09-22 10:00:00', 'shipments_added' => 0 ), $out );
		$legs = $order->get_meta( StatusWebhook::META_LEGS );
		$this->assertSame( 'Placed', $legs['DO-1']['status'] );
		$this->assertSame( 'RSR', $legs['DO-1']['distributor'] );
		$this->assertSame( 'GLK19', $legs['DO-1']['lines'][0]['item_code'] );
		$this->assertSame( 1, $order->save_count );
		$this->assertCount( 1, $order->notes );
		$this->assertStringContainsString( 'Drop-ship DO-1: Placed at RSR (ref W123)', $order->notes[0]['note'] ?? $order->notes[0] );
	}

	public function test_the_same_event_id_is_a_no_op(): void {
		$order = new \WC_Order( 1609 );
		$ev    = StatusWebhook::clean_event( $this->event() );
		StatusWebhook::apply( $order, $ev );
		$again = StatusWebhook::apply( $order, $ev );
		$this->assertTrue( $again['duplicate'] );
		$this->assertFalse( $again['noted'] );   // same shape on every branch
		$this->assertFalse( $again['stale'] );
		$this->assertSame( 1, $order->save_count );
		$this->assertCount( 1, $order->notes );
	}

	/** The POS sweep resends with a fresh id once a poll bumped `modified`. */
	public function test_a_resend_of_the_recorded_status_adds_no_second_note(): void {
		$order = new \WC_Order( 1609 );
		StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event() ) );
		$out = StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => 'DO-1:Placed:2026-09-22 10:30:00' ) ) ) );
		$this->assertFalse( $out['duplicate'] );
		$this->assertFalse( $out['noted'] );
		$this->assertCount( 1, $order->notes );
		$this->assertContains( 'DO-1:Placed:2026-09-22 10:30:00', $order->get_meta( StatusWebhook::META_EVENTS ) );
	}

	public function test_a_new_parcel_in_the_same_status_is_noted(): void {
		$order  = new \WC_Order( 1609 );
		$parcel = static fn( string $n ) => array( 'number' => $n, 'carrier' => '', 'shipped_at' => '2026-09-16' );
		StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => 'p1', 'status' => 'Partially Shipped', 'tracking' => array( $parcel( '1Z1' ) ) ) ) ) );
		$out = StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => 'p2', 'status' => 'Partially Shipped', 'tracking' => array( $parcel( '1Z1' ), $parcel( '1Z2' ) ) ) ) ) );
		$this->assertTrue( $out['noted'] );
		$this->assertSame( 1, $out['shipments_added'] );
		$this->assertCount( 2, $order->notes );
	}

	public function test_handle_serialises_on_a_per_order_lock_and_503s_when_busy(): void {
		$GLOBALS['__ffl_test_orders'][1609] = new \WC_Order( 1609 );
		$req = new StatusWebhookFakeRequest( wp_json_encode( $this->event() ) );

		$GLOBALS['wpdb'] = new StatusWebhookFakeDb( '0' );   // another event holds it
		$busy = ( new StatusWebhook() )->handle( $req );
		$this->assertInstanceOf( \WP_Error::class, $busy );
		$this->assertEmpty( $GLOBALS['__ffl_test_orders'][1609]->get_meta( StatusWebhook::META_LEGS ) );

		$GLOBALS['wpdb'] = new StatusWebhookFakeDb( '1' );
		$this->assertTrue( ( new StatusWebhook() )->handle( $req )['ok'] );
		$sql = $GLOBALS['wpdb']->sql;
		$this->assertMatchesRegularExpression( "/^SELECT GET_LOCK\\('ffl_ds_[0-9a-f]{32}_1609', 5\\)$/", $sql[0] );
		$this->assertStringStartsWith( 'SELECT RELEASE_LOCK(', end( $sql ), 'released even on the success path' );
	}

	public function test_a_later_status_for_the_same_leg_overwrites_it(): void {
		$order = new \WC_Order( 1609 );
		StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event() ) );
		StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => 'DO-1:Hold:x', 'status' => 'Hold', 'hold_reason' => 'FFL on file expired' ) ) ) );
		$legs = $order->get_meta( StatusWebhook::META_LEGS );
		$this->assertCount( 1, $legs );
		$this->assertSame( 'Hold', $legs['DO-1']['status'] );
		$this->assertStringContainsString( 'FFL on file expired', end( $order->notes )['note'] ?? end( $order->notes ) );
	}

	public function test_tracking_lands_in_osa_shipments_deduped(): void {
		$order = new \WC_Order( 1609 );
		$ev    = StatusWebhook::clean_event( $this->event( array(
			'event_id' => 'DO-1:Complete:x',
			'status'   => 'Complete',
			'tracking' => array(
				array( 'number' => '9400A', 'carrier' => 'USPS', 'shipped_at' => '2026-09-16' ),
				array( 'number' => '9400A', 'carrier' => 'USPS', 'shipped_at' => '2026-09-16' ),
				array( 'number' => '', 'carrier' => 'USPS' ),
			),
		) ) );
		$out = StatusWebhook::apply( $order, $ev );
		$this->assertSame( 1, $out['shipments_added'] );
		$shipments = $order->get_meta( OrderTracking::META_SHIPMENTS );
		$this->assertCount( 1, $shipments );
		$this->assertSame( '9400A', $shipments[0]['number'] );
		$this->assertSame( 'usps', $shipments[0]['carrier'] );
		$this->assertSame( strtotime( '2026-09-16' ), $shipments[0]['ts'] );
	}

	public function test_events_list_is_capped(): void {
		$order = new \WC_Order( 1609 );
		for ( $i = 0; $i < StatusWebhook::EVENTS_KEPT + 5; $i++ ) {
			StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => "e$i" ) ) ) );
		}
		$this->assertCount( StatusWebhook::EVENTS_KEPT, $order->get_meta( StatusWebhook::META_EVENTS ) );
	}

	public function test_clean_event_strips_markup_and_drops_junk(): void {
		$ev = StatusWebhook::clean_event( array(
			'event_id' => '<b>x</b>', 'do_name' => 'DO-1', 'woo_order_id' => '1609',
			'lines' => array( 'junk', array( 'item_code' => 'A', 'tracking' => array( '', ' 9400 ', array( 'nested' ) ) ) ),
			'tracking' => array( 'junk', array( 'number' => ' 9400 ' ) ),
		) );
		$this->assertSame( 'x', $ev['event_id'] );
		$this->assertSame( 1609, $ev['woo_order_id'] );
		$this->assertCount( 1, $ev['lines'] );
		$this->assertSame( array( '9400' ), $ev['lines'][0]['tracking'] );
		$this->assertSame( '9400', $ev['tracking'][0]['number'] );
	}

	// ------------------------------------------------------------- handle

	public function test_handle_rejects_an_event_without_an_order_or_id(): void {
		$req = new StatusWebhookFakeRequest( wp_json_encode( array( 'status' => 'Placed' ) ) );
		$this->assertInstanceOf( \WP_Error::class, ( new StatusWebhook() )->handle( $req ) );
	}

	public function test_handle_404s_an_unknown_order_and_applies_a_known_one(): void {
		$req = new StatusWebhookFakeRequest( wp_json_encode( $this->event() ) );
		$this->assertInstanceOf( \WP_Error::class, ( new StatusWebhook() )->handle( $req ) );

		$GLOBALS['__ffl_test_orders'][1609] = new \WC_Order( 1609 );
		$out = ( new StatusWebhook() )->handle( $req );
		$this->assertTrue( $out['ok'] );
		$this->assertSame( 'Placed', $GLOBALS['__ffl_test_orders'][1609]->get_meta( StatusWebhook::META_LEGS )['DO-1']['status'] );
	}

	public function test_route_is_registered_on_rest_api_init(): void {
		$GLOBALS['__ffl_test_routes'] = array();
		( new StatusWebhook() )->register_route();
		$this->assertSame( 'ffl-core/v1', $GLOBALS['__ffl_test_routes'][0][0] );
		$this->assertSame( '/dropship-status', $GLOBALS['__ffl_test_routes'][0][1] );
		$this->assertSame( 'POST', $GLOBALS['__ffl_test_routes'][0][2]['methods'] );
		$this->assertNotEmpty( $GLOBALS['__ffl_test_routes'][0][2]['permission_callback'] );
	}

	public function test_recorded_legs_take_the_live_grid_row_shape(): void {
		$rows = \FflCore\Dropship\ConsoleAjax::legs_as_grid_rows( array(
			'DO-1' => array(
				'status' => 'Hold', 'hold_reason' => 'FFL expired', 'distributor' => 'RSR', 'web_ref' => 'W1', 'updated' => 5,
				'lines'  => array( array( 'item_code' => 'GLK19', 'sku' => 'GLK19G5', 'qty' => 2, 'line_status' => 'Acked', 'tracking' => array( '9400A', '9400B' ) ) ),
			),
		) );
		$this->assertSame( 'DO-1', $rows[0]['name'] );
		$this->assertSame( 'Hold', $rows[0]['status'] );
		$this->assertSame( 'GLK19G5', $rows[0]['lines'][0]['sku'] );
		$this->assertSame( 2, $rows[0]['lines'][0]['wish_qty'] );
		$this->assertSame( '9400A,9400B', $rows[0]['lines'][0]['tracking_numbers'] );
		// No live POS → no buttons, only the sentence.
		$this->assertSame( array( 'note' ), array_keys( $rows[0]['actions'] ) );
	}

	/** A retried Placed landing after Complete must not roll the leg back. */
	public function test_an_older_event_is_noted_but_does_not_overwrite_the_leg(): void {
		$order = new \WC_Order( 1609 );
		StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => 'e2', 'status' => 'Complete', 'modified' => '2026-09-22 12:00:00' ) ) ) );
		$out = StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => 'e1', 'status' => 'Placed', 'modified' => '2026-09-22 10:00:00' ) ) ) );
		$this->assertTrue( $out['stale'] );
		$this->assertSame( 'Complete', $order->get_meta( StatusWebhook::META_LEGS )['DO-1']['status'] );
		$this->assertStringContainsString( 'arrived late', end( $order->notes ) );
		// Without stamps on either side (older POS) the last writer still wins.
		StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array( 'event_id' => 'e3', 'status' => 'Hold' ) ) ) );
		$this->assertSame( 'Hold', $order->get_meta( StatusWebhook::META_LEGS )['DO-1']['status'] );
	}

	public function test_is_older_compares_pos_stamps_as_text_and_ignores_blanks(): void {
		$this->assertTrue( StatusWebhook::is_older( '2026-09-22 10:00:00', '2026-09-22 12:00:00.123456' ) );
		$this->assertFalse( StatusWebhook::is_older( '2026-09-22 12:00:00', '2026-09-22 12:00:00' ) );
		$this->assertFalse( StatusWebhook::is_older( '', '2026-09-22 12:00:00' ) );
		$this->assertFalse( StatusWebhook::is_older( '2026-09-22 10:00:00', '' ) );
	}

	/** An unparseable shipped_at must not become ts=0 (the tracking page hides a zero date). */
	public function test_unparseable_shipped_at_falls_back_to_now(): void {
		$order = new \WC_Order( 1609 );
		$before = time();
		StatusWebhook::apply( $order, StatusWebhook::clean_event( $this->event( array(
			'event_id' => 'e9', 'tracking' => array( array( 'number' => '9400Z', 'carrier' => 'usps', 'shipped_at' => 'when the truck leaves' ) ),
		) ) ) );
		$ts = $order->get_meta( OrderTracking::META_SHIPMENTS )[0]['ts'];
		$this->assertGreaterThanOrEqual( $before, $ts );
	}

	public function test_recorded_legs_carry_placed_at_and_fall_back_to_item_code_for_a_blank_sku(): void {
		$rows = \FflCore\Dropship\ConsoleAjax::legs_as_grid_rows( array(
			'DO-2' => array( 'status' => 'Placed', 'placed_at' => '2026-09-22 10:05:00', 'lines' => array( array( 'item_code' => 'GLK19', 'sku' => '', 'qty' => 1 ) ) ),
		) );
		$this->assertSame( '2026-09-22 10:05:00', $rows[0]['placed_at'] );
		$this->assertSame( 'GLK19', $rows[0]['lines'][0]['sku'] );
	}
}
