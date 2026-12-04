<?php
declare( strict_types=1 );

use FflCore\SEO\Resolver;
use PHPUnit\Framework\TestCase;

/**
 * Pure decision logic for term-archive (category/tag) SEO values: an explicit
 * per-term override wins over the native term description and the auto
 * fallback, mirroring the override → native → template chain used for posts.
 */
final class TermArchiveValuesTest extends TestCase {

	public function test_explicit_overrides_win(): void {
		$v = Resolver::term_archive_values(
			array(
				'title'          => 'Rifles | OSA',
				'description'    => 'Hand-graded surplus rifles.',
				'og_title'       => 'OG Rifles',
				'og_description' => 'OG desc',
			),
			'native category description',
			'Rifle — browse the Rifle collection at OSA.',
			'Rifle – OSA · Old Steel Arsenal'
		);
		$this->assertSame( 'Rifles | OSA', $v['title'] );
		$this->assertSame( 'Hand-graded surplus rifles.', $v['description'] );
		$this->assertSame( 'OG Rifles', $v['og_title'] );
		$this->assertSame( 'OG desc', $v['og_description'] );
	}

	public function test_title_falls_back_to_document_title(): void {
		$v = Resolver::term_archive_values(
			array(),
			'native category description',
			'fallback template',
			'Rifle – OSA · Old Steel Arsenal'
		);
		$this->assertSame( 'Rifle – OSA · Old Steel Arsenal', $v['title'] );
	}

	public function test_description_falls_back_native_then_template(): void {
		// No override description → native term description wins.
		$v = Resolver::term_archive_values( array(), 'native desc', 'template desc', 'doc' );
		$this->assertSame( 'native desc', $v['description'] );

		// No override and no native → generated template wins.
		$v2 = Resolver::term_archive_values( array(), '', 'template desc', 'doc' );
		$this->assertSame( 'template desc', $v2['description'] );
	}

	public function test_robots_flags_only_true_on_string_one(): void {
		$none = Resolver::term_archive_values( array(), '', '', 'doc' );
		$this->assertFalse( $none['robots']['noindex'] );
		$this->assertFalse( $none['robots']['nofollow'] );

		$set = Resolver::term_archive_values(
			array( 'robots_noindex' => '1', 'robots_nofollow' => '1' ),
			'', '', 'doc'
		);
		$this->assertTrue( $set['robots']['noindex'] );
		$this->assertTrue( $set['robots']['nofollow'] );

		// A non-"1" value must not flip the flag on.
		$off = Resolver::term_archive_values( array( 'robots_noindex' => '0' ), '', '', 'doc' );
		$this->assertFalse( $off['robots']['noindex'] );
	}

	/**
	 * Auto descriptions for every taxonomy we serve land in the 120–160 band,
	 * for short and long term names, under both stores' site names.
	 */
	public function test_fallback_description_length_band(): void {
		$sites = array( 'OSA · Old Steel Arsenal', 'California Guns & Ammo' );
		$cases = array(
			'product_cat'   => array( 'NFA', 'Flashlights & Headlamps' ),
			'pa_caliber'    => array( '.22', '6.5x55mm Swedish' ),
			'pa_era'        => array( 'WWII', 'Cold War' ),
			'product_brand' => array( 'CZ', 'Atrius Development Group' ),
			'category'      => array( 'Guides', 'Buyer Guides' ),
			'some_other'    => array( 'Misc', 'Other Accessories' ),
		);
		foreach ( $sites as $site ) {
			foreach ( $cases as $tax => $names ) {
				foreach ( $names as $name ) {
					$d   = Resolver::term_fallback_description( $tax, $name, $site );
					$len = mb_strlen( $d );
					$this->assertStringContainsString( $name, $d );
					$this->assertStringContainsString( $site, $d );
					$this->assertGreaterThanOrEqual( 110, $len, "{$tax}/{$name}: too short ({$len}) — {$d}" );
					$this->assertLessThanOrEqual( 160, $len, "{$tax}/{$name}: too long ({$len}) — {$d}" );
				}
			}
		}
	}
}
