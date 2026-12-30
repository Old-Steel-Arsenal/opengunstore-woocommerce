<?php
/**
 * Minimal WordPress hook registry for the pure-PHP unit suite.
 *
 * Lets a test call `register()` on a class and then assert the resulting
 * wiring — which hook, which callback, which priority. That wiring is a real
 * contract here: the restricted-states hold MUST run before the fulfilment
 * listeners and MUST NOT run on a pre-payment hook, and neither of those is
 * expressible as a test of the decision functions alone.
 *
 * @package FflCore\Tests
 */

declare( strict_types=1 );

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['__ffl_test_hooks'][ $hook ][] = array(
			'callback'      => $callback,
			'priority'      => $priority,
			'accepted_args' => $accepted_args,
			'kind'          => 'action',
		);
		return true;
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['__ffl_test_hooks'][ $hook ][] = array(
			'callback'      => $callback,
			'priority'      => $priority,
			'accepted_args' => $accepted_args,
			'kind'          => 'filter',
		);
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
		foreach ( $GLOBALS['__ffl_test_hooks'][ $hook ] ?? array() as $i => $row ) {
			if ( $row['callback'] === $callback && $row['priority'] === $priority ) {
				unset( $GLOBALS['__ffl_test_hooks'][ $hook ][ $i ] );
				return true;
			}
		}
		return false;
	}
}

/** Test helper: forget every recorded registration. */
function ffl_test_reset_hooks(): void {
	$GLOBALS['__ffl_test_hooks'] = array();
}

/**
 * Test helper: the registration recorded for $hook whose callback method name
 * is $method, or null.
 *
 * @return array{callback:mixed,priority:int,accepted_args:int,kind:string}|null
 */
function ffl_test_hook( string $hook, string $method ): ?array {
	foreach ( $GLOBALS['__ffl_test_hooks'][ $hook ] ?? array() as $row ) {
		$cb = $row['callback'];
		if ( is_array( $cb ) && ( $cb[1] ?? '' ) === $method ) {
			return $row;
		}
	}
	return null;
}

/** Test helper: every hook name $method was registered on. @return array<int,string> */
function ffl_test_hooks_for( string $method ): array {
	$found = array();
	foreach ( $GLOBALS['__ffl_test_hooks'] ?? array() as $hook => $rows ) {
		foreach ( $rows as $row ) {
			$cb = $row['callback'];
			if ( is_array( $cb ) && ( $cb[1] ?? '' ) === $method ) {
				$found[] = $hook;
			}
		}
	}
	return $found;
}
