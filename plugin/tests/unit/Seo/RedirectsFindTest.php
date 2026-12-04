<?php
declare( strict_types=1 );

use FflCore\SEO\Redirects;
use PHPUnit\Framework\TestCase;

/**
 * Without a persistent object cache the redirect for a path is one indexed
 * row lookup, not the whole table read on every front-end request — and it
 * answers exactly what the in-memory map answered.
 */
final class RedirectsFindTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new class() {
			public string $prefix = 'wp_';
			/** @var array<int,array{id:int,source:string,target:string,type:int}> */
			public array $table = array();
			/** @var array<int,string> */
			public array $sql = array();
			public function prepare( $sql, ...$args ) { return array( (string) $sql, $args ); }
			public function get_results( $prepared, $output = null ) {
				list( $sql, $args ) = $prepared;
				$this->sql[]        = $sql;
				// MySQL's default collation: no regard to case.
				$wanted = array_map( 'strtolower', $args );
				return array_values( array_filter( $this->table, static fn( array $row ): bool => in_array( strtolower( $row['source'] ), $wanted, true ) ) );
			}
		};
		$GLOBALS['wpdb']->table = array(
			array( 'id' => 1, 'source' => '/product/type-53', 'target' => '/product/type-53-carbine/', 'type' => 301 ),
			array( 'id' => 2, 'source' => '/old-page/', 'target' => '/new-page/', 'type' => 302 ),
			array( 'id' => 3, 'source' => '/Guides/SKS', 'target' => '/guides/sks-rifles/', 'type' => 301 ),
		);
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_the_row_for_the_path_is_asked_for_by_name(): void {
		$hit = Redirects::find( '/product/type-53/?utm_source=x' );

		$this->assertSame( array( 'id' => 1, 'target' => '/product/type-53-carbine/', 'type' => 301 ), $hit );
		$this->assertCount( 1, $GLOBALS['wpdb']->sql );
		$this->assertStringContainsString( 'WHERE source IN (%s, %s)', $GLOBALS['wpdb']->sql[0] );
	}

	public function test_a_source_stored_with_a_trailing_slash_still_matches(): void {
		$this->assertSame( 2, Redirects::find( '/old-page' )['id'] );
	}

	public function test_a_path_that_differs_only_in_case_is_a_different_path(): void {
		$this->assertNull( Redirects::find( '/guides/sks' ) );
		$this->assertSame( 3, Redirects::find( '/Guides/SKS' )['id'] );
	}

	public function test_of_two_rows_for_one_path_the_newer_wins_whatever_order_they_come_back_in(): void {
		$GLOBALS['wpdb']->table = array(
			array( 'id' => 9, 'source' => '/old-page', 'target' => '/newest/', 'type' => 301 ),
			array( 'id' => 2, 'source' => '/old-page/', 'target' => '/new-page/', 'type' => 302 ),
		);
		$this->assertSame( '/newest/', Redirects::find( '/old-page' )['target'] );
	}

	public function test_no_row_is_no_redirect(): void {
		$this->assertNull( Redirects::find( '/product/k98k' ) );
	}
}
