<?php
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../opengunstore/includes/seo/db/install.php';

/**
 * Redirects are looked up by their path, so the upgrade rewrites any source
 * stored another way (rows written by hand or by an import).
 */
final class RedirectSourceMigrationTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_sources_become_paths_and_a_path_already_taken_is_left_alone(): void {
		$GLOBALS['wpdb'] = new class() {
			/** @var array<int,string> id => source */
			public array $rows = array(
				1 => '/product/type-53',
				2 => '/old-page/',
				3 => 'no-slash',
				4 => 'https://shop.example.test/moved/here/?utm=x',
				5 => '/Product/Type-53?ref=1',
				6 => '/sale?coupon=1',
			);
			public function get_results( $sql, $output = null ) {
				$out = array();
				foreach ( $this->rows as $id => $source ) {
					$out[] = array( 'id' => $id, 'source' => $source );
				}
				return $out;
			}
			public function update( $table, $data, $where, $format = null, $where_format = null ) {
				$this->rows[ $where['id'] ] = $data['source'];
				return 1;
			}
		};

		ffl_seo_normalize_redirect_sources( 'wp_ffl_seo_redirects' );

		$this->assertSame(
			array(
				1 => '/product/type-53',
				2 => '/old-page/',
				3 => '/no-slash',
				4 => '/moved/here',
				// Its path is row 1's under the column's collation: left as written.
				5 => '/Product/Type-53?ref=1',
				6 => '/sale',
			),
			$GLOBALS['wpdb']->rows
		);
	}
}
