<?php
/**
 * Admin screens let the layout explain; a line of help text stays only where
 * leaving it out makes people get it wrong. This holds the count of help-text
 * markers per file at what is there now, so new ones need a deliberate change
 * to this list.
 */

declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class AdminCopyBudgetTest extends TestCase {

	private const DIRS = array( 'admin', 'includes/seo/admin', 'includes/growth' );

	/** Files allowed any markers, and how many. Lower a number when you remove one. */
	private const BUDGET = array(
		'admin/assets/dropship-console.js'  => 3,
		'admin/class-dropship-console.php'  => 1,
		'admin/class-map-admin-page.php'    => 3,
		// The Features cards: one line of purpose each (core cards + every module).
		'admin/class-admin-rest.php'        => 3,
		// The marketing modules print their own small admin pages. buyers,
		// capture and crm-sync: the matches are FluentCRM note fields, not copy.
		'includes/growth/analytics.php'     => 1,
		'includes/growth/buyers.php'        => 1,
		'includes/growth/capture.php'       => 1,
		'includes/growth/crm-sync.php'      => 2,
		'includes/growth/heardfrom.php'     => 1,
	);

	// PHP: a description paragraph or a Settings API 'description' arg. The admin
	// app (React): a control's `help` prop, wp-components' slot for help text.
	private const MARKER = '/class=\\\\?["\']description|\'description\'\s*=>|\bhelp=\{|\bhelp:\s*__\(/';

	public function test_no_admin_file_adds_help_text_beyond_its_budget(): void {
		$root = dirname( __DIR__, 2 ) . '/opengunstore/';
		$over = array();
		foreach ( self::DIRS as $dir ) {
			$files = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ),
					// Sources only: the app's build output and its dev dependencies are not ours to budget.
					static fn( SplFileInfo $f ): bool => ! in_array( $f->getFilename(), array( 'node_modules', 'build' ), true )
				)
			);
			foreach ( $files as $file ) {
				if ( ! preg_match( '/\.(php|js|mjs)$/', $file->getFilename() ) ) {
					continue;
				}
				$rel   = substr( $file->getPathname(), strlen( $root ) );
				$count = preg_match_all( self::MARKER, (string) file_get_contents( $file->getPathname() ) );
				if ( $count > ( self::BUDGET[ $rel ] ?? 0 ) ) {
					$over[] = "{$rel}: {$count} (budget " . ( self::BUDGET[ $rel ] ?? 0 ) . ')';
				}
			}
		}
		$this->assertSame(
			array(),
			$over,
			"Help text added to an admin screen. Let the field label, grouping or a placeholder carry it; keep a line only where its absence causes mistakes, and then raise the budget here on purpose.\n"
		);
	}
}
