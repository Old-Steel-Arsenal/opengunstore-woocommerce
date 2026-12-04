<?php
/**
 * Action Scheduler stand-ins that record what was queued.
 *
 * Kept out of bootstrap.php on purpose: a suite needs to prove the "no Action
 * Scheduler" path too, and function_exists() cannot be undone. Tests that want
 * the functions require this file from a test body; the one that wants them
 * absent runs in a separate process and never does.
 *
 * $GLOBALS['__ffl_test_as'] = [ 'enqueued' => [...], 'scheduled' => [...], 'enqueue_result' => int, 'unscheduled' => [...], 'schedule_throws' => bool, 'unschedule_throws' => bool ]
 */

declare( strict_types=1 );

if ( ! function_exists( 'as_enqueue_async_action' ) ) {
	function as_enqueue_async_action( string $hook, array $args = array(), string $group = '' ) {
		$GLOBALS['__ffl_test_as']['enqueued'][] = compact( 'hook', 'args', 'group' );
		return $GLOBALS['__ffl_test_as']['enqueue_result'] ?? 1;
	}
}
if ( ! function_exists( 'as_schedule_single_action' ) ) {
	function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '' ) {
		if ( ! empty( $GLOBALS['__ffl_test_as']['schedule_throws'] ) ) {
			throw new \RuntimeException( 'scheduler down' );
		}
		// Records how many HTTP calls had happened by now, to prove ordering against the POS call.
		$http_calls_so_far                      = count( \FflCore\Tests\HttpRecorder::$calls );
		$GLOBALS['__ffl_test_as']['scheduled'][] = compact( 'timestamp', 'hook', 'args', 'group', 'http_calls_so_far' );
		return 1;
	}
}
if ( ! function_exists( 'as_unschedule_action' ) ) {
	function as_unschedule_action( string $hook, array $args = array(), string $group = '' ) {
		if ( ! empty( $GLOBALS['__ffl_test_as']['unschedule_throws'] ) ) {
			throw new \RuntimeException( 'scheduler down' );
		}
		$GLOBALS['__ffl_test_as']['unscheduled'][] = compact( 'hook', 'args', 'group' );
		return null;
	}
}
