<?php
/**
 * Pos\Events::emit on a site without Action Scheduler.
 *
 * Its own file and process: function_exists() cannot be undone, and the other
 * Events tests load the Action Scheduler stand-ins (tests/stubs/action-scheduler.php),
 * which this process never does.
 */

declare( strict_types=1 );

use FflCore\Pos\Connection;
use FflCore\Pos\Events;
use FflCore\Tests\HttpRecorder;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/pos/class-events.php';

final class EventsNoSchedulerTest extends TestCase {

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_emit_is_false_and_says_so_without_leaking_data(): void {
		$this->assertFalse( function_exists( 'as_enqueue_async_action' ) );
		$GLOBALS['__ffl_test_options'] = array( Connection::OPTION => array( 'base_url' => 'https://pos.test', 'api_key' => 'k', 'api_secret' => 's' ) );
		$log = (string) tempnam( sys_get_temp_dir(), 'evt' );
		$old = ini_set( 'error_log', $log );

		$result = Events::emit( Events::ALERT_REQUESTED, array( 'email' => 'ann.secret@example.com' ) );

		ini_set( 'error_log', (string) $old );
		$text = (string) file_get_contents( $log );
		unlink( $log );
		$this->assertFalse( $result );
		$this->assertStringContainsString( 'Action Scheduler', $text );
		$this->assertStringNotContainsString( 'ann.secret', $text );
		$this->assertSame( array(), HttpRecorder::$calls );
	}
}
