<?php
/**
 * The checkout block's stylesheet is enqueued as style-index.css?ver=<block.json
 * version> (WordPress uses the block version for block styles, not the file's
 * hash), so a release that ships new block CSS under an old version leaves
 * browsers on the cached copy. block.json follows the plugin version.
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class BlockVersionTest extends TestCase {

	public function test_block_json_versions_follow_the_plugin(): void {
		$main = (string) file_get_contents( __DIR__ . '/../../opengunstore/opengunstore.php' );
		$this->assertSame( 1, preg_match( "/define\(\s*'FFL_CORE_VERSION',\s*'([^']+)'/", $main, $constant ) );

		foreach ( array( 'src', 'build' ) as $dir ) {
			$meta = json_decode( (string) file_get_contents( __DIR__ . '/../../opengunstore/block/' . $dir . '/block.json' ), true );
			$this->assertSame( $constant[1], $meta['version'] ?? null, "block/$dir/block.json version differs from FFL_CORE_VERSION." );
		}
	}
}
