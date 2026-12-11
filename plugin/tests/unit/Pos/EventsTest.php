<?php
/**
 * Pos\Events — queueing is cheap and silent, delivery is acknowledged or retried
 * on the BACKOFF table, and nothing the visitor typed reaches the log.
 */

declare( strict_types=1 );

use FflCore\Pos\Connection;
use FflCore\Pos\Events;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/pos/class-events.php';

final class EventsTest extends TestCase {

	private const URL   = 'https://pos.test/api/method/ffl_woo_sync.woocommerce.client_api.web_events';
	private const EMAIL = 'ann.secret@example.com';

	private string $log = '';
	/** @var string|false */
	private $old_log = false;

	private static function event( int $n = 1 ): array {
		return array( 'id' => "evt-$n", 'type' => Events::CONTACT_SUBSCRIBED, 'occurred_at' => '2026-11-13T00:00:00+00:00', 'data' => array( 'email' => self::EMAIL ) );
	}

	private function connect(): void {
		$GLOBALS['__ffl_test_options'] = array( Connection::OPTION => array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's' ) );
	}

	protected function setUp(): void {
		require_once __DIR__ . '/../../stubs/action-scheduler.php';
		HttpRecorder::reset();
		$GLOBALS['__ffl_test_as'] = array( 'enqueued' => array(), 'scheduled' => array(), 'unscheduled' => array() );
		$this->connect();
		$this->log     = (string) tempnam( sys_get_temp_dir(), 'evt' );
		$this->old_log = ini_set( 'error_log', $this->log );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', (string) $this->old_log );
		@unlink( $this->log );
	}

	private function logged(): string {
		return (string) file_get_contents( $this->log );
	}

	private function respond( array $message ): void {
		HttpRecorder::stub( self::URL, 200, (string) json_encode( array( 'message' => $message ) ) );
	}

	// --- emit ---------------------------------------------------------------

	public function test_a_malformed_type_is_refused(): void {
		foreach ( array( '', 'contact', 'Contact.subscribed', 'contact.subscribed.now', 'contact.sub-scribed', 'contact. subscribed', "contact.subscribed\n" ) as $type ) {
			$this->assertFalse( Events::emit( $type, array() ), var_export( $type, true ) );
		}
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['enqueued'] );
	}

	public function test_a_site_without_a_pos_connection_queues_nothing(): void {
		$GLOBALS['__ffl_test_options'] = array();
		$this->assertFalse( Events::emit( Events::CONTACT_SUBSCRIBED, array( 'email' => self::EMAIL ) ) );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['enqueued'] );
		$this->assertSame( '', $this->logged(), 'an unconnected site is not an error' );
	}

	public function test_a_valid_event_is_queued_once_with_its_full_shape_and_no_http(): void {
		$before = time();
		$this->assertTrue( Events::emit( Events::CHECKOUT_UPDATED, array( 'step' => 'ffl', 'email' => self::EMAIL ) ) );

		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['enqueued'] );
		$queued = $GLOBALS['__ffl_test_as']['enqueued'][0];
		$this->assertSame( Events::HOOK, $queued['hook'] );
		$this->assertSame( Events::GROUP, $queued['group'] );
		$this->assertCount( 2, $queued['args'] );
		$this->assertSame( 0, $queued['args'][1], 'first attempt' );

		$event = $queued['args'][0];
		$this->assertSame( array( 'id', 'type', 'occurred_at', 'data' ), array_keys( $event ) );
		$this->assertNotSame( '', $event['id'] );
		$this->assertSame( 'checkout.updated', $event['type'] );
		$this->assertSame( array( 'step' => 'ffl', 'email' => self::EMAIL ), $event['data'] );
		$at = strtotime( $event['occurred_at'] );
		$this->assertGreaterThanOrEqual( $before, $at );
		$this->assertLessThanOrEqual( time(), $at );
		$this->assertStringEndsWith( '+00:00', $event['occurred_at'], 'UTC' );

		$this->assertSame( array(), HttpRecorder::$calls, 'the visitor request makes no HTTP call' );
	}

	public function test_the_unsubscribed_event_is_queued_under_its_contract_name_with_the_documented_data(): void {
		// The example in the class docblock (the contract the POS is built against)
		// and the one the POS's own tests take as input are the same JSON.
		$example = '{"email":"pat@example.com","status":"unsubscribed","reason":"Too many emails"}';
		$source  = (string) file_get_contents( __DIR__ . '/../../../opengunstore/includes/pos/class-events.php' );
		$this->assertSame( 1, preg_match( '/^ \*\s+(\{ "email": .*"status": "unsubscribed".*\})$/m', $source, $documented ) );
		$this->assertSame( json_decode( $example, true ), json_decode( $documented[1], true ) );

		$this->assertSame( 'contact.unsubscribed', Events::CONTACT_UNSUBSCRIBED );
		$this->assertTrue( Events::emit( Events::CONTACT_UNSUBSCRIBED, json_decode( $example, true ) ) );
		$event = $GLOBALS['__ffl_test_as']['enqueued'][0]['args'][0];
		$this->assertSame( 'contact.unsubscribed', $event['type'] );
		$this->assertSame( $example, json_encode( $event['data'] ) );
	}

	public function test_each_emit_is_its_own_event_id(): void {
		Events::emit( Events::CONTACT_SUBSCRIBED, array() );
		Events::emit( Events::CONTACT_SUBSCRIBED, array() );
		$ids = array_map( static fn( $q ) => $q['args'][0]['id'], $GLOBALS['__ffl_test_as']['enqueued'] );
		$this->assertCount( 2, array_unique( $ids ) );
	}

	public function test_a_queue_that_refuses_the_event_is_false_not_true(): void {
		$GLOBALS['__ffl_test_as']['enqueue_result'] = 0;
		$this->assertFalse( Events::emit( Events::CONTACT_SUBSCRIBED, array( 'email' => self::EMAIL ) ) );
		$this->assertStringContainsString( 'could not be queued', $this->logged() );
		$this->assertStringNotContainsString( self::EMAIL, $this->logged() );
	}

	// --- deliver ------------------------------------------------------------

	public function test_the_request_is_one_event_with_the_events_timeout(): void {
		$this->respond( array( 'accepted' => array( 'evt-1' ), 'rejected' => array() ) );
		Events::deliver( self::event(), 0 );

		$this->assertCount( 1, HttpRecorder::$calls );
		$call = HttpRecorder::$calls[0];
		$this->assertSame( self::URL, $call['url'] );
		$this->assertSame( Events::TIMEOUT, $call['args']['timeout'] );
		$this->assertSame( array( 'events' => array( self::event() ) ), json_decode( $call['args']['body'], true ) );
	}

	public function test_an_accepted_event_cancels_exactly_the_retry_it_pre_scheduled(): void {
		$this->respond( array( 'accepted' => array( 'evt-0', 'evt-1' ), 'rejected' => array() ) );
		Events::deliver( self::event(), 3 );

		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['unscheduled'] );
		$this->assertSame(
			array( 'hook' => Events::HOOK, 'args' => $GLOBALS['__ffl_test_as']['scheduled'][0]['args'], 'group' => Events::GROUP ),
			$GLOBALS['__ffl_test_as']['unscheduled'][0]
		);
		$this->assertSame( array( self::event(), 4 ), $GLOBALS['__ffl_test_as']['unscheduled'][0]['args'] );
		$this->assertSame( '', $this->logged() );
	}

	public function test_the_last_attempt_pre_schedules_nothing_and_so_cancels_nothing(): void {
		$this->respond( array( 'accepted' => array( 'evt-1' ), 'rejected' => array() ) );
		Events::deliver( self::event(), count( Events::BACKOFF ) );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['unscheduled'] );
	}

	public function test_a_rejected_event_is_logged_without_its_data_and_its_retry_cancelled(): void {
		$this->respond( array( 'accepted' => array(), 'rejected' => array( array( 'id' => 'evt-1', 'reason' => 'invalid_data' ) ) ) );
		Events::deliver( self::event(), 0 );

		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['unscheduled'] );
		$this->assertSame( $GLOBALS['__ffl_test_as']['scheduled'][0]['args'], $GLOBALS['__ffl_test_as']['unscheduled'][0]['args'] );
		$this->assertSame( array( self::event(), 1 ), $GLOBALS['__ffl_test_as']['unscheduled'][0]['args'] );
		$log = $this->logged();
		$this->assertStringContainsString( 'evt-1', $log );
		$this->assertStringContainsString( 'contact.subscribed', $log );
		$this->assertStringContainsString( 'invalid_data', $log );
		$this->assertStringNotContainsString( self::EMAIL, $log );
	}

	public function test_a_pos_that_does_not_know_the_type_yet_is_asked_again(): void {
		$this->respond( array( 'accepted' => array(), 'rejected' => array( array( 'id' => 'evt-1', 'reason' => 'unknown_type' ) ) ) );
		Events::deliver( self::event(), 0 );

		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertSame( array( self::event(), 1 ), $GLOBALS['__ffl_test_as']['scheduled'][0]['args'] );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['unscheduled'], 'the retry stays' );
		$this->assertSame( '', trim( $this->logged() ), 'nothing to log until the retries run out' );

		$GLOBALS['__ffl_test_as']['scheduled'] = array();
		Events::deliver( self::event(), count( Events::BACKOFF ) );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertStringContainsString( 'given up after 8 attempts: unknown_type', $this->logged() );
	}

	public function test_a_rejection_reason_is_reduced_to_a_short_code_before_it_is_logged(): void {
		$this->respond( array( 'accepted' => array(), 'rejected' => array( array( 'id' => 'evt-1', 'reason' => 'invalid email: ann@x.com' ) ) ) );
		Events::deliver( self::event(), 0 );
		$log = $this->logged();
		$this->assertStringNotContainsString( '@', $log );
		$this->assertStringNotContainsString( 'ann@x.com', $log );
		$this->assertStringContainsString( 'invalidemailannxcom', $log );
	}

	public function test_a_rejection_reason_is_capped_and_defaults_to_unspecified(): void {
		$this->respond( array( 'accepted' => array(), 'rejected' => array( array( 'id' => 'evt-1', 'reason' => str_repeat( 'a', 100 ) ) ) ) );
		Events::deliver( self::event(), 0 );
		$this->assertStringContainsString( ': ' . str_repeat( 'a', 40 ), $this->logged() );
		$this->assertStringNotContainsString( str_repeat( 'a', 41 ), $this->logged() );

		foreach ( array( array( 'id' => 'evt-1' ), array( 'id' => 'evt-1', 'reason' => '' ), array( 'id' => 'evt-1', 'reason' => '!!@@' ), array( 'id' => 'evt-1', 'reason' => array( 'x' ) ) ) as $row ) {
			file_put_contents( $this->log, '' );
			$this->respond( array( 'accepted' => array(), 'rejected' => array( $row ) ) );
			Events::deliver( self::event(), 0 );
			$this->assertStringEndsWith( 'rejected by the POS: unspecified', trim( $this->logged() ) );
		}
	}

	public function test_a_rejection_of_a_different_event_does_not_settle_this_one(): void {
		$this->respond( array( 'accepted' => array(), 'rejected' => array( array( 'id' => 'evt-9', 'reason' => 'x' ) ) ) );
		Events::deliver( self::event(), 0 );
		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['unscheduled'] );
	}

	/** @return array<string,array{0:mixed}> */
	public static function unacknowledged(): array {
		return array(
			'unreachable'            => array( new WP_Error( 'http_request_failed', 'timed out' ) ),
			'POS 500'                => array( array( 'response' => array( 'code' => 500 ), 'body' => '{"exception":"boom"}' ) ),
			'not deployed'           => array( array( 'response' => array( 'code' => 417 ), 'body' => '{"exception":"Failed to get method for command ffl_woo_sync.woocommerce.client_api.web_events with module has no attribute \'web_events\'"}' ) ),
			'forbidden'              => array( array( 'response' => array( 'code' => 403 ), 'body' => '{}' ) ),
			'id in neither list'     => array( array( 'response' => array( 'code' => 200 ), 'body' => '{"message":{"accepted":["other"],"rejected":[]}}' ) ),
			'empty message'          => array( array( 'response' => array( 'code' => 200 ), 'body' => '{"message":{}}' ) ),
			'not JSON'               => array( array( 'response' => array( 'code' => 200 ), 'body' => '<html>' ) ),
		);
	}

	/** @dataProvider unacknowledged */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'unacknowledged' )]
	public function test_anything_unacknowledged_keeps_the_pre_scheduled_retry_from_the_backoff_table( $response ): void {
		HttpRecorder::$responses[ self::URL ] = $response;

		foreach ( Events::BACKOFF as $attempt => $delay ) {
			$GLOBALS['__ffl_test_as']['scheduled']   = array();
			$GLOBALS['__ffl_test_as']['unscheduled'] = array();
			$before = time();
			Events::deliver( self::event(), $attempt );

			$this->assertCount( 1, $GLOBALS['__ffl_test_as']['scheduled'], "attempt $attempt" );
			$row = $GLOBALS['__ffl_test_as']['scheduled'][0];
			$this->assertGreaterThanOrEqual( $before + $delay, $row['timestamp'] );
			$this->assertLessThanOrEqual( time() + $delay, $row['timestamp'] );
			$this->assertSame( Events::HOOK, $row['hook'] );
			$this->assertSame( Events::GROUP, $row['group'] );
			$this->assertSame( array( self::event(), $attempt + 1 ), $row['args'] );
			$this->assertSame( array(), $GLOBALS['__ffl_test_as']['unscheduled'], "attempt $attempt keeps its retry" );
		}
		$this->assertSame( '', $this->logged(), 'retrying is quiet' );
	}

	public function test_the_backoff_table_is_the_agreed_one(): void {
		$this->assertSame( array( 60, 300, 1800, 7200, 43200, 86400, 86400 ), Events::BACKOFF );
	}

	public function test_when_retries_run_out_it_gives_up_and_logs_id_type_and_code_only(): void {
		HttpRecorder::$responses[ self::URL ] = new WP_Error( 'http_request_failed', 'timed out for ' . self::EMAIL );

		Events::deliver( self::event(), count( Events::BACKOFF ) );

		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['scheduled'] );
		$log = $this->logged();
		$this->assertStringContainsString( 'evt-1', $log );
		$this->assertStringContainsString( 'contact.subscribed', $log );
		$this->assertStringContainsString( 'unreachable', $log, 'the last error code' );
		$this->assertStringNotContainsString( self::EMAIL, $log );
	}

	public function test_a_throwable_from_the_transport_is_a_retry_not_a_throw(): void {
		// A response object where an array is expected makes the response readers
		// throw an Error, standing in for any failure inside the HTTP layer.
		HttpRecorder::$responses[ self::URL ] = new stdClass();

		Events::deliver( self::event(), 1 );

		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertSame( array( self::event(), 2 ), $GLOBALS['__ffl_test_as']['scheduled'][0]['args'] );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['unscheduled'] );
	}

	public function test_the_retry_is_scheduled_before_the_pos_call_so_a_process_killed_inside_it_still_retries(): void {
		// Stands in for a process killed mid-call: the transport blows up with an
		// Error, and the retry must already have been on the queue when the call began.
		HttpRecorder::$responses[ self::URL ] = new stdClass();

		Events::deliver( self::event(), 2 );

		$this->assertCount( 1, HttpRecorder::$calls, 'the call was attempted' );
		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertSame( 0, $GLOBALS['__ffl_test_as']['scheduled'][0]['http_calls_so_far'], 'scheduled before the HTTP call' );
		$this->assertSame( array( self::event(), 3 ), $GLOBALS['__ffl_test_as']['scheduled'][0]['args'] );
	}

	public function test_a_retry_that_cannot_be_pre_scheduled_does_not_stop_the_send(): void {
		$GLOBALS['__ffl_test_as']['schedule_throws'] = true;
		$this->respond( array( 'accepted' => array( 'evt-1' ), 'rejected' => array() ) );

		Events::deliver( self::event(), 0 );

		$this->assertCount( 1, HttpRecorder::$calls, 'still sent' );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['unscheduled'], 'nothing to cancel' );
		$log = $this->logged();
		$this->assertStringContainsString( 'evt-1', $log );
		$this->assertStringContainsString( 'contact.subscribed', $log );
		$this->assertStringContainsString( 'could not be scheduled', $log );
		$this->assertStringNotContainsString( self::EMAIL, $log );
	}

	public function test_a_failed_cancel_is_logged_and_does_not_throw(): void {
		$GLOBALS['__ffl_test_as']['unschedule_throws'] = true;
		$this->respond( array( 'accepted' => array( 'evt-1' ), 'rejected' => array() ) );

		Events::deliver( self::event(), 1 );

		$this->assertCount( 1, $GLOBALS['__ffl_test_as']['scheduled'] );
		$log = $this->logged();
		$this->assertStringContainsString( 'evt-1', $log );
		$this->assertStringContainsString( 'could not be cancelled', $log );
		$this->assertStringNotContainsString( self::EMAIL, $log );
	}

	public function test_an_exhausted_throwing_transport_logs_the_exception_class_not_its_message(): void {
		HttpRecorder::$responses[ self::URL ] = new stdClass();
		Events::deliver( self::event(), count( Events::BACKOFF ) );
		$this->assertSame( array(), $GLOBALS['__ffl_test_as']['scheduled'] );
		$this->assertStringContainsString( 'Error', $this->logged() );
		$this->assertStringContainsString( 'evt-1', $this->logged() );
	}

	public function test_deliver_never_throws_when_the_retry_cannot_be_scheduled_and_the_send_fails(): void {
		$GLOBALS['__ffl_test_options']               = array(); // → not_configured, which is retried like any error.
		$GLOBALS['__ffl_test_as']['schedule_throws'] = true;

		Events::deliver( self::event(), 0 );

		$this->assertStringContainsString( 'evt-1', $this->logged() );
		$this->assertStringContainsString( 'could not be scheduled', $this->logged() );
		$this->assertStringNotContainsString( self::EMAIL, $this->logged() );
	}

	public function test_hook_and_wiring_constants(): void {
		$this->assertSame( 'ffl_core_pos_event', Events::HOOK );
		$this->assertSame( 'ffl-core-pos', Events::GROUP );
		$this->assertSame( 'ffl_woo_sync.woocommerce.client_api.web_events', Events::METHOD );
		$this->assertSame( 15, Events::TIMEOUT );
		$this->assertSame( 'alert.requested', Events::ALERT_REQUESTED );
	}
}
