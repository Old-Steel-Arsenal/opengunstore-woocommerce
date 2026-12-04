<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Head;
use PHPUnit\Framework\TestCase;

/**
 * G15 — the posts page (blog index) is a real WP page, and must be treated as
 * one (spec 2026-08-26, P-B).
 *
 * /journal/ is `page_for_posts`. Because WordPress reports it as an archive
 * (`is_singular()` is false), canonical_url() fell through every branch and
 * returned '' — so the page shipped with NO canonical at all, while the page
 * behind it carries perfectly good SEO meta nobody was reading.
 *
 * THE TRAP THIS SUITE PINS: when the blog IS the front page, `is_home()` and
 * `is_front_page()` are BOTH true and `page_for_posts` is 0. The posts-page
 * branch must not fire there, or the site root would canonicalise to a
 * permalink for post 0.
 */
final class HeadPostsPageTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['osa_bc'], $GLOBALS['__ffl_test_options'], $GLOBALS['ffl_test_post_meta'] );
	}

	/** Stage a request for /journal/, the page_for_posts page (id 77). */
	private function stagePostsPage( int $paged = 1 ): void {
		$GLOBALS['osa_bc'] = array(
			'is_home'       => true,
			'is_front_page' => false,
			'is_singular'   => false,
			'permalinks'    => array( 77 => 'https://example.test/journal/' ),
			'query_vars'    => array( 'paged' => $paged ),
		);
		$GLOBALS['__ffl_test_options']['page_for_posts'] = 77;
	}

	// ─── canonical ──────────────────────────────────────────────────────────

	public function test_posts_page_canonical_is_the_pages_permalink(): void {
		$this->stagePostsPage();
		$this->assertSame( 'https://example.test/journal/', Head::canonical_url() );
	}

	public function test_paged_posts_page_canonicalises_to_its_own_page(): void {
		$this->stagePostsPage( 3 );
		$this->assertSame( 'https://example.test/journal/page/3/', Head::canonical_url() );
	}

	/**
	 * Blog-as-front-page: is_home() and is_front_page() are both true and
	 * page_for_posts is 0. The site root wins; nothing dereferences post 0.
	 */
	public function test_blog_as_front_page_still_canonicalises_to_the_root(): void {
		$GLOBALS['osa_bc'] = array(
			'is_home'       => true,
			'is_front_page' => true,
			'is_singular'   => false,
		);
		$GLOBALS['__ffl_test_options']['page_for_posts'] = 0;

		$this->assertSame( 'https://example.test/', Head::canonical_url() );
	}

	/** No page assigned to the blog: nothing to canonicalise to, so nothing is claimed. */
	public function test_unassigned_posts_page_emits_no_canonical(): void {
		$GLOBALS['osa_bc'] = array(
			'is_home'       => true,
			'is_front_page' => false,
			'is_singular'   => false,
		);
		$GLOBALS['__ffl_test_options']['page_for_posts'] = 0;

		$this->assertSame( '', Head::canonical_url() );
	}

	/** Parity: a request that is not the posts page is unaffected. */
	public function test_other_archives_are_untouched(): void {
		$GLOBALS['osa_bc'] = array( 'is_home' => false, 'is_front_page' => false, 'is_singular' => false );
		$this->assertSame( '', Head::canonical_url() );

		$GLOBALS['osa_bc'] = array( 'is_home' => false, 'is_front_page' => false, 'is_singular' => true );
		$GLOBALS['osa_bc']['permalinks'] = array( 0 => 'https://example.test/product/sks/' );
		$this->assertSame( 'https://example.test/product/sks/', Head::canonical_url() );
	}

	// ─── which page backs the request ───────────────────────────────────────

	public function test_posts_page_id_is_only_returned_on_the_posts_page(): void {
		$this->stagePostsPage();
		$this->assertSame( 77, Head::posts_page_id() );

		$GLOBALS['osa_bc']['is_front_page'] = true;
		$this->assertSame( 0, Head::posts_page_id(), 'front page is not the posts page' );

		$GLOBALS['osa_bc'] = array( 'is_home' => false, 'is_front_page' => false );
		$this->assertSame( 0, Head::posts_page_id() );
	}

	// ─── canonical override (MINOR-1) ───────────────────────────────────────

	/** An explicit per-page canonical outranks the permalink, as it does on any singular. */
	public function test_explicit_canonical_override_wins(): void {
		$this->stagePostsPage();
		$GLOBALS['ffl_test_post_meta'][77]['_ffl_seo_canonical'] = 'https://example.test/notes/';

		$this->assertSame( 'https://example.test/notes/', Head::canonical_url() );
	}

	// ─── robots (MINOR-1) ───────────────────────────────────────────────────

	/**
	 * THE HALF-WIRED TRAP. G15 wired the posts page's title, description and
	 * canonical to the page behind it — which makes the editor LOOK connected,
	 * so an admin ticking "noindex" on /journal/ reasonably assumes it took
	 * effect. It did not: robots() only ever consulted is_singular().
	 */
	public function test_posts_page_noindex_is_honoured(): void {
		$this->stagePostsPage();
		$GLOBALS['ffl_test_post_meta'][77]['_ffl_seo_robots_noindex'] = '1';

		$robots = Head::robots( array() );

		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['follow'], 'noindex,follow — the links still get crawled' );
	}

	public function test_posts_page_nofollow_is_honoured(): void {
		$this->stagePostsPage();
		$GLOBALS['ffl_test_post_meta'][77]['_ffl_seo_robots_nofollow'] = '1';

		$this->assertTrue( Head::robots( array() )['nofollow'] );
	}

	public function test_unflagged_posts_page_adds_no_robots_directives(): void {
		$this->stagePostsPage();
		$this->assertSame( array(), Head::robots( array() ) );
	}

	// ─── title / description adoption ───────────────────────────────────────

	/**
	 * MAJOR-3. The overrides handed to the merge are EXPLICIT ones only —
	 * Store::get_post_field(), not Resolver::for_post().
	 *
	 * Resolver::for_post() looks like the natural source and is the wrong one:
	 * its description falls back excerpt → post_content → tagline and its
	 * og_image falls back to the page's featured image, so it is very nearly
	 * never empty. Feeding it here meant "only non-empty values win" no longer
	 * bought parity — a /journal/ page with body text or a featured image would
	 * have silently changed its description and og:image on deploy, with nobody
	 * having configured anything.
	 */
	public function test_a_page_with_content_and_a_thumbnail_but_no_override_changes_nothing(): void {
		$this->stagePostsPage();
		// The realistic shape: real post_content, a featured image, zero SEO meta.
		$GLOBALS['ffl_test_post_meta'][77] = array();

		$this->assertSame( array(), Head::posts_page_overrides( 77 ), 'no overrides set, none reported' );

		$archive = array( 'title' => 'Journal · OSA', 'description' => 'site tagline', 'og_image' => 'https://example.test/default-og.png' );
		$this->assertSame( $archive, Head::merge_posts_page_values( $archive, Head::posts_page_overrides( 77 ) ) );
	}

	public function test_explicit_overrides_are_reported(): void {
		$this->stagePostsPage();
		$GLOBALS['ffl_test_post_meta'][77] = array(
			'_ffl_seo_title'          => 'Field Notes',
			'_ffl_seo_description'    => 'Bench notes on surplus rifles.',
			'_ffl_seo_og_description' => 'Shared blurb.',
		);

		$overrides = Head::posts_page_overrides( 77 );

		$this->assertSame( 'Field Notes', $overrides['title'] );
		$this->assertSame( 'Bench notes on surplus rifles.', $overrides['description'] );
		$this->assertSame( 'Shared blurb.', $overrides['og_description'] );
		$this->assertArrayNotHasKey( 'og_title', $overrides, 'unset overrides are absent, not empty' );
		$this->assertArrayNotHasKey( 'og_image', $overrides );
	}

	/**
	 * The page's own values win where it has them; every value it leaves unset
	 * keeps whatever the archive resolver produced.
	 */
	public function test_page_values_win_only_where_they_are_set(): void {
		$archive = array(
			'title'          => 'Journal · OSA',
			'description'    => 'archive fallback',
			'og_title'       => '',
			'og_description' => '',
			'og_image'       => 'https://example.test/og.png',
		);
		$page = array(
			'title'       => 'Field Notes',
			'description' => 'Bench notes on surplus rifles.',
		);

		$merged = Head::merge_posts_page_values( $archive, $page );

		$this->assertSame( 'Field Notes', $merged['title'] );
		$this->assertSame( 'Bench notes on surplus rifles.', $merged['description'] );
		$this->assertSame( '', $merged['og_title'] );
		$this->assertSame( 'https://example.test/og.png', $merged['og_image'] );
	}

	public function test_empty_page_values_change_nothing(): void {
		$archive = array( 'title' => 'A', 'description' => 'B', 'og_image' => 'C' );
		$page    = array( 'title' => '', 'description' => '   ', 'og_image' => '' );

		$this->assertSame( $archive, Head::merge_posts_page_values( $archive, $page ) );
	}

	/** Keys the archive never had are not invented by the merge. */
	public function test_merge_does_not_introduce_keys(): void {
		$merged = Head::merge_posts_page_values(
			array( 'description' => 'B' ),
			array( 'description' => 'C', 'schema_type' => 'Article' )
		);
		$this->assertSame( array( 'description' => 'C' ), $merged );
	}
}
