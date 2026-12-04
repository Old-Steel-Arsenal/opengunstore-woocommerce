<?php
/**
 * Nothing in this repository may tell anyone to run WP-CLI with
 * `--context=admin`. That context loads wp-admin/menu.php while WordPress is
 * still loading, WooCommerce's menu code is fatal there, and on a live store
 * the fatal emails the owner a recovery-mode link. No script can catch it: it
 * happens before any `wp eval-file` code runs.
 *
 * For an admin-side run use: wp --user=<admin> --exec='define("WP_ADMIN", true);' ...
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class NoAdminContextTest extends TestCase {

	/** The two files that name the flag in order to warn against it. */
	private const WARNINGS = array( 'plugin/tests/live/hook-dump.php', 'plugin/tests/unit/NoAdminContextTest.php' );

	public function test_no_file_recommends_the_admin_context(): void {
		$root  = dirname( __DIR__, 3 );
		$found = array();
		$files = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
				static fn( SplFileInfo $f ): bool => ! in_array( $f->getFilename(), array( 'node_modules', 'vendor', '.git', 'uploads', 'build' ), true )
			)
		);
		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) + 1 ) );
			if ( ! preg_match( '/\.(php|sh|md|yml|yaml|json|txt|mjs|js)$/', $path ) || in_array( $path, self::WARNINGS, true ) ) {
				continue;
			}
			if ( str_contains( (string) file_get_contents( $file->getPathname() ), '--context=admin' ) ) {
				$found[] = $path;
			}
		}
		$this->assertSame( array(), $found, "Use wp --user=<admin> --exec='define(\"WP_ADMIN\", true);' instead of --context=admin." );
	}
}
