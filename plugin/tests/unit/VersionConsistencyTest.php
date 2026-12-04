<?php
/**
 * The plugin header, the FFL_CORE_VERSION constant and readme.txt's Stable tag
 * are one version, bumped together.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class VersionConsistencyTest extends TestCase {

	public function test_header_constant_and_readme_agree(): void {
		$main   = (string) file_get_contents( __DIR__ . '/../../opengunstore/opengunstore.php' );
		$readme = (string) file_get_contents( __DIR__ . '/../../opengunstore/readme.txt' );

		$this->assertSame( 1, preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $main, $header ) );
		$this->assertSame( 1, preg_match( "/define\(\s*'FFL_CORE_VERSION',\s*'([^']+)'/", $main, $constant ) );
		$this->assertSame( 1, preg_match( '/^Stable tag:\s*(\S+)/m', $readme, $stable ) );

		$this->assertSame( $header[1], $constant[1], 'FFL_CORE_VERSION differs from the plugin header.' );
		$this->assertSame( $header[1], $stable[1], 'readme.txt Stable tag differs from the plugin header.' );
	}
}
