<?php
/**
 * The shared rate-limit counter: what counts, what does not, and whose count
 * it is.
 */
declare( strict_types=1 );

use FflCore\RateLimit;
use FflCore\Tests\RateLimitDb;
use PHPUnit\Framework\TestCase;

final class RateLimitTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new RateLimitDb();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['__ffl_test_ext_cache'], $GLOBALS['__ffl_test_expired_purged'], $_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
	}

	public function test_each_hit_returns_the_running_count(): void {
		$this->assertSame( 1, RateLimit::hit( 'ask', '203.0.113.9', 600 ) );
		$this->assertSame( 2, RateLimit::hit( 'ask', '203.0.113.9', 600 ) );
		$this->assertSame( 2, RateLimit::count( 'ask', '203.0.113.9', 600 ), 'Reading does not count.' );
	}

	public function test_buckets_and_subjects_do_not_share_a_count(): void {
		RateLimit::hit( 'ask', '203.0.113.9', 600 );
		$this->assertSame( 1, RateLimit::hit( 'map', '203.0.113.9', 600 ) );
		$this->assertSame( 1, RateLimit::hit( 'ask', '203.0.113.10', 600 ) );
		$this->assertSame( 0, RateLimit::count( 'ask', '203.0.113.11', 600 ) );
	}

	public function test_undo_gives_one_back_and_never_goes_below_zero(): void {
		RateLimit::hit( 'sell', 'a', 3600 );
		RateLimit::undo( 'sell', 'a', 3600 );
		RateLimit::undo( 'sell', 'a', 3600 );
		$this->assertSame( 0, RateLimit::count( 'sell', 'a', 3600 ) );
		$this->assertSame( 1, RateLimit::hit( 'sell', 'a', 3600 ) );
	}

	public function test_rows_are_laid_out_as_a_transient_so_core_cleans_them_up(): void {
		$before = time();
		RateLimit::hit( 'ask', 'a', 600 );
		$names = array_keys( $GLOBALS['wpdb']->rows );
		$this->assertCount( 2, $names );
		$this->assertStringStartsWith( '_transient_ffl_core_rl_', $names[0] );
		$this->assertSame( str_replace( '_transient_', '_transient_timeout_', $names[0] ), $names[1] );
		$this->assertGreaterThanOrEqual( $before + 600, $GLOBALS['wpdb']->rows[ $names[1] ] );
	}

	public function test_the_address_is_the_connection_not_a_header_the_client_wrote(): void {
		$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.1';
		$this->assertSame( '203.0.113.9', RateLimit::ip() );
	}

	public function test_expired_rows_are_purged_from_the_database_only_where_core_would_skip_it(): void {
		RateLimit::purge();
		$this->assertArrayNotHasKey( '__ffl_test_expired_purged', $GLOBALS );

		$GLOBALS['__ffl_test_ext_cache'] = true;
		RateLimit::purge();
		$this->assertSame( array( true ), $GLOBALS['__ffl_test_expired_purged'] );
	}
}
