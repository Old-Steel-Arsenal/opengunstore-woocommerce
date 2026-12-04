<?php
declare( strict_types=1 );

use FflCore\SEO\Frontend\Schema;
use FflCore\SEO\Store;
use PHPUnit\Framework\TestCase;

/**
 * The canonical GunStore node ships on EVERY page (MAJOR-4, lead's revised
 * ruling).
 *
 * WHY IT MOVED. The node used to be front-page only, and the product page's
 * seller was rewritten to `{"@id": "…/#gunstore"}`. Google parses structured
 * data per URL and performs no cross-URL graph merging, so that `@id` referred
 * to a node that did not exist on the page it was written on — a dangling
 * reference. The Article node's author/publisher had the same problem.
 *
 * The alternative was for each page to restate the business, which is four
 * copies that will drift — exactly the defect this whole round exists to fix.
 * One node, emitted once per request by the plugin, is the version where drift
 * is impossible. It costs roughly 1.5KB of uncompressed JSON-LD per page.
 *
 * THE THING THIS SUITE GUARDS MOST CAREFULLY is the node that did NOT move.
 * `WebPage#webpage` hard-codes the front page's URL in both its `@id` and its
 * `url`, so lifting the front-page guard off the whole method would have put an
 * identical `#webpage` node — all of them claiming to be the home page — on
 * every URL on the site. It stays behind the guard.
 */
final class SchemaOrgSitewideTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['__ffl_test_options'] = array(
			'woocommerce_default_country' => 'US:TX',
			'woocommerce_store_address'   => '3209 Premier Drive STE117',
			'woocommerce_store_city'      => 'Plano',
			'woocommerce_store_postcode'  => '75075',
			Store::OPTION                 => array(
				'social'  => array( 'og_image_id' => 296 ),
				'profile' => array(
					'name'  => 'Old Steel Arsenal',
					'phone' => '254-555-0100',
					'hours' => 'Tu-Sa 10:30-18:30',
				),
			),
		);
		$GLOBALS['osa_bc'] = array(
			'bloginfo'    => array( 'name' => 'OSA · Old Steel Arsenal', 'description' => 'Cold War surplus' ),
			'theme_mods'  => array( 'custom_logo' => 11 ),
			'attachments' => array(
				11  => array( 'url' => 'https://example.test/logo.png' ),
				296 => array( 'url' => 'https://example.test/og.png', 'width' => 1200, 'height' => 630 ),
			),
		);
		$this->resetSettingsCache();
		Schema::reset_org_emitted();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['__ffl_test_options'], $GLOBALS['osa_bc'] );
		$this->resetSettingsCache();
		Schema::reset_org_emitted();
	}

	private function resetSettingsCache(): void {
		( new ReflectionClass( Store::class ) )->getProperty( 'settings_cache' )->setValue( null, null );
	}

	/** @return list<array<string,mixed>> Every JSON-LD block org() emitted. */
	private function render( bool $front_page ): array {
		$GLOBALS['osa_bc']['is_front_page'] = $front_page;
		ob_start();
		Schema::org();
		$html = (string) ob_get_clean();

		$blocks = array();
		foreach ( preg_match_all( '#<script type="application/ld\+json">(.*?)</script>#s', $html, $m ) ? $m[1] : array() as $raw ) {
			$blocks[] = json_decode( $raw, true );
		}
		return $blocks;
	}

	/** @return list<string> */
	private function ids( array $blocks ): array {
		return array_map( static fn ( array $b ): string => (string) ( $b['@id'] ?? '' ), $blocks );
	}

	// ─── the front page is unchanged ────────────────────────────────────────

	/**
	 * PARITY. The front page emitted GunStore then WebPage before this change,
	 * and emits exactly that, in that order, after it.
	 */
	public function test_the_front_page_still_emits_both_nodes_in_the_same_order(): void {
		$blocks = $this->render( true );

		$this->assertCount( 2, $blocks );
		$this->assertSame( 'SportingGoodsStore', $blocks[0]['@type'] );
		$this->assertSame( 'WebPage', $blocks[1]['@type'] );
		$this->assertSame( array( 'https://example.test/#gunstore', 'https://example.test/#webpage' ), $this->ids( $blocks ) );
	}

	public function test_the_webpage_node_is_untouched(): void {
		$webpage = $this->render( true )[1];

		$this->assertSame(
			array(
				'@context'           => 'https://schema.org',
				'@type'              => 'WebPage',
				'@id'                => 'https://example.test/#webpage',
				'url'                => 'https://example.test/',
				'name'               => 'OSA · Old Steel Arsenal',
				'primaryImageOfPage' => array(
					'@type'  => 'ImageObject',
					'url'    => 'https://example.test/og.png',
					'width'  => 1200,
					'height' => 630,
				),
			),
			$webpage
		);
	}

	// ─── every other page ───────────────────────────────────────────────────

	/**
	 * THE LEAK GATE. `WebPage#webpage` names the home page in both its `@id`
	 * and its `url`. Emitting it anywhere else would tell Google that every URL
	 * on the site is the home page.
	 */
	public function test_a_non_front_page_gets_the_gunstore_node_and_no_webpage_node(): void {
		$blocks = $this->render( false );

		$this->assertCount( 1, $blocks );
		$this->assertSame( 'SportingGoodsStore', $blocks[0]['@type'] );
		$this->assertSame( 'https://example.test/#gunstore', $blocks[0]['@id'] );
	}

	/**
	 * The business node is the SAME node everywhere — that is the whole point.
	 * Byte-identical, front page included.
	 */
	public function test_the_gunstore_node_is_identical_on_and_off_the_front_page(): void {
		$front = $this->render( true )[0];
		Schema::reset_org_emitted();
		$other = $this->render( false )[0];

		$this->assertSame( $front, $other );
		$this->assertSame( 'https://example.test/', $other['url'], 'url identifies the business, not the page' );
	}

	// ─── once per request ───────────────────────────────────────────────────

	/**
	 * Two callers, one node. Without this a theme or plugin calling org() again
	 * — or a second registration — would put two definitions of the same `@id`
	 * on one page, which is the ambiguity the `@id` exists to remove.
	 */
	public function test_the_gunstore_node_is_emitted_at_most_once_per_request(): void {
		$first = $this->render( false );

		ob_start();
		Schema::org();
		$second = (string) ob_get_clean();

		$this->assertCount( 1, $first );
		$this->assertSame( '', $second, 'the second call emits nothing' );
	}

	/** The guard is per-request, not per-process: a new request emits again. */
	public function test_the_guard_resets_between_requests(): void {
		$this->render( false );
		Schema::reset_org_emitted();

		$this->assertCount( 1, $this->render( false ) );
	}

	// ─── the references now resolve ─────────────────────────────────────────

	/**
	 * THE POINT OF ALL OF THIS. A product page's `Offer.seller` is a bare
	 * `{"@id"}`, and this asserts that the id it names is DEFINED among the
	 * JSON-LD blocks on that same page — the reference is no longer dangling.
	 */
	public function test_the_seller_reference_resolves_within_the_same_page(): void {
		$markup = Schema::apply_seller_identity(
			array( 'offers' => array( array( 'seller' => array( '@type' => 'Organization', 'name' => 'OSA' ) ) ) ),
			Schema::seller_reference(
				array( 'name' => 'Old Steel Arsenal' ),
				'OSA · Old Steel Arsenal',
				'https://example.test/#gunstore',
				'https://example.test/'
			)
		);
		$seller_id = $markup['offers'][0]['seller']['@id'];

		$this->assertContains( $seller_id, $this->ids( $this->render( false ) ) );
	}

	/** Same for the Article node's author and publisher on a post page. */
	public function test_the_article_references_resolve_within_the_same_page(): void {
		$article = Schema::article_node(
			array( 'headline' => 'Reading import marks', 'url' => 'https://example.test/journal/marks/' ),
			'https://example.test/#gunstore'
		);

		$defined = $this->ids( $this->render( false ) );
		$this->assertContains( $article['author']['@id'], $defined );
		$this->assertContains( $article['publisher']['@id'], $defined );
	}
}
