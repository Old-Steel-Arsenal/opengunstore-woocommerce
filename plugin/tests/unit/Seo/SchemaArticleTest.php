<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Schema;
use PHPUnit\Framework\TestCase;

/**
 * G16 — Article JSON-LD on blog posts (spec increment, 2026-08-26).
 *
 * The GEO audit found the journal posts carrying no Article schema and no
 * visible update date, which costs them the two signals an AI search engine
 * leans on hardest when deciding whether a page is worth citing: who wrote it
 * and when it was last true.
 *
 * `author` and `publisher` are both references to the one GunStore entity, not
 * fresh nodes — same rule as the product seller. The shop is the byline.
 */
final class SchemaArticleTest extends TestCase {

	private const ORG_ID = 'https://example.test/#gunstore';

	/** @return array<string,string> */
	private function post( array $overrides = array() ): array {
		return array_merge(
			array(
				'headline'  => 'Reading Soviet import marks',
				'url'       => 'https://example.test/journal/soviet-import-marks/',
				'published' => '2026-08-01T14:00:00+00:00',
				'modified'  => '2026-08-20T09:30:00+00:00',
				'image'     => '',
			),
			$overrides
		);
	}

	public function test_node_shape(): void {
		$node = Schema::article_node( $this->post(), self::ORG_ID );

		$this->assertSame( 'https://schema.org', $node['@context'] );
		$this->assertSame( 'Article', $node['@type'] );
		$this->assertSame( 'Reading Soviet import marks', $node['headline'] );
		$this->assertSame( 'https://example.test/journal/soviet-import-marks/', $node['mainEntityOfPage'] );
		$this->assertSame( '2026-08-01T14:00:00+00:00', $node['datePublished'] );
		$this->assertSame( '2026-08-20T09:30:00+00:00', $node['dateModified'] );
	}

	/**
	 * NIT-1: every other node this PR touches carries an @id (GunStore
	 * `#gunstore`, WebPage `#webpage`). Giving Article one lets a future FAQ or
	 * breadcrumb node reference it instead of restating it.
	 */
	public function test_node_carries_a_page_scoped_id(): void {
		$node = Schema::article_node( $this->post(), self::ORG_ID );
		$this->assertSame( 'https://example.test/journal/soviet-import-marks/#article', $node['@id'] );
	}

	/** The store is the byline — a reference, never a second copy of the business. */
	public function test_author_and_publisher_both_reference_the_store(): void {
		$node = Schema::article_node( $this->post(), self::ORG_ID );

		$this->assertSame( array( '@id' => self::ORG_ID ), $node['author'] );
		$this->assertSame( array( '@id' => self::ORG_ID ), $node['publisher'] );
	}

	/**
	 * THE ENTITY TRAP, caught on osa-local before this test existed: the live
	 * node shipped `Mosin-Nagant Buyer&#8217;s Guide` verbatim. get_the_title()
	 * runs the `the_title` filter, and wptexturize turns a straight apostrophe
	 * into `&#8217;` — harmless in HTML, but JSON-LD is not HTML, so a consumer
	 * reads those eight characters literally.
	 *
	 * engine/Audit.php:29 documents the same trap for length measurement; the
	 * decode flags here are deliberately identical to that one.
	 */
	public function test_headline_is_decoded_not_entity_encoded(): void {
		$node = Schema::article_node(
			$this->post( array( 'headline' => 'Mosin-Nagant Buyer&#8217;s Guide &amp; Field Notes' ) ),
			self::ORG_ID
		);

		$this->assertSame( 'Mosin-Nagant Buyer’s Guide & Field Notes', $node['headline'] );
	}

	public function test_headline_markup_is_stripped(): void {
		$node = Schema::article_node(
			$this->post( array( 'headline' => 'Reading <em>Soviet</em> import marks' ) ),
			self::ORG_ID
		);

		$this->assertSame( 'Reading Soviet import marks', $node['headline'] );
	}

	/** A title that is nothing but markup is no title. */
	public function test_headline_of_only_markup_emits_nothing(): void {
		$this->assertSame(
			array(),
			Schema::article_node( $this->post( array( 'headline' => '<span></span>' ) ), self::ORG_ID )
		);
	}

	// ─── featured image ─────────────────────────────────────────────────────

	public function test_featured_image_is_emitted_when_there_is_one(): void {
		$node = Schema::article_node(
			$this->post( array( 'image' => 'https://example.test/wp-content/uploads/mark.jpg' ) ),
			self::ORG_ID
		);
		$this->assertSame( 'https://example.test/wp-content/uploads/mark.jpg', $node['image'] );
	}

	public function test_no_featured_image_means_no_image_key(): void {
		$node = Schema::article_node( $this->post(), self::ORG_ID );
		$this->assertArrayNotHasKey( 'image', $node );

		$node = Schema::article_node( $this->post( array( 'image' => '   ' ) ), self::ORG_ID );
		$this->assertArrayNotHasKey( 'image', $node );
	}

	// ─── dates ──────────────────────────────────────────────────────────────

	/**
	 * A dateModified BEFORE datePublished is a clock artefact — a scheduled post
	 * whose row was written before its publish date, or a timezone slip. Emitting
	 * it tells a search engine the article was edited before it existed, so only
	 * datePublished ships.
	 */
	public function test_modified_before_published_is_dropped(): void {
		$node = Schema::article_node(
			$this->post( array( 'published' => '2026-08-20T09:30:00+00:00', 'modified' => '2026-08-01T14:00:00+00:00' ) ),
			self::ORG_ID
		);

		$this->assertSame( '2026-08-20T09:30:00+00:00', $node['datePublished'] );
		$this->assertArrayNotHasKey( 'dateModified', $node );
	}

	/** Never edited: WordPress reports modified == published. That is a real value. */
	public function test_modified_equal_to_published_is_kept(): void {
		$node = Schema::article_node(
			$this->post( array( 'published' => '2026-08-01T14:00:00+00:00', 'modified' => '2026-08-01T14:00:00+00:00' ) ),
			self::ORG_ID
		);
		$this->assertSame( '2026-08-01T14:00:00+00:00', $node['dateModified'] );
	}

	public function test_unparseable_modified_is_dropped(): void {
		$node = Schema::article_node( $this->post( array( 'modified' => 'not a date' ) ), self::ORG_ID );
		$this->assertArrayNotHasKey( 'dateModified', $node );
	}

	public function test_missing_dates_are_simply_absent(): void {
		$node = Schema::article_node( $this->post( array( 'published' => '', 'modified' => '' ) ), self::ORG_ID );

		$this->assertArrayNotHasKey( 'datePublished', $node );
		$this->assertArrayNotHasKey( 'dateModified', $node );
		$this->assertSame( 'Article', $node['@type'], 'the node still stands without dates' );
	}

	// ─── refusing to emit ───────────────────────────────────────────────────

	/**
	 * headline and mainEntityOfPage are the node's whole reason to exist. Without
	 * either, nothing is emitted rather than an Article that says nothing.
	 */
	public function test_no_node_without_a_headline_or_url(): void {
		$this->assertSame( array(), Schema::article_node( $this->post( array( 'headline' => '' ) ), self::ORG_ID ) );
		$this->assertSame( array(), Schema::article_node( $this->post( array( 'url' => '' ) ), self::ORG_ID ) );
		$this->assertSame( array(), Schema::article_node( $this->post(), '' ) );
	}

	// ─── who gets a node ────────────────────────────────────────────────────

	/**
	 * NIT-4: `is_singular('post')` is true for a private post an administrator
	 * is viewing, and for a password-protected one before the password is given.
	 * Neither is public, so neither gets structured data claiming it is.
	 */
	public function test_only_public_posts_qualify(): void {
		$this->assertTrue( Schema::article_applies( 'publish', '' ) );

		$this->assertFalse( Schema::article_applies( 'private', '' ) );
		$this->assertFalse( Schema::article_applies( 'draft', '' ) );
		$this->assertFalse( Schema::article_applies( 'publish', 'hunter2' ), 'password-protected' );
	}

	// ─── wiring ─────────────────────────────────────────────────────────────

	public function test_article_shares_the_org_nodes_wp_head_hook(): void {
		ffl_test_reset_hooks();
		Schema::register();

		$org     = ffl_test_hook( 'wp_head', 'org' );
		$article = ffl_test_hook( 'wp_head', 'article' );

		$this->assertNotNull( $article );
		$this->assertSame( $org['priority'], $article['priority'] );
		$this->assertNotNull( ffl_test_hook( 'woocommerce_structured_data_context', 'normalize_context' ) );

		ffl_test_reset_hooks();
	}
}
