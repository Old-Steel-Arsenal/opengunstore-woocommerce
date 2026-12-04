<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Sitemap;
use PHPUnit\Framework\TestCase;

/**
 * Posts flagged _ffl_seo_robots_noindex = '1' stay out of the XML sitemap.
 * Posts with no flag, or a cleared flag (''), stay in.
 */
final class SitemapNoindexTest extends TestCase {

	public function test_excludes_flagged_posts_and_keeps_unflagged(): void {
		$mq = Sitemap::drop_noindexed( array( 'post_type' => 'page' ) )['meta_query'];

		$this->assertSame( 'OR', $mq['relation'] );
		$this->assertSame( array( 'key' => '_ffl_seo_robots_noindex', 'compare' => 'NOT EXISTS' ), $mq[0] );
		$this->assertSame( array( 'key' => '_ffl_seo_robots_noindex', 'value' => '1', 'compare' => '!=' ), $mq[1] );
	}

	public function test_preserves_an_existing_meta_query(): void {
		$existing = array( array( 'key' => '_other', 'value' => 'x' ) );
		$mq       = Sitemap::drop_noindexed( array( 'meta_query' => $existing ) )['meta_query'];

		$this->assertSame( 'AND', $mq['relation'] );
		$this->assertSame( $existing, $mq[0] );
		$this->assertSame( 'OR', $mq[1]['relation'] );
	}

	public function test_leaves_other_args_alone(): void {
		$out = Sitemap::drop_noindexed( array( 'post_type' => 'product', 'posts_per_page' => 2000 ) );

		$this->assertSame( 'product', $out['post_type'] );
		$this->assertSame( 2000, $out['posts_per_page'] );
	}
}
