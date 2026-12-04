<?php
/**
 * The plugin ships to other shops, so its source must not name ours: no store
 * name, no domain, no initialism — in strings, comments or committed build
 * output (it ships too). Zero tolerance; there is no baseline.
 *
 * What a store is called comes from its settings (FflCore\StoreIdentity).
 */
declare( strict_types=1 );

use PHPUnit\Framework\TestCase;

final class NoStoreResidueTest extends TestCase {

	private const ROOT    = __DIR__ . '/../../opengunstore';
	private const PATTERN = '/Old Steel|oldsteelarsenal|California Guns|caligunsandammo|\bOSA\b|\bCGA\b/i';

	/**
	 * Identifiers that stay as they are: stored data and contracts with the POS,
	 * the themes and pages already published. Removed from the text before it is
	 * scanned, so none of them can count as a mention.
	 */
	private const KEPT = array(
		'/_osa_\w*/i',                 // post, order and term meta keys.
		'/\bx-osa-[a-z-]+/i',          // signed-request headers.
		'#\bosa-seo/v1\b#i',           // REST namespace.
		'/\bosa_trk_\w*/i',            // order-tracking form fields and caches.
		'/\bosa-ship__[\w-]*/i',       // shipment email CSS classes.
		'/\[osa_order_tracking\b/i',   // shortcode.
		'#\bosa-growth/v1\b#i',        // email-open pixel REST namespace (in sent email).
		'/\bwp osa-growth\b/i',        // WP-CLI commands.
		'/\bosa_[a-z0-9]+_\w*/i',      // marketing options, hooks, cron events and functions.
		'/\bosa_shipstation_api\b/i',  // credentials option.
		'/\bOSA_SHIPSTATION_\w+/',     // wp-config constants.
		'#\bosa/[a-z-]+#i',            // block names.
		// Every other lower-case osa- / osa_ / --osa- identifier: CSS classes and
		// custom properties, function names, script handles, the companion
		// plugin's slug. Prose is what this test is after, and prose capitalises.
		'/(?<![A-Za-z0-9])osa(?=[-_][a-z0-9])/',
		'/(?<=[-_a-z])osa(?![A-Za-z0-9])/',
		'/\bosa[A-Z]\w*/',             // camelCase JS names.
		'/(["\'])osa\1/',              // the block category slug.
	);

	/** @return array<int,string> "file:line: text" for every mention */
	private static function scan(): array {
		$found = array();
		$files = new RecursiveIteratorIterator(
			new RecursiveCallbackFilterIterator(
				new RecursiveDirectoryIterator( self::ROOT, FilesystemIterator::SKIP_DOTS ),
				static fn( SplFileInfo $f ): bool => 'node_modules' !== $f->getFilename()
			)
		);
		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', substr( $file->getPathname(), strlen( self::ROOT ) + 1 ) );
			if ( ! preg_match( '/\.(php|js|jsx|mjs|css|scss|json|txt)$/', $path ) ) {
				continue;
			}
			foreach ( explode( "\n", (string) file_get_contents( $file->getPathname() ) ) as $i => $line ) {
				if ( preg_match( self::PATTERN, (string) preg_replace( self::KEPT, '', $line ) ) ) {
					$found[] = $path . ':' . ( $i + 1 ) . ': ' . substr( trim( $line ), 0, 120 );
				}
			}
		}
		sort( $found );
		return $found;
	}

	public function test_no_store_names(): void {
		$this->assertSame(
			array(),
			self::scan(),
			"Store names in plugin source. Read the store's name from FflCore\\StoreIdentity, or use neutral wording."
		);
	}

	public function test_the_scan_catches_a_mention_and_spares_kept_identifiers(): void {
		$strip = static fn( string $s ): string => (string) preg_replace( self::KEPT, '', $s );
		foreach ( array( 'Sell to OSA', 'the osa store', 'Old Steel Arsenal', 'info@oldsteelarsenal.com', 'CGA does not', 'OSA-API' ) as $bad ) {
			$this->assertSame( 1, preg_match( self::PATTERN, $strip( $bad ) ), $bad );
		}
		foreach ( array( "'_osa_map_price'", 'x-osa-signature', 'osa-seo/v1', 'osa_trk_nonce', '.osa-ship__row', '[osa_order_tracking]', 'osa_shipstation_api', 'OSA_SHIPSTATION_KEY', 'wp:osa/grade-chip', '.osa-condition-scale', '--osa-ink', 'osa_grade_chip()', 'osa-growth/v1', 'wp osa-growth new-arrivals send', 'osa_ga4_settings', 'osa_review_send' ) as $ok ) {
			$this->assertSame( 0, preg_match( self::PATTERN, $strip( $ok ) ), $ok );
		}
	}
}
